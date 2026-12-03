<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;

/**
 * 주문서 제출 → 모의 결제창 → 결과 화면 (3단계 Task 5). 서비스 규칙은 Tests\Services\CheckoutServiceTest가 확인하고,
 * 여기서는 웹 경계를 확인한다:
 * - CSRF 토큰 없는 POST는 거부 (주문 안 생김)
 * - 입력 형식 오류·주문 거부는 주문서를 다시 보여 주며 이유와 입력값을 남김
 * - 성공하면 결제창 → 승인·실패 → 결과 화면
 * - 남의 주문 번호로는 결제창·결과 화면 모두 404
 */
final class CheckoutPaymentTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        foreach (['buyer', 'other'] as $name) {
            $this->database->table('members')->insert([
                'email' => "{$name}@test.local", 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
                'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $this->memberId = (int) $this->database->table('members')->select('id')->where('email', 'buyer@test.local')->get()->getRow()->id;

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => '테스트 그래픽카드', 'brand' => '테스트',
            'price' => 100000, 'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
        $this->database->table('cart_items')->insert([
            'member_id' => $this->memberId, 'product_id' => $this->productId, 'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function login(string $email = 'buyer@test.local'): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt($email, 'pass1234!'));
    }

    /**
     * 화면의 csrf_field()가 넣어 주는 토큰을 그대로 보낸다 (브라우저가 폼을 제출하는 것과 같다).
     * 테스트에서는 CSRF 검사 객체가 요청 사이에 새로 만들어지지 않으므로, 그 객체가 기억하는 토큰을 꺼내 쓴다.
     */
    private function postWithCsrf(string $path, array $fields): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function orderFields(array $override = []): array
    {
        return $override + [
            'order_key' => str_repeat('a', 64), 'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000',
            'address' => '가상시 부품구 1 (시뮬레이션)', 'points_used' => '0', 'items_total' => '100000',
        ];
    }

    private function countRows(string $table): int
    {
        return $this->database->table($table)->countAllResults();
    }

    private function body(TestResponse $result): string
    {
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조로 바뀌어 있어 풀어서 비교한다
        return html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 주문을 만들고 결제창 주소의 주문 번호를 돌려준다 */
    private function placeOrder(): string
    {
        $this->login();
        $this->postWithCsrf('checkout', $this->orderFields());

        return $this->database->table('orders')->select('order_no')->get()->getRow()->order_no;
    }

    /** CSRF 토큰 없이 보낸 주문은 거부되고 주문이 생기지 않는다 (다른 사이트가 몰래 결제를 보내는 공격) */
    public function test_post_without_csrf_token_is_rejected(): void
    {
        $this->login();

        try {
            $result = $this->post('checkout', $this->orderFields());
            $this->assertNotSame(302, $result->response()->getStatusCode());
        } catch (\CodeIgniter\Security\Exceptions\SecurityException) {
            // 테스트 환경에서는 CSRF 거부가 예외로 올라온다 (운영에서는 403 화면)
        }

        $this->assertSame(0, $this->countRows('orders'));
    }

    /** 주문하면 결제창(/checkout/pay/주문번호)으로 간다 */
    public function test_post_creates_order_and_redirects_to_payment(): void
    {
        $this->login();

        $result = $this->postWithCsrf('checkout', $this->orderFields());

        $orderNo = $this->database->table('orders')->select('order_no')->get()->getRow()->order_no;
        $result->assertRedirectTo("/checkout/pay/{$orderNo}");
    }

    /** 입력 형식이 틀리면 주문서를 다시 보여 준다: 이유 + 입력한 값 유지, 주문은 없음 */
    public function test_invalid_input_shows_form_again_with_errors(): void
    {
        $this->login();

        $result = $this->postWithCsrf('checkout', $this->orderFields(['receiver_phone' => '전화번호', 'receiver_name' => '새 이름']));

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('연락처는 숫자와 하이픈(-)으로', $body);
        $this->assertStringContainsString('value="새 이름"', $body);
        $this->assertSame(0, $this->countRows('orders'));
    }

    /** 주문서를 연 뒤 금액이 바뀌었으면(서비스가 거부) 이유와 함께 주문서를 다시 보여 준다 */
    public function test_rejected_order_shows_reason(): void
    {
        $this->login();

        $result = $this->postWithCsrf('checkout', $this->orderFields(['items_total' => '90000']));

        $result->assertStatus(422);
        $this->assertStringContainsString('장바구니나 가격이 바뀌었습니다', $this->body($result));
        $this->assertSame(0, $this->countRows('orders'));
    }

    /** 결제창: 주문 번호와 결제 금액, 결제·실패 버튼 */
    public function test_payment_page_shows_amount(): void
    {
        $orderNo = $this->placeOrder();

        $result = $this->get("checkout/pay/{$orderNo}");

        $result->assertStatus(200);
        $body = $this->body($result);
        $this->assertStringContainsString($orderNo, $body);
        $this->assertStringContainsString('100,000', $body);
        $this->assertStringContainsString('value="approve"', $body);
        $this->assertStringContainsString('value="fail"', $body);
    }

    /** 결제 → 결과 화면에 결제 완료 */
    public function test_approve_shows_completed_order(): void
    {
        $orderNo = $this->placeOrder();

        $result = $this->postWithCsrf("checkout/pay/{$orderNo}", ['outcome' => 'approve']);
        $result->assertRedirectTo("/checkout/complete/{$orderNo}");

        $page = $this->get("checkout/complete/{$orderNo}");
        $this->assertStringContainsString('결제가 완료되었습니다', $this->body($page));
        $this->assertSame('approved', $this->database->table('payments')->get()->getRow()->status);
    }

    /** 결제창에서 실패 → 결과 화면에 실패 이유, 장바구니는 그대로 */
    public function test_fail_shows_reason_and_keeps_cart(): void
    {
        $orderNo = $this->placeOrder();

        $this->postWithCsrf("checkout/pay/{$orderNo}", ['outcome' => 'fail']);
        $page = $this->get("checkout/complete/{$orderNo}");

        $body = $this->body($page);
        $this->assertStringContainsString('결제하지 못했습니다', $body);
        $this->assertStringContainsString('잔액 부족', $body);
        $this->assertSame(1, $this->countRows('cart_items'));
    }

    /** 이미 끝난 결제의 결제창을 다시 열면 결과 화면으로 보낸다 (뒤로 가기로 두 번 결제 시도 방지) */
    public function test_finished_payment_page_redirects_to_result(): void
    {
        $orderNo = $this->placeOrder();
        $this->postWithCsrf("checkout/pay/{$orderNo}", ['outcome' => 'approve']);

        $result = $this->get("checkout/pay/{$orderNo}");

        $result->assertRedirectTo("/checkout/complete/{$orderNo}");
    }

    /** 남의 주문 번호로는 결제창·결과 화면·결제 요청 모두 404 */
    public function test_other_members_order_is_404(): void
    {
        $orderNo = $this->placeOrder();
        $this->login('other@test.local');

        // 테스트 환경에서는 404가 예외로 올라온다 (웹에서는 CI4가 404 화면으로 바꾼다)
        $requests = [
            'GET pay'      => fn () => $this->get("checkout/pay/{$orderNo}"),
            'GET complete' => fn () => $this->get("checkout/complete/{$orderNo}"),
            'POST pay'     => fn () => $this->postWithCsrf("checkout/pay/{$orderNo}", ['outcome' => 'approve']),
        ];
        foreach ($requests as $label => $request) {
            try {
                $request();
                $this->fail("404여야 함: {$label}");
            } catch (PageNotFoundException) {
                $this->assertSame('ready', $this->database->table('payments')->get()->getRow()->status, $label);
            }
        }
    }
}
