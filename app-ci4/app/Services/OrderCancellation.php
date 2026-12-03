<?php

namespace App\Services;

use App\Services\Payment\PaymentGateway;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use RuntimeException;

/**
 * 고객의 주문 상품 부분 취소와 구매 확정 (3단계 Task 7, 설계 6.3 · 7).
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

    private readonly PointLedger $points;
    private readonly StockReservation $reservations;

    public function __construct(private readonly BaseConnection $db, private readonly PaymentGateway $gateway)
    {
        $this->points       = new PointLedger($db);
        $this->reservations = new StockReservation($db);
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
        $payment = $this->db->table('payments')->where('order_id', $item['order_id'])->get()->getRowArray();
        $paid    = (int) $item['paid_amount'];
        $reason  = '고객 부분 취소';

        $this->db->transBegin();
        try {
            $this->transition($itemId, $item['status'], OrderStatus::CANCELLED, $memberId);

            if ($item['reservation_id'] !== null) {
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
            $this->transition($itemId, OrderStatus::DELIVERED, OrderStatus::CONFIRMED, $memberId);
            $this->points->earn($memberId, $earned, $itemId);
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $earned;
    }

    /** 고객이 상태를 바꾼다. 그사이 다른 요청(연타·배송 처리)이 먼저 바꿨으면 고객에게 보일 거절로 바꾼다 */
    private function transition(int $itemId, string $from, string $to, int $memberId): void
    {
        try {
            OrderStatus::transition($this->db, $itemId, $from, $to, 'member', $memberId);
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
