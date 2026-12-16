<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use LogicException;

/**
 * 재고 선점 (3단계 Task 2, 설계 5.3).
 *
 * 주문서에 들어온 고객 몫으로 재고를 30분 잡아 두고, 결제하지 않으면 풀어 준다.
 * 방식: products.stock을 "지금 팔 수 있는 수량"으로 쓴다. 잡을 때 빼고, 풀 때 되돌린다.
 *
 * 동시 요청에 안전한 이유 (모두 "읽고 → 판단 → 쓰기" 대신 조건을 건 UPDATE 한 번이다):
 * - 잡기: `stock >= 수량`일 때만 뺀다 → 1,000명이 동시에 와도 DB가 하나씩 판단해 재고 밑으로 내려가지 않는다
 * - 풀기: `status = 'active'`인 줄만 released로 바꾸고, 바꾸는 데 성공한 쪽만 재고를 되돌린다
 *         → 정리 명령과 다른 회원의 선점이 같은 줄을 동시에 풀어도 재고는 한 번만 돌아온다
 * - 회원·상품당 active 선점 1개는 DB 유일 제약(active_key)이 보장한다 (두 탭 동시 진입)
 *
 * 정기 작업(크론)이 없으므로, reserve()가 그 상품의 만료 선점을 먼저 풀고 시작한다.
 * 만료 시각은 다시 들어와도 늘리지 않는다: 새로고침으로 재고를 끝없이 붙잡아 둘 수 없게.
 */
