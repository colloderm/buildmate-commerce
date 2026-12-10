<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;

/**
 * 상품 목록 화면과 목록의 담기 (5단계 Task 4, 레거시 products.php·cart_add.php에서 CI4로 이관). 구현보다 먼저 썼다.
 * 검색 규칙은 Tests\Services\ProductSearchTest, 담기 규칙은 Tests\Shared\CartTest가 보고 여기서는 웹 경계를 본다:
 * - 비로그인도 볼 수 있음. 머리글은 로그인(지금 주소로 돌아오기)·회원가입, 로그인하면 이름·장바구니 배지
 * - 선택한 카테고리·검색어 유지, 정렬·페이지 링크는 레거시와 같은 주소, 없는 카테고리는 쇼핑몰 디자인 404
 * - 배열로 온 값(?category[]=x)은 없는 값으로 (에러 없음)
 * - 담기(POST /products/{id}/cart): CI4 CSRF, 비로그인은 로그인 화면(돌아올 주소 + 안내), 결과는 보던 목록으로 303 + 안내
 * - 돌아갈 주소는 상품 목록만 (그 밖이면 /products)
 */
final class ProductsListTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;
    /** @var array<string, int> 상품 이름 => 번호 */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('members')->insert([
            'email' => 'buyer@test.local', 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
            'name' => '<b>구매자</b>', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->memberId = (int) $this->database->insertID();

        $categories = [];
        foreach (['gpu' => '그래픽카드', 'cpu' => 'CPU'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => count($categories) + 1, 'created_at' => $now, 'updated_at' => $now]);
            $categories[$slug] = (int) $this->database->insertID();
        }
        foreach ([
            ['gpu', 'RTX 4070', 899000, 3, 'on_sale'],
            ['gpu', 'RX 7600', 339000, 10, 'on_sale'],
            ['gpu', '숨긴 카드', 100000, 10, 'hidden'],
            ['cpu', '품절 CPU', 300000, 0, 'on_sale'],
        ] as $i => [$category, $name, $price, $stock, $status]) {
            $at = date('Y-m-d H:i:s', strtotime('2026-12-01') + $i * 60);
            $this->database->table('products')->insert([
                'category_id' => $categories[$category], 'brand' => '테스트', 'name' => $name, 'price' => $price,
                'stock' => $stock, 'status' => $status, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $this->ids[$name] = (int) $this->database->insertID();
        }
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function login(): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt('buyer@test.local', 'pass1234!'));
    }

    private function body(TestResponse $result): string
    {
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조로 바뀌어 있어 풀어서 비교한다 (&amp;도 &로 풀린다)
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function addToCart(int $productId, string $return = '/products?category=gpu', array $extra = []): TestResponse
    {
        return $this->post("/products/{$productId}/cart", $extra + [
            'quantity' => '1', 'return' => $return, 'csrf_test_name' => service('security')->getHash(),
        ]);
    }

    private function cartQuantity(int $productId): ?int
    {
        $row = $this->database->table('cart_items')->where(['member_id' => $this->memberId, 'product_id' => $productId])->get()->getRow();

        return $row === null ? null : (int) $row->quantity;
    }

    // ----- 목록 화면 -----

    public function test_guest_sees_products_on_sale_with_login_links(): void
    {
        $result = $this->get('/products');

        $result->assertStatus(200);
        $body = $this->body($result);
        $this->assertStringContainsString('<title>전체 상품 - BuildMate</title>', $body);
        $this->assertStringContainsString('<span class="total">상품 3개</span>', $body);
        $this->assertStringContainsString("href=\"/products/{$this->ids['RTX 4070']}\">RTX 4070</a>", $body);
        $this->assertStringNotContainsString('숨긴 카드', $body);
        $this->assertStringContainsString('3개 남음', $body);
        $this->assertStringContainsString('<p class="price">899,000<small>원</small></p>', $body);
        $this->assertStringContainsString('disabled>품절</button>', $body);
        // 비로그인 머리글: 로그인하면 지금 보던 주소로 돌아온다
        $this->assertStringContainsString('<a href="/login.php?return=%2Fproducts">로그인</a>', $body);
        $this->assertStringContainsString('<a href="/register.php">회원가입</a>', $body);
    }

    public function test_member_header_shows_name_escaped_and_cart_badge(): void
    {
        $this->database->table('cart_items')->insert([
            'member_id' => $this->memberId, 'product_id' => $this->ids['RX 7600'], 'quantity' => 1,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $this->login();

        $raw = (string) $this->get('/products')->getBody();

        $this->assertStringContainsString('&lt;b&gt;', $raw);   // 회원 이름은 이스케이프
        $this->assertStringContainsString('<span class="cart-count">1</span>', $raw);
        $this->assertStringNotContainsString('/login.php?return', $raw);
    }

    public function test_category_search_and_sort_are_kept_in_links(): void
    {
        $body = $this->body($this->get('/products?category=gpu&q=RTX&sort=price_asc'));

        $this->assertStringContainsString('<title>그래픽카드 - BuildMate</title>', $body);
        $this->assertStringContainsString('<a href="/products?category=gpu" aria-current="page">그래픽카드</a>', $body);
        $this->assertStringContainsString('name="q" value="RTX"', $body);
        $this->assertStringContainsString("<p class=\"search-note\">'RTX'(으)로 찾은 상품</p>", $body);
        $this->assertStringContainsString('<a href="/products?category=gpu&q=RTX&sort=price_asc" aria-current="true">낮은 가격순</a>', $body);
        $this->assertStringContainsString('<span class="total">상품 1개</span>', $body);   // RX 7600에는 "RTX"가 없다
    }

    public function test_deal_price_is_shown_with_the_shared_format(): void
    {
        $this->database->table('special_deals')->insert([
            'product_id' => $this->ids['RX 7600'], 'deal_price' => 299000, 'starts_at' => date('Y-m-d H:i:s', time() - 60),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $body = $this->body($this->get('/products?category=gpu'));

        $this->assertStringContainsString('339,000원</s> <b class="off">11%</b>', $body);
        $this->assertStringContainsString('/assets/js/deal-countdown.js', $body);   // 남은 시간이 1초마다 줄어든다
    }

    public function test_unknown_category_is_shop_404(): void
    {
        $result = $this->get('/products?category=nope');

        $result->assertStatus(404);
        $body = $this->body($result);
        $this->assertStringContainsString('<title>찾을 수 없음 - BuildMate</title>', $body);
        $this->assertStringContainsString('<h1>찾는 카테고리가 없습니다.</h1>', $body);
        $this->assertStringContainsString('class="site-head"', $body);   // CI4 기본 404가 아니라 쇼핑몰 화면
    }

    public function test_huge_page_number_is_an_empty_list(): void
    {
        // 6단계 Task 7: 정수 최댓값이면 건너뛸 줄 수 계산이 넘쳐 500이었다
        foreach (['9223372036854775807', '99999999999999999999'] as $page) {
            $result = $this->get("/products?page={$page}");
            $result->assertStatus(200);
            $this->assertStringContainsString('이 페이지에는 상품이 없습니다', html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }

    public function test_array_values_are_treated_as_missing(): void
    {
        $result = $this->get('/products?category[]=gpu&q[]=RTX&page[]=2');

        $result->assertStatus(200);
        $this->assertStringContainsString('<span class="total">상품 3개</span>', $this->body($result));
    }

    public function test_list_add_form_posts_to_ci4_with_ci4_token_and_return_to_this_list(): void
    {
        $body = $this->body($this->get('/products?category=gpu&sort=name'));

        $this->assertStringContainsString("action=\"/products/{$this->ids['RTX 4070']}/cart\"", $body);
        $this->assertStringContainsString('name="csrf_test_name"', $body);
        $this->assertStringContainsString('name="return" value="/products?category=gpu&sort=name"', $body);
    }

    // ----- 담기 -----

    public function test_guest_add_goes_to_login_with_return_and_reason(): void
    {
        $result = $this->addToCart($this->ids['RTX 4070']);

        $result->assertStatus(303);
        $result->assertRedirectTo('/login.php?return=%2Fproducts%3Fcategory%3Dgpu&reason=cart');
    }

    public function test_member_add_returns_to_the_list_with_a_notice(): void
    {
        $this->login();

        $result = $this->addToCart($this->ids['RTX 4070']);

        $result->assertStatus(303);
        $result->assertRedirectTo('/products?category=gpu&cart=added');
        $this->assertSame(1, $this->cartQuantity($this->ids['RTX 4070']));

        $body = $this->body($this->get('/products?category=gpu&cart=added'));
        $this->assertMatchesRegularExpression('/<p class="flash flash-success" role="status">\s*장바구니에 담았습니다\.\s*<a href="\/cart.php">장바구니 보기<\/a>/', $body);
        $this->assertStringContainsString('name="return" value="/products?category=gpu"', $body);   // 안내 값은 다음 주소로 따라가지 않는다
    }

    public function test_over_the_limit_comes_back_with_the_same_reason_as_legacy(): void
    {
        $this->login();
        $this->addToCart($this->ids['RTX 4070'], extra: ['quantity' => '3']);

        $result = $this->addToCart($this->ids['RTX 4070']);

        $result->assertRedirectTo('/products?category=gpu&cart=limit&max=3');
        $this->assertSame(3, $this->cartQuantity($this->ids['RTX 4070']));
        $body = $this->body($this->get('/products?category=gpu&cart=limit&max=3'));
        $this->assertMatchesRegularExpression('/<p class="flash flash-error" role="alert">\s*더 담을 수 없습니다\. 이 상품은 장바구니에 최대 3개까지 담을 수 있습니다\./', $body);
    }

    public function test_hidden_sold_out_and_bad_quantity_are_refused(): void
    {
        $this->login();

        $this->addToCart($this->ids['숨긴 카드'])->assertRedirectTo('/products?category=gpu&cart=unavailable');
        $this->addToCart($this->ids['품절 CPU'])->assertRedirectTo('/products?category=gpu&cart=sold_out');
        $this->addToCart($this->ids['RX 7600'], extra: ['quantity' => 'abc'])->assertRedirectTo('/products?category=gpu&cart=quantity');
        $this->assertSame(0, $this->database->table('cart_items')->countAllResults());

        $this->assertStringContainsString('품절된 상품입니다.', $this->body($this->get('/products?cart=sold_out')));
        $this->assertStringNotContainsString('class="flash', $this->body($this->get('/products?cart=<script>')));   // 모르는 값은 무시
    }

    public function test_return_address_must_be_the_product_list(): void
    {
        $this->login();

        foreach (['//evil.example/products', '/admin', 'https://evil.example', '/products/../admin', ''] as $return) {
            $this->addToCart($this->ids['RX 7600'], $return)->assertRedirectTo('/products?cart=added');
        }
    }

    public function test_add_without_csrf_token_is_refused(): void
    {
        $this->login();

        try {
            $this->post("/products/{$this->ids['RX 7600']}/cart", ['quantity' => '1', 'return' => '/products']);
            $this->fail('CSRF 토큰 없는 담기는 거부되어야 함');
        } catch (SecurityException) {
            // 테스트 환경에서는 CSRF 거부가 예외로 올라온다 (개발·운영에서는 403 화면)
        }
        $this->assertNull($this->cartQuantity($this->ids['RX 7600']));
    }
}
