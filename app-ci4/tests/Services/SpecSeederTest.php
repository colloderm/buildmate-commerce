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
        $this->assertSame(58, $first[0], '스펙 항목 58개 (8단계까지 47개 + 9단계 주변장치 11개)');
        $filterable = db_connect()->table('spec_attributes')->where('is_filterable', 1)->countAllResults();
        $this->assertSame(24, $filterable, '필터 항목 24개 (18개 + 주변장치 6개): 상세 스펙은 보여 주기만');

        $db       = db_connect();
        $products = $db->table('products')->countAllResults();
        $withSpec = $db->query('SELECT COUNT(DISTINCT product_id) AS n FROM (SELECT product_id FROM product_spec_options UNION ALL SELECT product_id FROM product_spec_numbers) v')->getRow()->n;
        $this->assertSame($products, (int) $withSpec, '샘플 상품 전부에 스펙이 있어야 함');

        // 8단계 Task 4: 샘플 상품은 자기 카테고리의 모든 항목(주요 + 상세)에 값이 있다 = 빠뜨린 값이 없다
        // 주변장치는 키보드·마우스가 한 카테고리라 종류별 항목이 비는 게 맞다 → 아래 테스트에서 따로 본다
        $values = '(SELECT product_id, attribute_id FROM product_spec_options UNION SELECT product_id, attribute_id FROM product_spec_numbers)';
        $filled = $db->query("SELECT COUNT(*) AS n FROM {$values} v JOIN products p ON p.id = v.product_id JOIN categories c ON c.id = p.category_id WHERE c.slug <> 'peripheral'")->getRow()->n;
        $wanted = $db->query("SELECT COUNT(*) AS n FROM products p JOIN spec_attributes a ON a.category_id = p.category_id JOIN categories c ON c.id = p.category_id WHERE c.slug <> 'peripheral'")->getRow()->n;
        $this->assertSame((int) $wanted, (int) $filled, '샘플 상품마다 카테고리 항목 전부에 값');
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

        // 상세 스펙(8단계 Task 4) 샘플 값
        $this->assertSame(96, $cpu['cpu.l3']);
        $this->assertSame(['있음'], $names((int) $cpuRow->category_id, 'cpu.igpu', $cpu['cpu.igpu']));
        $this->assertSame(['메시'], $names((int) $caseRow->category_id, 'case.side_panel', $case['case.side_panel']));
    }

    public function testPeripheralsHaveOnlyTheirKindsSpecs(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);

        $db    = db_connect();
        $specs = Services::productSpecs(false);
        $rows  = $db->table('products p')->select('p.id, p.name')->join('categories c', 'c.id = p.category_id')->where('c.slug', 'peripheral')->get()->getResultArray();
        $this->assertCount(10, $rows);

        $kindOptions = array_column($specs->definitions((int) $db->table('categories')->select('id')->where('slug', 'peripheral')->get()->getRow()->id), 'options', 'code')['peripheral.kind'];
        foreach ($specs->of(array_map('intval', array_column($rows, 'id'))) as $values) {
            $kind = $kindOptions[$values['peripheral.kind']];
            // 키보드: 스위치·배열·키 수가 있고 DPI·무게·버튼이 없다. 마우스는 반대
            $mine   = $kind === '키보드' ? ['peripheral.switch', 'peripheral.layout', 'peripheral.keys'] : ['peripheral.dpi', 'peripheral.weight', 'peripheral.buttons', 'peripheral.sensor'];
            $others = $kind === '키보드' ? ['peripheral.dpi', 'peripheral.weight', 'peripheral.buttons', 'peripheral.sensor'] : ['peripheral.switch', 'peripheral.layout', 'peripheral.keys'];
            foreach ($mine as $code) {
                $this->assertArrayHasKey($code, $values, "{$kind}에 {$code} 값이 있어야 함");
            }
            foreach ($others as $code) {
                $this->assertArrayNotHasKey($code, $values, "{$kind}에 {$code} 값이 없어야 함");
            }
            $this->assertArrayHasKey('peripheral.connection', $values);
        }
    }
}
