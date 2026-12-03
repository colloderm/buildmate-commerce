<?php

namespace Tests\Shared;

use BuildMate\Shared\Db;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 특가 규칙 공용 클래스 테스트 (3단계 Task 6).
 *
 * 레거시 화면(가격 표시·장바구니)과 CI4 주문(결제 금액)이 같은 답을 내야 하므로 규칙을 한 클래스에 두고 여기서 확인한다.
 * - 특가는 시작 시각 이상, 끝 시각 미만일 때만 진행 중 (끝나는 순간부터 정가)
 * - "이미 산 특가"는 결제로 확정된 선점(consumed)만 센다. 주문서에서 잡는 중(active)인 것은 그 회원이 계속 쓸 수 있어야 한다
 */
final class SpecialDealsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private SpecialDeals $deals;
    private int $memberId;
    private int $gpu;
    private int $ssd;

    protected function setUp(): void
    {
        parent::setUp();

        $pdo = Db::connect(getenv('DB_TEST_NAME'));
        ResetTables::clear($pdo);
        $this->database = db_connect();
        $this->deals    = new SpecialDeals($pdo);
        $now            = date('Y-m-d H:i:s');

        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => 'buyer', 'created_at' => $now, 'updated_at' => $now]);
        $this->memberId = (int) $this->database->insertID();
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $categoryId = (int) $this->database->insertID();
        foreach (['gpu' => 500000, 'ssd' => 100000] as $prop => $price) {
            $this->database->table('products')->insert([
                'category_id' => $categoryId, 'name' => $prop, 'brand' => '테스트', 'price' => $price,
                'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->{$prop} = (int) $this->database->insertID();
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function addDeal(int $productId, int $price, string $startsAt, string $endsAt): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $productId, 'deal_price' => $price, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function addReservation(int $dealId, string $status): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('stock_reservations')->insert([
            'member_id' => $this->memberId, 'product_id' => $this->gpu, 'quantity' => 1, 'status' => $status,
            'deal_id' => $dealId, 'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** 기간 안이면 특가 번호·가격·끝 시각, 기간 밖(시작 전·끝난 순간 이후)이면 없음 */
    public function test_deal_is_active_only_between_start_and_end(): void
    {
        $dealId = $this->addDeal($this->gpu, 399000, '2026-12-10 10:00:00', '2026-12-10 12:00:00');

        $this->assertSame([], $this->deals->active([$this->gpu], '2026-12-10 09:59:59'));
        $this->assertSame(
            [$this->gpu => ['id' => $dealId, 'price' => 399000, 'ends_at' => '2026-12-10 12:00:00']],
            $this->deals->active([$this->gpu], '2026-12-10 10:00:00'),
        );
        $this->assertSame([], $this->deals->active([$this->gpu], '2026-12-10 12:00:00'));
    }

    /** 상품 번호를 주면 그 상품들만, 주지 않으면 진행 중인 특가 전부 (메인 화면 특가 목록) */
    public function test_filters_by_product_or_returns_all_active(): void
    {
        $this->addDeal($this->gpu, 399000, '2026-12-10 10:00:00', '2026-12-11 10:00:00');
        $this->addDeal($this->ssd, 79000, '2026-12-10 10:00:00', '2026-12-11 10:00:00');

        $this->assertSame([$this->ssd], array_keys($this->deals->active([$this->ssd], '2026-12-10 11:00:00')));
        $this->assertEqualsCanonicalizing([$this->gpu, $this->ssd], array_keys($this->deals->active(null, '2026-12-10 11:00:00')));
        $this->assertSame([], $this->deals->active([], '2026-12-10 11:00:00'));
    }

    /** 이미 산 특가 = 결제로 확정된 선점이 있는 특가. 잡는 중·풀린 선점은 세지 않는다 */
    public function test_purchased_counts_only_consumed_reservations(): void
    {
        $bought  = $this->addDeal($this->gpu, 399000, '2026-12-01 00:00:00', '2026-12-31 00:00:00');
        $holding = $this->addDeal($this->gpu, 399000, '2027-01-01 00:00:00', '2027-01-31 00:00:00');
        $this->addReservation($bought, 'consumed');
        $this->addReservation($holding, 'released');

        $this->assertSame([$bought], $this->deals->purchasedBy($this->memberId, [$bought, $holding]));
        $this->assertSame([], $this->deals->purchasedBy($this->memberId, []));
    }
}
