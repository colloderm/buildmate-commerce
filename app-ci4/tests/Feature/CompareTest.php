<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 상품 비교 화면과 비교함 쿠키 (5단계 Task 7). 구현보다 먼저 썼다. 담기 규칙 자체는 Tests\Services\CompareListTest.
 * 여기서는 웹 경계를 본다:
 * - /compare: 열 = 상품, 줄 = 스펙 항목, 값이 다른 줄 강조, 값 없음은 "정보 없음", 비었을 때·1개일 때 안내
 * - 쿠키 bm_compare는 열 때마다 정리하고, 바뀌었으면 고친 값을 다시 쓴다 (숨김·조작 값 제거)
 * - POST /compare/add|remove|clear: CSRF 필요, 결과는 보던 화면으로 303 + ?compare=이유, 돌아갈 주소는 상품 목록·상세·비교만
 * - 상품 목록·상세: "비교 담기"/"비교 빼기" 버튼과 비교함 막대, 결과 안내 줄
 */
final class CompareTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    /** @var array<string, int> 상품 이름 => 번호 */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        service('superglobals')->unsetCookie('bm_compare');
        // 실제 서버는 요청마다 응답을 새로 만든다. 테스트는 공유 응답 객체가 이전 요청의 쿠키를 들고 있으므로 비운다
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $categories = [];
        foreach (['gpu' => '그래픽카드', 'cpu' => 'CPU'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => count($categories) + 1, 'created_at' => $now, 'updated_at' => $now]);
            $categories[$slug] = (int) $this->database->insertID();
        }

        $attributes = [];
        $options    = [];
        foreach ([
            ['gpu.chipset', '칩셋', 'option', null, ['RTX 4060', 'RTX 4070']],
            ['gpu.memory', '메모리', 'option', null, ['8GB']],
            ['gpu.length', '길이', 'number', 'mm', []],
        ] as $order => [$code, $name, $type, $unit, $names]) {
            $this->database->table('spec_attributes')->insert([
                'category_id' => $categories['gpu'], 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
                'is_multiple' => 0, 'is_filterable' => 1, 'sort_order' => $order + 1,
            ]);
            $attributes[$code] = (int) $this->database->insertID();
            foreach ($names as $i => $option) {
                $this->database->table('spec_options')->insert(['attribute_id' => $attributes[$code], 'name' => $option, 'sort_order' => $i + 1]);
                $options[$option] = (int) $this->database->insertID();
            }
        }

        // [이름, 카테고리, 상태, 재고, 칩셋, 길이]. 모두 메모리 8GB (같은 값 = 강조 안 함)
        foreach ([
            ['카드 <b>A</b>', 'gpu', 'on_sale', 5, 'RTX 4060', 240],
            ['카드 B', 'gpu', 'on_sale', 0, 'RTX 4070', null],
            ['카드 C', 'gpu', 'on_sale', 5, 'RTX 4060', 250],
            ['카드 D', 'gpu', 'on_sale', 5, 'RTX 4070', 300],
            ['카드 E', 'gpu', 'on_sale', 5, 'RTX 4060', 260],
            ['숨긴 카드', 'gpu', 'hidden', 5, 'RTX 4060', 200],
            ['CPU 하나', 'cpu', 'on_sale', 5, null, null],
        ] as $i => [$name, $slug, $status, $stock, $chipset, $length]) {
            $at = date('Y-m-d H:i:s', strtotime('2026-12-01') + $i * 60);
            $this->database->table('products')->insert([
                'category_id' => $categories[$slug], 'brand' => '테스트', 'name' => $name, 'price' => 300000 + $i * 1000,
                'stock' => $stock, 'status' => $status, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $this->ids[$name] = $id = (int) $this->database->insertID();
            if ($chipset !== null) {
                $this->database->table('product_spec_options')->insertBatch([
                    ['product_id' => $id, 'attribute_id' => $attributes['gpu.chipset'], 'option_id' => $options[$chipset]],
                    ['product_id' => $id, 'attribute_id' => $attributes['gpu.memory'], 'option_id' => $options['8GB']],
                ]);
            }
            if ($length !== null) {
                $this->database->table('product_spec_numbers')->insert(['product_id' => $id, 'attribute_id' => $attributes['gpu.length'], 'value' => $length]);
            }
        }
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_compare');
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

    /** 비교함 쿠키를 상품 이름(또는 그대로 쓸 글자)으로 보낸다 */
    private function box(string ...$items): void
    {
        service('superglobals')->setCookie('bm_compare', implode('.', array_map(fn (string $item) => $this->ids[$item] ?? $item, $items)));
    }

    /** 응답이 다시 쓴 비교함 쿠키 값 (안 썼으면 null) */
    private function boxSent(TestResponse $result): ?string
    {
        $response = $result->response();

        return $response->hasCookie('bm_compare') ? $response->getCookie('bm_compare')->getValue() : null;
    }

    private function send(string $path, array $fields): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    public function test_empty_compare_page_invites_to_pick_products(): void
    {
        $result = $this->get('/compare');

        $result->assertStatus(200);
        $html = $this->body($result);
        $this->assertStringContainsString('<title>상품 비교 - BuildMate</title>', $html);
        $this->assertStringContainsString('비교할 상품이 없습니다.', $html);
        $this->assertStringContainsString('<a class="btn ghost" href="/products">상품 보러 가기</a>', $html);
        $this->assertStringNotContainsString('compare-table', $html);
    }

    public function test_compare_page_lines_up_specs_and_marks_rows_that_differ(): void
    {
        $this->box('카드 <b>A</b>', '카드 B');

        $result = $this->get('/compare');
        $result->assertStatus(200);
        $html = $this->body($result);

        $this->assertStringContainsString('<span class="total">그래픽카드 2개 · 최대 4개</span>', $html);
        // 열 순서 = 담은 순서, 상품 링크
        $this->assertMatchesRegularExpression('#href="/products/' . $this->ids['카드 <b>A</b>'] . '">카드 <b>A</b></a>.*href="/products/' . $this->ids['카드 B'] . '">카드 B</a>#s', $html);
        // 칩셋은 다르고(강조), 메모리는 같고, 길이는 B에 값이 없다
        $this->assertMatchesRegularExpression('#<tr class="is-diff">\s*<th scope="row">칩셋 <span class="diff-mark">다름</span></th>\s*<td>RTX 4060</td>\s*<td>RTX 4070</td>#', $html);
        $this->assertMatchesRegularExpression('#<tr>\s*<th scope="row">메모리</th>\s*<td>8GB</td>\s*<td>8GB</td>#', $html);
        $this->assertMatchesRegularExpression('#<th scope="row">길이 <span class="diff-mark">다름</span></th>\s*<td>240mm</td>\s*<td class="is-missing">정보 없음</td>#', $html);
        // 상품마다 빼기, 재고 있으면 담기(돌아올 곳 /compare), 품절이면 비활성
        $this->assertStringContainsString('<form method="post" action="/compare/remove">', $html);
        $this->assertMatchesRegularExpression('#action="/products/' . $this->ids['카드 <b>A</b>'] . '/cart">.*?name="return" value="/compare"#s', $html);
        $this->assertStringContainsString('<button class="btn ghost small" type="button" disabled>품절</button>', $html);
        // 비우기
        $this->assertStringContainsString('<form method="post" action="/compare/clear">', $html);
        // 정리할 것이 없었으면 쿠키를 다시 쓰지 않는다
        $this->assertNull($this->boxSent($result));
    }

    public function test_compare_page_escapes_names(): void
    {
        $this->box('카드 <b>A</b>');

        $html = $this->escaped($this->get('/compare'));
        $this->assertStringContainsString('카드 &lt;b&gt;A&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>A</b>', $html);
    }

    public function test_compare_page_drops_hidden_and_tampered_entries_and_rewrites_the_cookie(): void
    {
        $this->box('숨긴 카드', 'x', '카드 C', '카드 C', 'CPU 하나', '0', '카드 D');

        $result = $this->get('/compare');
        $result->assertStatus(200);
        $html = $this->body($result);

        $this->assertStringContainsString('카드 C', $html);
        $this->assertStringContainsString('카드 D', $html);
        $this->assertStringNotContainsString('숨긴 카드', $html);
        $this->assertStringNotContainsString('CPU 하나', $html);
        $this->assertSame($this->ids['카드 C'] . '.' . $this->ids['카드 D'], $this->boxSent($result));
    }

    public function test_one_product_asks_for_one_more(): void
    {
        $this->box('카드 C');

        $html = $this->body($this->get('/compare'));
        $this->assertStringContainsString('1개 더 담으면 나란히 비교할 수 있습니다.', $html);
        $this->assertStringContainsString('href="/products?category=gpu">그래픽카드 더 보기</a>', $html);
        // 혼자서는 다른 값이 없다
        $this->assertStringNotContainsString('is-diff', $html);
    }

    public function test_add_puts_the_product_in_the_cookie_and_goes_back(): void
    {
        $result = $this->send('/compare/add', ['product' => (string) $this->ids['카드 C'], 'return' => '/products?category=gpu&cart=added&compare=full']);

        // 이전 안내 값(cart, compare)은 떼고 새 결과만
        $result->assertRedirectTo('/products?category=gpu&compare=added');
        $this->assertSame(303, $result->response()->getStatusCode());
        $this->assertSame((string) $this->ids['카드 C'], $this->boxSent($result));

        $cookie = $result->response()->getCookie('bm_compare');
        $this->assertTrue($cookie->isHTTPOnly());
        $this->assertSame('Lax', $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertGreaterThan(time() + 29 * 86400, $cookie->getExpiresTimestamp());   // 30일
    }

    public function test_add_refusals_keep_the_cookie_and_say_why(): void
    {
        $this->box('카드 <b>A</b>', '카드 B', '카드 C', '카드 D');
        $full = $this->send('/compare/add', ['product' => (string) $this->ids['카드 E'], 'return' => "/products/{$this->ids['카드 E']}"]);
        $full->assertRedirectTo("/products/{$this->ids['카드 E']}?compare=full");
        $this->assertNull($this->boxSent($full));

        $this->box('카드 C');
        $this->send('/compare/add', ['product' => (string) $this->ids['CPU 하나'], 'return' => '/products'])->assertRedirectTo('/products?compare=category');
        $this->send('/compare/add', ['product' => (string) $this->ids['숨긴 카드'], 'return' => '/products'])->assertRedirectTo('/products?compare=unavailable');
        $this->send('/compare/add', ['product' => 'abc', 'return' => '/products'])->assertRedirectTo('/products?compare=unavailable');
        $this->send('/compare/add', ['product' => (string) $this->ids['카드 C'], 'return' => '/compare'])->assertRedirectTo('/compare?compare=already');
    }

    public function test_return_address_is_limited_to_shop_pages(): void
    {
        foreach (['https://evil.example/', '//evil.example', '/admin', '/products/../admin', '/compare/clear', ['x']] as $return) {
            $this->send('/compare/add', ['product' => (string) $this->ids['카드 C'], 'return' => $return])->assertRedirectTo('/products?compare=added');
        }
    }

    public function test_remove_and_clear(): void
    {
        $this->box('카드 C', '카드 D');
        $removed = $this->send('/compare/remove', ['product' => (string) $this->ids['카드 C'], 'return' => '/compare']);
        $removed->assertRedirectTo('/compare?compare=removed');
        $this->assertSame((string) $this->ids['카드 D'], $this->boxSent($removed));

        $cleared = $this->send('/compare/clear', []);
        $cleared->assertRedirectTo('/compare?compare=cleared');
        $this->assertSame('', $this->boxSent($cleared));   // 지우는 쿠키 (빈 값, 지난 만료일)
    }

    public function test_changes_without_csrf_token_are_refused(): void
    {
        // 테스트 환경에서는 CSRF 거부가 예외로 올라온다 (개발·운영에서는 403 화면, check-builder.sh가 확인)
        $this->expectException(SecurityException::class);
        $this->post('/compare/add', ['product' => (string) $this->ids['카드 C'], 'return' => '/products']);
    }

    public function test_product_list_shows_compare_buttons_bar_and_notice(): void
    {
        $this->box('카드 C');

        $result = $this->get('/products?category=gpu&compare=category');
        $result->assertStatus(200);
        $html = $this->body($result);

        // 담긴 상품은 "비교 빼기", 나머지는 "비교 담기". 돌아올 곳은 지금 목록
        $this->assertMatchesRegularExpression('#action="/compare/remove">.*?name="product" value="' . $this->ids['카드 C'] . '">\s*<input type="hidden" name="return" value="/products\?category=gpu">\s*<button class="btn ghost small compare-toggle" type="submit" aria-pressed="true"[^>]*>비교 빼기</button>#s', $html);
        $this->assertMatchesRegularExpression('#action="/compare/add">.*?name="product" value="' . $this->ids['카드 D'] . '">.*?aria-pressed="false"[^>]*>비교 담기</button>#s', $html);
        // 비교함 막대
        $this->assertStringContainsString('<span class="compare-bar-count">비교함 1/4</span>', $html);
        $this->assertStringContainsString('<a class="btn small" href="/compare">비교하기</a>', $html);
        // 결과 안내: 지금 담긴 카테고리 이름과 비교함 링크
        $this->assertStringContainsString('비교함에는 같은 카테고리 상품만 담을 수 있습니다 (지금: 그래픽카드).', $html);
        $this->assertStringContainsString('<a href="/compare">비교함 보기</a>', $html);
    }

    public function test_product_list_without_a_box_has_no_bar(): void
    {
        $html = $this->body($this->get('/products?category=gpu'));

        $this->assertStringNotContainsString('compare-bar', $html);
        $this->assertStringContainsString('비교 담기', $html);
    }

    public function test_product_detail_has_compare_button_and_bar(): void
    {
        $this->box('카드 C');

        $html = $this->body($this->get("/products/{$this->ids['카드 D']}?compare=added"));
        $this->assertMatchesRegularExpression('#action="/compare/add">.*?name="product" value="' . $this->ids['카드 D'] . '">\s*<input type="hidden" name="return" value="/products/' . $this->ids['카드 D'] . '">#s', $html);
        $this->assertStringContainsString('<span class="compare-bar-count">비교함 1/4</span>', $html);
        $this->assertStringContainsString('비교함에 담았습니다.', $html);

        // 품절 상품도 비교에는 담을 수 있다
        $soldOut = $this->body($this->get("/products/{$this->ids['카드 B']}"));
        $this->assertStringContainsString('name="product" value="' . $this->ids['카드 B'] . '"', $soldOut);
    }
}
