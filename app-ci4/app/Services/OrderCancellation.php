<?php

namespace App\Services;

use App\Services\Payment\PaymentGateway;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use RuntimeException;

/**
 * 주문 상품 부분 취소와 구매 확정 (3단계 Task 7, 설계 6.3 · 7) + 관리자 취소·환불·배송 진행 (4단계 Task 4).
 * 고객 취소·관리자 취소·환불은 모두 reverse() 하나로 처리한다: 같은 규칙을 두 곳에 두지 않으려고.
 *
 * 취소는 "줄(주문 상품) 단위"다. 한 줄을 취소하면 그 줄의 것만 돌아온다:
 * - 재고: 그 줄의 팔린 선점을 되돌린다 (StockReservation::returnConsumed)
 * - 돈: 그 줄의 실결제액(paid_amount)만 PG 부분 취소
 * - 적립금: 주문 때 그 줄에 나눠 저장한 몫(points_used)만 복구. 그사이 만료된 몫은 돌려주지 않는다(소멸)
 * 금액을 취소 시점에 다시 계산하지 않고 주문 때 저장한 값을 그대로 되돌리므로, 모든 줄을 취소하면
 * 처음 결제·사용한 금액과 1원도 다르지 않다 (리뷰 포인트 3).
 *
 * 두 번 처리되지 않는 이유: 상태 변경이 "지금 상태가 X일 때만"인 조건부 UPDATE(OrderStatus::transition)라
 * 연타·동시 요청 중 하나만 통과한다. 취소 기록(payment_cancels.order_item_id)과 적립(point_entries.order_item_id)의
 * UNIQUE가 2차로 막는다.
 */
final class OrderCancellation
{
    /** 고객이 취소할 수 있는 상태: 배송 전까지 (OrderStatus의 허용 변경과 같다) */
    private const CANCELLABLE = [OrderStatus::PAID, OrderStatus::PREPARING];

    /** 고객 본인 취소의 기록 사유. 고객 화면은 이것과 다른 사유(= 관리자가 적은 것)만 "사유:"로 보여 준다 */
    public const CUSTOMER_REASON = '고객 부분 취소';

    private readonly PointLedger $points;
    private readonly StockReservation $reservations;
    private readonly AdminActivity $activity;   // 관리자 취소·환불의 작업 로그 (4단계 Task 4)

    public function __construct(private readonly BaseConnection $db, private readonly PaymentGateway $gateway)
    {
        $this->points       = new PointLedger($db);
        $this->reservations = new StockReservation($db);
        $this->activity     = new AdminActivity($db);
    }

    /**
     * 주문 상품 한 줄을 취소한다. 재고·적립금·취소 기록·PG 부분 취소를 한 덩어리로 처리한다:
     * PG 취소가 실패하면 DB 변경도 모두 되돌린다 (돈이 안 돌아갔는데 "취소됨"이 되지 않게).
     *
     * @return array{refunded: int, points_restored: int, points_forfeited: int}
     *
     * @throws PageNotFoundException 남의 주문이거나 주문 번호와 주문 상품이 맞지 않음
     * @throws OrderActionRejected   취소할 수 없는 상태 (이유 = 고객에게 보일 문구)
     */
    public function cancelItem(int $memberId, string $orderNo, int $itemId): array
    {
        $item = $this->findItem($memberId, $orderNo, $itemId);
        if (! in_array($item['status'], self::CANCELLABLE, true)) {
            throw new OrderActionRejected(self::cancelRefusal($item['status']));
        }

        return $this->reverse($item, OrderStatus::CANCELLED, 'member', $memberId, self::CUSTOMER_REASON, true);
    }

    /**
     * 관리자가 배송 전(결제완료·상품준비중) 주문 상품을 취소한다 (4단계 Task 4). 처리는 고객 취소와 같다(reverse).
     * 다른 점: 사유 필수, 상태 이력의 "누가" = 관리자, 작업 로그 1줄(PG 호출 전, 같은 트랜잭션).
     * "이 주문의 상품인지"는 부르는 쪽(관리자 화면)이 주문 번호로 확인한다.
     *
     * @return array{refunded: int, points_restored: int, points_forfeited: int}
     *
     * @throws PageNotFoundException 없는 주문 상품
     * @throws OrderActionRejected   사유 없음, 취소할 수 없는 상태 (이유 = 관리자에게 보일 문구)
     */
    public function cancelByAdmin(int $adminId, int $itemId, string $reason): array
    {
        $item   = $this->findItemById($itemId);
        $reason = self::requireReason($reason, '취소');
        if (! in_array($item['status'], self::CANCELLABLE, true)) {
            throw new OrderActionRejected(self::adminCancelRefusal($item['status']));
        }

        return $this->reverse($item, OrderStatus::CANCELLED, 'admin', $adminId, $reason, true,
            fn (int $paid) => $this->activity->record($adminId, 'order_item.cancel', 'order_item', $itemId,
                ['status' => $item['status']], ['status' => OrderStatus::CANCELLED, 'amount' => $paid, 'reason' => $reason]));
    }

