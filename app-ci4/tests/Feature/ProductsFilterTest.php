<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;

/**
 * 상품 목록의 스펙 필터 화면 (5단계 Task 6). 구현보다 먼저 썼다. 필터·패싯 규칙은 Tests\Services\ProductSearchFilterTest.
 * 여기서는 웹 경계를 본다:
 * - 카테고리를 고르면 필터 칸(GET 폼): 선택지는 체크 상자 + 개수, 숫자는 구간 라디오 하나 + "제한 없음", 개수 0은 비활성
 * - 고른 조건은 칩(하나씩 빼는 링크)과 "필터 초기화"(카테고리·검색어·정렬은 유지)
 * - 정렬·페이지 링크가 필터를 유지하고, 주소는 spec[코드][]=번호 모양
 * - 카테고리가 없으면 필터 칸도 없고 spec 값은 무시. 이상한 spec 값은 에러 없이 무시
 * - 선택지 이름은 이스케이프
 */
final class ProductsFilterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    /** @var array<string, int> 항목 코드 => 번호 */
    private array $attributes = [];
    /** @var array<string, int> 선택지 이름 => 번호 */
    private array $options = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $categories = [];
        foreach (['gpu' => '그래픽카드', 'cpu' => 'CPU'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => count($categories) + 1, 'created_at' => $now, 'updated_at' => $now]);
            $categories[$slug] = (int) $this->database->insertID();
        }

        foreach ([
            ['gpu.chipset', '칩셋', 'option', null, null, ['RTX 4060', 'RX <b>7600</b>', 'RTX 4090']],
            ['gpu.length', '길이', 'number', 'mm', ['op' => 'max', 'values' => [250, 300]], []],
        ] as $order => [$code, $name, $type, $unit, $ranges, $options]) {
            $this->database->table('spec_attributes')->insert([
                'category_id' => $categories['gpu'], 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
                'is_multiple' => 0, 'is_filterable' => 1, 'filter_ranges' => $ranges === null ? null : json_encode($ranges), 'sort_order' => $order + 1,
            ]);
            $this->attributes[$code] = (int) $this->database->insertID();
            foreach ($options as $i => $option) {
                $this->database->table('spec_options')->insert(['attribute_id' => $this->attributes[$code], 'name' => $option, 'sort_order' => $i + 1]);
                $this->options[$option] = (int) $this->database->insertID();
            }
        }

        // [이름, 칩셋, 길이, 상태]. RTX 4090은 숨김 상품만 있어 개수 0
        foreach ([
            ['카드 A', 'RTX 4060', 227, 'on_sale'],
            ['카드 B', 'RTX 4060', 281, 'on_sale'],
            ['카드 C', 'RX <b>7600</b>', 200, 'on_sale'],
            ['숨긴 카드', 'RTX 4090', 240, 'hidden'],
        ] as $i => [$name, $chipset, $length, $status]) {
            $at = date('Y-m-d H:i:s', strtotime('2026-12-01') + $i * 60);
            $this->database->table('products')->insert([
                'category_id' => $categories['gpu'], 'brand' => '테스트', 'name' => $name, 'price' => 300000 + $i,
                'stock' => 5, 'status' => $status, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $id = (int) $this->database->insertID();
            $this->database->table('product_spec_options')->insert(['product_id' => $id, 'attribute_id' => $this->attributes['gpu.chipset'], 'option_id' => $this->options[$chipset]]);
            $this->database->table('product_spec_numbers')->insert(['product_id' => $id, 'attribute_id' => $this->attributes['gpu.length'], 'value' => $length]);
        }
        $this->database->table('products')->insert([
            'category_id' => $categories['cpu'], 'brand' => '테스트', 'name' => 'CPU 하나', 'price' => 200000,
            'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function body(TestResponse $result): string
    {
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조로 바뀌어 있어 풀어서 비교한다 (&amp;도 &로 풀린다)
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 이스케이프 확인용: 숫자 문자 참조(한글)만 풀고 &lt; 같은 이름 참조는 그대로 둔다 */
    private function escaped(TestResponse $result): string
    {
        return preg_replace_callback('/&#(\d+);/', static fn (array $m) => mb_chr((int) $m[1], 'UTF-8'), (string) $result->getBody());
    }

    /** spec[칩셋][]=번호 주소 조각 (화면 링크와 같은 모양: [] 는 %5B%5D) */
    private function chip(string $option): string
    {
        return 'spec%5Bgpu.chipset%5D%5B%5D=' . $this->options[$option];
    }

    public function test_category_page_shows_filters_with_counts_and_disables_empty_options(): void
    {
        $result = $this->get('/products?category=gpu');
        $result->assertStatus(200);
        $html = $this->body($result);

        $this->assertStringContainsString('<form class="filter-form" method="get" action="/products">', $html);
        $this->assertStringContainsString('<input type="hidden" name="category" value="gpu">', $html);
        $this->assertStringContainsString('<legend>칩셋</legend>', $html);
        $this->assertMatchesRegularExpression('#name="spec\[gpu\.chipset\]\[\]" value="' . $this->options['RTX 4060'] . '">\s*<span class="facet-name">RTX 4060</span>\s*<span class="facet-count">2</span>#', $html);
        // 숨김 상품만 있는 RTX 4090: 개수 0 → 누를 수 없음
        $this->assertMatchesRegularExpression('#name="spec\[gpu\.chipset\]\[\]" value="' . $this->options['RTX 4090'] . '" disabled>\s*<span class="facet-name">RTX 4090</span>\s*<span class="facet-count">0</span>#', $html);
        // 숫자 항목: 제한 없음(골라져 있음) + 구간별 개수
        $this->assertMatchesRegularExpression('#name="spec\[gpu\.length\]" value="" checked>\s*<span class="facet-name">제한 없음</span>#', $html);
        $this->assertMatchesRegularExpression('#name="spec\[gpu\.length\]" value="250">\s*<span class="facet-name">250mm 이하</span>\s*<span class="facet-count">2</span>#', $html);
        $this->assertMatchesRegularExpression('#name="spec\[gpu\.length\]" value="300">\s*<span class="facet-name">300mm 이하</span>\s*<span class="facet-count">3</span>#', $html);
        // 고른 조건이 없으면 칩·초기화 없음
        $this->assertStringNotContainsString('filter-chip', $html);
        $this->assertStringNotContainsString('필터 초기화', $html);
    }

    public function test_picked_filters_narrow_the_list_and_show_chips_and_reset(): void
    {
        $result = $this->get('/products?category=gpu&q=카드&sort=price_asc&spec[gpu.chipset][]=' . $this->options['RTX 4060'] . '&spec[gpu.length]=250');
        $result->assertStatus(200);
        $html = $this->body($result);

        // RTX 4060 이면서 250mm 이하 = 카드 A 하나
        $this->assertStringContainsString('<span class="total">상품 1개</span>', $html);
        $this->assertStringContainsString('카드 A', $html);
        $this->assertStringNotContainsString('카드 B', $html);
        // 고른 값은 체크·선택된 상태로 다시 그린다. 칩셋 개수는 길이 조건만 반영(RTX 4060 1개, RX 7600 1개)
        $this->assertMatchesRegularExpression('#value="' . $this->options['RTX 4060'] . '" checked>\s*<span class="facet-name">RTX 4060</span>\s*<span class="facet-count">1</span>#', $html);
        $this->assertMatchesRegularExpression('#name="spec\[gpu\.length\]" value="250" checked>#', $html);
        // 폼이 검색어·정렬을 함께 보낸다
        $this->assertStringContainsString('<input type="hidden" name="q" value="카드">', $html);
        $this->assertStringContainsString('<input type="hidden" name="sort" value="price_asc">', $html);

        // 칩: 그 조건만 뺀 주소 (나머지 조건·검색어·정렬 유지, 1페이지)
        $this->assertStringContainsString('href="/products?category=gpu&q=' . rawurlencode('카드') . '&sort=price_asc&spec%5Bgpu.length%5D=250" aria-label="칩셋 RTX 4060 조건 빼기"', $html);
        $this->assertStringContainsString('href="/products?category=gpu&q=' . rawurlencode('카드') . '&sort=price_asc&' . $this->chip('RTX 4060') . '" aria-label="길이 250mm 이하 조건 빼기"', $html);
        // 초기화: 스펙 조건만 지운다
        $this->assertStringContainsString('<a class="filter-reset" href="/products?category=gpu&q=' . rawurlencode('카드') . '&sort=price_asc">필터 초기화</a>', $html);
        // 정렬 링크는 필터를 유지한다
        $this->assertStringContainsString('href="/products?category=gpu&q=' . rawurlencode('카드') . '&' . $this->chip('RTX 4060') . '&spec%5Bgpu.length%5D=250"', $html);
    }

    public function test_pages_keep_the_filters(): void
    {
        $result = $this->get('/products?category=gpu&spec[gpu.chipset][]=' . $this->options['RTX 4060'] . '&page=3');

        $result->assertStatus(200);
        // 범위 밖 페이지: "첫 페이지로"가 필터를 유지한다
        $this->assertStringContainsString('href="/products?category=gpu&' . $this->chip('RTX 4060') . '">첫 페이지로</a>', $this->body($result));
    }

    public function test_no_results_for_the_filters_says_so_and_offers_reset(): void
    {
        $result = $this->get('/products?category=gpu&spec[gpu.chipset][]=' . $this->options['RX <b>7600</b>'] . '&spec[gpu.length]=250&q=없는이름');

        $result->assertStatus(200);
        $html = $this->body($result);
        $this->assertStringContainsString('고른 조건에 맞는 상품이 없습니다.', $html);
        $this->assertStringContainsString('<a class="btn ghost" href="/products?category=gpu&q=' . rawurlencode('없는이름') . '">필터 초기화</a>', $html);
    }

    public function test_option_names_are_escaped(): void
    {
        $result = $this->get('/products?category=gpu&spec[gpu.chipset][]=' . $this->options['RX <b>7600</b>']);

        $html = $this->escaped($result);
        $this->assertStringContainsString('<span class="facet-name">RX &lt;b&gt;7600&lt;/b&gt;</span>', $html);
        $this->assertStringContainsString('aria-label="칩셋 RX &lt;b&gt;7600&lt;/b&gt; 조건 빼기"', $html);
        $this->assertStringNotContainsString('<b>7600</b>', $html);
    }

    public function test_without_a_category_there_are_no_filters_and_spec_is_ignored(): void
    {
        $result = $this->get('/products?spec[gpu.chipset][]=' . $this->options['RTX 4060']);

        $result->assertStatus(200);
        $html = $this->body($result);
        $this->assertStringNotContainsString('filter-form', $html);
        $this->assertStringContainsString('<span class="total">상품 4개</span>', $html);   // 판매 중 전부 (숨김 제외)
        // 목록 링크에도 spec이 붙지 않는다
        $this->assertStringNotContainsString('spec%5B', $html);
    }

    public function test_odd_spec_values_are_ignored_without_errors(): void
    {
        foreach ([
            'spec=abc',
            'spec[gpu.chipset]=' . $this->options['RTX 4060'],
            'spec[gpu.chipset][]=1%20OR%201=1',
            'spec[gpu.chipset][][]=1',
            'spec[gpu.length]=999',
            'spec[gpu.length][]=250',
            "spec[nope'][]=1",
        ] as $query) {
            $result = $this->get('/products?category=gpu&' . $query);
            $result->assertStatus(200);
            $this->assertStringContainsString('<span class="total">상품 3개</span>', $this->body($result), $query);
        }
    }
}