final class StockReservation
{
    /** 선점 유지 시간: 30분 (2026-12-02 사용자 결정, 처음 계획은 10분) */
    public const TTL_SECONDS = 1800;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 회원이 상품을 $quantity개 잡는다.
     *
     * - 같은 회원·상품에 잡는 중인 선점이 있고 수량이 같으면 그대로 다시 쓴다 (주문서 새로고침)
     * - 수량이 다르면(장바구니 수정) 기존 것을 풀고 새로 잡는다. 새로 잡기가 실패하면 기존 것도 그대로 둔다 (한 트랜잭션)
     * - 특가(Task 6): $dealId를 주면 1개만 잡을 수 있고, 선점에 특가 번호를 붙인다. 특가가 다른(정가 포함) 기존 선점은
     *   수량이 같아도 풀고 새로 잡는다. 이미 그 특가를 산 회원이면 DB 유일 제약(deal_key)에 걸려 null
     *
     * @return int|null 선점 번호. 재고가 모자라거나 판매 중이 아니거나 이미 산 특가면 null
     */
    public function reserve(int $memberId, int $productId, int $quantity, ?int $dealId = null): ?int
    {
        if ($quantity < 1) {
            throw new LogicException("선점 수량은 1 이상이어야 합니다: {$quantity}");
        }
        if ($dealId !== null && $quantity !== 1) {
            // 주문서가 먼저 "1인 1개"로 막아야 한다. 여기까지 오면 호출한 코드의 실수
            throw new LogicException("특가 선점은 1개만 잡을 수 있습니다: {$quantity}");
        }

        $this->releaseExpired($productId);

        $existing = $this->activeReservation($memberId, $productId);
        if ($existing !== null && (int) $existing['quantity'] === $quantity && self::sameDeal($existing, $dealId)) {
            return (int) $existing['id'];
        }

        $now = date('Y-m-d H:i:s');   // 시간은 PHP에서 계산 (프로젝트 규칙)

        $this->db->transBegin();
        try {
            if ($existing !== null) {
                $this->releaseRow((int) $existing['id'], $now);
            }

            if (! $this->takeStock($productId, $quantity)) {
                $this->db->transRollback();   // 기존 선점 해제도 함께 되돌린다

                return null;
            }

            $this->db->table('stock_reservations')->insert([
                'member_id'  => $memberId,
                'product_id' => $productId,
                'quantity'   => $quantity,
                'deal_id'    => $dealId,
                'status'     => 'active',
                'expires_at' => date('Y-m-d H:i:s', strtotime($now) + self::TTL_SECONDS),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $id = (int) $this->db->insertID();

            $this->db->transCommit();

            return $id;
        } catch (DatabaseException $e) {
            $this->db->transRollback();
            // 1062 = 유일 제약 위반. 둘 중 하나다 (롤백했으니 재고는 그대로):
            // - active_key: 같은 회원이 다른 탭에서 동시에 먼저 잡았다 → 그 선점을 쓴다 (특가가 같을 때만)
            // - deal_key: 이미 그 특가를 샀다(consumed) → 잡는 중인 선점이 없거나 특가가 달라 null
            if ($e->getCode() === 1062) {
                $other = $this->activeReservation($memberId, $productId);

                return $other !== null && self::sameDeal($other, $dealId) ? (int) $other['id'] : null;
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 선점 하나를 바로 푼다 (결제 실패, 주문서에서 빠진 상품 등).
     *
     * @return bool 이번 호출로 풀었으면 true, 이미 풀렸거나 확정된 선점이면 false
     */
    public function release(int $reservationId): bool
    {
        $this->db->transBegin();
        try {
            $released = $this->releaseRow($reservationId, date('Y-m-d H:i:s'));
            $this->db->transCommit();

            return $released;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 만료된 선점을 풀어 재고를 되돌린다. reserve()가 상품별로, `spark reservations:release`가 전체를 부른다.
     *
     * @return int 이번 호출로 푼 선점 수
     */
    public function releaseExpired(?int $productId = null): int
    {
        $now   = date('Y-m-d H:i:s');
        $query = $this->db->table('stock_reservations')->select('id')
            ->where('status', 'active')
            ->where('expires_at <=', $now);
        if ($productId !== null) {
            $query->where('product_id', $productId);
        }

        $released = 0;
        foreach ($query->get()->getResultArray() as $row) {
            // 한 줄씩 따로 처리: 다른 요청이 먼저 푼 줄은 releaseRow()가 false를 돌려줄 뿐이다
            if ($this->release((int) $row['id'])) {
                $released++;
            }
        }

        return $released;
    }

    /**
     * 결제 승인 때 선점을 확정한다 (Task 5).
     *
     * - 잡는 중(active): 만료 시각이 지났어도 아직 풀리지 않았으면 재고가 그대로 잡혀 있으므로 그대로 확정
     * - 이미 풀림(released): 재고가 남아 있으면 다시 잡아서 확정, 없으면 false (재고는 0 아래로 내려가지 않는다)
     * - 이미 같은 주문으로 확정됨: true (승인 요청 재시도에도 재고를 두 번 빼지 않는다). 다른 주문이면 false
     */
    public function consume(int $reservationId, int $orderId): bool
    {
        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            $this->db->table('stock_reservations')
                ->where('id', $reservationId)
                ->where('status', 'active')
                ->update(['status' => 'consumed', 'order_id' => $orderId, 'updated_at' => $now]);
            if ($this->db->affectedRows() === 1) {
                $this->db->transCommit();

                return true;
            }

            $row = $this->db->table('stock_reservations')->where('id', $reservationId)->get()->getRowArray();

            if ($row === null || $row['status'] === 'consumed') {
                $this->db->transRollback();

                return $row !== null && (int) $row['order_id'] === $orderId;
            }

            // released: 재고를 다시 잡을 수 있을 때만 확정한다
            if (! $this->takeStock((int) $row['product_id'], (int) $row['quantity'])) {
                $this->db->transRollback();

                return false;
            }
            $this->db->table('stock_reservations')
                ->where('id', $reservationId)
                ->where('status', 'released')
                ->update(['status' => 'consumed', 'order_id' => $orderId, 'updated_at' => $now]);
            if ($this->db->affectedRows() !== 1) {
                $this->db->transRollback();   // 그사이 다른 요청이 확정했다: 방금 뺀 재고도 되돌린다

                return false;
            }

            $this->db->transCommit();

            return true;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 팔린(consumed) 선점을 되돌린다: 주문 상품 취소 (Task 7).
     *
     * consumed → released로 바꾸는 데 성공했을 때만 재고를 되돌린다 (취소 연타에도 재고는 한 번만).
     * released가 되면 특가 "1인 1개" 칸(deal_key는 active·consumed만 셈)도 비어 그 특가를 다시 살 수 있다.
     * 호출한 쪽의 트랜잭션 안에서 쓴다 (취소 전체가 한 덩어리).
     *
     * @return bool 이번 호출로 되돌렸으면 true
     */
    public function returnConsumed(int $reservationId): bool
    {
        $this->db->table('stock_reservations')
            ->where('id', $reservationId)
            ->where('status', 'consumed')
            ->update(['status' => 'released', 'updated_at' => date('Y-m-d H:i:s')]);
        if ($this->db->affectedRows() !== 1) {
            return false;
        }

        $row      = $this->db->table('stock_reservations')->select('product_id, quantity')->where('id', $reservationId)->get()->getRowArray();
        $products = $this->db->prefixTable('products');
        $this->db->query("UPDATE {$products} SET stock = stock + ? WHERE id = ?", [(int) $row['quantity'], (int) $row['product_id']]);

        return true;
    }

    /**
     * 이 회원이 주문서를 열면 stock으로 돌아올 수량 (10단계 Task 2, 장바구니·주문서의 "살 수 있는 수량").
     * = 이 회원이 잡아 둔 것(reserve가 다시 쓰거나 바꿔 잡음) + 누구 것이든 시간이 지난 것(reserve가 먼저 풂).
     *
     * @param list<int> $productIds
     *
     * @return array<int, int> 상품 번호 => 수량 (없는 상품은 빠짐)
     */
    public function reclaimable(int $memberId, array $productIds): array
    {
        $rows = $this->db->table('stock_reservations')->select('product_id')->selectSum('quantity', 'held')
            ->whereIn('product_id', $productIds)->where('status', 'active')
            ->groupStart()->where('member_id', $memberId)->orWhere('expires_at <=', date('Y-m-d H:i:s'))->groupEnd()
            ->groupBy('product_id')->get()->getResultArray();

        return array_map('intval', array_column($rows, 'held', 'product_id'));
    }

    /** 선점이 풀리는 시각. reserve()가 준 번호로 부른다 (다시 쓴 선점이면 처음 잡은 시각 기준이라 지금 + 30분이 아니다) */
    public function expiresAt(int $reservationId): string
    {
        return $this->db->table('stock_reservations')->select('expires_at')->where('id', $reservationId)->get()->getRow()->expires_at;
    }

    /** 회원·상품의 잡는 중인 선점 (없으면 null) */
    private function activeReservation(int $memberId, int $productId): ?array
    {
        return $this->db->table('stock_reservations')->select('id, quantity, deal_id')
            ->where('member_id', $memberId)
            ->where('product_id', $productId)
            ->where('status', 'active')
            ->get()->getRowArray();
    }

    /** 선점의 특가 번호가 $dealId와 같은가 (둘 다 정가(null)여도 같다) */
    private static function sameDeal(array $reservation, ?int $dealId): bool
    {
        return ($reservation['deal_id'] === null ? null : (int) $reservation['deal_id']) === $dealId;
    }

    /** 판매 중이고 재고가 충분할 때만 재고를 뺀다. 성공하면 true (호출한 쪽의 트랜잭션 안에서 쓴다) */
    private function takeStock(int $productId, int $quantity): bool
    {
        $products = $this->db->prefixTable('products');
        $this->db->query(
            "UPDATE {$products} SET stock = stock - ? WHERE id = ? AND status = 'on_sale' AND stock >= ?",
            [$quantity, $productId, $quantity],
        );

        return $this->db->affectedRows() === 1;
    }

    /** active인 선점을 released로 바꾸는 데 성공했을 때만 재고를 되돌린다 (호출한 쪽의 트랜잭션 안에서 쓴다) */
    private function releaseRow(int $reservationId, string $now): bool
    {
        $this->db->table('stock_reservations')
            ->where('id', $reservationId)
            ->where('status', 'active')
            ->update(['status' => 'released', 'updated_at' => $now]);
        if ($this->db->affectedRows() !== 1) {
            return false;
        }

        $row      = $this->db->table('stock_reservations')->select('product_id, quantity')->where('id', $reservationId)->get()->getRowArray();
        $products = $this->db->prefixTable('products');
        $this->db->query("UPDATE {$products} SET stock = stock + ? WHERE id = ?", [(int) $row['quantity'], (int) $row['product_id']]);

        return true;
    }
}
