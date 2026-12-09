<?php

namespace Tests\Feature;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Services\EventLog;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 쇼핑몰 화면에서 이벤트가 기록되는 순간 (6단계 Task 1). 구현보다 먼저 썼다. 기록 규칙 자체는 Tests\Services\EventLogTest.
 *
 * - 방문자 쿠키 bm_vid: 처음 기록할 때 만들고 (HttpOnly, 1년), 리디렉트 응답에도 붙는다. 로그인 전후로 같은 값
 * - 상품 상세(404 제외) · 담기 성공 · 주문서 · 결제 승인(커밋된 것만, 다시 눌러도 1번) · 견적 저장 · 견적 화면의 호환성 문제
 * - 기록이 실패해도 화면은 그대로 동작
 */
final class EventTrackingTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private int $memberId;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);
        $now = date('Y-m-d H:i:s');
        db_connect()->table('members')->insert(['email' => 'me@test.local', 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT), 'name' => '회원', 'created_at' => $now, 'updated_at' => $now]);
        $this->memberId = (int) db_connect()->insertID();
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        service('superglobals')->unsetCookie(EventLog::COOKIE);
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function login(): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt('me@test.local', 'pass1234!'));
    }

    private function postWithCsrf(string $path, array $fields): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function product(string $name): int
    {
        return (int) db_connect()->table('products')->select('id')->like('name', $name, 'after')->get()->getRow()->id;
    }

    /** @return list<array<string, mixed>> */
    private function events(?string $type = null): array
    {
        $builder = db_connect()->table('events')->orderBy('id');
        if ($type !== null) {
            $builder->where('type', $type);
        }

        return $builder->get()->getResultArray();
    }

    /** 응답이 붙인 방문자 쿠키를 다음 요청에도 보낸다 (브라우저처럼). 붙인 값을 돌려준다 */
    private function keepVisitor(TestResponse $result): string
    {
        $cookie = $result->response()->getCookie(EventLog::COOKIE);
        $this->assertNotNull($cookie, '방문자 쿠키가 응답에 없음');
        service('superglobals')->setCookie(EventLog::COOKIE, $cookie->getValue());
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');

        return $cookie->getValue();
    }

    /** 소켓·메모리 규격이 안 맞는 견적 (문제 2개: 규칙 2개) */
    private function problemBuild(): array
    {
        return ['cpu' => $this->product('코어 i5-14400F'), 'mainboard' => $this->product('TUF GAMING B650-PLUS'), 'memory' => $this->product('DDR4-3200')];
    }

    // ----- 상품 상세 -----

    /** 처음 보는 방문자: 조회 1줄 + 방문자 쿠키(22자, HttpOnly, 약 1년) */
    public function test_product_view_records_event_and_sets_visitor_cookie(): void
    {
        $id = $this->product('지포스 RTX 4060 Ti');

        $result = $this->get("/products/{$id}");

        $result->assertOK();
        $cookie = $result->response()->getCookie(EventLog::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue(EventLog::isVisitorId($cookie->getValue()));
        $this->assertTrue($cookie->isHTTPOnly());
        $this->assertEqualsWithDelta(time() + 365 * 86400, $cookie->getExpiresTimestamp(), 120);

        $rows = $this->events('product_view');
        $this->assertCount(1, $rows);
        $this->assertSame($cookie->getValue(), $rows[0]['visitor_id']);
        $this->assertSame((string) $id, (string) $rows[0]['product_id']);
        $this->assertNull($rows[0]['member_id']);
    }

    /** 쿠키를 가진 방문자가 새로고침: 쿠키를 다시 만들지 않고, 조회도 1줄 그대로 */
    public function test_refresh_keeps_visitor_and_counts_once(): void
    {
        $id      = $this->product('지포스 RTX 4060 Ti');
        $visitor = $this->keepVisitor($this->get("/products/{$id}"));

        $result = $this->get("/products/{$id}");
        $this->get("/products/{$id}");

        $this->assertNull($result->response()->getCookie(EventLog::COOKIE), '이미 있는 쿠키를 다시 보냄');
        $this->assertCount(1, $this->events('product_view'));
        $this->assertSame($visitor, $this->events()[0]['visitor_id']);
    }

    /** 없는 상품·숨김 상품(404)은 기록하지 않는다 */
    public function test_not_found_product_is_not_recorded(): void
    {
        $hidden = $this->product('지포스 RTX 4060 Ti');
        db_connect()->table('products')->where('id', $hidden)->update(['status' => 'hidden']);

        $this->get('/products/999999')->assertStatus(404);
        $this->get("/products/{$hidden}")->assertStatus(404);

        $this->assertSame([], $this->events());
    }

    // ----- 담기 -----

    /** 로그인 회원 담기 성공: 리디렉트 응답에도 쿠키가 붙고, 회원·상품·수량이 남는다. 로그인 전 쿠키와 같은 방문자 */
    public function test_cart_add_records_event_with_same_visitor_after_login(): void
    {
        $id      = $this->product('DDR5-5600 16GB');
        $visitor = $this->keepVisitor($this->get("/products/{$id}"));
        $this->login();

        $this->postWithCsrf("/products/{$id}/cart", ['quantity' => '2', 'return' => '/products'])->assertStatus(303);

        $rows = $this->events('cart_add');
        $this->assertCount(1, $rows);
        $this->assertSame($visitor, $rows[0]['visitor_id']);
        $this->assertSame((string) $this->memberId, (string) $rows[0]['member_id']);
        $this->assertSame(['quantity' => 2], json_decode($rows[0]['data'], true));
    }

    /** 쿠키 없이 바로 담기(첫 이벤트가 리디렉트): 리디렉트 응답에 쿠키가 붙는다 */
    public function test_first_event_on_redirect_sets_cookie(): void
    {
        $this->login();

        $result = $this->postWithCsrf('/products/' . $this->product('DDR5-5600 16GB') . '/cart', ['quantity' => '1', 'return' => '/products']);

        $result->assertStatus(303);
        $cookie = $result->response()->getCookie(EventLog::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame($cookie->getValue(), $this->events('cart_add')[0]['visitor_id']);
    }

    /** 담기가 거부되면(재고 초과) 기록하지 않는다 */
    public function test_rejected_cart_add_is_not_recorded(): void
    {
        $this->login();

        $this->postWithCsrf('/products/' . $this->product('DDR5-5600 16GB') . '/cart', ['quantity' => '100000', 'return' => '/products']);

        $this->assertSame([], $this->events('cart_add'));
    }

    /** 견적 전체 담기: 담긴 부품마다 1줄 (한 요청 안에서 방문자 번호는 하나) */
    public function test_build_cart_records_each_added_part(): void
    {
        $this->login();
        $parts = ['cpu' => $this->product('코어 i5-14400F'), 'mainboard' => $this->product('PRIME Z790-P D5')];

        $this->postWithCsrf('/builder/cart', $parts)->assertStatus(303);

        $rows = $this->events('cart_add');
        $this->assertCount(2, $rows);
        $this->assertSame(array_values($parts), array_map('intval', array_column($rows, 'product_id')));
        $this->assertSame($rows[0]['visitor_id'], $rows[1]['visitor_id']);
    }

    // ----- 주문서·결제 -----

    /** 주문서가 그려지면 1줄, 빈 장바구니로 돌려보낼 때는 기록하지 않는다 */
    public function test_checkout_enter_only_when_form_is_shown(): void
    {
        $this->login();
        $this->get('/checkout')->assertRedirectTo('/cart.php');
        $this->assertSame([], $this->events('checkout_enter'));

        $this->postWithCsrf('/products/' . $this->product('DDR5-5600 16GB') . '/cart', ['quantity' => '1', 'return' => '/products']);
        Services::resetSingle('response');
        $this->get('/checkout')->assertOK();

        $this->assertCount(1, $this->events('checkout_enter'));
    }

    /** 결제 승인: 1줄(주문 번호), 다시 눌러도 그대로 1줄 / 결제 실패는 0줄 */
    public function test_payment_approved_recorded_once_and_not_on_fail(): void
    {
        $this->login();
        $orderNo = $this->placeOrder();
        $orderId = (int) db_connect()->table('orders')->select('id')->where('order_no', $orderNo)->get()->getRow()->id;

        $this->postWithCsrf("/checkout/pay/{$orderNo}", ['outcome' => 'approve']);
        $this->postWithCsrf("/checkout/pay/{$orderNo}", ['outcome' => 'approve']);

        $rows = $this->events('payment_approved');
        $this->assertCount(1, $rows);
        $this->assertSame((string) $orderId, (string) $rows[0]['order_id']);

        $failed = $this->placeOrder();
        $this->postWithCsrf("/checkout/pay/{$failed}", ['outcome' => 'fail']);
        $this->assertCount(1, $this->events('payment_approved'));
    }

    /** 승인 뒤 처리 실패로 망취소된 결제(적립금이 그사이 모자람)는 기록하지 않는다 */
    public function test_cancelled_payment_is_not_recorded(): void
    {
        $this->login();
        $orderNo = $this->placeOrder();
        // 주문이 쓰겠다고 한 적립금을 회원이 갖고 있지 않게: 승인 트랜잭션 안에서 적립금 사용이 실패 → 롤백 + 망취소
        db_connect()->table('orders')->where('order_no', $orderNo)->update(['points_used' => 1000]);

        $this->postWithCsrf("/checkout/pay/{$orderNo}", ['outcome' => 'approve']);

        $this->assertSame('failed', db_connect()->table('payments')->select('status')->get()->getRow()->status);
        $this->assertSame([], $this->events('payment_approved'));
    }

    /** 장바구니에 상품 하나를 담고 주문을 만든다 → 주문 번호 */
    private function placeOrder(): string
    {
        $id    = $this->product('DDR5-5600 16GB');
        $price = (int) db_connect()->table('products')->select('price')->where('id', $id)->get()->getRow()->price;
        db_connect()->table('cart_items')->where('member_id', $this->memberId)->delete();
        $now = date('Y-m-d H:i:s');
        db_connect()->table('cart_items')->insert(['member_id' => $this->memberId, 'product_id' => $id, 'quantity' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $before = db_connect()->table('orders')->countAllResults();

        $this->postWithCsrf('/checkout', [
            'order_key' => bin2hex(random_bytes(32)), 'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000',
            'address' => '가상시 부품구 1 (시뮬레이션)', 'points_used' => '0', 'items_total' => (string) $price,
        ]);
        $this->assertSame($before + 1, db_connect()->table('orders')->countAllResults(), '주문이 만들어지지 않음');

        return db_connect()->table('orders')->select('order_no')->orderBy('id', 'DESC')->get()->getRow()->order_no;
    }

    // ----- 견적 -----

    /** 견적 저장: 견적 번호와 부품 번호 목록 */
    public function test_build_save_records_build_and_products(): void
    {
        $this->login();
        $parts = ['cpu' => $this->product('코어 i5-14400F'), 'mainboard' => $this->product('PRIME Z790-P D5')];

        $this->postWithCsrf('/builder/save', $parts + ['name' => '내 견적'])->assertStatus(303);

        $rows    = $this->events('build_save');
        $buildId = (int) db_connect()->table('builds')->select('id')->get()->getRow()->id;
        $this->assertCount(1, $rows);
        $this->assertSame(['build_id' => $buildId, 'products' => array_values($parts)], json_decode($rows[0]['data'], true));
    }

    /** 견적 화면에 문제가 보이면 문제마다 1줄(규칙 + 부품), 새로고침해도 그대로. 문제 없는 견적은 0줄 */
    public function test_build_problem_recorded_per_problem_once(): void
    {
        $parts = $this->problemBuild();

        $this->keepVisitor($this->get('/builder?' . http_build_query($parts)));
        $this->get('/builder?' . http_build_query($parts));

        $rows = $this->events('build_problem');
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $data = json_decode($row['data'], true);
            $this->assertIsInt($data['rule']);
            $this->assertContains($parts['mainboard'], $data['products']);
        }

        $this->get('/builder?' . http_build_query(['cpu' => $parts['cpu'], 'mainboard' => $this->product('PRIME Z790-P D5')]));
        $this->assertCount(2, $this->events('build_problem'));
    }

    // ----- 기록 실패 -----

    /** events 표를 쓸 수 없어도 상품 상세·담기는 정상 */
    public function test_pages_work_when_recording_fails(): void
    {
        $this->login();
        $id = $this->product('DDR5-5600 16GB');
        db_connect()->query('RENAME TABLE events TO events_off');
        try {
            $this->get("/products/{$id}")->assertOK();
            $this->postWithCsrf("/products/{$id}/cart", ['quantity' => '1', 'return' => '/products'])->assertStatus(303);
        } finally {
            db_connect()->query('RENAME TABLE events_off TO events');
        }

        $this->assertSame(1, db_connect()->table('cart_items')->where('product_id', $id)->countAllResults());
    }
}
