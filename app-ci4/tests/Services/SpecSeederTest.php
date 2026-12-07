<?php

namespace Tests\Services;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\SpecSeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 샘플 스펙 시더 (5단계 Task 1): 샘플 상품 전부에 스펙이 들어가고, 두 번 실행해도 줄이 늘지 않으며,
 * 선택지 이름으로 적은 값이 맞는 번호로 바뀌어 저장된다.
 */
final class SpecSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        // 앞 테스트가 트랜잭션 안에서 일부러 실패시킨 쿼리(1062 등)가 있으면 CI4 엄격 모드는 연결의 transStatus를 false로 남긴다.
        // 그러면 CatalogSeeder의 transComplete()가 말없이 롤백하므로(전체 실행에서만 실패) 시작 전에 되돌린다.
        db_connect()->resetTransStatus();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** @return list<int> [항목, 선택지, 상품 선택지 값, 상품 숫자 값] 줄 수 */
    private function counts(): array
    {
        $db = db_connect();

        return array_map(static fn (string $t) => $db->table($t)->countAllResults(),
            ['spec_attributes', 'spec_options', 'product_spec_options', 'product_spec_numbers']);
    }

    public function testEverySampleProductGetsSpecsAndRunningTwiceAddsNothing(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $first = $this->counts();

        $this->seed(SpecSeeder::class);

        $this->assertSame($first, $this->counts());
        $this->assertSame(21, $first[0], '스펙 항목 21개 (카테고리 7개)');

        $db       = db_connect();
        $products = $db->table('products')->countAllResults();
        $withSpec = $db->query('SELECT COUNT(DISTINCT product_id) AS n FROM (SELECT product_id FROM product_spec_options UNION ALL SELECT product_id FROM product_spec_numbers) v')->getRow()->n;
        $this->assertSame($products, (int) $withSpec, '샘플 상품 전부에 스펙이 있어야 함');
    }

    public function testOptionNamesAreStoredAsTheRightOptions(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);

        $db      = db_connect();
        $specs   = Services::productSpecs(false);
        $caseRow = $db->table('products')->where('name', 'MasterBox Q300L')->get()->getRow();
        $cpuRow  = $db->table('products')->where('name', '라이젠7 7800X3D 정품 멀티팩')->get()->getRow();

        // 저장된 선택지 번호를 이름으로 되돌려 비교한다 (번호는 DB마다 다르므로)
        $names = static function (int $categoryId, string $code, int|array $value) use ($specs): array {
            $options = array_column($specs->definitions($categoryId), 'options', 'code')[$code];

            return array_map(static fn (int $id) => $options[$id], (array) $value);
        };

        $case = $specs->of([(int) $caseRow->id])[(int) $caseRow->id];
        $this->assertSame(['Micro-ATX', 'Mini-ITX'], $names((int) $caseRow->category_id, 'case.form_factor', $case['case.form_factor']));
        $this->assertSame(360, $case['case.gpu_max']);

        $cpu = $specs->of([(int) $cpuRow->id])[(int) $cpuRow->id];
        $this->assertSame(['AM5'], $names((int) $cpuRow->category_id, 'cpu.socket', $cpu['cpu.socket']));
    }
}
