<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * 관리자 재고 증감 (4단계 Task 6). 사용: service('stockAdjustment')
 *
 * 재고(products.stock)는 "지금 팔 수 있는 수량"이고, 주문서 선점(StockReservation)이 동시에 빼고 취소·환불이 되돌린다.
 * 그래서 관리자도 "재고를 17로" 같은 절댓값이 아니라 **변화량**(+5 입고, -3 파손)만 넣는다.
 * DB가 그 순간의 값에 더하고 빼므로, 관리자가 화면을 연 뒤 고객이 잡은 선점을 덮어쓰지 않는다.
 *
 * 빼기는 "stock >= 뺄 수량"일 때만 바꾸는 조건부 UPDATE 한 번 (선점의 takeStock과 같은 방식):
 * 동시에 여러 요청이 와도 DB가 줄을 잠그고 하나씩 판단해 0 밑으로 내려가지 않는다.
 * (stock은 UNSIGNED라 "stock + (-3) >= 0"처럼 음수를 더하는 식은 MySQL이 범위 오류를 낸다 → 더하기·빼기를 따로 쓴다)
 *
 * 작업 로그 product.stock(전후 재고·사유)은 같은 트랜잭션에 남긴다. 거부되면 재고도 로그도 그대로.
 */
final class StockAdjustment
{
    public const MAX_DELTA  = 10_000;   // 한 번에 ±10,000까지: "100000"처럼 0을 하나 더 친 실수를 막는다
    public const MAX_REASON = 200;      // 주문 취소·환불 사유(Task 4)와 같다

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
    ) {
    }

    /**
     * 재고를 변화량만큼 바꾼다.
     *
     * @param string $delta  화면에서 온 글자 그대로: "+5", "-3", "5"
     * @param string $reason 사유 (입고, 파손, 실사 차이 …)
     * @return int 바뀐 뒤 재고
     *
     * @throws ProductRejected       변화량·사유가 틀렸거나, 지금 재고보다 많이 빼려 함 (칸 → 이유)
     * @throws PageNotFoundException 없는 상품
     */
    public function adjust(int $adminId, int $productId, string $delta, string $reason): int
    {
        [$amount, $reason] = $this->check($delta, $reason);
        $products          = $this->db->prefixTable('products');

        $this->db->transBegin();
        try {
            if ($amount > 0) {
                $this->db->query("UPDATE {$products} SET stock = stock + ? WHERE id = ?", [$amount, $productId]);
            } else {
                $this->db->query("UPDATE {$products} SET stock = stock - ? WHERE id = ? AND stock >= ?", [-$amount, $productId, -$amount]);
            }

            if ($this->db->affectedRows() === 0) {
                // 없는 상품이거나, 빼려는 수량이 지금 재고보다 많다 (그사이 선점으로 줄었을 수도 있어 지금 값을 다시 읽어 알려 준다)
                $row = $this->db->table('products')->select('stock')->where('id', $productId)->get()->getRow();
                $this->db->transRollback();
                if ($row === null) {
                    throw PageNotFoundException::forPageNotFound('없는 상품입니다.');
                }
                throw new ProductRejected(['delta' => sprintf(
                    '지금 재고(%s개)보다 많이 뺄 수 없습니다. 그사이 주문서에서 잡힌 수량은 이미 빠져 있습니다.',
                    number_format((int) $row->stock),
                )]);
            }

            // 방금 UPDATE가 이 줄을 잠갔으므로 커밋 전까지 다른 요청이 못 바꾼다 → 읽은 값이 정확히 "이 변경 뒤" 재고
            $after = (int) $this->db->table('products')->select('stock')->where('id', $productId)->get()->getRow()->stock;
            $this->activity->record($adminId, 'product.stock', 'product', $productId, ['stock' => $after - $amount], ['stock' => $after, 'reason' => $reason]);

            $this->db->transCommit();

            return $after;
        } catch (ProductRejected|PageNotFoundException $e) {
            throw $e;   // 위에서 이미 롤백했다
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 변화량·사유 검사. 틀린 칸을 한 번에 모두 알려 준다.
     *
     * @return array{0: int, 1: string} [변화량, 앞뒤 공백을 뗀 사유]
     */
    private function check(string $delta, string $reason): array
    {
        $delta  = trim($delta);
        $reason = trim($reason);
        $errors = [];

        // 부호는 있어도 없어도 되고, 0으로 시작하는 수("05")·0·소수·쉼표는 안 된다
        if (preg_match('/^[+-]?[1-9][0-9]{0,4}$/', $delta) !== 1 || abs((int) $delta) > self::MAX_DELTA) {
            $errors['delta'] = '변화량은 +5, -3처럼 0이 아닌 정수로 적어 주세요. 한 번에 ' . number_format(self::MAX_DELTA) . '개까지입니다.';
        }
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            $errors['reason'] = '사유를 ' . self::MAX_REASON . '자 안에서 적어 주세요. 작업 로그에 남습니다.';
        }
        if ($errors !== []) {
            throw new ProductRejected($errors);
        }

        return [(int) $delta, $reason];
    }
}
