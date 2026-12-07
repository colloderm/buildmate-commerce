<?php

namespace Tests\Services;

use App\Services\ProductCatalog;
use App\Services\ProductRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 스펙 입력 (5단계 Task 2). 구현보다 먼저 썼다.
 * - updateSpecs: 스펙 저장 + 작업 로그 product.specs 한 트랜잭션. 바뀐 항목만, 선택지는 이름·숫자는 단위를 붙인 글자로, 항목 순서대로
 * - 바뀐 것이 없으면 false·로그 없음, 틀린 값이면 ProductRejected·아무것도 안 바뀜
 * - update()로 카테고리를 바꾸면 이전 카테고리 스펙을 같은 트랜잭션에서 지우고 product.specs 로그를 남긴다
 */
final class ProductCatalogSpecsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductCatalog $catalog;
    private int $adminId;
    private int $productId;
    /** @var array<string, int> slug => 카테고리 번호 */
    private array $categories = [];
    /** @var array<string, int> 선택지 이름 => 번호 */
    private array $option = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        foreach (['gpu' => '그래픽카드', 'memory' => '메모리'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->categories[$slug] = (int) $this->database->insertID();
        }
        $this->attribute('gpu', 'gpu.chipset', '칩셋', 'option', 1, ['RTX 4060', 'RTX 4070']);
        $this->attribute('gpu', 'gpu.ports', '출력 단자', 'option', 2, ['HDMI', 'DP'], multiple: true);
        $this->attribute('gpu', 'gpu.length', '길이', 'number', 3, unit: 'mm');
        $this->attribute('memory', 'memory.type', '규격', 'option', 1, ['DDR4', 'DDR5']);

        $this->database->table('products')->insert([
            'category_id' => $this->categories['gpu'], 'name' => '테스트 RTX 4070', 'brand' => '테스트전자', 'price' => 100000,
            'stock' => 5, 'status' => 'on_sale', 'description' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();

        $this->adminId = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->catalog = Services::productCatalog(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** @param list<string> $options */
    private function attribute(string $category, string $code, string $name, string $type, int $order, array $options = [], bool $multiple = false, ?string $unit = null): void
    {
        $this->database->table('spec_attributes')->insert([
            'category_id' => $this->categories[$category], 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
            'is_multiple' => (int) $multiple, 'is_filterable' => 1, 'sort_order' => $order,
        ]);
        $attributeId = (int) $this->database->insertID();
        foreach ($options as $i => $option) {
            $this->database->table('spec_options')->insert(['attribute_id' => $attributeId, 'name' => $option, 'sort_order' => $i + 1]);
            $this->option[$option] = (int) $this->database->insertID();
        }
    }

    /** @return list<array{before: mixed, after: mixed}> product.specs 로그 (오래된 것부터) */
    private function specLogs(): array
    {
        $rows = $this->database->table('admin_action_logs')->where('action', 'product.specs')->orderBy('id')->get()->getResultArray();

        return array_map(static fn (array $row) => [
            'before' => json_decode((string) $row['before_data'], true),
            'after'  => json_decode((string) $row['after_data'], true),
        ], $rows);
    }

    private function values(): array
    {
        return Services::productSpecs(false)->of([$this->productId])[$this->productId] ?? [];
    }

    public function testSavingSpecsLogsChangedAttributesByNameInOrder(): void
    {
        $saved = $this->catalog->updateSpecs($this->adminId, $this->productId, [
            'gpu.length'  => '305',
            'gpu.chipset' => (string) $this->option['RTX 4070'],
            'gpu.ports'   => [(string) $this->option['DP'], (string) $this->option['HDMI']],
        ]);

        $this->assertTrue($saved);
        $this->assertSame([[
            // 항목 순서(sort_order)대로, 처음 넣은 값의 전 값은 null(화면에서 "(없음)")
            'before' => ['specs' => [['칩셋', null], ['출력 단자', null], ['길이', null]]],
            'after'  => ['specs' => [['칩셋', 'RTX 4070'], ['출력 단자', 'HDMI, DP'], ['길이', '305mm']]],
        ]], $this->specLogs());
        $log = $this->database->table('admin_action_logs')->where('action', 'product.specs')->get()->getRow();
        $this->assertSame([$this->adminId, 'product', $this->productId], [(int) $log->admin_id, $log->target_type, (int) $log->target_id]);
    }

    public function testOnlyChangedAttributesAreLoggedAndNoChangeMeansNoLog(): void
    {
        $this->catalog->updateSpecs($this->adminId, $this->productId, ['gpu.chipset' => (string) $this->option['RTX 4070'], 'gpu.length' => '305']);

        $this->assertFalse($this->catalog->updateSpecs($this->adminId, $this->productId, ['gpu.chipset' => (string) $this->option['RTX 4070'], 'gpu.length' => '305']));
        $this->assertTrue($this->catalog->updateSpecs($this->adminId, $this->productId, ['gpu.chipset' => (string) $this->option['RTX 4070'], 'gpu.length' => '']));

        $logs = $this->specLogs();
        $this->assertCount(2, $logs);
        $this->assertSame(['before' => ['specs' => [['길이', '305mm']]], 'after' => ['specs' => [['길이', null]]]], $logs[1]);
    }

    public function testRejectedSpecsChangeNothingAndLogNothing(): void
    {
        try {
            $this->catalog->updateSpecs($this->adminId, $this->productId, ['gpu.chipset' => (string) $this->option['RTX 4070'], 'gpu.length' => '305mm']);
            $this->fail('틀린 숫자면 거부되어야 함');
        } catch (ProductRejected $e) {
            $this->assertSame(['gpu.length'], array_keys($e->errors));
        }

        $this->assertSame([], $this->values());
        $this->assertSame([], $this->specLogs());
    }

    public function testChangingCategoryRemovesOldSpecsAndLogsIt(): void
    {
        $this->catalog->updateSpecs($this->adminId, $this->productId, ['gpu.chipset' => (string) $this->option['RTX 4070'], 'gpu.length' => '305']);

        $this->catalog->update($this->adminId, $this->productId, [
            'category_id' => (string) $this->categories['memory'], 'name' => '테스트 RTX 4070', 'brand' => '테스트전자',
            'price' => '100000', 'status' => 'on_sale', 'description' => '',
        ]);

        $this->assertSame([], $this->values());
        $logs = $this->specLogs();
        $this->assertCount(2, $logs);
        $this->assertSame(['before' => ['specs' => [['칩셋', 'RTX 4070'], ['길이', '305mm']]], 'after' => ['specs' => [['칩셋', null], ['길이', null]]]], $logs[1]);
    }

    public function testUpdateWithoutCategoryChangeKeepsSpecs(): void
    {
        $this->catalog->updateSpecs($this->adminId, $this->productId, ['gpu.length' => '305']);

        $this->catalog->update($this->adminId, $this->productId, [
            'category_id' => (string) $this->categories['gpu'], 'name' => '테스트 RTX 4070', 'brand' => '테스트전자',
            'price' => '120000', 'status' => 'on_sale', 'description' => '',
        ]);

        $this->assertSame(['gpu.length' => 305], $this->values());
        $this->assertCount(1, $this->specLogs());
    }
}
