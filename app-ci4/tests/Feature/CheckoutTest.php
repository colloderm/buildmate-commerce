<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ResetTables;

/**
 * GET /checkout 원페이지 주문서 테스트 (3단계 Task 4).
 *
 * 레거시 장바구니에서 "주문하기" 링크로 넘어오는 CI4 첫 화면이다. 확인하는 것:
 * - 로그인 공유(bm_auth): 비로그인이면 레거시 로그인으로, 돌아올 주소(/checkout)를 담아서
 * - 장바구니가 비면 장바구니로
 * - 주문서를 열면 담긴 상품마다 재고를 선점하고, 새로고침해도 재고가 또 빠지지 않음
 * - 판매 중지·품절·재고 부족 상품은 주문서에서 빠지고 이유가 보임 (선점도 하지 않음)
 * - 화면 출력은 이스케이프 (상품 이름에 넣은 태그가 실행되지 않음)
 */
final class CheckoutTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('members')->insert([
            'email' => 'buyer@test.local', 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
            'name' => '구매자', 'phone' => '010-1234-5678', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->memberId = (int) $this->database->insertID();

        $this->database->table('categories')->insert([
            'slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->categoryId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        // 선점·장바구니가 회원·상품을 삭제 금지로 가리키므로 다른 테스트를 위해 비운다
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 레거시에서 로그인한 것처럼 bm_auth 쿠키를 보낸다 (ApiMeTest와 같은 방식) */
    private function login(): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt('buyer@test.local', 'pass1234!'));
    }

    private function insertProduct(string $name, int $price, int $stock, string $status = 'on_sale'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => $name, 'brand' => '테스트', 'price' => $price,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function addToCart(int $productId, int $quantity): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('cart_items')->insert([
            'member_id' => $this->memberId, 'product_id' => $productId, 'quantity' => $quantity,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function stock(int $productId): int
    {
        return (int) $this->database->table('products')->select('stock')->where('id', $productId)->get()->getRow()->stock;
    }

    /** @return list<array<string, mixed>> 이 회원의 살아 있는 선점 */
    private function activeReservations(): array
    {
        return $this->database->table('stock_reservations')
            ->where(['member_id' => $this->memberId, 'status' => 'active'])
            ->orderBy('product_id')->get()->getResultArray();
    }

    /** 비로그인 → 레거시 로그인 화면, 로그인 뒤 주문서로 돌아오게 return 주소를 담는다 */
    public function test_guest_is_sent_to_legacy_login(): void
    {
        $result = $this->get('checkout');

        $result->assertRedirectTo('/login.php?return=%2Fcheckout');
    }

    /** 장바구니가 비어 있으면 장바구니 화면으로 (주문할 것이 없다) */
    public function test_empty_cart_redirects_to_cart(): void
    {
        $this->login();

        $result = $this->get('checkout');

        $result->assertRedirectTo('/cart.php');
    }

    /** 주문서를 열면 담긴 상품마다 30분 선점이 생기고 재고가 그만큼 줄어든다 */
    public function test_opening_checkout_reserves_cart_items(): void
    {
        $gpu = $this->insertProduct('테스트 그래픽카드', 899000, 5);
        $ssd = $this->insertProduct('테스트 SSD', 120000, 10);
        $this->addToCart($gpu, 1);
        $this->addToCart($ssd, 2);
        $this->login();

        $result = $this->get('checkout');

        $result->assertStatus(200);
        $result->assertSee('테스트 그래픽카드');
        $result->assertSee('테스트 SSD');
        $result->assertSee('1,139,000');   // 899,000 + 120,000 × 2
        $this->assertSame(4, $this->stock($gpu));
        $this->assertSame(8, $this->stock($ssd));
        $this->assertCount(2, $this->activeReservations());

        // 확보 시각("HH:MM까지")을 보여 준다
        $expiresAt = $this->activeReservations()[0]['expires_at'];
        $result->assertSee(date('H:i', strtotime($expiresAt)));
    }

    /** 새로고침(다시 열기)은 같은 선점을 다시 쓴다: 재고가 또 빠지지 않고 선점도 늘지 않는다 */
    public function test_reopening_checkout_reuses_reservations(): void
    {
        $gpu = $this->insertProduct('테스트 그래픽카드', 899000, 5);
        $this->addToCart($gpu, 2);
        $this->login();

        $this->get('checkout');
        $first = $this->activeReservations();
        $this->get('checkout');

        $this->assertSame(3, $this->stock($gpu));
        $this->assertSame(array_column($first, 'id'), array_column($this->activeReservations(), 'id'));
    }

    /** 판매 중지·품절·재고 부족 상품은 주문서에서 빠지고 이유가 보이며, 선점하지 않는다 */
    public function test_unorderable_items_are_excluded_with_reason(): void
    {
        $ok       = $this->insertProduct('정상 상품', 50000, 5);
        $hidden   = $this->insertProduct('숨김 상품', 50000, 5, 'hidden');
        $soldOut  = $this->insertProduct('품절 상품', 50000, 0);
        $tooMany  = $this->insertProduct('부족 상품', 50000, 2);
        $this->addToCart($ok, 1);
        $this->addToCart($hidden, 1);
        $this->addToCart($soldOut, 1);
        $this->addToCart($tooMany, 3);
        $this->login();

        $result = $this->get('checkout');

        $result->assertStatus(200);
        $result->assertSee('판매 중지된 상품');
        $result->assertSee('품절된 상품');
        $result->assertSee('재고가 2개 남았습니다');
        $result->assertSee('50,000');   // 결제 금액은 정상 상품만
        $this->assertSame([$ok], array_map('intval', array_column($this->activeReservations(), 'product_id')));
        $this->assertSame(5, $this->stock($hidden));
        $this->assertSame(2, $this->stock($tooMany));
    }

    /** 특가 (3단계 Task 6): 1개면 특가 가격으로 잡고(선점에 특가 번호), 2개면 주문서에서 빼고 1인 1개 이유를 보여 준다 */
    public function test_deal_item_uses_deal_price_and_one_per_member(): void
    {
        $gpu = $this->insertProduct('특가 그래픽카드', 899000, 5);
        $ssd = $this->insertProduct('특가 SSD', 120000, 5);
        $now = date('Y-m-d H:i:s');
        foreach ([[$gpu, 699000], [$ssd, 99000]] as [$productId, $price]) {
            $this->database->table('special_deals')->insert([
                'product_id' => $productId, 'deal_price' => $price, 'starts_at' => date('Y-m-d H:i:s', time() - 60),
                'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->addToCart($gpu, 1);
        $this->addToCart($ssd, 2);
        $this->login();

        $result = $this->get('checkout');

        $result->assertStatus(200);
        $result->assertSee('899,000');   // 정가 (취소선)
        $result->assertSee('699,000');   // 특가 = 결제 금액
        $result->assertSee('특가 상품은 1인 1개만 살 수 있습니다');
        $reservations = $this->activeReservations();
        $this->assertSame([$gpu], array_map('intval', array_column($reservations, 'product_id')));
        $this->assertNotNull($reservations[0]['deal_id']);
        $this->assertSame(5, $this->stock($ssd));
    }

    /** 주문할 수 있는 상품이 하나도 없으면 결제 칸(주문 키) 없이 이유만 보여 준다 */
    public function test_no_orderable_items_shows_no_payment_form(): void
    {
        $soldOut = $this->insertProduct('품절 상품', 50000, 0);
        $this->addToCart($soldOut, 1);
        $this->login();

        $result = $this->get('checkout');

        $result->assertStatus(200);
        $result->assertSee('품절된 상품');
        $result->assertDontSee('name="order_key"');
        $this->assertSame([], $this->activeReservations());
    }

    /** 결제하기 폼에는 중복 결제 방지용 주문 키(무작위 64글자)와 회원 정보로 채운 배송지가 있다 */
    public function test_payment_form_has_order_key_and_member_defaults(): void
    {
        $gpu = $this->insertProduct('테스트 그래픽카드', 899000, 5);
        $this->addToCart($gpu, 1);
        $this->login();

        $result = $this->get('checkout');

        $this->assertMatchesRegularExpression('/name="order_key" value="[0-9a-f]{64}"/', $result->getBody());
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조(&#44396;…)로 바뀌어 있어 풀어서 비교한다 (브라우저가 보는 글자는 같다)
        $body = html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('value="구매자"', $body);
        $this->assertStringContainsString('value="010-1234-5678"', $body);
        $result->assertSee('시뮬레이션');
    }

    /** 적립금 보유액을 보여 주고, 사용 입력의 기본값은 0이다 */
    public function test_shows_point_balance(): void
    {
        $gpu = $this->insertProduct('테스트 그래픽카드', 899000, 5);
        $this->addToCart($gpu, 1);
        $this->database->table('point_entries')->insert([
            'member_id' => $this->memberId, 'type' => 'earn', 'amount' => 3500, 'remaining' => 3500,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+1 year')), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->login();

        $result = $this->get('checkout');

        $result->assertSee('3,500');
        $this->assertMatchesRegularExpression('/name="points_used"[^>]*value="0"/', $result->getBody());
    }

    /** 상품 이름에 태그가 들어 있어도 글자로 보일 뿐 실행되지 않는다 */
    public function test_output_is_escaped(): void
    {
        $evil = $this->insertProduct('<script>alert(1)</script>', 10000, 5);
        $this->addToCart($evil, 1);
        $this->login();

        $result = $this->get('checkout');

        $result->assertStatus(200);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $result->getBody());
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $result->getBody());
    }
}
