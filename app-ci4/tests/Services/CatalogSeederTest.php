<?php

namespace Tests\Services;

use App\Database\Seeds\CatalogSeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 카탈로그 시더 (9단계 Task 1): 주변장치 카테고리를 더해도 새 DB에서 기존 샘플 39개의 번호·순서가 그대로여야 한다.
 * 테스트·CI·시연 DB는 매번 빈 DB에 시드하고, 테스트와 이관 비교 기준이 상품 번호(4번, 11번 등)를 쓰기 때문이다.
 */
final class CatalogSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** @return list<string> 들어간 순서(번호 순)의 상품 이름 */
    private function names(): array
    {
        return array_column(db_connect()->table('products')->select('name')->orderBy('id')->get()->getResultArray(), 'name');
    }

    public function testPeripheralsComeAfterTheOriginalSamplesSoOldNumbersStay(): void
    {
        $this->seed(CatalogSeeder::class);
        $names = $this->names();

        $this->assertCount(49, $names, '샘플 39개 + 주변장치 10개');
        // 번갈아 넣던 기존 순서 그대로: 1번째 CPU 첫 상품, 4번째 그래픽카드 첫 상품, 39번째 저장장치 6번째 상품(6개짜리 카테고리 중 마지막)
        $this->assertSame('라이젠7 7800X3D 정품 멀티팩', $names[0]);
        $this->assertSame('지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB', $names[3]);
        $this->assertSame('바라쿠다 HDD 2TB (ST2000DM008)', $names[38]);

        $peripheral = (int) db_connect()->table('categories')->select('id')->where('slug', 'peripheral')->get()->getRow()->id;
        $tail       = db_connect()->table('products')->select('category_id')->orderBy('id')->limit(10, 39)->get()->getResultArray();
        $this->assertSame(array_fill(0, 10, (string) $peripheral), array_map('strval', array_column($tail, 'category_id')), '40~49번은 모두 주변장치');
    }

    public function testPeripheralIsTheLastMenuCategoryAndRunningTwiceAddsNothing(): void
    {
        $this->seed(CatalogSeeder::class);
        $this->seed(CatalogSeeder::class);

        $slugs = array_column(db_connect()->table('categories')->select('slug')->orderBy('sort_order')->get()->getResultArray(), 'slug');
        $this->assertSame(['cpu', 'mainboard', 'memory', 'gpu', 'storage', 'psu', 'case', 'peripheral'], $slugs);
        $this->assertCount(49, $this->names());
    }
}
