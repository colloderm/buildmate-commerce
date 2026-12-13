<?php

namespace Tests\Services;

use App\Services\PriceHistory;
use App\Services\ProductImport;
use App\Services\ProductRejected;
use App\Services\Spreadsheet\XlsxWriter;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use LogicException;
use Tests\Support\ResetTables;

/**
 * 상품 정가 변동 이력 (8단계 Task 1). 구현보다 먼저 썼다.
 * - 정가가 바뀌는 세 길(관리자 등록·수정, 엑셀 등록)에서 "이 시각부터 이 정가" 한 줄을 같은 트랜잭션으로 남긴다
 * - 정가가 그대로인 수정, 거부된 수정은 이력을 늘리지 않는다
 * - 이력이 없는 상품(시더·생성기가 직접 넣은 것)은 "등록 시각부터 지금 정가"로 읽고,
 *   정가가 처음 바뀔 때 그 옛 가격 줄을 먼저 남긴다 (마이그레이션 뒤에 들어온 상품도 같은 규칙)
 */
final class PriceHistoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private PriceHistory $history;
    private int $adminId;
    private int $gpu;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->gpu     = (int) $this->database->insertID();
        $this->adminId = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->history = Services::priceHistory(false);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 관리자 화면 폼 모양 (모두 글자) */
    private function input(array $override = []): array
    {
        return $override + [
            'category_id' => (string) $this->gpu, 'name' => '테스트 RTX 5070', 'brand' => '테스트전자',
            'price' => '799000', 'status' => 'on_sale', 'description' => '',
        ];
    }

    /** @return list<int> 이력의 정가만, 시각 순 */
    private function prices(int $productId): array
    {
        return array_column($this->history->rows($productId), 'price');
    }

    /** 시더·생성기처럼 이력 없이 상품을 직접 넣는다 */
    private function insertWithoutHistory(int $price, string $createdAt): int
    {
        $this->database->table('products')->insert([
            'category_id' => $this->gpu, 'name' => '시더 상품', 'brand' => '시더전자', 'price' => $price, 'stock' => 3,
            'status' => 'on_sale', 'description' => null, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return (int) $this->database->insertID();
    }

    public function test_create_records_the_first_price_at_creation_time(): void
    {
        $id = Services::productCatalog(false)->create($this->adminId, $this->input());

        $rows    = $this->history->rows($id);
        $created = $this->database->table('products')->select('created_at')->where('id', $id)->get()->getRow()->created_at;
        $this->assertSame([['price' => 799000, 'starts_at' => $created]], $rows);
        $this->assertSame(1, $this->database->table('product_price_history')->where('product_id', $id)->countAllResults(), '실제 줄로 저장됨');
    }

    public function test_price_change_adds_a_row_with_the_new_price(): void
    {
        $catalog = Services::productCatalog(false);
        $id      = $catalog->create($this->adminId, $this->input());

        $catalog->update($this->adminId, $id, $this->input(['price' => '749000']));
        $catalog->update($this->adminId, $id, $this->input(['price' => '769000']));

        $this->assertSame([799000, 749000, 769000], $this->prices($id));
    }

    public function test_update_without_a_price_change_adds_nothing(): void
    {
        $catalog = Services::productCatalog(false);
        $id      = $catalog->create($this->adminId, $this->input());

        $catalog->update($this->adminId, $id, $this->input(['name' => '테스트 RTX 5070 화이트', 'status' => 'hidden']));
        $catalog->update($this->adminId, $id, $this->input(['name' => '테스트 RTX 5070 화이트', 'status' => 'hidden']));

        $this->assertSame([799000], $this->prices($id));
    }

    public function test_rejected_price_change_leaves_the_history_alone(): void
    {
        $catalog = Services::productCatalog(false);
        $id      = $catalog->create($this->adminId, $this->input());
        $now     = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $id, 'deal_price' => 700000, 'starts_at' => $now,
            'ends_at'    => date('Y-m-d H:i:s', strtotime('+1 day')), 'created_at' => $now, 'updated_at' => $now,
        ]);

        try {
            $catalog->update($this->adminId, $id, $this->input(['price' => '690000']));
            $this->fail('특가보다 낮은 정가는 거부되어야 함');
        } catch (ProductRejected $e) {
            $this->assertArrayHasKey('price', $e->errors);
        }

        $this->assertSame([799000], $this->prices($id));
    }

    public function test_excel_import_records_one_row_per_product(): void
    {
        $path   = $this->paths[] = tempnam(sys_get_temp_dir(), 'price-history-');
        $writer = new XlsxWriter($path);
        $writer->addRow(ProductImport::COLUMNS);
        foreach ([['A', 100000], ['B', 200000], ['C', 300000]] as [$name, $price]) {
            $writer->addRow(['gpu', "테스트 {$name}", '테스트전자', $price, 1, '판매중', '']);
        }
        $writer->close();

        $ids = Services::productImport(false)->import($this->adminId, $path, '신상품.xlsx');

        $this->assertSame([[100000], [200000], [300000]], array_map(fn (int $id): array => $this->prices($id), $ids));
    }

    public function test_product_without_history_reads_as_its_current_price_since_creation(): void
    {
        $id = $this->insertWithoutHistory(500000, '2026-01-05 10:00:00');

        $this->assertSame([['price' => 500000, 'starts_at' => '2026-01-05 10:00:00']], $this->history->rows($id));
        $this->assertSame(0, $this->database->table('product_price_history')->where('product_id', $id)->countAllResults(), '읽기만 해서는 쓰지 않음');
    }

    public function test_first_change_of_a_product_without_history_keeps_the_old_price_first(): void
    {
        $id = $this->insertWithoutHistory(500000, '2026-01-05 10:00:00');

        Services::productCatalog(false)->update($this->adminId, $id, [
            'category_id' => (string) $this->gpu, 'name' => '시더 상품', 'brand' => '시더전자',
            'price' => '450000', 'status' => 'on_sale', 'description' => '',
        ]);

        $rows = $this->history->rows($id);
        $this->assertSame([500000, 450000], array_column($rows, 'price'));
        $this->assertSame('2026-01-05 10:00:00', $rows[0]['starts_at'], '옛 가격은 등록 시각부터');
        $this->assertGreaterThan('2026-01-05 10:00:00', $rows[1]['starts_at']);
    }

    public function test_unknown_product_has_no_history(): void
    {
        $this->assertSame([], $this->history->rows(999999));
    }

    public function test_recording_outside_a_transaction_is_refused(): void
    {
        $id = $this->insertWithoutHistory(500000, '2026-01-05 10:00:00');

        $this->expectException(LogicException::class);
        $this->history->record($id, 450000, date('Y-m-d H:i:s'));
    }

    public function test_deleting_a_product_removes_its_history(): void
    {
        $id = Services::productCatalog(false)->create($this->adminId, $this->input());

        $this->database->table('products')->where('id', $id)->delete();

        $this->assertSame(0, $this->database->table('product_price_history')->where('product_id', $id)->countAllResults(),
            '검증 스크립트가 임시 상품을 지울 때 이력도 함께 지워짐');
    }
}
