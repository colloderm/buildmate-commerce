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
 * /cart.php 장바구니 화면·수량 변경·빼기 (10단계 Task 2, 레거시 cart.php에서 이관).
 *
 * 레거시와 글자까지 같은지는 scripts/compare-migration.sh의 cart 묶음이 본다. 여기서 잡는 고장:
 * - 주문할 수 없는 이유 문구·합계·주문하기 버튼이 틀림
 * - 남의 항목 번호로 변경·빼기가 됨 (항목 번호만 바꿔 보내는 공격)
 * - 수량 한도(재고, 99개, 특가 1개)를 넘김
 * - 주문서를 열어 내가 잡아 둔 재고 때문에 내 상품이 품절로 보임 (레거시에 있던 문제)
 */
final class CartPageTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;
    private int $otherId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        foreach (['memberId' => 'buyer', 'otherId' => 'other'] as $prop => $name) {
            $this->database->table('members')->insert([
                'email' => "{$name}@test.local", 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
                'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->{$prop} = (int) $this->database->insertID();
        }
        $this->database->table('categories')->insert([
            'slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->categoryId = (int) $this->database->insertID();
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

    private function insertProduct(string $name, int $price, int $stock, string $status = 'on_sale'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => $name, 'brand' => '테스트', 'price' => $price,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function insertDeal(int $productId, int $price): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $productId, 'deal_price' => $price, 'starts_at' => date('Y-m-d H:i:s', time() - 60),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** @return int 장바구니 항목 번호 */
    private function addToCart(int $productId, int $quantity, ?int $memberId = null): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('cart_items')->insert([
            'member_id' => $memberId ?? $this->memberId, 'product_id' => $productId, 'quantity' => $quantity,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** @return int|null 항목의 수량, 지워졌으면 null */
    private function quantity(int $itemId): ?int
    {
        $row = $this->database->table('cart_items')->select('quantity')->where('id', $itemId)->get()->getRow();

        return $row === null ? null : (int) $row->quantity;
    }

    private function change(array $fields): TestResponse
    {
        return $this->post('cart.php', $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    /** 테스트 응답은 한글이 HTML 문자 참조로 바뀌어 있어 되돌려 비교한다 */
    private function page(string $query = ''): string
    {
        $result = $this->get('cart.php' . $query);
        $result->assertStatus(200);

        return html_entity_decode((string) $result->getBody());
    }

    // ----- 화면 -----

    /** 비로그인 → 로그인 화면, 로그인하면 장바구니로 돌아오게 */
    public function test_guest_is_sent_to_login(): void
    {
        $this->get('cart.php')->assertRedirectTo('/login.php?return=%2Fcart.php');
    }

    public function test_empty_cart_shows_guide(): void
    {
        $this->login();

        $body = $this->page();

        $this->assertStringContainsString('장바구니가 비어 있습니다. 상품을 둘러보고 담아 보세요.', $body);
        $this->assertStringNotContainsString('href="/checkout"', $body);
    }

    /** 주문할 수 없는 다섯 가지 이유를 보여 주고, 합계는 주문할 수 있는 것만 (100,000 × 2 + 특가 150,000 = 350,000) */
    public function test_shows_reasons_and_totals_only_orderable_items(): void
    {
        $this->addToCart($this->insertProduct('일반 상품', 100000, 10), 2);
        $deal = $this->insertProduct('특가 상품', 200000, 10);
        $this->insertDeal($deal, 150000);
        $this->addToCart($deal, 1);
        $two = $this->insertProduct('특가 두 개', 300000, 10);
        $this->insertDeal($two, 240000);
        $this->addToCart($two, 2);
        $bought = $this->insertProduct('이미 산 특가', 50000, 10);
        $this->reserve($bought, 1, 'consumed', '+30 minutes', $this->memberId, $this->insertDeal($bought, 40000));
        $this->addToCart($bought, 1);
        $this->addToCart($this->insertProduct('품절 상품', 60000, 0), 1);
        $this->addToCart($this->insertProduct('부족 상품', 70000, 2), 3);
        $this->addToCart($this->insertProduct('중지 상품', 80000, 5, 'hidden'), 1);
        $this->login();

        $body = $this->page();

        foreach (['판매 중지된 상품입니다. 장바구니에서 빼 주세요.', '이미 구매한 특가 상품입니다 (1인 1개). 장바구니에서 빼 주세요.',
            '특가 상품은 1인 1개만 살 수 있습니다. 수량을 1개로 바꿔 주세요.', '품절된 상품입니다.', '재고가 2개 남았습니다. 수량을 줄여 주세요.'] as $issue) {
            $this->assertStringContainsString("<p class=\"cart-issue\">{$issue}</p>", $body);
        }
        $this->assertSame(5, substr_count($body, 'class="cart-row is-blocked"'));
        $this->assertStringContainsString('주문할 수 있는 상품 2종', $body);
        $this->assertStringContainsString('<strong class="cart-total">350,000<small>원</small></strong>', $body);
        $this->assertStringContainsString('href="/checkout">주문하기</a>', $body);
    }

    /** 주문할 수 있는 상품이 없으면 주문하기 버튼이 없다 */
    public function test_no_orderable_item_hides_order_button(): void
    {
        $this->addToCart($this->insertProduct('품절 상품', 60000, 0), 1);
        $this->login();

        $body = $this->page();

        $this->assertStringContainsString('지금 주문할 수 있는 상품이 없습니다.', $body);
        $this->assertStringNotContainsString('href="/checkout"', $body);
    }

    /** 상품 이름의 태그가 실행되지 않는다 */
    public function test_escapes_product_name(): void
    {
        $this->addToCart($this->insertProduct('<script>alert(1)</script>', 1000, 5), 1);
        $this->login();

        $this->assertStringNotContainsString('<script>alert(1)', (string) $this->get('cart.php')->getBody());
    }

    /** 주문서를 열면 재고가 내 몫으로 빠진다. 그 뒤 장바구니로 돌아와도 내 상품은 주문할 수 있고 수량도 바꿀 수 있다 */
    public function test_own_hold_does_not_make_item_sold_out(): void
    {
        $product = $this->insertProduct('마지막 세 개', 100000, 3);
        $item    = $this->addToCart($product, 3);
        $this->login();
        $this->get('checkout')->assertStatus(200);   // 재고 3 → 0 (내 선점 3)

        $body = $this->page();
        $this->assertStringNotContainsString('cart-issue', $body);
        $this->assertStringContainsString('value="3" min="1" max="3"', $body);

        $this->change(['action' => 'update', 'item_id' => $item, 'quantity' => 2])->assertRedirectTo('/cart.php?cart=updated');
        $this->assertSame(2, $this->quantity($item));
    }

    // ----- 수량 변경·빼기 -----

    public function test_updates_quantity_and_shows_notice(): void
    {
        $item = $this->addToCart($this->insertProduct('일반 상품', 100000, 10), 2);
        $this->login();

        $result = $this->change(['action' => 'update', 'item_id' => $item, 'quantity' => 10]);

        $result->assertStatus(303);
        $result->assertRedirectTo('/cart.php?cart=updated');
        $this->assertSame(10, $this->quantity($item));
        $this->assertStringContainsString('수량을 바꿨습니다.', $this->page('?cart=updated'));
    }

    /** 한도 = min(99, 재고). 0·한도 초과·숫자 아님·배열·빈 값은 그대로 두고 범위를 알려 준다 */
    public function test_rejects_quantity_out_of_range(): void
    {
        $few  = $this->addToCart($this->insertProduct('재고 10개', 100000, 10), 2);
        $many = $this->addToCart($this->insertProduct('재고 많음', 100000, 500), 2);
        $this->login();

        foreach (['0', '-1', '11', 'abc', '1.5', ['3'], null] as $bad) {
            $this->change(['action' => 'update', 'item_id' => $few, 'quantity' => $bad])->assertRedirectTo('/cart.php?cart=quantity&max=10');
        }
        $this->change(['action' => 'update', 'item_id' => $many, 'quantity' => 100])->assertRedirectTo('/cart.php?cart=quantity&max=99');

        $this->assertSame([2, 2], [$this->quantity($few), $this->quantity($many)]);
        $this->assertStringContainsString('수량은 1~10개로 입력해 주세요.', $this->page('?cart=quantity&max=10'));
    }

    /** 특가는 1개까지, 품절·판매 중지 상품은 수량을 바꿀 수 없다 */
    public function test_deal_and_blocked_items_limit(): void
    {
        $product = $this->insertProduct('특가 상품', 200000, 10);
        $this->insertDeal($product, 150000);
        $deal    = $this->addToCart($product, 1);
        $soldOut = $this->addToCart($this->insertProduct('품절 상품', 60000, 0), 1);
        $hidden  = $this->addToCart($this->insertProduct('중지 상품', 80000, 5, 'hidden'), 1);
        $this->login();

        $this->change(['action' => 'update', 'item_id' => $deal, 'quantity' => 2])->assertRedirectTo('/cart.php?cart=quantity&max=1');
        $this->change(['action' => 'update', 'item_id' => $soldOut, 'quantity' => 2])->assertRedirectTo('/cart.php?cart=blocked');
        $this->change(['action' => 'update', 'item_id' => $hidden, 'quantity' => 2])->assertRedirectTo('/cart.php?cart=blocked');

        $this->assertSame([1, 1, 1], [$this->quantity($deal), $this->quantity($soldOut), $this->quantity($hidden)]);
    }

    public function test_deletes_item(): void
    {
        $item = $this->addToCart($this->insertProduct('중지 상품', 80000, 5, 'hidden'), 1);
        $keep = $this->addToCart($this->insertProduct('남길 상품', 80000, 5), 1);
        $this->login();

        $this->change(['action' => 'delete', 'item_id' => $item])->assertRedirectTo('/cart.php?cart=deleted');

        $this->assertNull($this->quantity($item));
        $this->assertSame(1, $this->quantity($keep));
    }

    /** 남의 항목 번호로 보내면 "찾을 수 없음"이고 남의 장바구니는 그대로다 */
    public function test_other_members_item_is_untouched(): void
    {
        $item = $this->addToCart($this->insertProduct('일반 상품', 100000, 10), 5, $this->otherId);
        $this->login();

        $this->change(['action' => 'update', 'item_id' => $item, 'quantity' => 1])->assertRedirectTo('/cart.php?cart=missing');
        $this->change(['action' => 'delete', 'item_id' => $item])->assertRedirectTo('/cart.php?cart=missing');

        $this->assertSame(5, $this->quantity($item));
    }

    public function test_unknown_action_changes_nothing(): void
    {
        $item = $this->addToCart($this->insertProduct('일반 상품', 100000, 10), 2);
        $this->login();

        $this->change(['action' => 'clear', 'item_id' => $item])->assertRedirectTo('/cart.php?cart=unknown');

        $this->assertSame(2, $this->quantity($item));
    }

    public function test_post_without_csrf_is_rejected(): void
    {
        $item = $this->addToCart($this->insertProduct('일반 상품', 100000, 10), 2);
        $this->login();

        try {
            $this->post('cart.php', ['action' => 'delete', 'item_id' => $item]);
            $this->fail('CSRF 토큰이 없으면 거부되어야 함');
        } catch (SecurityException) {
            $this->assertSame(2, $this->quantity($item));
        }
    }

    /** 주소로 받은 안내 값은 정해 둔 코드만 알아본다 (주소로 엉뚱한 문구를 띄우지 못하게) */
    public function test_ignores_unknown_notice(): void
    {
        $this->login();

        foreach (['?cart=hello', '?cart[]=updated', '?cart=quantity', '?cart=quantity&max=100', '?cart=quantity&max=abc'] as $query) {
            $this->assertStringNotContainsString('class="flash', $this->page($query), $query);
        }
    }

    private function reserve(int $productId, int $quantity, string $status, string $expires, int $memberId, ?int $dealId = null): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('stock_reservations')->insert([
            'member_id' => $memberId, 'product_id' => $productId, 'quantity' => $quantity, 'deal_id' => $dealId, 'status' => $status,
            'expires_at' => date('Y-m-d H:i:s', strtotime($expires)), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
