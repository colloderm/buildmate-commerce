<?php

namespace Tests\Services;

use App\Services\StockReservation;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 재고 선점 테스트 (3단계 Task 2).
 *
 * 주문서에 들어온 고객 몫의 재고를 30분 잡아 두고, 결제하지 않으면 풀어 준다 (설계 5.3).
 * 어떤 순서로 선점·만료·해제·결제가 섞여도 재고가 음수가 되거나 재고보다 많이 팔리면 안 되므로 테스트를 먼저 썼다.
 * (진짜 동시 요청 1,000건 측정은 Task 6. 여기서는 순서를 바꿔 가며 같은 상황을 만든다)
 */
final class StockReservationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private StockReservation $reservations;
    private int $alice;
    private int $bob;
    private int $productId;   // 재고 3
    private int $hiddenId;    // 숨김 상품, 재고 10

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database     = db_connect();
        $this->reservations = new StockReservation($this->database);
        $now                = date('Y-m-d H:i:s');

        foreach (['alice', 'bob'] as $name) {
            $this->database->table('members')->insert([
                'email' => "{$name}@test.local", 'password_hash' => 'x', 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->{$name} = (int) $this->database->insertID();
        }

        $this->database->table('categories')->insert([
            'slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $categoryId = (int) $this->database->insertID();

        $this->productId = $this->insertProduct($categoryId, '특가 그래픽카드', 3, 'on_sale');
        $this->hiddenId  = $this->insertProduct($categoryId, '숨김 상품', 10, 'hidden');
    }

    protected function tearDown(): void
    {
        // 선점은 회원·상품을 삭제 금지로 가리키므로, 다른 테스트의 `DELETE FROM members`를 막지 않게 정리한다
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function insertProduct(int $categoryId, string $name, int $stock, string $status): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $categoryId, 'name' => $name, 'brand' => '테스트', 'price' => 100000,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function stock(?int $productId = null): int
    {
        return (int) $this->database->table('products')->select('stock')->where('id', $productId ?? $this->productId)->get()->getRow()->stock;
    }

    private function reservation(int $id): array
    {
        return $this->database->table('stock_reservations')->where('id', $id)->get()->getRowArray();
    }

    /** 선점을 만료시킨다 (30분이 지난 것처럼) */
    private function expire(int $id): void
    {
        $this->database->table('stock_reservations')->where('id', $id)->update(['expires_at' => '2000-01-01 00:00:00']);
    }

    /** consume()의 주문 번호 외래 키를 채우기 위한 주문 한 건 */
    private function insertOrder(int $memberId): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('orders')->insert([
            'order_no' => 'BM-T' . bin2hex(random_bytes(4)), 'member_id' => $memberId, 'order_key' => bin2hex(random_bytes(32)),
            'items_total' => 100000, 'points_used' => 0, 'paid_total' => 100000,
            'receiver_name' => '테스트', 'receiver_phone' => '010-0000-0000', 'address' => '시뮬레이션',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 선점하면 재고가 줄고, 30분 뒤 만료로 잡는 중(active) 기록이 생긴다 */
    public function test_reserve_takes_stock_for_30_minutes(): void
    {
        $before = time();
        $id     = $this->reservations->reserve($this->alice, $this->productId, 2);

        $this->assertNotNull($id);
        $this->assertSame(1, $this->stock());
        $row = $this->reservation($id);
        $this->assertSame('active', $row['status']);
        $this->assertSame(2, (int) $row['quantity']);
        $expires = strtotime($row['expires_at']);
        $this->assertGreaterThanOrEqual($before + 1800, $expires);
        $this->assertLessThanOrEqual(time() + 1800, $expires);
    }

    /** 재고보다 많이는 잡을 수 없다: null, 재고·기록 그대로 */
    public function test_cannot_reserve_more_than_stock(): void
    {
        $this->assertNull($this->reservations->reserve($this->alice, $this->productId, 4));

        $this->assertSame(3, $this->stock());
        $this->assertSame(0, $this->database->table('stock_reservations')->countAllResults());
    }

    /** 판매하지 않는(숨김) 상품은 재고가 있어도 잡을 수 없다 */
    public function test_cannot_reserve_hidden_product(): void
    {
        $this->assertNull($this->reservations->reserve($this->alice, $this->hiddenId, 1));
        $this->assertSame(10, $this->stock($this->hiddenId));
    }

    /** 주문서에 다시 들어와도(같은 회원·상품·수량) 같은 선점을 쓰고 재고를 두 번 빼지 않는다 */
    public function test_same_member_reuses_active_reservation(): void
    {
        $first  = $this->reservations->reserve($this->alice, $this->productId, 1);
        $second = $this->reservations->reserve($this->alice, $this->productId, 1);

        $this->assertSame($first, $second);
        $this->assertSame(2, $this->stock());
    }

    /** 장바구니 수량이 바뀌어 다시 들어오면: 기존 선점을 풀고 새 수량만큼만 잡는다 */
    public function test_quantity_change_replaces_reservation(): void
    {
        $first  = $this->reservations->reserve($this->alice, $this->productId, 1);
        $second = $this->reservations->reserve($this->alice, $this->productId, 3);

        $this->assertNotSame($first, $second);
        $this->assertSame('released', $this->reservation($first)['status']);
        $this->assertSame(0, $this->stock());
    }

    /** 수량을 늘리려는데 재고가 모자라면 실패하고, 기존 선점은 그대로 남는다 (한 트랜잭션) */
    public function test_failed_quantity_change_keeps_old_reservation(): void
    {
        $first = $this->reservations->reserve($this->alice, $this->productId, 1);
        $this->reservations->reserve($this->bob, $this->productId, 2);   // 남은 재고 0

        $this->assertNull($this->reservations->reserve($this->alice, $this->productId, 2));
        $this->assertSame('active', $this->reservation($first)['status']);
        $this->assertSame(0, $this->stock());
    }

    /** 만료된 선점은 한 번만 풀린다: 재고가 한 번만 돌아오고 두 번째 정리는 0건 */
    public function test_expired_reservation_is_released_once(): void
    {
        $id = $this->reservations->reserve($this->alice, $this->productId, 2);
        $this->expire($id);

        $this->assertSame(1, $this->reservations->releaseExpired());
        $this->assertSame(0, $this->reservations->releaseExpired());
        $this->assertSame(3, $this->stock());
        $this->assertSame('released', $this->reservation($id)['status']);
    }

    /** 만료되지 않은 선점은 정리 대상이 아니다 */
    public function test_active_reservation_is_not_released_by_cleanup(): void
    {
        $this->reservations->reserve($this->alice, $this->productId, 2);

        $this->assertSame(0, $this->reservations->releaseExpired());
        $this->assertSame(1, $this->stock());
    }

    /** 다른 회원이 선점할 때 그 상품의 만료 선점을 먼저 풀어서 재고를 쓸 수 있다 (정기 작업 없이) */
    public function test_reserve_releases_expired_reservations_first(): void
    {
        $aliceId = $this->reservations->reserve($this->alice, $this->productId, 3);   // 재고 0
        $this->expire($aliceId);

        $this->assertNotNull($this->reservations->reserve($this->bob, $this->productId, 3));
        $this->assertSame('released', $this->reservation($aliceId)['status']);
        $this->assertSame(0, $this->stock());
    }

    /** release(): 결제 실패 등으로 바로 풀기. 두 번 풀어도 재고는 한 번만 돌아온다 */
    public function test_release_returns_stock_once(): void
    {
        $id = $this->reservations->reserve($this->alice, $this->productId, 2);

        $this->assertTrue($this->reservations->release($id));
        $this->assertFalse($this->reservations->release($id));
        $this->assertSame(3, $this->stock());
    }

    /** 결제 승인: 잡는 중인 선점은 확정되고 주문 번호가 남는다 (재고는 이미 빠져 있으므로 그대로) */
    public function test_consume_active_reservation(): void
    {
        $id      = $this->reservations->reserve($this->alice, $this->productId, 2);
        $orderId = $this->insertOrder($this->alice);

        $this->assertTrue($this->reservations->consume($id, $orderId));
        $row = $this->reservation($id);
        $this->assertSame('consumed', $row['status']);
        $this->assertSame($orderId, (int) $row['order_id']);
        $this->assertSame(1, $this->stock());
    }

    /** 만료 시각은 지났지만 아직 풀리지 않았으면 재고가 그대로 잡혀 있으므로 그대로 확정한다 */
    public function test_consume_expired_but_unreleased_reservation(): void
    {
        $id = $this->reservations->reserve($this->alice, $this->productId, 2);
        $this->expire($id);

        $this->assertTrue($this->reservations->consume($id, $this->insertOrder($this->alice)));
        $this->assertSame(1, $this->stock());
        $this->assertSame(0, $this->reservations->releaseExpired());   // 확정된 것은 다시 풀리지 않는다
    }

    /** 이미 풀린 선점: 재고가 남아 있으면 다시 잡아서 확정한다 */
    public function test_consume_released_reservation_retakes_stock(): void
    {
        $id = $this->reservations->reserve($this->alice, $this->productId, 2);
        $this->expire($id);
        $this->reservations->releaseExpired();   // 재고 3으로 복구

        $this->assertTrue($this->reservations->consume($id, $this->insertOrder($this->alice)));
        $this->assertSame('consumed', $this->reservation($id)['status']);
        $this->assertSame(1, $this->stock());
    }

    /** 이미 풀렸고 그사이 다른 회원이 재고를 가져갔으면 실패한다. 재고는 0 아래로 내려가지 않는다 */
    public function test_consume_released_reservation_fails_without_stock(): void
    {
        $aliceId = $this->reservations->reserve($this->alice, $this->productId, 2);
        $this->expire($aliceId);
        $this->reservations->reserve($this->bob, $this->productId, 3);   // alice 것을 풀고 bob이 전부 가져감

        $this->assertFalse($this->reservations->consume($aliceId, $this->insertOrder($this->alice)));
        $this->assertSame('released', $this->reservation($aliceId)['status']);
        $this->assertSame(0, $this->stock());
    }

    /** 결제 승인 요청이 재시도로 다시 와도(같은 주문) 성공으로 답하고 재고는 한 번만 빠진다 */
    public function test_consume_is_idempotent_for_same_order(): void
    {
        $id      = $this->reservations->reserve($this->alice, $this->productId, 2);
        $orderId = $this->insertOrder($this->alice);

        $this->assertTrue($this->reservations->consume($id, $orderId));
        $this->assertTrue($this->reservations->consume($id, $orderId));
        $this->assertSame(1, $this->stock());
        // 다른 주문으로는 이미 확정된 선점을 쓸 수 없다
        $this->assertFalse($this->reservations->consume($id, $this->insertOrder($this->alice)));
    }

    /** 같은 회원·상품의 잡는 중인 선점 2개는 DB가 막는다 (두 탭에서 동시에 주문서를 열어도 1개) */
    public function test_database_rejects_two_active_reservations_for_same_member_and_product(): void
    {
        $this->reservations->reserve($this->alice, $this->productId, 1);

        $this->expectException(DatabaseException::class);
        $this->database->table('stock_reservations')->insert([
            'member_id' => $this->alice, 'product_id' => $this->productId, 'quantity' => 1, 'status' => 'active',
            'expires_at' => date('Y-m-d H:i:s', time() + 1800), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // ----- 특가 1인 1개 (3단계 Task 6) -----

    /** 지금 진행 중인 특가 한 건 */
    private function insertDeal(): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $this->productId, 'deal_price' => 70000,
            'starts_at' => date('Y-m-d H:i:s', time() - 3600), 'ends_at' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 특가 선점은 1개만: 2개를 잡으려 하면 호출한 코드의 실수(주문서가 먼저 막아야 함) */
    public function test_deal_reservation_must_be_single_quantity(): void
    {
        $this->expectException(\LogicException::class);
        $this->reservations->reserve($this->alice, $this->productId, 2, $this->insertDeal());
    }

    /** 특가를 이미 산(결제로 확정된) 회원은 같은 특가를 다시 잡을 수 없다. 재고도 빠지지 않는다 */
    public function test_member_cannot_reserve_deal_again_after_buying(): void
    {
        $dealId = $this->insertDeal();
        $first  = $this->reservations->reserve($this->alice, $this->productId, 1, $dealId);
        $this->reservations->consume($first, $this->insertOrder($this->alice));

        $this->assertNull($this->reservations->reserve($this->alice, $this->productId, 1, $dealId));
        $this->assertSame(2, $this->stock());
        // 다른 회원은 그대로 살 수 있다
        $this->assertNotNull($this->reservations->reserve($this->bob, $this->productId, 1, $dealId));
    }

    /** 결제 확정된 특가 선점이 있는데 같은 특가 선점을 또 넣으면 DB가 막는다 (두 탭 동시 결제에도 1개) */
    public function test_database_rejects_second_claim_of_same_deal(): void
    {
        $dealId = $this->insertDeal();
        $first  = $this->reservations->reserve($this->alice, $this->productId, 1, $dealId);
        $this->reservations->consume($first, $this->insertOrder($this->alice));

        $this->expectException(DatabaseException::class);
        $this->database->table('stock_reservations')->insert([
            'member_id' => $this->alice, 'product_id' => $this->productId, 'quantity' => 1, 'status' => 'active', 'deal_id' => $dealId,
            'expires_at' => date('Y-m-d H:i:s', time() + 1800), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 특가 전에 정가로 잡아 둔 선점은 특가가 시작되면 특가 선점으로 바꿔 잡는다 (정가 선점으로 1인 1개를 피해 가지 못하게) */
    public function test_regular_reservation_is_replaced_by_deal_reservation(): void
    {
        $regular = $this->reservations->reserve($this->alice, $this->productId, 1);
        $dealId  = $this->insertDeal();

        $deal = $this->reservations->reserve($this->alice, $this->productId, 1, $dealId);

        $this->assertNotSame($regular, $deal);
        $this->assertSame('released', $this->reservation($regular)['status']);
        $this->assertSame($dealId, (int) $this->reservation($deal)['deal_id']);
        $this->assertSame(2, $this->stock());
    }

    /** 풀린 특가 선점(결제 안 함)은 1인 1개에 세지 않는다: 다시 잡을 수 있다 */
    public function test_released_deal_reservation_can_be_taken_again(): void
    {
        $dealId = $this->insertDeal();
        $first  = $this->reservations->reserve($this->alice, $this->productId, 1, $dealId);
        $this->reservations->release($first);

        $this->assertNotNull($this->reservations->reserve($this->alice, $this->productId, 1, $dealId));
    }
}
