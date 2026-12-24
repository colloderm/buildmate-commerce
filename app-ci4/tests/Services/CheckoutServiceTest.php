<?php

namespace Tests\Services;

use App\Services\Checkout;
use App\Services\CheckoutRejected;
use App\Services\EventLog;
use App\Services\Payment\MockPaymentGateway;
use App\Services\Payment\PaymentDeclined;
use App\Services\Payment\PaymentGateway;
use App\Services\PointLedger;
use App\Services\StockReservation;
use BuildMate\Shared\Db;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 주문 생성과 모의 결제 (3단계 Task 5, 설계 5.3 중복 결제 방지 · 9.2 한 트랜잭션).
 *
 * 각 테스트가 잡는 고장:
 * - 같은 주문 키로 두 번 → 주문 2건 (연타·새로고침)
 * - 승인 두 번 → 재고·적립금 두 번 처리
 * - 실패·망취소 뒤 재고·적립금·장바구니가 원래대로 돌아오지 않음
 * - 적립금 나누기에서 1원이라도 새거나 남음
 * - 남의 주문 번호로 결제
 * - 오래된 주문이 옛 가격으로 결제됨, PG 오류 뒤 "승인 중"에 멈춤 (14단계)
 * 기대값(금액·재고)은 모두 손으로 계산한 숫자다.
 */