    /**
     * 관리자가 배송완료된(구매 확정 전) 주문 상품을 환불한다 (4단계 Task 4): 실결제액 부분 취소 + 쓴 적립금 복구.
     * 재고는 $restock일 때만 되돌린다(반품이 정상 입고됐을 때. 불량 반품까지 팔 수 있는 재고가 되면 안 된다).
     * 구매 확정 뒤에는 적립까지 얽혀 범위 밖이라 거절한다(계획서 확정 값).
     *
     * @return array{refunded: int, points_restored: int, points_forfeited: int}
     *
     * @throws PageNotFoundException 없는 주문 상품
     * @throws OrderActionRejected   사유 없음, 배송완료가 아님
     */
    public function refundByAdmin(int $adminId, int $itemId, string $reason, bool $restock): array
    {
        $item   = $this->findItemById($itemId);
        $reason = self::requireReason($reason, '환불');
        if ($item['status'] !== OrderStatus::DELIVERED) {
            throw new OrderActionRejected(self::refundRefusal($item['status']));
        }

        return $this->reverse($item, OrderStatus::REFUNDED, 'admin', $adminId, $reason, $restock,
            fn (int $paid) => $this->activity->record($adminId, 'order_item.refund', 'order_item', $itemId,
                ['status' => $item['status']], ['status' => OrderStatus::REFUNDED, 'amount' => $paid, 'reason' => $reason, 'restock' => $restock]));
    }

