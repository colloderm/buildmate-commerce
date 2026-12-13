<?php

namespace Tests\Services;

use App\Services\PriceHistory;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 상세 화면 가격 그래프의 계산 (8단계 Task 2). 구현보다 먼저 썼다.
 * 정가 이력 + 특가 기록 → 기간 안 구간마다 "그때 실제 판매가"(특가 중이면 특가 가격), 최저·최고·지금.
 * - 기간보다 오래된 정가 줄은 기간 첫 시각의 가격으로 잘라 쓴다
 * - 기간에 걸친 특가는 기간 안쪽만, 아직 시작하지 않은 특가는 넣지 않는다
 * - 가격·특가 여부가 같은 구간이 이어지면 하나로 합친다
 */
final class PriceSeriesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const FROM = '2025-12-13 00:00:00';
    private const TO   = '2026-12-13 00:00:00';

    private BaseConnection $database;
    private PriceHistory $history;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = '2025-01-01 09:00:00';
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => '테스트 RTX', 'brand' => '테스트전자', 'price' => 100000,
            'stock' => 5, 'status' => 'on_sale', 'description' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
        $this->history   = Services::priceHistory(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function price(int $price, string $startsAt): void
    {
        $this->database->table('product_price_history')->insert(['product_id' => $this->productId, 'price' => $price, 'starts_at' => $startsAt]);
    }

    private function deal(int $price, string $startsAt, string $endsAt): void
    {
        $this->database->table('special_deals')->insert([
            'product_id' => $this->productId, 'deal_price' => $price, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
            'created_at' => $startsAt, 'updated_at' => $startsAt,
        ]);
    }

    /** @return list<array{0: string, 1: string, 2: int, 3: bool}> [시작, 끝, 가격, 특가] */
    private function segments(): array
    {
        return array_map(static fn (array $s): array => [$s['from'], $s['to'], $s['price'], $s['deal']],
            $this->history->series($this->productId, self::FROM, self::TO)['segments']);
    }

    public function test_product_without_history_is_one_flat_segment_over_the_period(): void
    {
        $series = $this->history->series($this->productId, self::FROM, self::TO);

        $this->assertSame([[self::FROM, self::TO, 100000, false]], $this->segments());
        $this->assertSame(100000, $series['current']);
        $this->assertSame(['price' => 100000, 'at' => self::FROM, 'deal' => false], $series['low']);
        $this->assertSame(['price' => 100000, 'at' => self::FROM, 'deal' => false], $series['high']);
    }

    public function test_a_row_older_than_the_period_is_cut_at_the_period_start(): void
    {
        $this->price(120000, '2025-01-01 09:00:00');
        $this->price(100000, '2026-03-01 10:00:00');

        $this->assertSame([
            [self::FROM, '2026-03-01 10:00:00', 120000, false],
            ['2026-03-01 10:00:00', self::TO, 100000, false],
        ], $this->segments());
    }

    public function test_product_newer_than_the_period_starts_at_its_first_price(): void
    {
        $this->database->table('products')->where('id', $this->productId)->update(['created_at' => '2026-06-01 12:00:00']);

        $this->assertSame([['2026-06-01 12:00:00', self::TO, 100000, false]], $this->segments());
    }

    public function test_deal_in_the_middle_shows_its_price_and_becomes_the_low(): void
    {
        $this->price(100000, '2025-01-01 09:00:00');
        $this->deal(80000, '2026-05-01 10:00:00', '2026-05-08 10:00:00');

        $series = $this->history->series($this->productId, self::FROM, self::TO);

        $this->assertSame([
            [self::FROM, '2026-05-01 10:00:00', 100000, false],
            ['2026-05-01 10:00:00', '2026-05-08 10:00:00', 80000, true],
            ['2026-05-08 10:00:00', self::TO, 100000, false],
        ], $this->segments());
        $this->assertSame(['price' => 80000, 'at' => '2026-05-01 10:00:00', 'deal' => true], $series['low']);
        $this->assertSame(100000, $series['current']);
    }

    public function test_deals_crossing_the_period_edges_are_cut_and_a_running_deal_is_the_current_price(): void
    {
        $this->price(100000, '2025-01-01 09:00:00');
        $this->deal(90000, '2025-12-01 10:00:00', '2025-12-20 10:00:00');   // 기간 시작 전에 시작
        $this->deal(85000, '2026-12-10 10:00:00', '2026-12-31 23:59:59');   // 지금 진행 중

        $series = $this->history->series($this->productId, self::FROM, self::TO);

        $this->assertSame([
            [self::FROM, '2025-12-20 10:00:00', 90000, true],
            ['2025-12-20 10:00:00', '2026-12-10 10:00:00', 100000, false],
            ['2026-12-10 10:00:00', self::TO, 85000, true],
        ], $this->segments());
        $this->assertSame(85000, $series['current']);
    }

    public function test_upcoming_deal_is_left_out(): void
    {
        $this->deal(70000, '2026-12-20 10:00:00', '2026-12-27 10:00:00');

        $this->assertSame([[self::FROM, self::TO, 100000, false]], $this->segments());
    }

    public function test_neighbouring_segments_with_the_same_price_merge(): void
    {
        $this->price(100000, '2025-01-01 09:00:00');
        $this->price(100000, '2026-04-01 10:00:00');
        $this->price(95000, '2026-08-01 10:00:00');

        $series = $this->history->series($this->productId, self::FROM, self::TO);

        $this->assertSame([
            [self::FROM, '2026-08-01 10:00:00', 100000, false],
            ['2026-08-01 10:00:00', self::TO, 95000, false],
        ], $this->segments());
        $this->assertSame(['price' => 100000, 'at' => self::FROM, 'deal' => false], $series['high'], '같은 값이면 처음 시각');
    }

    public function test_unknown_product_has_no_series(): void
    {
        $this->assertNull($this->history->series(999999, self::FROM, self::TO));
    }
}
