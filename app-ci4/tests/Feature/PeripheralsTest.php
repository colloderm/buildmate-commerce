<?php

namespace Tests\Feature;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\SpecSeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;

/**
 * 주변장치 카테고리 (9단계 Task 1). 키보드·마우스가 한 카테고리이고 "종류" 스펙으로 나뉜다.
 * - 목록: 판매 중 9개(판매 중지 마우스 1개 제외, 품절 키보드는 보임)
 * - 종류·스위치 필터: 키보드에만 있는 값으로 거르면 마우스는 빠진다 (값 없는 상품은 그 필터에서 빠지는 기존 규칙)
 * - 상세: 주요 스펙(필터 항목) / 상세 스펙 두 묶음
 * - PC 견적에는 칸이 없다
 */
final class PeripheralsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 테스트 응답 본문은 한글이 문자 참조로 바뀌어 있어 풀어서 비교한다 (3단계 Task 4에서 알게 된 점) */
    private function body(TestResponse $result): string
    {
        return html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function option(string $code, string $name): int
    {
        return (int) db_connect()->table('spec_options o')->select('o.id')
            ->join('spec_attributes a', 'a.id = o.attribute_id')
            ->where('a.code', $code)->where('o.name', $name)->get()->getRow()->id;
    }

    public function testListShowsOnSaleKeyboardsAndMice(): void
    {
        $body = $this->body($this->get('/products?category=peripheral'));

        $this->assertStringContainsString('상품 9개', $body);
        $this->assertStringContainsString('G PRO X SUPERLIGHT 2 무선', $body);
        $this->assertStringContainsString('K660 청축 게이밍 키보드', $body, '품절 상품은 목록에 보인다');
        $this->assertStringNotContainsString('A660 유선 게이밍 마우스', $body, '판매 중지 상품은 안 보인다');
    }

    public function testKindAndSwitchFiltersDropMice(): void
    {
        $keyboards = $this->body($this->get('/products?category=peripheral&spec[peripheral.kind][]=' . $this->option('peripheral.kind', '키보드')));
        $this->assertStringContainsString('상품 5개', $keyboards);
        $this->assertStringNotContainsString('DeathAdder V3', $keyboards);

        $red = $this->body($this->get('/products?category=peripheral&spec[peripheral.switch][]=' . $this->option('peripheral.switch', '적축')));
        $this->assertStringContainsString('상품 1개', $red);
        $this->assertStringContainsString('K70 RGB PRO 적축', $red);
        $this->assertStringNotContainsString('G102 2세대 LIGHTSYNC', $red, '스위치 값이 없는 마우스는 스위치 필터에서 빠진다');
    }

    public function testDetailSplitsMainAndDetailSpecs(): void
    {
        $id   = (int) db_connect()->table('products')->select('id')->where('name', 'FC900R PD 그레이 갈축')->get()->getRow()->id;
        $body = $this->body($this->get("/products/{$id}"));

        $this->assertMatchesRegularExpression('/<caption>주요 스펙<\/caption>.*스위치.*갈축.*<caption>상세 스펙<\/caption>.*키 수.*104/s', $body);
        $this->assertStringNotContainsString('최대 DPI', $body, '키보드에는 마우스 항목이 없다');
    }

    public function testBuilderHasNoPeripheralSlot(): void
    {
        $body = $this->body($this->get('/builder?pick=peripheral'));

        $this->assertStringNotContainsString('K70 RGB PRO 적축', $body);
        $this->assertStringNotContainsString('DeathAdder V3', $body);
    }
}