    /**
     * 주문 상품 한 줄을 되돌린다 (고객 취소·관리자 취소·환불이 모두 쓰는 하나뿐인 처리).
     * 상태 → (재고) → 적립금 → 취소 기록 → $record(작업 로그) → PG 부분 취소를 한 트랜잭션으로.
     * PG가 마지막이라 PG가 실패하면 작업 로그까지 모두 롤백된다 (돈이 안 돌아갔는데 "취소됨"·로그만 남지 않게).
     *
     * @param callable|null $record function(int $paid): void — 관리자 작업 로그
     * @return array{refunded: int, points_restored: int, points_forfeited: int}
     */
    private function reverse(array $item, string $to, string $actorType, int $actorId, string $reason, bool $restock, ?callable $record = null): array
    {
        $itemId  = (int) $item['id'];
        $payment = $this->db->table('payments')->where('order_id', $item['order_id'])->get()->getRowArray();
        $paid    = (int) $item['paid_amount'];

        $this->db->transBegin();
        try {
            $this->transition($itemId, $item['status'], $to, $actorType, $actorId);

            if ($restock && $item['reservation_id'] !== null) {
                $this->reservations->returnConsumed((int) $item['reservation_id']);
            }
            $points = (int) $item['points_used'] > 0
                ? $this->points->restore((int) $item['order_id'], (int) $item['points_used'])
                : ['restored' => 0, 'forfeited' => 0];

            $this->db->table('payment_cancels')->insert([
                'payment_id'       => $payment['id'],
                'order_item_id'    => $itemId,
                'amount'           => $paid,
                'points_restored'  => $points['restored'],
                'points_forfeited' => $points['forfeited'],
                'reason'           => $reason,
                'created_at'       => date('Y-m-d H:i:s'),
            ]);

            if ($record !== null) {
                $record($paid);
            }

            // PG는 마지막에: 여기서 실패하면 위의 DB 변경이 모두 롤백된다. 적립금으로 전부 낸 줄(0원)은 돌려줄 돈이 없다
            if ($paid > 0) {
                $this->gateway->cancel($payment['tid'], $paid, $reason);
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['refunded' => $paid, 'points_restored' => $points['restored'], 'points_forfeited' => $points['forfeited']];
    }

    /**
     * 배송완료된 주문 상품을 구매 확정하고, 그 줄 실결제액의 1%를 1년짜리 적립금으로 준다 (설계 7).
     *
     * @return int 적립한 금액
     *
     * @throws PageNotFoundException 남의 주문이거나 주문 번호와 주문 상품이 맞지 않음
     * @throws OrderActionRejected   배송완료가 아님 (이미 확정한 경우 포함)
     */
    public function confirmItem(int $memberId, string $orderNo, int $itemId): int
    {
        $item = $this->findItem($memberId, $orderNo, $itemId);
        if ($item['status'] !== OrderStatus::DELIVERED) {
            throw new OrderActionRejected($item['status'] === OrderStatus::CONFIRMED
                ? '이미 구매 확정한 상품입니다.'
                : '배송완료된 상품만 구매 확정할 수 있습니다.');
        }
        $earned = PointLedger::earnAmountFor((int) $item['paid_amount']);

        $this->db->transBegin();
        try {
            $this->transition($itemId, OrderStatus::DELIVERED, OrderStatus::CONFIRMED, 'member', $memberId);
            $this->points->earn($memberId, $earned, $itemId);
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $earned;
    }

    /**
     * 관리자 배송 처리 (4단계 Task 4, 13단계 Task 1에서 컨트롤러에서 옮김): 주문 상품들을 $from 단계에서 다음 칸으로 한 칸씩.
     * 줄마다 "상태 변경 + 이력 + 작업 로그"가 한 트랜잭션이다. 규칙(다음 칸, 100건 한도, 건너뛰기)은 OrderStatus::advanceMany에 있다.
     *
     * @param list<int> $itemIds
     * @return array{changed: list<int>, skipped: list<array{id: int, reason: string}>}
     */
    public function advanceByAdmin(int $adminId, array $itemIds, string $from): array
    {
        return OrderStatus::advanceMany($this->db, $itemIds, $from, 'admin', $adminId, fn (int $itemId, string $before, string $after) => $this->activity
            ->record($adminId, 'order_item.advance', 'order_item', $itemId, ['status' => $before], ['status' => $after]));
    }

    /** 상태를 바꾼다. 그사이 다른 요청(연타·배송 처리·다른 관리자)이 먼저 바꿨으면 화면에 보일 거절로 바꾼다 */
    private function transition(int $itemId, string $from, string $to, string $actorType, int $actorId): void
    {
        try {
            OrderStatus::transition($this->db, $itemId, $from, $to, $actorType, $actorId);
        } catch (DatabaseException $e) {
            throw $e;   // DB 오류는 그대로 (DatabaseException도 RuntimeException이라 먼저 걸러 낸다)
        } catch (RuntimeException) {
            throw new OrderActionRejected('주문 상태가 그사이 바뀌었습니다. 화면을 새로고침해 확인해 주세요.');
        }
    }

    /** 이 회원의 주문 번호 아래에 있는 주문 상품. 아니면 404 (남의 주문이 있는지도 알려 주지 않는다) */
    private function findItem(int $memberId, string $orderNo, int $itemId): array
    {
        $item = $this->db->table('order_items oi')->select('oi.*')
            ->join('orders o', 'o.id = oi.order_id')
            ->where(['oi.id' => $itemId, 'o.order_no' => $orderNo, 'o.member_id' => $memberId])
            ->get()->getRowArray();

        return $item ?? throw PageNotFoundException::forPageNotFound();
    }

    /** 관리자용: 주문 상품 번호만으로 찾는다 (회원 확인 없음. 주문 번호 확인은 관리자 화면이 한다) */
    private function findItemById(int $itemId): array
    {
        return $this->db->table('order_items')->where('id', $itemId)->get()->getRowArray()
            ?? throw PageNotFoundException::forPageNotFound();
    }

    /** 관리자 취소·환불 사유: 앞뒤 공백을 빼고 비었으면 거절, 저장 칸(payment_cancels.reason 200자)에 맞게 자른다 */
    private static function requireReason(string $reason, string $what): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new OrderActionRejected("{$what} 사유를 적어 주세요. 고객 주문 상세의 환불 안내에 그대로 보입니다.");
        }

        return mb_substr($reason, 0, 200);
    }

    private static function adminCancelRefusal(string $status): string
    {
        return match ($status) {
            OrderStatus::SHIPPING, OrderStatus::DELIVERED => '배송이 시작된 상품은 취소할 수 없습니다. 배송완료 뒤 환불로 처리하세요.',
            OrderStatus::CANCELLED => '이미 취소한 상품입니다.',
            OrderStatus::CONFIRMED => '구매 확정된 상품은 취소할 수 없습니다.',
            OrderStatus::REFUNDED  => '이미 환불한 상품입니다.',
            default                => '결제가 끝나지 않은 상품은 취소할 수 없습니다.',
        };
    }

    private static function refundRefusal(string $status): string
    {
        return match ($status) {
            OrderStatus::CONFIRMED => '구매 확정된 상품은 환불할 수 없습니다. 적립금까지 얽혀 있어 이번 범위 밖입니다.',
            OrderStatus::REFUNDED  => '이미 환불한 상품입니다.',
            OrderStatus::CANCELLED => '이미 취소한 상품입니다.',
            default                => '배송완료된 상품만 환불할 수 있습니다. 배송 전이면 취소를 쓰세요.',
        };
    }

    private static function cancelRefusal(string $status): string
    {
        return match ($status) {
            OrderStatus::SHIPPING, OrderStatus::DELIVERED => '배송이 시작된 상품은 취소할 수 없습니다. 배송완료 후 반품·환불을 문의해 주세요.',
            OrderStatus::CANCELLED => '이미 취소한 상품입니다.',
            OrderStatus::CONFIRMED => '구매 확정한 상품은 취소할 수 없습니다.',
            OrderStatus::REFUNDED  => '이미 환불한 상품입니다.',
            default                => '결제가 끝나지 않은 상품은 취소할 수 없습니다.',
        };
    }
}
