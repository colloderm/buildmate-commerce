<?php

namespace Tests\Services;

use App\Services\AdminActivity;
use App\Services\OrderActionRejected;
use App\Services\OrderCancellation;
use App\Services\OrderStatus;
use App\Services\Payment\MockPaymentGateway;
use App\Services\Payment\PaymentGateway;
use App\Services\PointLedger;
use App\Services\StockReservation;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 부분 취소와 구매 확정 (3단계 Task 7, 설계 6.3 · 7, 리뷰 포인트 3·5).
 *
 * 각 테스트가 잡는 고장:
 * - 한 줄을 취소했는데 다른 줄의 재고·결제액·적립금까지 되돌아감 (또는 덜 돌아감)
 * - 모든 줄을 취소했을 때 처음 결제·사용한 금액과 1원이라도 다름
 * - 같은 줄을 두 번 취소(연타)해서 두 번 환불, 두 번 확정해서 두 번 적립
 * - 배송이 시작된 줄을 취소, 배송완료 전에 구매 확정
 * - 남의 주문 상품을 취소·확정
 * 기대값은 모두 손으로 계산한 숫자다.
 */
final class OrderCancellationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;
    private int $otherId;
    private int $gpu;   // 100,000원, 재고 5
    private int $ssd;   //  50,000원, 재고 5
    private int $fan;   //  30,000원, 재고 5

    /** PG 호출을 기록하는 모의 PG: 환불이 몇 번, 얼마로 불렸는지 확인한다 */
    private MockPaymentGateway $gateway;

    private const RECEIVER = ['name' => '받는이', 'phone' => '010-0000-0000', 'address' => '가상시 부품구 1 (시뮬레이션)'];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        foreach (['memberId' => 'buyer', 'otherId' => 'other'] as $prop => $name) {
            $this->database->table('members')->insert([
                'email' => "{$name}@test.local", 'password_hash' => 'x', 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->{$prop} = (int) $this->database->insertID();
        }

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $categoryId = (int) $this->database->insertID();

        foreach (['gpu' => ['테스트 그래픽카드', 100000], 'ssd' => ['테스트 SSD', 50000], 'fan' => ['테스트 쿨러', 30000]] as $prop => [$name, $price]) {
            $this->database->table('products')->insert([
                'category_id' => $categoryId, 'name' => $name, 'brand' => '테스트', 'price' => $price,
                'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->{$prop} = (int) $this->database->insertID();
        }

        $this->gateway = new class () extends MockPaymentGateway {
            /** @var list<array{0: string, 1: int}> */
            public array $cancels = [];

            public function cancel(string $tid, int $amount, string $reason): void
            {
                $this->cancels[] = [$tid, $amount];
            }
        };
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function orders(?PaymentGateway $gateway = null): OrderCancellation
    {
        return new OrderCancellation(
            $this->database,
            $gateway ?? $this->gateway,
            new PointLedger($this->database),
            new StockReservation($this->database),
            new AdminActivity($this->database),
        );
    }

    private function givePoints(int $amount): int
    {
        $this->database->table('point_entries')->insert([
            'member_id' => $this->memberId, 'type' => 'earn', 'amount' => $amount, 'remaining' => $amount,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+1 year')), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->database->insertID();
    }

    /** 장바구니를 채우고 주문·결제 승인까지 한다 (실제 흐름 그대로) */
    private function paidOrder(array $cart, int $points, int $total): string
    {
        $now = date('Y-m-d H:i:s');
        foreach ($cart as $productId => $quantity) {
            $this->database->table('cart_items')->insert([
                'member_id' => $this->memberId, 'product_id' => $productId, 'quantity' => $quantity, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $checkout = Services::checkout(false);
        $orderNo  = $checkout->placeOrder($this->memberId, bin2hex(random_bytes(32)), self::RECEIVER, $points, $total);
        $this->assertSame('approved', $checkout->approve($this->memberId, $orderNo));

        return $orderNo;
    }

    /** gpu 1 + ssd 2 = 200,000원, 적립금 30,000원 사용 → 줄마다 15,000원씩 나눠 저장, 실결제 85,000원씩 */
    private function standardOrder(): string
    {
        $this->givePoints(30000);

        return $this->paidOrder([$this->gpu => 1, $this->ssd => 2], 30000, 200000);
    }

    private function item(string $orderNo, int $productId): array
    {
        return $this->database->table('order_items oi')->select('oi.*')
            ->join('orders o', 'o.id = oi.order_id')
            ->where(['o.order_no' => $orderNo, 'oi.product_id' => $productId])
            ->get()->getRowArray();
    }

    private function stock(int $productId): int
    {
        return (int) $this->database->table('products')->select('stock')->where('id', $productId)->get()->getRow()->stock;
    }

    private function balance(): int
    {
        return (int) $this->database->table('point_entries')->selectSum('remaining')
            ->where(['member_id' => $this->memberId, 'type' => 'earn'])->where('expires_at >', date('Y-m-d H:i:s'))
            ->get()->getRow()->remaining;
    }

    /** 개발용 배송 진행과 같은 상태 변경 (시스템) */
    private function advanceTo(int $itemId, string $target): void
    {
        $path = [OrderStatus::PAID, OrderStatus::PREPARING, OrderStatus::SHIPPING, OrderStatus::DELIVERED];
        for ($i = 0; $path[$i] !== $target; $i++) {
            OrderStatus::transition($this->database, $itemId, $path[$i], $path[$i + 1], 'system', null);
        }
    }

    // ----- 부분 취소 -----

    /** 한 줄 취소: 그 줄의 재고·실결제액(PG 부분 취소)·적립금 사용분만 돌아오고, 다른 줄은 그대로 */
    public function test_cancel_one_line_returns_only_that_line(): void
    {
        $orderNo = $this->standardOrder();
        $gpuItem = $this->item($orderNo, $this->gpu);

        $result = $this->orders()->cancelItem($this->memberId, $orderNo, (int) $gpuItem['id']);

        $this->assertSame(['refunded' => 85000, 'points_restored' => 15000, 'points_forfeited' => 0], $result);
        $this->assertSame('cancelled', $this->item($orderNo, $this->gpu)['status']);
        $this->assertSame('paid', $this->item($orderNo, $this->ssd)['status']);
        $this->assertSame([5, 3], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(15000, $this->balance());
        $this->assertCount(1, $this->gateway->cancels);
        $this->assertSame(85000, $this->gateway->cancels[0][1]);

        $record = $this->database->table('payment_cancels')->where('order_item_id', $gpuItem['id'])->get()->getRowArray();
        $this->assertSame([85000, 15000, 0], [(int) $record['amount'], (int) $record['points_restored'], (int) $record['points_forfeited']]);
    }

    /** 모든 줄을 취소하면 처음 결제한 금액·쓴 적립금·재고와 1원·1개도 다르지 않다 (리뷰 포인트 3) */
    public function test_cancel_all_lines_returns_exactly_what_was_paid(): void
    {
        $orderNo = $this->standardOrder();

        foreach ([$this->gpu, $this->ssd] as $productId) {
            $this->orders()->cancelItem($this->memberId, $orderNo, (int) $this->item($orderNo, $productId)['id']);
        }

        $paidTotal = (int) $this->database->table('orders')->where('order_no', $orderNo)->get()->getRow()->paid_total;
        $refunded  = (int) $this->database->table('payment_cancels')->selectSum('amount')->get()->getRow()->amount;
        $this->assertSame(170000, $paidTotal);
        $this->assertSame($paidTotal, $refunded);
        $this->assertSame(30000, $this->balance());
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
    }

    /** 상품준비중도 취소할 수 있다 */
    public function test_preparing_line_can_be_cancelled(): void
    {
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $this->advanceTo($itemId, OrderStatus::PREPARING);

        $this->orders()->cancelItem($this->memberId, $orderNo, $itemId);

        $this->assertSame('cancelled', $this->item($orderNo, $this->gpu)['status']);
    }

    /** 배송이 시작된 줄은 취소할 수 없다. 아무것도 바뀌지 않는다 */
    public function test_shipping_line_cannot_be_cancelled(): void
    {
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $this->advanceTo($itemId, OrderStatus::SHIPPING);

        try {
            $this->orders()->cancelItem($this->memberId, $orderNo, $itemId);
            $this->fail('배송중 취소는 거부되어야 함');
        } catch (OrderActionRejected $e) {
            $this->assertStringContainsString('배송', $e->getMessage());
        }
        $this->assertSame('shipping', $this->item($orderNo, $this->gpu)['status']);
        $this->assertSame([], $this->gateway->cancels);
        $this->assertSame(4, $this->stock($this->gpu));
    }

    /** 같은 줄을 두 번 취소(연타)해도 환불·재고·적립금은 한 번만 */
    public function test_cancelling_twice_refunds_once(): void
    {
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $this->orders()->cancelItem($this->memberId, $orderNo, $itemId);

        try {
            $this->orders()->cancelItem($this->memberId, $orderNo, $itemId);
            $this->fail('두 번째 취소는 거부되어야 함');
        } catch (OrderActionRejected) {
        }

        $this->assertCount(1, $this->gateway->cancels);
        $this->assertSame(1, $this->database->table('payment_cancels')->countAllResults());
        $this->assertSame(5, $this->stock($this->gpu));
        $this->assertSame(15000, $this->balance());
    }

    /** 사용했던 적립금이 그사이 만료됐으면 돌려주지 않고 소멸로 기록한다 (설계 7) */
    public function test_expired_points_are_forfeited_on_cancel(): void
    {
        $orderNo = $this->standardOrder();
        $this->database->table('point_entries')->where('type', 'earn')->update(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);

        $result = $this->orders()->cancelItem($this->memberId, $orderNo, (int) $this->item($orderNo, $this->gpu)['id']);

        $this->assertSame(['refunded' => 85000, 'points_restored' => 0, 'points_forfeited' => 15000], $result);
        $this->assertSame(0, $this->balance());
    }

    /** 적립금으로 전부 낸 줄(실결제 0원)은 PG를 부르지 않고 적립금만 돌려준다 */
    public function test_zero_paid_line_restores_points_without_pg(): void
    {
        $this->givePoints(30000);
        $orderNo = $this->paidOrder([$this->fan => 1], 30000, 30000);

        $result = $this->orders()->cancelItem($this->memberId, $orderNo, (int) $this->item($orderNo, $this->fan)['id']);

        $this->assertSame(['refunded' => 0, 'points_restored' => 30000, 'points_forfeited' => 0], $result);
        $this->assertSame([], $this->gateway->cancels);
        $this->assertSame(30000, $this->balance());
    }

    /** 특가를 취소하면 같은 특가를 다시 살 수 있다 (팔린 선점이 풀려 1인 1개 칸이 빔, Task 6에서 미룬 것) */
    public function test_cancelled_deal_can_be_bought_again(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $this->gpu, 'deal_price' => 70000, 'starts_at' => date('Y-m-d H:i:s', time() - 3600),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $dealId  = (int) $this->database->insertID();
        $orderNo = $this->paidOrder([$this->gpu => 1], 0, 70000);

        $this->orders()->cancelItem($this->memberId, $orderNo, (int) $this->item($orderNo, $this->gpu)['id']);

        $this->assertNotNull((new StockReservation($this->database))->reserve($this->memberId, $this->gpu, 1, $dealId));
    }

    // ----- 구매 확정 -----

    /** 배송완료를 확정하면 그 줄 실결제액의 1%(원 미만 버림)가 1년짜리 적립금으로 쌓인다 */
    public function test_confirm_earns_one_percent_rounded_down(): void
    {
        $this->givePoints(1);
        $orderNo = $this->paidOrder([$this->fan => 1], 1, 30000);   // 실결제 29,999원 → 299원
        $itemId  = (int) $this->item($orderNo, $this->fan)['id'];
        $this->advanceTo($itemId, OrderStatus::DELIVERED);

        $earned = $this->orders()->confirmItem($this->memberId, $orderNo, $itemId);

        $this->assertSame(299, $earned);
        $this->assertSame('confirmed', $this->item($orderNo, $this->fan)['status']);
        $entry = $this->database->table('point_entries')->where('order_item_id', $itemId)->get()->getRowArray();
        $this->assertSame([299, 299], [(int) $entry['amount'], (int) $entry['remaining']]);
        $this->assertSame(date('Y-m-d', strtotime('+1 year')), substr($entry['expires_at'], 0, 10));
    }

    /** 배송완료 전에는 확정할 수 없다 */
    public function test_cannot_confirm_before_delivery(): void
    {
        $orderNo = $this->standardOrder();

        $this->expectException(OrderActionRejected::class);
        $this->orders()->confirmItem($this->memberId, $orderNo, (int) $this->item($orderNo, $this->gpu)['id']);
    }

    /** 두 번 확정해도 적립은 한 번 */
    public function test_confirming_twice_earns_once(): void
    {
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $this->advanceTo($itemId, OrderStatus::DELIVERED);
        $this->orders()->confirmItem($this->memberId, $orderNo, $itemId);

        try {
            $this->orders()->confirmItem($this->memberId, $orderNo, $itemId);
            $this->fail('두 번째 확정은 거부되어야 함');
        } catch (OrderActionRejected) {
        }

        $this->assertSame(1, $this->database->table('point_entries')->where('order_item_id', $itemId)->countAllResults());
    }

    // ----- 남의 주문 (리뷰 포인트 5) -----

    /** 남의 주문 상품은 취소·확정 모두 "없는 주문"(404), 다른 주문 번호에 섞어 보내도 404 */
    public function test_other_members_item_is_not_found(): void
    {
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];

        foreach (['cancelItem', 'confirmItem'] as $method) {
            try {
                $this->orders()->{$method}($this->otherId, $orderNo, $itemId);
                $this->fail("{$method}: 남의 주문은 404여야 함");
            } catch (PageNotFoundException) {
            }
        }
        try {
            $this->orders()->cancelItem($this->memberId, 'BM00000000-000000', $itemId);
            $this->fail('주문 번호와 맞지 않는 주문 상품은 404여야 함');
        } catch (PageNotFoundException) {
        }
        $this->assertSame('paid', $this->item($orderNo, $this->gpu)['status']);
    }

    // ===== 관리자 취소·환불·일괄 진행 (4단계 Task 4) =====
    // 고객 취소와 같은 처리(내부 메서드 하나)를 쓰는지, 관리자만의 규칙(사유 필수, 환불은 배송완료만, 재고 되돌림 선택)과
    // 작업 로그가 변경과 함께 커밋·취소되는지 본다. 위 고객 테스트는 손대지 않았다.

    private function admin(): int
    {
        return \Config\Services::adminAccounts(false)->create(null, 'op@test.local', '운영 관리자', 'operator', 'admin-pass-1234');
    }

    /** @return list<array<string, mixed>> 이 주문 상품의 작업 로그 */
    private function adminLogs(int $itemId): array
    {
        return $this->database->table('admin_action_logs')
            ->where(['target_type' => 'order_item', 'target_id' => $itemId])->orderBy('id')->get()->getResultArray();
    }

    private function lastHistory(int $itemId): array
    {
        return $this->database->table('order_item_status_logs')->where('order_item_id', $itemId)->orderBy('id', 'DESC')->get()->getRowArray();
    }

    /** 관리자 취소의 금액·적립금·재고는 고객 취소(test_cancel_one_line_returns_only_that_line)와 같은 숫자. "누가"와 사유·로그만 다르다 */
    public function test_admin_cancel_gives_the_same_result_as_customer_cancel(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];

        $result = $this->orders()->cancelByAdmin($adminId, $itemId, '재고 불량으로 출고 불가');

        $this->assertSame(['refunded' => 85000, 'points_restored' => 15000, 'points_forfeited' => 0], $result);
        $this->assertSame([5, 3], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(15000, $this->balance());
        $this->assertSame(85000, $this->gateway->cancels[0][1]);
        $history = $this->lastHistory($itemId);
        $this->assertSame(['cancelled', 'admin', $adminId], [$history['to_status'], $history['actor_type'], (int) $history['actor_id']]);
        $this->assertSame('재고 불량으로 출고 불가', $this->database->table('payment_cancels')->where('order_item_id', $itemId)->get()->getRow()->reason);

        $logs = $this->adminLogs($itemId);
        $this->assertCount(1, $logs);
        $this->assertSame(['order_item.cancel', $adminId], [$logs[0]['action'], (int) $logs[0]['admin_id']]);
        $after = json_decode($logs[0]['after_data'], true);
        $this->assertSame(['cancelled', 85000, '재고 불량으로 출고 불가'], [$after['status'], $after['amount'], $after['reason']]);
    }

    /** 사유 없는 취소, 배송이 시작된 상품 취소는 거절하고 아무것도 바꾸지 않는다 */
    public function test_admin_cancel_needs_a_reason_and_an_unshipped_item(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];

        try {
            $this->orders()->cancelByAdmin($adminId, $itemId, '   ');
            $this->fail('사유 없는 취소는 거절되어야 함');
        } catch (OrderActionRejected $e) {
            $this->assertStringContainsString('사유', $e->getMessage());
        }

        $this->advanceTo($itemId, OrderStatus::SHIPPING);
        try {
            $this->orders()->cancelByAdmin($adminId, $itemId, '고객 요청');
            $this->fail('배송중 상품 취소는 거절되어야 함');
        } catch (OrderActionRejected $e) {
            $this->assertStringContainsString('환불', $e->getMessage());   // 배송완료 뒤 환불로 처리하라는 안내
        }

        $this->assertSame('shipping', $this->item($orderNo, $this->gpu)['status']);
        $this->assertSame([], $this->gateway->cancels);
        $this->assertSame([], $this->adminLogs($itemId));
    }

    /** 환불: 배송완료 상품의 실결제액 부분 취소 + 적립금 복구. 재고 되돌림을 체크하면 재고가 돌아온다 */
    public function test_refund_with_restock_returns_money_points_and_stock(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $this->advanceTo($itemId, OrderStatus::DELIVERED);

        $result = $this->orders()->refundByAdmin($adminId, $itemId, '단순 변심 반품, 정상 입고', true);

        $this->assertSame(['refunded' => 85000, 'points_restored' => 15000, 'points_forfeited' => 0], $result);
        $this->assertSame('refunded', $this->item($orderNo, $this->gpu)['status']);
        $this->assertSame(5, $this->stock($this->gpu));
        $this->assertSame(15000, $this->balance());
        $after = json_decode($this->adminLogs($itemId)[0]['after_data'], true);
        $this->assertSame(['refunded', true], [$after['status'], $after['restock']]);
    }

    /** 재고 되돌림을 체크하지 않으면(불량 반품) 돈·적립금만 돌아오고 재고는 그대로 */
    public function test_refund_without_restock_keeps_stock(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $this->advanceTo($itemId, OrderStatus::DELIVERED);

        $this->orders()->refundByAdmin($adminId, $itemId, '불량 반품', false);

        $this->assertSame(4, $this->stock($this->gpu));
        $this->assertSame(85000, $this->gateway->cancels[0][1]);
        $this->assertFalse(json_decode($this->adminLogs($itemId)[0]['after_data'], true)['restock']);
    }

    /** 환불은 배송완료만: 구매 확정한 상품(적립까지 얽힘)과 배송중 상품은 거절 */
    public function test_refund_only_for_delivered_items(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $gpuItem = (int) $this->item($orderNo, $this->gpu)['id'];
        $ssdItem = (int) $this->item($orderNo, $this->ssd)['id'];
        $this->advanceTo($gpuItem, OrderStatus::DELIVERED);
        $this->orders()->confirmItem($this->memberId, $orderNo, $gpuItem);
        $this->advanceTo($ssdItem, OrderStatus::SHIPPING);

        foreach ([[$gpuItem, '구매 확정'], [$ssdItem, '배송완료']] as [$itemId, $expected]) {
            try {
                $this->orders()->refundByAdmin($adminId, $itemId, '반품', true);
                $this->fail('배송완료가 아닌 상품 환불은 거절되어야 함');
            } catch (OrderActionRejected $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertSame([], $this->gateway->cancels);
    }

    /** PG 환불이 실패하면 상태·재고·적립금·작업 로그까지 모두 되돌아간다 (로그만 남는 일이 없게) */
    public function test_failed_pg_cancel_rolls_back_the_admin_log_too(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $itemId  = (int) $this->item($orderNo, $this->gpu)['id'];
        $failing = new class () extends MockPaymentGateway {
            public function cancel(string $tid, int $amount, string $reason): void
            {
                throw new \RuntimeException('PG 점검 중');
            }
        };

        try {
            $this->orders($failing)->cancelByAdmin($adminId, $itemId, '고객 요청');
            $this->fail('PG 실패는 그대로 올라와야 함');
        } catch (\RuntimeException $e) {
            $this->assertSame('PG 점검 중', $e->getMessage());
        }

        $this->assertSame('paid', $this->item($orderNo, $this->gpu)['status']);
        $this->assertSame(4, $this->stock($this->gpu));
        $this->assertSame([], $this->adminLogs($itemId));
        $this->assertSame(0, $this->database->table('payment_cancels')->countAllResults());
    }

    // ----- 일괄 진행 (OrderStatus::advanceMany) -----

    /** 고른 단계의 상품만 한 칸 진행, 줄마다 이력 1줄 + 기록 함수 1번. 같은 요청을 다시 보내면 전부 건너뜀(이유 있음) */
    public function test_advance_many_moves_each_item_once(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $ids     = [(int) $this->item($orderNo, $this->gpu)['id'], (int) $this->item($orderNo, $this->ssd)['id']];
        $logged  = [];
        $log     = static function (int $itemId, string $from, string $to) use (&$logged): void {
            $logged[] = [$itemId, $from, $to];
        };

        $first = OrderStatus::advanceMany($this->database, $ids, OrderStatus::PAID, 'admin', $adminId, $log);
        // 다른 관리자가 예전 화면(아직 결제완료로 보이는)에서 같은 진행을 누른 경우
        $second = OrderStatus::advanceMany($this->database, $ids, OrderStatus::PAID, 'admin', $adminId, $log);

        $this->assertSame($ids, $first['changed']);
        $this->assertSame([], $first['skipped']);
        $this->assertSame([], $second['changed']);
        $this->assertSame($ids, array_column($second['skipped'], 'id'));
        $this->assertStringContainsString('그사이', $second['skipped'][0]['reason']);
        $this->assertSame([[$ids[0], 'paid', 'preparing'], [$ids[1], 'paid', 'preparing']], $logged);
        foreach ($ids as $id) {
            $this->assertSame(2, $this->database->table('order_item_status_logs')->where('order_item_id', $id)->countAllResults());   // 결제 승인 + 진행 1번
            $this->assertSame(['preparing', 'admin'], [$this->lastHistory($id)['to_status'], $this->lastHistory($id)['actor_type']]);
        }
    }

    /** 일부가 그사이 바뀌었어도(다른 관리자가 먼저 진행) 나머지는 진행된다 */
    public function test_advance_many_skips_only_the_changed_item(): void
    {
        $orderNo = $this->standardOrder();
        $gpu     = (int) $this->item($orderNo, $this->gpu)['id'];
        $ssd     = (int) $this->item($orderNo, $this->ssd)['id'];
        $this->advanceTo($gpu, OrderStatus::PREPARING);

        $result = OrderStatus::advanceMany($this->database, [$gpu, $ssd], OrderStatus::PAID, 'system', null);

        $this->assertSame([$ssd], $result['changed']);
        $this->assertSame([$gpu], array_column($result['skipped'], 'id'));
        $this->assertSame(['preparing', 'preparing'], [$this->item($orderNo, $this->gpu)['status'], $this->item($orderNo, $this->ssd)['status']]);
    }

    /** 기록 함수(작업 로그)가 실패하면 그 줄의 상태 변경도 되돌아간다 (줄마다 한 트랜잭션) */
    public function test_advance_many_rolls_back_an_item_when_logging_fails(): void
    {
        $orderNo = $this->standardOrder();
        $gpu     = (int) $this->item($orderNo, $this->gpu)['id'];

        try {
            OrderStatus::advanceMany($this->database, [$gpu], OrderStatus::PAID, 'system', null, static function (): void {
                throw new \LogicException('로그 쓰기 실패');
            });
            $this->fail('기록 실패는 그대로 올라와야 함');
        } catch (\LogicException) {
        }

        $this->assertSame('paid', $this->item($orderNo, $this->gpu)['status']);
        $this->assertSame(1, $this->database->table('order_item_status_logs')->where('order_item_id', $gpu)->countAllResults());
    }

    /** 관리자 진행 (13단계 Task 1: 컨트롤러에서 옮김): 바뀐 줄마다 작업 로그 한 줄, 건너뛴 줄은 로그 없음 */
    public function test_advance_by_admin_logs_each_changed_item(): void
    {
        $adminId = $this->admin();
        $orderNo = $this->standardOrder();
        $gpu     = (int) $this->item($orderNo, $this->gpu)['id'];
        $ssd     = (int) $this->item($orderNo, $this->ssd)['id'];
        $this->advanceTo($gpu, OrderStatus::PREPARING);   // 다른 관리자가 먼저 바꾼 줄

        $result = $this->orders()->advanceByAdmin($adminId, [$gpu, $ssd], OrderStatus::PAID);

        $this->assertSame([$ssd], $result['changed']);
        $this->assertSame([$gpu], array_column($result['skipped'], 'id'));
        $this->assertSame(['admin', $adminId], [$this->lastHistory($ssd)['actor_type'], (int) $this->lastHistory($ssd)['actor_id']]);
        $this->assertSame([], $this->adminLogs($gpu));
        $log = $this->adminLogs($ssd);
        $this->assertCount(1, $log);
        $this->assertSame(['order_item.advance', $adminId], [$log[0]['action'], (int) $log[0]['admin_id']]);
        $this->assertSame([['status' => 'paid'], ['status' => 'preparing']], [json_decode($log[0]['before_data'], true), json_decode($log[0]['after_data'], true)]);
    }

    /** 한 번에 100건 넘게, 배송완료 뒤 단계(구매 확정은 고객 몫)는 받지 않는다 */
    public function test_advance_many_limits(): void
    {
        try {
            OrderStatus::advanceMany($this->database, range(1, OrderStatus::ADVANCE_LIMIT + 1), OrderStatus::PAID, 'system', null);
            $this->fail('100건 초과는 거절되어야 함');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\LogicException::class);
        OrderStatus::advanceMany($this->database, [1], OrderStatus::DELIVERED, 'system', null);
    }
}
