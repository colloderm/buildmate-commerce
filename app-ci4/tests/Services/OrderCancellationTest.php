<?php

namespace Tests\Services;

use App\Services\Checkout;
use App\Services\OrderActionRejected;
use App\Services\OrderCancellation;
use App\Services\OrderStatus;
use App\Services\Payment\MockPaymentGateway;
use App\Services\StockReservation;
use BuildMate\Shared\Db;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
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

    private function orders(): OrderCancellation
    {
        return new OrderCancellation($this->database, $this->gateway);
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
        $checkout = new Checkout($this->database, new MockPaymentGateway(), new SpecialDeals(Db::connect(getenv('DB_TEST_NAME'))));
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
}
