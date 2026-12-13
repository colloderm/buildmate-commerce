<?php

namespace Tests\Services;

use App\Database\Seeds\PriceHistorySeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 시뮬레이션 가격 이력 시더 (8단계 Task 2). 구현보다 먼저 썼다.
 * - 이력이 없는 판매 중 상품마다 지난 1년 안 정가 변경 0~4번, 1,000원 단위, 마지막 가격 = 지금 정가
 * - 이미 이력이 있는 상품(관리자가 바꾼 것)과 숨긴 상품은 건드리지 않는다 → 두 번 실행해도 같다
 */
final class PriceHistorySeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $category;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->category = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function product(string $name, int $price, string $status = 'on_sale'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->category, 'name' => $name, 'brand' => '테스트전자', 'price' => $price, 'stock' => 1,
            'status' => $status, 'description' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** @return list<array{price: string, starts_at: string}> */
    private function historyOf(int $id): array
    {
        return $this->database->table('product_price_history')->select('price, starts_at')->where('product_id', $id)
            ->orderBy('starts_at')->orderBy('id')->get()->getResultArray();
    }

    public function test_every_product_on_sale_gets_a_year_of_history_ending_at_its_current_price(): void
    {
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = $this->product("테스트 {$i}", 100000 + $i * 37000);
        }

        $this->seed(PriceHistorySeeder::class);

        $yearAgo = date('Y-m-d H:i:s', strtotime('-1 year -1 day'));
        $counts  = [];
        foreach ($ids as $id) {
            $rows     = $this->historyOf($id);
            $counts[] = count($rows);
            $this->assertGreaterThanOrEqual(1, count($rows));
            $this->assertLessThanOrEqual(5, count($rows), '첫 가격 + 변경 0~4번');
            $this->assertSame((string) $this->database->table('products')->select('price')->where('id', $id)->get()->getRow()->price,
                (string) end($rows)['price'], '마지막 가격 = 지금 정가');
            $this->assertGreaterThanOrEqual($yearAgo, $rows[0]['starts_at'], '1년 안');
            $this->assertLessThanOrEqual(date('Y-m-d H:i:s'), end($rows)['starts_at'], '미래 줄 없음');
            foreach ($rows as $row) {
                $this->assertSame(0, (int) $row['price'] % 1000, '1,000원 단위');
                $this->assertGreaterThan(0, (int) $row['price']);
            }
        }
        $this->assertGreaterThan(1, count(array_unique($counts)), '상품마다 변경 횟수가 다름 (12개가 모두 같으면 시드가 상품을 안 탐)');
    }

    public function test_running_twice_changes_nothing(): void
    {
        $id = $this->product('테스트 RTX', 499000);

        $this->seed(PriceHistorySeeder::class);
        $first = $this->historyOf($id);
        $this->seed(PriceHistorySeeder::class);

        $this->assertSame($first, $this->historyOf($id));
    }

    public function test_products_with_history_and_hidden_products_are_left_alone(): void
    {
        $edited = $this->product('관리자가 바꾼 상품', 300000);
        $this->database->table('product_price_history')->insert(['product_id' => $edited, 'price' => 300000, 'starts_at' => '2026-12-01 10:00:00']);
        $hidden = $this->product('숨긴 상품', 200000, 'hidden');

        $this->seed(PriceHistorySeeder::class);

        $this->assertSame([['price' => '300000', 'starts_at' => '2026-12-01 10:00:00']], $this->historyOf($edited));
        $this->assertSame([], $this->historyOf($hidden));
    }
}
