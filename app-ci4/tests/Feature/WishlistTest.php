<?php

namespace Tests\Feature;

use App\Services\Wishlist;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;

/**
 * 찜하기 (12단계 Task 2). 구현보다 먼저 썼다. 규칙(Services\Wishlist)과 화면을 함께 본다.
 *
 * 여기서 잡는 고장:
 * - 같은 요청이 두 번 왔을 때 줄이 늘거나, 찜이 거꾸로 풀림
 * - 남의 찜이 보이거나 지워짐
 * - 숨긴 상품을 번호로 찜해 존재를 알아냄
 * - 판매 중지된 찜이 말없이 사라지거나, 404로 가는 링크·담기 버튼이 남음
 * - 돌아갈 주소로 다른 사이트를 넣음 (오픈 리다이렉트)
 */
final class WishlistTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private Wishlist $wishlist;
    private int $memberId;
    private int $otherId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->wishlist = new Wishlist($this->database);
        $now            = date('Y-m-d H:i:s');

        foreach (['memberId' => 'buyer', 'otherId' => 'other'] as $prop => $name) {
            $this->database->table('members')->insert([
                'email' => "{$name}@test.local", 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
                'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->{$prop} = (int) $this->database->insertID();
        }
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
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

    private function product(string $name, int $stock = 5, string $status = 'on_sale'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => $name, 'brand' => '테스트', 'price' => 100000,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function hide(int $productId): void
    {
        $this->database->table('products')->where('id', $productId)->update(['status' => 'hidden']);
    }

    /** @return list<int> 회원의 찜 상품 번호 (번호 순) */
    private function wished(int $memberId): array
    {
        return array_map('intval', array_column($this->database->table('wishlist_items')->where('member_id', $memberId)
            ->orderBy('product_id')->get()->getResultArray(), 'product_id'));
    }

    private function send(int|string $productId, array $fields): TestResponse
    {
        return $this->post("products/{$productId}/wish", $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    /** 테스트 응답은 한글이 HTML 문자 참조로 바뀌어 있어 되돌려 비교한다 */
    private function page(string $path): string
    {
        $result = $this->get($path);
        $result->assertStatus(200);

        return html_entity_decode((string) $result->getBody());
    }

    private function assertGoesTo(string $expected, TestResponse $result): void
    {
        $result->assertStatus(303);
        $this->assertStringEndsWith($expected, $result->response()->getHeaderLine('Location'));
    }

    // ----- 규칙 -----

    public function test_adding_or_removing_twice_gives_the_same_result(): void
    {
        $a = $this->product('카드 A');

        $this->assertTrue($this->wishlist->add($this->memberId, $a));
        $this->assertTrue($this->wishlist->add($this->memberId, $a));
        $this->assertSame([$a], $this->wished($this->memberId));

        $this->wishlist->remove($this->memberId, $a);
        $this->wishlist->remove($this->memberId, $a);
        $this->assertSame([], $this->wished($this->memberId));
    }

    public function test_sold_out_can_be_wished_but_hidden_and_missing_cannot(): void
    {
        $soldOut = $this->product('품절 카드', 0);
        $hidden  = $this->product('숨긴 카드', 5, 'hidden');

        $this->assertTrue($this->wishlist->add($this->memberId, $soldOut));
        $this->assertFalse($this->wishlist->add($this->memberId, $hidden));
        $this->assertFalse($this->wishlist->add($this->memberId, $hidden + 1000));
        $this->assertFalse($this->wishlist->add($this->memberId, 0));
        $this->assertSame([$soldOut], $this->wished($this->memberId));
    }

    public function test_members_do_not_see_or_remove_each_others_wishes(): void
    {
        [$a, $b] = [$this->product('카드 A'), $this->product('카드 B')];
        $this->wishlist->add($this->memberId, $a);
        $this->wishlist->add($this->otherId, $a);
        $this->wishlist->add($this->otherId, $b);

        $this->assertSame([$a], $this->wishlist->among($this->memberId, [$a, $b]));
        $this->assertSame([], $this->wishlist->among($this->memberId, []));
        $this->wishlist->remove($this->memberId, $b);
        $this->assertSame([$a, $b], $this->wished($this->otherId));
    }

    public function test_list_is_newest_first_in_pages_and_clamps_the_page(): void
    {
        $ids = [];
        for ($i = 1; $i <= 21; $i++) {
            $ids[] = $id = $this->product("카드 {$i}");
            $this->database->table('wishlist_items')->insert(['member_id' => $this->memberId, 'product_id' => $id, 'created_at' => date('Y-m-d H:i:s', strtotime('2026-12-01') + $i)]);
        }

        $first = $this->wishlist->page($this->memberId, 1);
        $this->assertSame([21, 1, 2], [$first['total'], $first['page'], $first['pages']]);
        $this->assertSame(array_slice(array_reverse($ids), 0, 20), array_map('intval', array_column($first['items'], 'id')));

        // 마지막 쪽의 하나 남은 찜을 빼고 돌아와도 빈 쪽이 아니라 있는 마지막 쪽을 본다
        $last = $this->wishlist->page($this->memberId, 99);
        $this->assertSame([2, [$ids[0]]], [$last['page'], array_map('intval', array_column($last['items'], 'id'))]);
        $this->assertSame([], $this->wishlist->page($this->otherId, 1)['items']);
    }

    // ----- 찜하기·빼기 요청 -----

    public function test_guest_goes_to_login_and_comes_back_to_the_page(): void
    {
        $a = $this->product('카드 A');

        $this->assertGoesTo('/login.php?return=' . rawurlencode("/products/{$a}") . '&reason=wish', $this->send($a, ['action' => 'add', 'return' => "/products/{$a}"]));
        $this->assertSame(0, $this->database->table('wishlist_items')->countAllResults());

        $this->assertStringEndsWith('/login.php?return=%2Fwishlist', $this->get('wishlist')->response()->getHeaderLine('Location'));
    }

    public function test_result_returns_to_the_page_the_member_was_on(): void
    {
        $this->login();
        $a = $this->product('카드 A');

        // 상세·찜 목록은 맨 위의 안내로, 상품 목록은 여러 개를 이어서 찜하도록 그 상품 자리로
        $this->assertGoesTo("/products/{$a}?wish=added", $this->send($a, ['action' => 'add', 'return' => "/products/{$a}"]));
        $this->assertGoesTo("/products?category=gpu&page=2&wish=added#p{$a}", $this->send($a, ['action' => 'add', 'return' => '/products?category=gpu&page=2&wish=removed']));
        $this->assertSame([$a], $this->wished($this->memberId));
        $this->assertGoesTo('/wishlist?page=2&wish=removed', $this->send($a, ['action' => 'remove', 'return' => '/wishlist?page=2']));
        $this->assertSame([], $this->wished($this->memberId));
    }

    public function test_bad_requests_change_nothing(): void
    {
        $this->login();
        $a      = $this->product('카드 A');
        $hidden = $this->product('숨긴 카드', 5, 'hidden');

        $this->assertGoesTo('/products?wish=unavailable', $this->send($hidden, ['action' => 'add', 'return' => '/products']));
        $this->assertGoesTo('/products?wish=unavailable', $this->send('99999999999999999999', ['action' => 'add', 'return' => '/products']));
        $this->assertGoesTo('/products?wish=unknown', $this->send($a, ['action' => ['add'], 'return' => '/products']));
        $this->assertGoesTo('/products?wish=unknown', $this->send($a, ['return' => '/products']));
        // 다른 사이트·관리자 주소는 상품 목록으로 바꾼다
        foreach (['https://evil.test/', '//evil.test', '/wishlist/../admin', '/admin', ['/wishlist']] as $return) {
            $this->assertGoesTo('/products?wish=removed#p' . $a, $this->send($a, ['action' => 'remove', 'return' => $return]));
        }
        $this->assertSame([], $this->wished($this->memberId));

        $this->expectException(SecurityException::class);
        $this->post("products/{$a}/wish", ['action' => 'add']);
    }

    // ----- 화면 -----

    public function test_detail_and_list_show_whether_it_is_wished(): void
    {
        $a = $this->product('카드 A');
        $b = $this->product('카드 B');

        // 비로그인도 버튼은 보인다 (누르면 로그인 화면)
        $this->assertStringContainsString('카드 A 찜하기', $this->page("products/{$a}"));

        $this->login();
        $this->wishlist->add($this->memberId, $a);
        $detail = $this->page("products/{$a}");
        $this->assertStringContainsString('카드 A 찜 빼기', $detail);
        // 상세의 하트는 수량보다 앞이고 글자가 없다 (이름은 aria-label로만, 사용자 결정 2026-12-15)
        $this->assertSame(1, preg_match('#<form class="wish-form".*?</form>#s', $detail, $form, PREG_OFFSET_CAPTURE));
        $this->assertSame('', trim(strip_tags($form[0][0])));
        $this->assertLessThan(strpos($detail, 'id="quantity"'), $form[0][1]);

        $list = $this->page('products');
        $this->assertStringContainsString("id=\"p{$a}\"", $list);
        $this->assertStringContainsString('카드 A 찜 빼기', $list);
        $this->assertStringContainsString('카드 B 찜하기', $list);
        $this->assertStringNotContainsString('카드 B 찜 빼기', $list);

        // 안내 문구는 정해 둔 코드만
        $this->assertStringContainsString('찜했습니다.', $this->page("products/{$b}?wish=added"));
        $this->assertStringNotContainsString('flash-', $this->page("products/{$b}?wish=%3Cscript%3E"));
    }

    public function test_wishlist_page_shows_current_price_stock_and_discontinued(): void
    {
        $this->login();
        $this->assertStringContainsString('찜한 상품이 없습니다.', $this->page('wishlist'));

        $deal    = $this->product('특가 <b>카드</b>');
        $soldOut = $this->product('품절 카드', 0);
        $gone    = $this->product('단종 카드');
        $now     = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $deal, 'deal_price' => 77000, 'starts_at' => date('Y-m-d H:i:s', time() - 60),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ([$deal, $soldOut, $gone] as $id) {
            $this->wishlist->add($this->memberId, $id);
        }
        $this->hide($gone);

        $raw = (string) $this->get('wishlist')->getBody();
        $this->assertStringNotContainsString('<b>', $raw);   // 상품 이름은 이스케이프

        $body = html_entity_decode($raw);
        $this->assertStringContainsString('77,000', $body);
        $this->assertStringContainsString("action=\"/products/{$deal}/cart\"", $body);
        $this->assertStringContainsString("href=\"/products/{$soldOut}\"", $body);
        $this->assertStringNotContainsString("action=\"/products/{$soldOut}/cart\"", $body);

        // 판매 중지: 이름과 "판매 중지"는 남고 링크·담기는 없으며, 뺄 수 있다
        $this->assertStringContainsString('단종 카드', $body);
        $this->assertStringContainsString('판매 중지', $body);
        $this->assertStringNotContainsString("href=\"/products/{$gone}\"", $body);
        $this->assertStringNotContainsString("action=\"/products/{$gone}/cart\"", $body);
        $this->assertGoesTo('/wishlist?wish=removed', $this->send($gone, ['action' => 'remove', 'return' => '/wishlist']));
        $this->assertSame([$deal, $soldOut], $this->wished($this->memberId));
    }

    /** 찜 목록에서 담으면 찜 목록으로 돌아와 담기 안내를 본다 */
    public function test_cart_button_returns_to_the_wishlist(): void
    {
        $this->login();
        $a      = $this->product('카드 A');
        $result = $this->post("products/{$a}/cart", ['quantity' => '1', 'return' => '/wishlist', 'csrf_test_name' => service('security')->getHash()]);

        $this->assertGoesTo('/wishlist?cart=added', $result);
        $this->assertStringContainsString('장바구니 보기', $this->page('wishlist?cart=added'));
    }
}
