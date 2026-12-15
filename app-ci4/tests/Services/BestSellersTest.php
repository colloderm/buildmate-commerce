<?php

namespace Tests\Services;

use App\Services\BestSellers;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Tests\Support\ResetTables;

/**
 * 메인 "베스트" 순위 계산 (12단계 Task 1). 구현보다 먼저 썼다.
 *
 * - 순위 = 어제까지 30일 동안 팔린 수량의 합, 같으면 상품 번호 순
 * - 결제대기·취소·환불 줄은 팔린 것이 아니다 (한 주문에서 일부만 취소했으면 남은 줄만)
 * - 다시 계산하면 통째로 바뀐다 (옛 순위가 남지 않는다). 40개까지만 둔다
 */
final class BestSellersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private BestSellers $best;
    private DateTimeImmutable $now;
    private int $category;
    private int $member;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->database->resetTransStatus();
        $this->best = new BestSellers($this->database);
        $this->now  = new DateTimeImmutable('2026-12-15 03:30:00');   // 새벽 예약 시각. 기간은 11-15 0시 ~ 12-15 0시 전

        $at = '2026-11-01 00:00:00';
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $at, 'updated_at' => $at]);
        $this->category = (int) $this->database->insertID();
        $this->database->table('members')->insert(['email' => 'best@test.local', 'password_hash' => 'x', 'name' => '베스트', 'created_at' => $at, 'updated_at' => $at]);
        $this->member = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function product(): int
    {
        $at = '2026-11-01 00:00:00';
        $this->database->table('products')->insert([
            'category_id' => $this->category, 'name' => '베스트 상품 ' . ++$this->seq, 'brand' => '테스트전자', 'price' => 100000,
            'stock' => 10, 'status' => 'on_sale', 'created_at' => $at, 'updated_at' => $at,
        ]);

        return (int) $this->database->insertID();
    }

    /** 주문 하나와 주문 상품 줄들. $items = [[상품 번호, 수량, 상태], …] */
    private function order(string $at, array $items): void
    {
        $seq = ++$this->seq;
        $this->database->table('orders')->insert([
            'order_no' => sprintf('BMBEST-%04d', $seq), 'member_id' => $this->member, 'order_key' => hash('sha256', (string) $seq),
            'items_total' => 100000, 'points_used' => 0, 'paid_total' => 100000, 'receiver_name' => '베스트', 'receiver_phone' => '010-0000-0000',
            'address' => '시뮬레이션 주소', 'created_at' => $at, 'updated_at' => $at,
        ]);
        $orderId = (int) $this->database->insertID();
        foreach ($items as [$productId, $quantity, $status]) {
            $this->database->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $productId, 'product_name' => '베스트 상품', 'unit_price' => 100000, 'quantity' => $quantity,
                'line_total' => 100000 * $quantity, 'points_used' => 0, 'paid_amount' => 100000 * $quantity, 'status' => $status,
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    /** 저장된 순위: [상품 번호 => 수량] (메인이 읽는 순서) */
    private function ranking(): array
    {
        $rows = $this->database->table('best_sellers')->orderBy('quantity', 'DESC')->orderBy('product_id')->get()->getResultArray();

        return array_map('intval', array_column($rows, 'quantity', 'product_id'));
    }

    public function test_ranks_by_quantity_then_product_id(): void
    {
        [$a, $b, $c] = [$this->product(), $this->product(), $this->product()];
        $this->order('2026-12-01 10:00:00', [[$a, 2, 'confirmed'], [$c, 3, 'paid']]);
        $this->order('2026-12-02 10:00:00', [[$b, 1, 'shipping']]);
        $this->order('2026-12-03 10:00:00', [[$b, 1, 'delivered'], [$a, 1, 'preparing']]);

        $this->assertSame(3, $this->best->refresh($this->now));
        $this->assertSame([$a => 3, $c => 3, $b => 2], $this->ranking());   // a와 c는 3개로 같아 번호 순
        $this->assertSame('2026-12-15 03:30:00', $this->database->table('best_sellers')->get()->getRow()->computed_at);
    }

    public function test_unpaid_cancelled_and_refunded_items_do_not_count(): void
    {
        [$a, $b] = [$this->product(), $this->product()];
        $this->order('2026-12-01 10:00:00', [[$a, 5, 'pending_payment'], [$b, 1, 'confirmed']]);
        $this->order('2026-12-01 11:00:00', [[$a, 5, 'cancelled'], [$a, 5, 'refunded']]);

        $this->best->refresh($this->now);

        $this->assertSame([$b => 1], $this->ranking());
    }

    public function test_counts_thirty_days_up_to_yesterday(): void
    {
        [$a, $b, $c, $d] = [$this->product(), $this->product(), $this->product(), $this->product()];
        $this->order('2026-11-14 23:59:59', [[$a, 9, 'confirmed']]);   // 31일 전 → 빠짐
        $this->order('2026-11-15 00:00:00', [[$b, 2, 'confirmed']]);   // 30일 전 0시 → 들어감
        $this->order('2026-12-14 23:59:59', [[$c, 1, 'paid']]);        // 어제 마지막 → 들어감
        $this->order('2026-12-15 00:00:00', [[$d, 9, 'paid']]);        // 오늘 → 내일 순위에

        $this->best->refresh($this->now);

        $this->assertSame([$b => 2, $c => 1], $this->ranking());
    }

    public function test_refresh_replaces_the_old_ranking(): void
    {
        $a = $this->product();
        $this->order('2026-11-20 10:00:00', [[$a, 1, 'confirmed']]);
        $this->best->refresh($this->now);
        $this->assertSame([$a => 1], $this->ranking());

        // 열흘 뒤에는 11-20 주문이 기간 밖 → 팔린 것이 없으면 순위도 빈다
        $this->assertSame(0, $this->best->refresh($this->now->modify('+10 days')));
        $this->assertSame([], $this->ranking());
    }

    public function test_keeps_only_the_top_forty(): void
    {
        $items = [];
        for ($i = 1; $i <= 41; $i++) {
            $items[] = [$this->product(), $i, 'confirmed'];
        }
        $this->order('2026-12-01 10:00:00', $items);

        $this->assertSame(40, $this->best->refresh($this->now));
        $this->assertArrayNotHasKey($items[0][0], $this->ranking());   // 가장 적게 팔린 41번째만 빠짐
    }
}
