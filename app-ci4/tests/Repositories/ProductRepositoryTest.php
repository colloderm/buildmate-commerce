<?php

namespace Tests\Repositories;

use App\Repositories\ProductRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 상품·카테고리 읽기 (13단계 Task 2). 구현보다 먼저 썼다.
 * 관리자 검색 조건 하나하나는 AdminProductsTest가 화면으로 본다. 여기서는 숨긴 상품이 새지 않는지와 카테고리 순서를 지킨다.
 */
final class ProductRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductRepository $products;
    private int $gpu;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->products = new ProductRepository($this->database);
        $this->gpu      = $this->category('gpu', '그래픽카드', 2);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function category(string $slug, string $name, int $order): int
    {
        $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => $order, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        return (int) $this->database->insertID();
    }

    private function product(string $name, int $stock = 10, string $status = 'on_sale'): int
    {
        $this->database->table('products')->insert([
            'category_id' => $this->gpu, 'name' => $name, 'brand' => '테스트', 'price' => 1000, 'stock' => $stock, 'status' => $status,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);

        return (int) $this->database->insertID();
    }

    /** 쇼핑몰은 숨긴 상품을 못 찾고, 관리자는 찾는다 */
    public function test_hidden_product_is_found_only_for_the_admin(): void
    {
        $shown  = $this->product('RTX 4060');
        $hidden = $this->product('RTX 5070', status: 'hidden');

        $this->assertSame(['RTX 4060', 'gpu', '그래픽카드'], array_values(array_intersect_key($this->products->findOnSale($shown), array_flip(['name', 'category_slug', 'category_name']))));
        $this->assertTrue($this->products->isOnSale($shown));
        $this->assertNull($this->products->findOnSale($hidden));
        $this->assertFalse($this->products->isOnSale($hidden));
        $this->assertSame('RTX 5070', $this->products->find($hidden)['name']);
        $this->assertNull($this->products->find($hidden + 1));
        $this->assertFalse($this->products->isOnSale($hidden + 1));
    }

    /** 전체 수는 조건에 맞는 모든 상품, 줄은 한 쪽만. 새 상품부터 */
    public function test_search_counts_everything_and_returns_one_page(): void
    {
        $ids    = [$this->product('A'), $this->product('B'), $this->product('C', stock: 0)];
        $hidden = $this->product('D', stock: 0, status: 'hidden');
        $all    = ['category' => '', 'status' => '', 'q' => '', 'stock' => ''];

        $first  = $this->products->search($all, 3, 0);
        $second = $this->products->search($all, 3, 3);

        $this->assertSame([4, 4], [$first['total'], $second['total']]);
        $this->assertSame([$hidden, $ids[2], $ids[1]], array_map('intval', array_column($first['rows'], 'id')));
        $this->assertSame([$ids[0]], array_map('intval', array_column($second['rows'], 'id')));
        // 재고 적음: 판매 중인 것만
        $this->assertSame([$ids[2]], array_map('intval', array_column($this->products->search(['stock' => 'low'] + $all, 3, 0)['rows'], 'id')));
    }

    /** 카테고리는 메뉴 순서(sort_order), 같으면 먼저 만든 것부터: 화면 네 곳이 같은 순서로 보인다 */
    public function test_categories_are_in_menu_order(): void
    {
        $this->category('cpu', 'CPU', 1);
        $this->category('ssd', '저장장치', 2);

        $this->assertSame(['cpu', 'gpu', 'ssd'], array_column($this->products->categories(), 'slug'));
        $this->assertSame(['id', 'slug', 'name'], array_keys($this->products->categories()[0]));
    }

    /** 첫 화면 "재고 적음": 기준값까지 포함하고 숨긴 상품은 뺀다. 같은 조건의 목록과 수가 같아야 한다 */
    public function test_low_stock_count_matches_the_low_stock_list(): void
    {
        $this->product('A', stock: ProductRepository::LOW_STOCK);
        $this->product('B', stock: ProductRepository::LOW_STOCK + 1);
        $this->product('C', stock: 0);
        $this->product('D', stock: 0, status: 'hidden');

        $this->assertSame(2, $this->products->lowStockCount());
        $this->assertSame(2, $this->products->search(['category' => '', 'status' => '', 'q' => '', 'stock' => 'low'], 50, 0)['total']);
    }
}
