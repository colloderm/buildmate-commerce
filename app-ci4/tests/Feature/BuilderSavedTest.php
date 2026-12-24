<?php

namespace Tests\Feature;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 견적 저장·공유·내 견적·바로 주문 화면 (5단계 Task 10). 구현보다 먼저 썼다. 저장 규칙 자체는 Tests\Services\BuildsTest.
 *
 * - 저장: 로그인 회원만 (비로그인은 로그인 화면으로, 돌아오면 다시 누름), 저장하면 공유 화면으로
 * - 공유 화면 /builder/s/{토큰}: 로그인 없이 읽기, 없는 토큰·번호 주소는 404, 숨김이 된 부품은 빈칸 + 안내, 이름은 이스케이프
 * - 내 견적 /builder/saved: 로그인 필요, 내 것만, 삭제는 내 것만 (남의 견적은 404)
 * - 바로 주문: 다 담기면 /checkout, 하나라도 못 담으면 견적 화면에 이유 + "주문서로 가기"
 */
final class BuilderSavedTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private int $me;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);
        $this->me    = $this->member('me@test.local');
        $this->other = $this->member('other@test.local');
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function member(string $email): int
    {
        $now = date('Y-m-d H:i:s');
        db_connect()->table('members')->insert(['email' => $email, 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT), 'name' => '회원', 'created_at' => $now, 'updated_at' => $now]);

        return (int) db_connect()->insertID();
    }

    private function login(string $email = 'me@test.local'): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt($email, 'pass1234!'));
    }

    private function product(string $name): int
    {
        return (int) db_connect()->table('products')->select('id')->like('name', $name, 'after')->get()->getRow()->id;
    }

    /** 문제 없는 견적 (인텔 CPU + Z790 + DDR5) */
    private function parts(): array
    {
        return ['cpu' => $this->product('코어 i5-14400F'), 'mainboard' => $this->product('PRIME Z790-P D5'), 'memory' => $this->product('DDR5-5600 16GB')];
    }

    private function saveFor(int $memberId, string $name, array $parts): array
    {
        return service('builds')->save($memberId, $name, array_map('strval', $parts));
    }

    private function send(string $path, array $fields): TestResponse
    {
        return $this->post($path, array_map('strval', $fields) + ['csrf_test_name' => service('security')->getHash()]);
    }

    private static function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function location(TestResponse $result): string
    {
        return $result->response()->getHeaderLine('Location');
    }

    private function cartRows(): int
    {
        return db_connect()->table('cart_items')->where('member_id', $this->me)->countAllResults();
    }

    // ----- 저장 -----

    public function test_builder_offers_save_to_members_and_login_to_guests(): void
    {
        $query = http_build_query($this->parts());

        $guest = self::body($this->get("/builder?{$query}"));
        $this->assertStringNotContainsString('action="/builder/save"', $guest);
        $this->assertStringContainsString('href="/login.php?return=' . rawurlencode("/builder?{$query}") . '&reason=build"', $guest);

        $this->login();
        $member = self::body($this->get("/builder?{$query}"));
        $this->assertStringContainsString('action="/builder/save"', $member);
        $this->assertStringContainsString('name="name"', $member);
    }

    public function test_save_goes_to_the_shared_page(): void
    {
        $this->login();
        $result = $this->send('/builder/save', $this->parts() + ['name' => '사무용 <b>견적</b>']);

        $result->assertStatus(303);
        $build = db_connect()->table('builds')->where('member_id', $this->me)->get()->getRowArray();
        $this->assertSame('사무용 <b>견적</b>', $build['name']);
        $this->assertStringEndsWith("/builder/s/{$build['share_token']}?saved=1", self::location($result));

        $raw = (string) $this->get("/builder/s/{$build['share_token']}?saved=1")->getBody();
        $this->assertStringNotContainsString('<b>견적</b>', $raw, '이름은 사람이 쓴 글: 이스케이프');
        $body = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('견적을 저장했습니다', $body);
        $this->assertStringContainsString("/builder/s/{$build['share_token']}", $body);
    }

    public function test_rejected_save_returns_to_the_builder_with_the_reason(): void
    {
        $this->login();
        $result = $this->send('/builder/save', $this->parts() + ['name' => str_repeat('가', 51)]);

        $this->assertStringEndsWith('/builder?' . http_build_query($this->parts() + ['save' => 'name']), self::location($result));
        $this->assertStringContainsString('견적 이름은 50자까지 쓸 수 있습니다.', self::body($this->get('/builder?' . http_build_query($this->parts() + ['save' => 'name']))));
        $this->assertSame(0, db_connect()->table('builds')->countAllResults());
    }

    /** 글자가 아닌 바이트(깨진 UTF-8)나 NUL이 든 POST는 DB까지 가지 않고 400 (CleanInputFilter, 14단계) */
    public function test_a_name_with_broken_characters_is_a_bad_request(): void
    {
        $this->login();

        foreach (["\xff\xfe", "견적\0"] as $name) {
            $this->send('/builder/save', $this->parts() + ['name' => $name])->assertStatus(400);
        }
        $this->assertSame(0, db_connect()->table('builds')->countAllResults());
    }

    public function test_guest_save_goes_to_login(): void
    {
        $result = $this->send('/builder/save', $this->parts() + ['name' => '견적']);

        $this->assertStringEndsWith('/login.php?return=' . rawurlencode('/builder?' . http_build_query($this->parts())) . '&reason=build', self::location($result));
        $this->assertSame(0, db_connect()->table('builds')->countAllResults());
    }

    // ----- 공유 화면 -----

    public function test_shared_page_opens_without_login(): void
    {
        $parts = $this->parts();
        $saved = $this->saveFor($this->other, '남이 공유한 견적', $parts);

        $result = $this->get("/builder/s/{$saved['token']}");
        $result->assertStatus(200);
        $body = self::body($result);
        $this->assertStringContainsString('남이 공유한 견적', $body);
        $this->assertStringContainsString('코어 i5-14400F', $body);
        $this->assertStringContainsString('문제 없음', $body);
        $this->assertStringContainsString('href="/builder?' . http_build_query($parts) . '"', $body, '이 견적으로 시작');
        $this->assertStringContainsString('action="/builder/cart"', $body);
        $this->assertStringContainsString('name="then" value="checkout"', $body, '바로 주문');
        $this->assertStringContainsString('장바구니에 다른 상품이 있으면 주문서에 함께 나옵니다', $body);
    }

    public function test_unknown_token_and_number_address_are_404(): void
    {
        $saved = $this->saveFor($this->me, '견적', $this->parts());

        // 쇼핑몰 머리글이 있는 404 화면 (BaseController::shopNotFound, 상품 상세와 같음)
        foreach (["/builder/s/{$saved['id']}", '/builder/s/' . str_repeat('A', 22), "/builder/s/{$saved['token']}x"] as $path) {
            $result = $this->get($path);
            $result->assertStatus(404);
            $this->assertStringContainsString('찾는 견적이 없습니다', self::body($result));
        }
    }

    public function test_hidden_part_in_a_saved_build_is_left_empty_with_a_notice(): void
    {
        $saved = $this->saveFor($this->me, '견적', $this->parts());
        db_connect()->table('products')->where('id', $this->parts()['memory'])->update(['status' => 'hidden']);

        $body = self::body($this->get("/builder/s/{$saved['token']}"));
        $this->assertStringContainsString('고른 메모리는 지금 판매하지 않는 상품이라 뺐습니다', $body);
        $this->assertStringNotContainsString('DDR5-5600 16GB', $body);
    }

    // ----- 내 견적 -----

    public function test_saved_list_shows_only_my_builds(): void
    {
        $this->saveFor($this->me, '내 게임용', $this->parts());
        $this->saveFor($this->other, '남의 사무용', $this->parts());
        $this->login();

        $body = self::body($this->get('/builder/saved'));
        $this->assertStringContainsString('내 게임용', $body);
        $this->assertStringNotContainsString('남의 사무용', $body);
        $this->assertStringContainsString('1/50', $body);
    }

    public function test_saved_list_needs_login(): void
    {
        $result = $this->get('/builder/saved');

        $this->assertStringContainsString('/login.php?return=' . rawurlencode('/builder/saved'), self::location($result));
    }

    public function test_only_my_build_can_be_deleted(): void
    {
        $mine   = $this->saveFor($this->me, '내 견적', $this->parts());
        $theirs = $this->saveFor($this->other, '남의 견적', $this->parts());
        $this->login();

        $this->send("/builder/saved/{$theirs['id']}/delete", [])->assertStatus(404);
        $this->assertNotNull(service('builds')->byToken($theirs['token']));

        $result = $this->send("/builder/saved/{$mine['id']}/delete", []);
        $this->assertStringEndsWith('/builder/saved?deleted=1', self::location($result));
        $this->assertNull(service('builds')->byToken($mine['token']));
    }

    // ----- 바로 주문 -----

    public function test_order_now_adds_the_build_and_opens_checkout(): void
    {
        $this->login();
        $result = $this->send('/builder/cart', $this->parts() + ['then' => 'checkout']);

        $result->assertStatus(303);
        $this->assertStringEndsWith('/checkout', self::location($result));
        $this->assertSame(3, $this->cartRows());
    }

    public function test_order_now_stops_when_a_part_is_refused(): void
    {
        $this->login();
        $parts  = $this->parts() + ['case' => $this->product('LANCOOL 216')];   // 품절
        $result = $this->send('/builder/cart', $parts + ['then' => 'checkout']);

        $done = '/builder?' . http_build_query($parts + ['cart' => 'done', 'added' => 3, 'skip' => ['case' => 'sold_out'], 'then' => 'checkout']);
        $this->assertStringEndsWith($done, self::location($result));
        $body = self::body($this->get($done));
        $this->assertStringContainsString('담지 못한 부품: 케이스(품절)', $body);
        $this->assertStringContainsString('href="/checkout"', $body, '그래도 주문서로 갈 수 있게');
    }

    public function test_guest_order_now_comes_back_to_checkout_after_login(): void
    {
        $parts  = $this->parts();
        $query  = http_build_query($parts);
        $result = $this->send('/builder/cart', $parts + ['then' => 'checkout']);
        $this->assertStringEndsWith('/login.php?return=' . rawurlencode("/builder?{$query}&cart=resume&then=checkout") . '&reason=cart', self::location($result));

        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        $this->login();
        service('superglobals')->setCookie('bm_build_cart', $query);
        $back = $this->get("/builder?{$query}&cart=resume&then=checkout");
        service('superglobals')->unsetCookie('bm_build_cart');

        $this->assertStringEndsWith('/checkout', self::location($back));
        $this->assertSame(3, $this->cartRows());
    }
}
