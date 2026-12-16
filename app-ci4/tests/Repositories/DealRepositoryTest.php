<?php

namespace Tests\Repositories;

use App\Repositories\DealRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 관리자 특가 읽기 (13단계 Task 4). 구현보다 먼저 썼다.
 * 상태 경계는 쇼핑몰(SpecialDeals::active)과 같아야 한다: 시작 시각과 같으면 진행 중, 끝 시각과 같으면 끝남.
 */
final class DealRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const NOW = '2026-12-10 12:00:00';

    private BaseConnection $database;
    private DealRepository $deals;
    private int $gpu;
    private int $ssd;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->deals    = new DealRepository($this->database);

        $at = ['created_at' => self::NOW, 'updated_at' => self::NOW];
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1] + $at);
        $category = (int) $this->database->insertID();
        foreach (['gpu' => 'RTX 4060', 'ssd' => 'SSD 1TB'] as $prop => $name) {
            $this->database->table('products')->insert(['category_id' => $category, 'name' => $name, 'brand' => '테스트', 'price' => 1000, 'stock' => 10, 'status' => 'on_sale'] + $at);
            $this->{$prop} = (int) $this->database->insertID();
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function deal(int $productId, string $startsAt, string $endsAt): int
    {
        $this->database->table('special_deals')->insert([
            'product_id' => $productId, 'deal_price' => 900, 'starts_at' => $startsAt, 'ends_at' => $endsAt, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return (int) $this->database->insertID();
    }

    /** @return list<int> 찾은 특가 번호, 나온 순서대로 */
    private function found(string $state, int $productId = 0): array
    {
        $result = $this->deals->search($state, $productId, self::NOW, 50, 0);
        $this->assertSame(count($result['rows']), $result['total']);

        return array_map('intval', array_column($result['rows'], 'id'));
    }

    public function test_a_deal_is_active_from_its_start_until_just_before_its_end(): void
    {
        $ended    = $this->deal($this->gpu, '2026-12-01 00:00:00', self::NOW);
        $active   = $this->deal($this->gpu, self::NOW, '2026-12-11 00:00:00');
        $upcoming = $this->deal($this->ssd, '2026-12-10 12:00:01', '2026-12-12 00:00:00');

        $this->assertSame([[$upcoming], [$active], [$ended]], [$this->found('upcoming'), $this->found('active'), $this->found('ended')]);
        $this->assertSame([$upcoming, $active, $ended], $this->found(''));   // 늦게 시작하는 것부터
        $this->assertSame([$active, $ended], $this->found('', $this->gpu));
    }

    public function test_the_total_counts_every_page(): void
    {
        $first  = $this->deal($this->gpu, '2026-12-01 00:00:00', '2026-12-02 00:00:00');
        $second = $this->deal($this->gpu, '2026-12-03 00:00:00', '2026-12-04 00:00:00');

        $page = $this->deals->search('', 0, self::NOW, 1, 1);

        $this->assertSame([2, [$first]], [$page['total'], array_map('intval', array_column($page['rows'], 'id'))]);
        $this->assertSame('RTX 4060', $this->deals->search('', 0, self::NOW, 1, 0)['rows'][0]['name']);
        $this->assertNotSame($first, $second);
    }

    /** 팔린 수 = 결제까지 끝난 선점만. 주문서만 열어 잡고 있는 것은 세지 않는다 */
    public function test_only_paid_holds_count_as_sold(): void
    {
        $deal = $this->deal($this->gpu, '2026-12-01 00:00:00', '2026-12-20 00:00:00');
        foreach (['consumed', 'consumed', 'active', 'released'] as $i => $status) {
            $this->database->table('members')->insert(['email' => "m{$i}@test.local", 'password_hash' => 'x', 'name' => 'm', 'created_at' => self::NOW, 'updated_at' => self::NOW]);
            $this->database->table('stock_reservations')->insert([
                'member_id' => (int) $this->database->insertID(), 'product_id' => $this->gpu, 'quantity' => 1, 'deal_id' => $deal, 'status' => $status,
                'expires_at' => '2026-12-10 12:30:00', 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]);
        }

        $this->assertSame(2, (int) $this->deals->search('', 0, self::NOW, 50, 0)['rows'][0]['sold']);
    }

    /** 특가 화면 옆 "이 상품의 다른 특가": 끝난 것과 지금 보는 것은 뺀다 */
    public function test_open_deals_of_a_product_leave_out_ended_ones_and_the_current_one(): void
    {
        $this->deal($this->gpu, '2026-12-01 00:00:00', self::NOW);
        $later   = $this->deal($this->gpu, '2026-12-15 00:00:00', '2026-12-16 00:00:00');
        $current = $this->deal($this->gpu, '2026-12-09 00:00:00', '2026-12-11 00:00:00');
        $this->deal($this->ssd, '2026-12-09 00:00:00', '2026-12-11 00:00:00');

        $this->assertSame([$later], array_map('intval', array_column($this->deals->openOf($this->gpu, self::NOW, $current), 'id')));
        $this->assertSame([$current, $later], array_map('intval', array_column($this->deals->openOf($this->gpu, self::NOW, 0), 'id')));   // 새로 만들 때
        $this->assertSame($this->gpu, (int) $this->deals->find($current)['product_id']);
        $this->assertNull($this->deals->find($current + 99));
    }
}