final class CheckoutServiceTest extends CIUnitTestCase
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
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function checkout(?PaymentGateway $gateway = null): Checkout
    {
        return new Checkout(
            $this->database,
            $gateway ?? new MockPaymentGateway(),
            new SpecialDeals(Db::connect(getenv('DB_TEST_NAME'))),
            new StockReservation($this->database),
            new PointLedger($this->database),
            new EventLog($this->database),
        );
    }

    private function addToCart(int $productId, int $quantity, ?int $memberId = null): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('cart_items')->insert([
            'member_id' => $memberId ?? $this->memberId, 'product_id' => $productId, 'quantity' => $quantity, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function givePoints(int $amount): void
    {
        $this->database->table('point_entries')->insert([
            'member_id' => $this->memberId, 'type' => 'earn', 'amount' => $amount, 'remaining' => $amount,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+1 year')), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function stock(int $productId): int
    {
        return (int) $this->database->table('products')->select('stock')->where('id', $productId)->get()->getRow()->stock;
    }

    private function balance(): int
    {
        return (int) $this->database->table('point_entries')->selectSum('remaining')
            ->where(['member_id' => $this->memberId, 'type' => 'earn'])->get()->getRow()->remaining;
    }

    private function orderRow(string $orderNo): array
    {
        return $this->database->table('orders')->where('order_no', $orderNo)->get()->getRowArray();
    }

    /** @return list<array<string, mixed>> 주문 상품 (상품 번호 순) */
    private function items(string $orderNo): array
    {
        return $this->database->table('order_items')->where('order_id', $this->orderRow($orderNo)['id'])
            ->orderBy('product_id')->get()->getResultArray();
    }

    private function payment(string $orderNo): array
    {
        return $this->database->table('payments')->where('order_id', $this->orderRow($orderNo)['id'])->get()->getRowArray();
    }

    private function countRows(string $table): int
    {
        return $this->database->table($table)->countAllResults();
    }

    private function key(string $char = 'a'): string
    {
        return str_repeat($char, 64);
    }

    /** 장바구니(gpu 1 + ssd 2 = 200,000원)로 주문을 만든다 */
    private function placeStandardOrder(int $points = 0, string $key = 'a'): string
    {
        $this->addToCart($this->gpu, 1);
        $this->addToCart($this->ssd, 2);

        return $this->checkout()->placeOrder($this->memberId, $this->key($key), self::RECEIVER, $points, 200000);
    }

    // ----- 주문서 열기: 재고 잡기 (13단계 Task 3, 주문서 컨트롤러에서 옮김) -----

    public function test_reserve_cart_with_an_empty_cart_is_all_empty(): void
    {
        $this->assertSame(['items' => [], 'blocked' => [], 'hold_until' => null], $this->checkout()->reserveCart($this->memberId));
    }

    /** 살 수 있는 상품만 잡고, 못 사는 상품은 이유와 함께 따로 준다 */
    public function test_reserve_cart_separates_items_that_cannot_be_ordered(): void
    {
        $this->addToCart($this->gpu, 2);
        $this->addToCart($this->ssd, 1);
        $this->database->table('products')->where('id', $this->ssd)->update(['stock' => 0]);

        $sheet = $this->checkout()->reserveCart($this->memberId);

        $this->assertSame([[$this->gpu, 200000]], array_map(static fn (array $i): array => [$i['product_id'], $i['line_total']], $sheet['items']));
        $this->assertSame([[$this->ssd, '품절된 상품입니다.']], array_map(static fn (array $i): array => [$i['product_id'], $i['issue']], $sheet['blocked']));
        $this->assertSame([3, 1], [$this->stock($this->gpu), $this->countRows('stock_reservations')]);
    }

    /** 다른 회원이 주문서를 먼저 열어 마지막 재고를 잡고 있으면 나는 살 수 없다 */
    public function test_reserve_cart_is_blocked_when_another_member_holds_the_last_stock(): void
    {
        $this->database->table('products')->where('id', $this->gpu)->update(['stock' => 1]);
        $this->addToCart($this->gpu, 1);
        $this->addToCart($this->gpu, 1, $this->otherId);

        $this->assertCount(1, $this->checkout()->reserveCart($this->otherId)['items']);
        $mine = $this->checkout()->reserveCart($this->memberId);

        $this->assertSame([[], '품절된 상품입니다.', null], [$mine['items'], $mine['blocked'][0]['issue'], $mine['hold_until']]);
        $this->assertSame(0, $this->stock($this->gpu));
    }

    /** "살 수 있다"고 판단한 바로 다음 순간에 재고가 사라져도 지금 이유를 보여 준다: 판단 쿼리 직후에 재고를 없애 그 순간을 만든다 */
    public function test_reserve_cart_rereads_the_reason_when_stock_is_taken_in_between(): void
    {
        $this->addToCart($this->gpu, 1);
        $taken = false;
        $steal = function ($query) use (&$taken): void {
            if (! $taken && str_contains((string) $query, 'AS `held`')) {
                $taken = true;
                Db::connect(getenv('DB_TEST_NAME'))->prepare('UPDATE products SET stock = 0 WHERE id = ?')->execute([$this->gpu]);
            }
        };
        Events::on('DBQuery', $steal);
        try {
            $sheet = $this->checkout()->reserveCart($this->memberId);
        } finally {
            Events::removeListener('DBQuery', $steal);
        }

        $this->assertTrue($taken, '판단 쿼리를 찾지 못함: 이 테스트가 아무것도 확인하지 않고 있다');
        $this->assertSame([[], '품절된 상품입니다.'], [$sheet['items'], $sheet['blocked'][0]['issue']]);
        $this->assertSame(0, $this->countRows('stock_reservations'));
    }

    /** 결제 기한은 가장 먼저 풀리는 선점의 시각. 다시 열어도 선점은 늘지 않고 시각도 그대로 */
    public function test_reserve_cart_holds_until_the_earliest_expiry_and_reuses_holds(): void
    {
        $this->addToCart($this->gpu, 1);
        $this->checkout()->reserveCart($this->memberId);
        $early = date('Y-m-d H:i:s', time() + 600);
        $this->database->table('stock_reservations')->update(['expires_at' => $early]);
        $this->addToCart($this->ssd, 1);

        $first  = $this->checkout()->reserveCart($this->memberId);
        $second = $this->checkout()->reserveCart($this->memberId);

        $this->assertCount(2, $first['items']);
        $this->assertSame([$early, $early], [$first['hold_until'], $second['hold_until']]);
        $this->assertSame([2, 4, 4], [$this->countRows('stock_reservations'), $this->stock($this->gpu), $this->stock($this->ssd)]);
    }

    // ----- 주문 생성 -----

    /** 주문 + 주문 상품(결제대기, 주문 시점 이름·가격 복사) + 결제(준비, 금액 = 합계 - 적립금)가 생기고 재고가 잡힌다 */
    public function test_place_order_creates_pending_order_and_ready_payment(): void
    {
        $this->givePoints(5000);

        $orderNo = $this->placeStandardOrder(3000);

        $this->assertMatchesRegularExpression('/\ABM\d{8}-[0-9A-F]{6}\z/', $orderNo);
        $order = $this->orderRow($orderNo);
        $this->assertSame([200000, 3000, 197000], [(int) $order['items_total'], (int) $order['points_used'], (int) $order['paid_total']]);
        $this->assertSame('받는이', $order['receiver_name']);

        $items = $this->items($orderNo);
        $this->assertSame(['테스트 그래픽카드', '테스트 SSD'], array_column($items, 'product_name'));
        $this->assertSame([100000, 100000], array_map('intval', array_column($items, 'line_total')));
        $this->assertSame(['pending_payment', 'pending_payment'], array_column($items, 'status'));
        // 관리자 주문 검색이 기간을 주문 상품의 시각으로 거른다 (Admin\Orders::search): 주문과 같은 시각이어야 한다
        $this->assertSame([$order['created_at'], $order['created_at']], array_column($items, 'created_at'));

        $payment = $this->payment($orderNo);
        $this->assertSame(['ready', 197000], [$payment['status'], (int) $payment['amount']]);

        // 재고는 선점으로 잡혔고(5-1, 5-2), 적립금은 아직 그대로 (승인 때 뺀다)
        $this->assertSame([4, 3], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(5000, $this->balance());
    }

    /** 같은 주문 키로 두 번 보내도(연타·새로고침) 주문은 1건이고 같은 주문 번호를 돌려준다 */
    public function test_same_order_key_returns_first_order(): void
    {
        $first  = $this->placeStandardOrder();
        $second = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 200000);

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->countRows('orders'));
        $this->assertSame(1, $this->countRows('payments'));
    }

    /**
     * 트랜잭션 안의 쿼리 실패는 예외로 올라와야 한다 (2026-12-03 동시 제출 검증에서 발견).
     *
     * CI4 기본값은 트랜잭션 안의 실패 쿼리를 예외 없이 false로 넘기고 커밋은 그대로 한다. 그러면 주문 INSERT가
     * 유일 제약에 걸려도 "있지도 않은 주문 번호"를 돌려준다. 여기서는 다른 회원 주문이 같은 키를 쓰고 있게 해서
     * (주문 키 조회는 회원별이라 통과하고) INSERT가 반드시 충돌하게 만든다.
     */
    public function test_failed_insert_inside_transaction_is_not_ignored(): void
    {
        $this->addToCart($this->gpu, 1, $this->otherId);
        $taken = $this->checkout()->placeOrder($this->otherId, $this->key('b'), self::RECEIVER, 0, 100000);
        $this->addToCart($this->gpu, 1);

        try {
            $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key('b'), self::RECEIVER, 0, 100000);
            $this->fail("가짜 주문 번호를 돌려주면 안 됨: {$orderNo}");
        } catch (DatabaseException) {
            $this->assertSame([$taken], array_column($this->database->table('orders')->select('order_no')->get()->getResultArray(), 'order_no'));
            $this->assertSame(1, $this->countRows('payments'));
        }
    }

    /** 적립금은 줄 금액 비율로 나누고(원 미만 버림), 남는 원은 마지막 상품에 붙인다: 합계가 사용액과 1원도 다르지 않다 */
    public function test_points_are_split_by_line_total_with_remainder_on_last_item(): void
    {
        $this->givePoints(1000);
        $this->addToCart($this->gpu, 1);   // 100,000
        $this->addToCart($this->ssd, 1);   //  50,000
        $this->addToCart($this->fan, 1);   //  30,000 → 합계 180,000

        $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 1000, 180000);

        // 1000×100000/180000 = 555.5 → 555, 1000×50000/180000 = 277.7 → 277, 나머지 1000-555-277 = 168
        $items = $this->items($orderNo);
        $this->assertSame([555, 277, 168], array_map('intval', array_column($items, 'points_used')));
        $this->assertSame([99445, 49723, 29832], array_map('intval', array_column($items, 'paid_amount')));
    }

    /**
     * 적립금이 합계에 가까우면 버린 원이 쌓여 마지막 상품 몫이 그 상품 금액을 넘을 수 있다 → 넘친 만큼 앞 상품으로 옮긴다.
     * (옮기지 않으면 마지막 상품의 실결제액이 음수가 된다)
     */
    public function test_points_split_never_exceeds_a_line_total(): void
    {
        $this->givePoints(179999);
        $this->addToCart($this->gpu, 1);
        $this->addToCart($this->ssd, 1);
        $this->addToCart($this->fan, 1);

        $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 179999, 180000);

        // 버림: 99,999 / 49,999 / 나머지 30,001(> 30,000) → 넘친 1원을 그래픽카드로: 100,000 / 49,999 / 30,000
        $items = $this->items($orderNo);
        $this->assertSame([100000, 49999, 30000], array_map('intval', array_column($items, 'points_used')));
        $this->assertSame([0, 1, 0], array_map('intval', array_column($items, 'paid_amount')));
    }

    /** 주문할 수 없는 요청은 거부하고 주문을 하나도 남기지 않는다 */
    public function test_rejects_invalid_requests_without_creating_order(): void
    {
        $this->givePoints(1000);
        $this->addToCart($this->gpu, 1);
        $cases = [
            '보유 적립금 초과'   => [2000, 100000],
            '결제 금액 초과'    => [100001, 100000],
            '음수 적립금'      => [-1, 100000],
            '주문서와 금액 다름' => [0, 90000],
        ];

        foreach ($cases as $label => [$points, $expected]) {
            try {
                $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, $points, $expected);
                $this->fail("거부되어야 함: {$label}");
            } catch (CheckoutRejected) {
                $this->assertSame(0, $this->countRows('orders'), $label);
            }
        }
    }

    /** 주문서를 연 뒤 판매 중지되었으면 거부 */
    public function test_rejects_when_cart_changed(): void
    {
        $this->addToCart($this->gpu, 1);
        $this->database->table('products')->where('id', $this->gpu)->update(['status' => 'hidden']);

        $this->expectException(CheckoutRejected::class);
        $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 100000);
    }

    // ----- 승인 -----

    /** 승인: 주문 상품 결제완료, 결제 승인, 선점 확정(재고는 더 빠지지 않음), 적립금 사용, 산 상품만 장바구니에서 빠짐 */
    public function test_approve_pays_items_uses_points_and_clears_bought_cart_items(): void
    {
        $this->givePoints(5000);
        $orderNo = $this->placeStandardOrder(3000);
        $this->addToCart($this->fan, 1);   // 주문 뒤에 담은 상품은 장바구니에 남아야 한다

        $result = $this->checkout()->approve($this->memberId, $orderNo);

        $this->assertSame('approved', $result);
        $this->assertSame(['paid', 'paid'], array_column($this->items($orderNo), 'status'));
        $this->assertSame('approved', $this->payment($orderNo)['status']);
        $this->assertSame([4, 3], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(2000, $this->balance());
        $this->assertSame(
            [$this->fan],
            array_map('intval', array_column($this->database->table('cart_items')->select('product_id')->get()->getResultArray(), 'product_id')),
        );
        $this->assertSame(2, $this->database->table('stock_reservations')->where('status', 'consumed')->countAllResults());
        $this->assertSame(2, $this->database->table('order_item_status_logs')->where('to_status', 'paid')->countAllResults());
    }

    /** 승인을 두 번 눌러도 두 번째는 아무것도 바꾸지 않는다 (적립금·이력 한 번만) */
    public function test_second_approve_changes_nothing(): void
    {
        $this->givePoints(5000);
        $orderNo = $this->placeStandardOrder(3000);

        $this->checkout()->approve($this->memberId, $orderNo);
        $again = $this->checkout()->approve($this->memberId, $orderNo);

        $this->assertSame('approved', $again);
        $this->assertSame(2000, $this->balance());
        $this->assertSame(2, $this->database->table('order_item_status_logs')->where('to_status', 'paid')->countAllResults());
    }

    /** 선점이 풀렸고 그사이 재고가 다 팔렸으면: 결제 실패 + 망취소 기록, 재고는 음수가 되지 않고 적립금은 그대로 */
    public function test_approve_without_stock_fails_and_cancels_payment(): void
    {
        $this->givePoints(5000);
        $orderNo = $this->placeStandardOrder(3000);
        // 선점이 만료되어 풀렸고(재고 반환), 다른 고객이 그래픽카드 재고를 다 사 갔다
        $this->database->table('stock_reservations')->update(['status' => 'released']);
        $this->database->table('products')->where('id', $this->gpu)->update(['stock' => 0]);
        $this->database->table('products')->where('id', $this->ssd)->update(['stock' => 5]);

        $result = $this->checkout()->approve($this->memberId, $orderNo);

        $this->assertSame('failed', $result);
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->items($orderNo), 'status'));
        $this->assertSame('failed', $this->payment($orderNo)['status']);
        $this->assertSame([0, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(5000, $this->balance());
        $cancel = $this->database->table('payment_cancels')->get()->getRowArray();
        $this->assertSame(197000, (int) $cancel['amount']);
    }

    /** 승인 트랜잭션 중간 실패(그사이 적립금을 다른 데 씀): 재고·적립금·상태가 하나도 바뀌지 않고 실패로 끝난다 */
    public function test_failure_inside_approval_leaves_nothing_half_done(): void
    {
        $this->givePoints(5000);
        $orderNo = $this->placeStandardOrder(3000);
        $this->database->table('point_entries')->update(['remaining' => 1000]);   // 다른 주문에서 4,000원을 썼다

        $result = $this->checkout()->approve($this->memberId, $orderNo);

        $this->assertSame('failed', $result);
        $this->assertSame(1000, $this->balance());
        $this->assertSame(0, $this->countRows('point_usages'));
        // 실패 처리에서 선점을 풀어 재고는 처음(5, 5)으로 돌아온다
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->items($orderNo), 'status'));
        $this->assertSame(0, $this->database->table('order_item_status_logs')->where('to_status', 'paid')->countAllResults());
        $this->assertSame(1, $this->countRows('payment_cancels'));
    }

    /** PG가 승인을 거절하면 실패로 끝나고, 승인된 돈이 없으니 취소 기록은 없다 */
    public function test_declined_by_gateway_fails_without_cancel_record(): void
    {
        $orderNo  = $this->placeStandardOrder();
        $declines = new class () extends MockPaymentGateway {
            public function approve(string $tid, int $amount): void
            {
                throw new PaymentDeclined('카드 한도 초과');
            }
        };

        $result = $this->checkout($declines)->approve($this->memberId, $orderNo);

        $this->assertSame('failed', $result);
        $this->assertSame('카드 한도 초과', $this->payment($orderNo)['fail_reason']);
        $this->assertSame(0, $this->countRows('payment_cancels'));
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
    }

    /**
     * 두 탭에서 같은 선점으로 주문을 하나씩 만들고 둘 다 결제하면 (Task 6 측정에서 50건):
     * 먼저 승인된 탭이 선점을 가져가고, 나머지 탭은 PG 승인을 부르기 전에 거절한다 (승인 → 망취소 문자가 가지 않게, Task 7)
     */
    public function test_second_tab_is_rejected_before_pg_approval(): void
    {
        $first  = $this->placeStandardOrder(0, 'a');
        $second = $this->checkout()->placeOrder($this->memberId, $this->key('b'), self::RECEIVER, 0, 200000);   // 장바구니 그대로, 같은 선점
        $this->assertSame('approved', $this->checkout()->approve($this->memberId, $first));
        $spy = new class () extends MockPaymentGateway {
            public int $approvals = 0;

            public function approve(string $tid, int $amount): void
            {
                $this->approvals++;
            }
        };

        $result = $this->checkout($spy)->approve($this->memberId, $second);

        $this->assertSame('failed', $result);
        $this->assertSame(0, $spy->approvals);
        $this->assertStringContainsString('다른 주문', $this->payment($second)['fail_reason']);
        $this->assertSame(0, $this->countRows('payment_cancels'));
        $this->assertSame(['paid', 'paid'], array_column($this->items($first), 'status'));
        $this->assertSame([4, 3], [$this->stock($this->gpu), $this->stock($this->ssd)]);
    }

    // ----- 결제 시간 제한과 멈춘 결제 (14단계) -----

    /** 승인·취소를 몇 번 불렀는지 세고, 시키면 오류를 내는 가짜 PG. 거절(PaymentDeclined)이 아니라 응답 시간 초과 같은 오류 */
    private function brokenGateway(bool $approveFails = true, bool $cancelFails = false): MockPaymentGateway
    {
        return new class ($approveFails, $cancelFails) extends MockPaymentGateway {
            public int $approvals = 0;
            /** @var list<int> 취소를 요청한 금액 */
            public array $cancels = [];

            public function __construct(private readonly bool $approveFails, public bool $cancelFails)
            {
            }

            public function approve(string $tid, int $amount): void
            {
                $this->approvals++;
                if ($this->approveFails) {
                    throw new \RuntimeException('응답 시간 초과');
                }
            }

            public function cancel(string $tid, int $amount, string $reason): void
            {
                if ($this->cancelFails) {
                    throw new \RuntimeException('취소 응답 없음');
                }
                $this->cancels[] = $amount;
            }
        };
    }

    /** 주문을 $ago 전에 만든 것으로 바꾼다 (재고 선점도 같은 때 잡은 것으로) */
    private function ageOrder(string $orderNo, string $ago): void
    {
        $this->database->table('orders')->where('order_no', $orderNo)->update(['created_at' => date('Y-m-d H:i:s', strtotime("-{$ago}"))]);
        $this->database->table('stock_reservations')->update(['expires_at' => date('Y-m-d H:i:s', strtotime("-{$ago} +30 minutes"))]);
    }

    /** 결제를 $ago 전부터 "승인 중"인 것으로 바꾼다 (승인하다가 서버가 꺼진 상태) */
    private function stickPayment(string $orderNo, string $ago): void
    {
        $this->database->table('payments')->where('id', $this->payment($orderNo)['id'])
            ->update(['status' => 'processing', 'updated_at' => date('Y-m-d H:i:s', strtotime("-{$ago}"))]);
    }

    /** 주문한 지 30분이 지나면 PG를 부르지 않고 거절한다. 재고는 돌아오고 장바구니는 그대로라 다시 주문할 수 있다 */
    public function test_order_older_than_30_minutes_is_rejected_before_pg_approval(): void
    {
        $orderNo = $this->placeStandardOrder();
        $this->ageOrder($orderNo, '31 minutes');
        $gateway = $this->brokenGateway(approveFails: false);

        $result = $this->checkout($gateway)->approve($this->memberId, $orderNo);

        $this->assertSame('failed', $result);
        $this->assertSame([0, []], [$gateway->approvals, $gateway->cancels]);
        $this->assertStringContainsString('결제 시간이 지났습니다', $this->payment($orderNo)['fail_reason']);
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->items($orderNo), 'status'));
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(2, $this->countRows('cart_items'));
    }

    /** 주문한 뒤 특가가 끝나도 30분 안이면 주문한 가격으로 결제된다 */
    public function test_deal_that_ended_after_ordering_is_honored_within_30_minutes(): void
    {
        $dealId = $this->insertDeal();
        $this->addToCart($this->gpu, 1);
        $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 70000);
        $this->ageOrder($orderNo, '29 minutes');
        $this->database->table('special_deals')->where('id', $dealId)->update(['ends_at' => date('Y-m-d H:i:s', strtotime('-20 minutes'))]);

        $this->assertSame('approved', $this->checkout()->approve($this->memberId, $orderNo));
        $this->assertSame(70000, (int) $this->payment($orderNo)['amount']);
    }

    /** PG 오류로 승인 결과를 모르면: 승인됐을 수도 있으니 전액 취소를 요청하고 실패로 끝낸다 ("승인 중"에 멈추지 않는다) */
    public function test_gateway_error_cancels_payment_and_fails(): void
    {
        $this->givePoints(5000);
        $orderNo = $this->placeStandardOrder(3000);
        $gateway = $this->brokenGateway();

        $result = $this->checkout($gateway)->approve($this->memberId, $orderNo);

        $this->assertSame('failed', $result);
        $this->assertSame([197000], $gateway->cancels);
        $this->assertSame(1, $this->countRows('payment_cancels'));
        $this->assertSame('failed', $this->payment($orderNo)['status']);
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->items($orderNo), 'status'));
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(5000, $this->balance());
    }

    /** 망취소까지 실패하면 "승인 중"으로 남기고(돈이 나갔을 수 있다), 10분 뒤 정리 명령이 다시 취소해 마무리한다 */
    public function test_failed_cancel_is_left_for_recovery(): void
    {
        $orderNo = $this->placeStandardOrder();
        $gateway = $this->brokenGateway(cancelFails: true);

        $this->assertSame('processing', $this->checkout($gateway)->approve($this->memberId, $orderNo));
        $this->assertSame('processing', $this->payment($orderNo)['status']);
        $this->assertSame(0, $this->countRows('payment_cancels'), '취소하지 못했으면 취소 기록도 없어야 한다');

        $this->stickPayment($orderNo, '11 minutes');
        $this->assertSame(0, $this->checkout($gateway)->recoverStuckPayments(), '아직 취소가 안 되면 그대로 두고 다음에 다시');
        $this->assertSame('processing', $this->payment($orderNo)['status']);

        $gateway->cancelFails = false;
        $this->assertSame(1, $this->checkout($gateway)->recoverStuckPayments());
        $this->assertSame([200000], $gateway->cancels);
        $this->assertSame('failed', $this->payment($orderNo)['status']);
        $this->assertSame(1, $this->countRows('payment_cancels'));
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);

        $this->assertSame(0, $this->checkout($gateway)->recoverStuckPayments(), '두 번 돌려도 한 번만 처리');
    }

    /** 정리 명령은 막 승인 중인 결제, 결제 전 주문, 끝난 결제를 건드리지 않는다 */
    public function test_recovery_leaves_other_payments_alone(): void
    {
        $orderNo = $this->placeStandardOrder();
        $gateway = $this->brokenGateway(approveFails: false);
        $old     = date('Y-m-d H:i:s', strtotime('-1 day'));

        $this->stickPayment($orderNo, '9 minutes');
        $this->assertSame(0, $this->checkout($gateway)->recoverStuckPayments());

        foreach (['ready', 'approved', 'failed'] as $status) {
            $this->database->table('payments')->update(['status' => $status, 'updated_at' => $old]);
            $this->assertSame(0, $this->checkout($gateway)->recoverStuckPayments());
            $this->assertSame($status, $this->payment($orderNo)['status']);
        }
        $this->assertSame([], $gateway->cancels);
    }

    /** 승인이 아주 늦게 끝나 정리 명령이 먼저 취소했으면: 취소된 결제가 승인으로 바뀌지 않고, 재고·적립금도 그대로 */
    public function test_late_approval_does_not_revive_a_recovered_payment(): void
    {
        $orderNo = $this->placeStandardOrder();
        $recover = function () use ($orderNo): void {
            $this->stickPayment($orderNo, '11 minutes');
            $this->assertSame(1, $this->checkout()->recoverStuckPayments());
        };
        $slow = new class ($recover) extends MockPaymentGateway {
            public function __construct(private readonly \Closure $meanwhile)
            {
            }

            public function approve(string $tid, int $amount): void
            {
                ($this->meanwhile)();   // PG 응답을 기다리는 사이 정리 명령이 돌았다
            }
        };

        $this->assertSame('failed', $this->checkout($slow)->approve($this->memberId, $orderNo));
        $this->assertSame('failed', $this->payment($orderNo)['status']);
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->items($orderNo), 'status'));
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(1, $this->countRows('payment_cancels'));
    }

    // ----- 결제창에서 실패 -----

    /** 결제창에서 실패: 주문 상품 취소, 재고 반환, 결제 실패(이유), 적립금·장바구니 그대로 */
    public function test_fail_cancels_items_and_releases_stock(): void
    {
        $this->givePoints(5000);
        $orderNo = $this->placeStandardOrder(3000);

        $result = $this->checkout()->fail($this->memberId, $orderNo, '잔액 부족');

        $this->assertSame('failed', $result);
        $this->assertSame(['cancelled', 'cancelled'], array_column($this->items($orderNo), 'status'));
        $this->assertSame(['failed', '잔액 부족'], [$this->payment($orderNo)['status'], $this->payment($orderNo)['fail_reason']]);
        $this->assertSame([5, 5], [$this->stock($this->gpu), $this->stock($this->ssd)]);
        $this->assertSame(5000, $this->balance());
        $this->assertSame(2, $this->countRows('cart_items'));
    }

    /** 승인된 결제는 결제창 실패 요청(늦게 도착한 요청)으로 되돌릴 수 없다 */
    public function test_fail_after_approve_changes_nothing(): void
    {
        $orderNo = $this->placeStandardOrder();
        $this->checkout()->approve($this->memberId, $orderNo);

        $result = $this->checkout()->fail($this->memberId, $orderNo, '잔액 부족');

        $this->assertSame('approved', $result);
        $this->assertSame(['paid', 'paid'], array_column($this->items($orderNo), 'status'));
    }

    // ----- 특가 (3단계 Task 6) -----

    /** 그래픽카드 특가 70,000원 (정가 100,000원). 기본은 지금 진행 중 */
    private function insertDeal(string $startsAt = '-1 hour', string $endsAt = '+1 hour'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $this->gpu, 'deal_price' => 70000,
            'starts_at' => date('Y-m-d H:i:s', strtotime($startsAt)), 'ends_at' => date('Y-m-d H:i:s', strtotime($endsAt)),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 특가 기간이면 주문 금액에 특가 가격이 들어가고, 선점에 특가 번호가 붙는다 (1인 1개를 DB가 셀 수 있게) */
    public function test_deal_price_is_used_for_order(): void
    {
        $dealId = $this->insertDeal();
        $this->addToCart($this->gpu, 1);   // 70,000 (특가)
        $this->addToCart($this->ssd, 1);   // 50,000

        $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 120000);

        $this->assertSame(120000, (int) $this->orderRow($orderNo)['items_total']);
        $this->assertSame([70000, 50000], array_map('intval', array_column($this->items($orderNo), 'unit_price')));
        $reservation = $this->database->table('stock_reservations')->where('product_id', $this->gpu)->get()->getRowArray();
        $this->assertSame($dealId, (int) $reservation['deal_id']);
    }

    /** 특가 기간이 끝났으면 정가 */
    public function test_regular_price_outside_deal_period(): void
    {
        $this->insertDeal('-2 hours', '-1 hour');
        $this->addToCart($this->gpu, 1);

        $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 100000);

        $this->assertSame(100000, (int) $this->items($orderNo)[0]['unit_price']);
    }

    /** 특가 상품을 2개 담았으면 거부 (1인 1개), 주문·선점 없음 */
    public function test_rejects_deal_quantity_over_one(): void
    {
        $this->insertDeal();
        $this->addToCart($this->gpu, 2);

        try {
            $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 140000);
            $this->fail('특가 2개는 거부되어야 함');
        } catch (CheckoutRejected $e) {
            $this->assertStringContainsString('1인 1개', $e->getMessage());
            $this->assertSame(0, $this->countRows('orders'));
            $this->assertSame(5, $this->stock($this->gpu));
        }
    }

    /** 특가를 이미 산 회원이 또 주문하면 거부 */
    public function test_rejects_member_who_already_bought_deal(): void
    {
        $this->insertDeal();
        $this->addToCart($this->gpu, 1);
        $first = $this->checkout()->placeOrder($this->memberId, $this->key('a'), self::RECEIVER, 0, 70000);
        $this->checkout()->approve($this->memberId, $first);
        $this->addToCart($this->gpu, 1);

        try {
            $this->checkout()->placeOrder($this->memberId, $this->key('b'), self::RECEIVER, 0, 70000);
            $this->fail('이미 산 특가는 거부되어야 함');
        } catch (CheckoutRejected $e) {
            $this->assertStringContainsString('이미 구매한 특가', $e->getMessage());
            $this->assertSame(1, $this->countRows('orders'));
            $this->assertSame(4, $this->stock($this->gpu));
        }
    }

    /** 장바구니 줄 정보(주문서 화면용): 특가면 특가 가격·정가·끝 시각, 1개 넘게 담았으면 이유 */
    public function test_cart_lines_show_deal_and_issue(): void
    {
        $this->insertDeal();
        $this->addToCart($this->gpu, 2);

        $line = $this->checkout()->cartLines($this->memberId)[0];

        $this->assertSame([70000, 100000], [$line['unit_price'], (int) $line['price']]);
        $this->assertNotNull($line['deal']);
        $this->assertStringContainsString('1인 1개', $line['issue']);
    }

    /**
     * 살 수 있는 수량 (10단계 Task 2) = 남은 재고 + 내가 잡아 둔 수량 + 시간이 지난 선점(주문서를 열 때 풀린다).
     * 남이 아직 잡고 있는 수량은 세지 않는다. 재고 1 + 내 2 + 만료된 남의 1 = 4 (남의 살아 있는 3은 제외)
     */
    public function test_cart_lines_count_own_and_expired_holds_as_available(): void
    {
        $this->database->table('products')->where('id', $this->gpu)->update(['stock' => 1]);
        $this->addToCart($this->gpu, 4);
        $third = $this->insertMember('third');
        $this->hold($this->memberId, $this->gpu, 2, '+10 minutes');
        $this->hold($this->otherId, $this->gpu, 3, '+10 minutes');
        $this->hold($third, $this->gpu, 1, '-1 minute');

        $line = $this->checkout()->cartLines($this->memberId)[0];
        $this->assertSame([4, null], [$line['available'], $line['issue']]);

        // 한 개만 더 담아도 이유가 나온다. 문구는 장바구니 안에서와 주문서에서 다르다
        $this->database->table('cart_items')->update(['quantity' => 5]);
        $this->assertSame('재고가 4개 남았습니다. 장바구니에서 수량을 줄여 주세요.', $this->checkout()->cartLines($this->memberId)[0]['issue']);
        $this->assertSame('재고가 4개 남았습니다. 수량을 줄여 주세요.', $this->checkout()->cartLines($this->memberId, true)[0]['issue']);
    }

    /** 주문서를 열어 마지막 재고를 잡은 뒤에도 그대로 주문할 수 있다 (내 선점 때문에 품절로 판단하면 안 됨) */
    public function test_places_order_with_all_stock_held_by_me(): void
    {
        $this->addToCart($this->gpu, 5);
        (new \App\Services\StockReservation($this->database))->reserve($this->memberId, $this->gpu, 5);
        $this->assertSame(0, $this->stock($this->gpu));

        $orderNo = $this->checkout()->placeOrder($this->memberId, $this->key(), self::RECEIVER, 0, 500000);

        $this->assertSame(500000, (int) $this->orderRow($orderNo)['items_total']);
    }

    private function insertMember(string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => "{$name}@test.local", 'password_hash' => 'x', 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 잡는 중(active)인 선점 한 줄을 직접 넣는다 (재고는 건드리지 않는다: 이미 빠진 뒤의 상태로 본다) */
    private function hold(int $memberId, int $productId, int $quantity, string $expires): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('stock_reservations')->insert([
            'member_id' => $memberId, 'product_id' => $productId, 'quantity' => $quantity, 'status' => 'active',
            'expires_at' => date('Y-m-d H:i:s', strtotime($expires)), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    // ----- 남의 주문 -----

    /** 남의 주문 번호로는 승인·실패·조회 모두 "없는 주문"(404) */
    public function test_other_members_order_is_not_found(): void
    {
        $orderNo = $this->placeStandardOrder();

        foreach (['approve' => fn () => $this->checkout()->approve($this->otherId, $orderNo),
                  'fail'    => fn () => $this->checkout()->fail($this->otherId, $orderNo, 'x'),
                  'order'   => fn () => $this->checkout()->order($this->otherId, $orderNo)] as $label => $call) {
            try {
                $call();
                $this->fail("404여야 함: {$label}");
            } catch (PageNotFoundException) {
                $this->assertSame('ready', $this->payment($orderNo)['status'], $label);
            }
        }
    }
}
