<?php

namespace Tests\Feature;

use App\Services\OrderStatus;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;

/**
 * 주문 내역·주문 상세·부분 취소·구매 확정 화면 (3단계 Task 7). 돈·재고 규칙은 Tests\Services\OrderCancellationTest가 확인하고,
 * 여기서는 웹 경계를 확인한다:
 * - 비로그인은 레거시 로그인으로
 * - 목록에는 내 주문만, 남의 주문 상세는 404
 * - 취소·확정은 POST + CSRF, 끝나면 303으로 상세 화면에 돌아와 결과(환불액·적립액)를 보여 줌
 * - 할 수 없는 동작(배송중 취소)은 이유와 함께 상세 화면을 다시 보여 줌
 */
final class OrdersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private array $memberIds = [];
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
            $this->memberIds[$name] = (int) $this->database->insertID();
        }

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => '테스트 그래픽카드', 'brand' => '테스트',
            'price' => 100000, 'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function login(string $name = 'buyer'): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt("{$name}@test.local", 'pass1234!'));
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조로 바뀌어 있어 풀어서 비교한다
        return html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 이 회원이 그래픽카드 1개(100,000원)를 결제한 주문을 만든다 (실제 주문·결제 서비스 그대로) */
    private function paidOrder(string $name = 'buyer'): string
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('cart_items')->insert([
            'member_id' => $this->memberIds[$name], 'product_id' => $this->productId, 'quantity' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $receiver = ['name' => '받는이', 'phone' => '010-0000-0000', 'address' => '가상시 부품구 1 (시뮬레이션)'];
        $orderNo  = service('checkout')->placeOrder($this->memberIds[$name], bin2hex(random_bytes(32)), $receiver, 0, 100000);
        service('checkout')->approve($this->memberIds[$name], $orderNo);

        return $orderNo;
    }

    private function itemId(string $orderNo): int
    {
        return (int) $this->database->table('order_items oi')->select('oi.id')->join('orders o', 'o.id = oi.order_id')
            ->where('o.order_no', $orderNo)->get()->getRow()->id;
    }

    private function advanceTo(int $itemId, string $target): void
    {
        $path = [OrderStatus::PAID, OrderStatus::PREPARING, OrderStatus::SHIPPING, OrderStatus::DELIVERED];
        for ($i = 0; $path[$i] !== $target; $i++) {
            OrderStatus::transition($this->database, $itemId, $path[$i], $path[$i + 1], 'system', null);
        }
    }

    // ----- 목록·상세 -----

    /** 비로그인 → 레거시 로그인, 로그인 뒤 주문 내역으로 돌아오게 */
    public function test_guest_is_sent_to_legacy_login(): void
    {
        $this->get('orders')->assertRedirectTo('/login.php?return=%2Forders');
    }

    /** 목록에는 내 주문만 보인다 (주문 번호·상태·결제 금액) */
    public function test_list_shows_only_my_orders(): void
    {
        $mine   = $this->paidOrder('buyer');
        $theirs = $this->paidOrder('other');
        $this->login();

        $body = $this->body($this->get('orders'));

        $this->assertStringContainsString($mine, $body);
        $this->assertStringNotContainsString($theirs, $body);
        $this->assertStringContainsString('결제완료', $body);
        $this->assertStringContainsString('100,000', $body);
    }

    /** 아주 큰 쪽 번호도 오류 없이 빈 목록 (6단계 Task 7) */
    public function test_huge_page_number_is_an_empty_list(): void
    {
        $orderNo = $this->paidOrder('buyer');
        $this->login();

        $result = $this->get('orders?page=99999999999999999999');

        $result->assertStatus(200);
        $this->assertStringNotContainsString($orderNo, $this->body($result));
    }

    /** 상세: 주문 상품마다 상태와 "취소" 버튼(결제완료일 때) */
    public function test_detail_shows_items_with_cancel_button(): void
    {
        $orderNo = $this->paidOrder();
        $this->login();

        $result = $this->get("orders/{$orderNo}");

        $result->assertStatus(200);
        $body = $this->body($result);
        $this->assertStringContainsString('테스트 그래픽카드', $body);
        $this->assertStringContainsString("/orders/{$orderNo}/items/{$this->itemId($orderNo)}/cancel", $body);
        $this->assertStringNotContainsString('/confirm"', $body);
    }

    /** 남의 주문 상세는 404 */
    public function test_other_members_order_is_not_found(): void
    {
        $orderNo = $this->paidOrder('other');
        $this->login();

        $this->expectException(PageNotFoundException::class);
        $this->get("orders/{$orderNo}");
    }

    // ----- 취소·확정 -----

    /** 취소: 303으로 상세에 돌아오고, 환불 금액과 바뀐 상태를 보여 준다 */
    public function test_cancel_redirects_and_shows_refund(): void
    {
        $orderNo = $this->paidOrder();
        $itemId  = $this->itemId($orderNo);
        $this->login();

        $result = $this->postWithCsrf("orders/{$orderNo}/items/{$itemId}/cancel");

        $result->assertRedirectTo("/orders/{$orderNo}?cancelled={$itemId}");
        $this->assertSame(303, $result->response()->getStatusCode());
        $body = $this->body($this->get("orders/{$orderNo}?cancelled={$itemId}"));
        $this->assertStringContainsString('취소했습니다', $body);
        $this->assertStringContainsString('100,000원 환불', $body);
        $this->assertStringNotContainsString('사유:', $body);   // 고객 본인 취소는 사유 줄이 없다 (자기가 한 일)
        $this->assertSame('cancelled', $this->database->table('order_items')->where('id', $itemId)->get()->getRow()->status);
    }

    /** 관리자가 환불한 줄 (4단계 Task 4): 고객 상세에 환불 금액과 관리자가 적은 사유가 보인다 (관리자 폼의 "고객 주문 상세에 보임" 약속) */
    public function test_admin_refund_shows_reason_to_customer(): void
    {
        $orderNo = $this->paidOrder();
        $itemId  = $this->itemId($orderNo);
        $this->advanceTo($itemId, OrderStatus::DELIVERED);
        $adminId = \Config\Services::adminAccounts(false)->create(null, 'owner@test.local', '대표', 'owner', 'admin-pass-1234');
        service('orders')->refundByAdmin($adminId, $itemId, '반품 입고 확인', false);
        $this->login();

        $body = $this->body($this->get("orders/{$orderNo}"));

        $this->assertStringContainsString('100,000원 환불', $body);
        $this->assertStringContainsString('사유: 반품 입고 확인', $body);
    }

    /** CSRF 토큰 없는 취소는 거부, 상태 그대로 */
    public function test_cancel_without_csrf_is_rejected(): void
    {
        $orderNo = $this->paidOrder();
        $itemId  = $this->itemId($orderNo);
        $this->login();

        try {
            $this->post("orders/{$orderNo}/items/{$itemId}/cancel");
        } catch (\CodeIgniter\Security\Exceptions\SecurityException) {
            // 테스트 환경에서는 CSRF 거부가 예외로 올라온다 (운영에서는 403 화면)
        }

        $this->assertSame('paid', $this->database->table('order_items')->where('id', $itemId)->get()->getRow()->status);
    }

    /** 배송중 취소는 이유와 함께 상세를 다시 보여 준다 (422) */
    public function test_shipping_cancel_shows_reason(): void
    {
        $orderNo = $this->paidOrder();
        $itemId  = $this->itemId($orderNo);
        $this->advanceTo($itemId, OrderStatus::SHIPPING);
        $this->login();

        $result = $this->postWithCsrf("orders/{$orderNo}/items/{$itemId}/cancel");

        $result->assertStatus(422);
        $this->assertStringContainsString('배송', $this->body($result));
        $this->assertSame('shipping', $this->database->table('order_items')->where('id', $itemId)->get()->getRow()->status);
    }

    /** 배송완료 → "구매 확정" 버튼, 확정하면 적립 금액(1%)을 보여 준다 */
    public function test_confirm_redirects_and_shows_earned_points(): void
    {
        $orderNo = $this->paidOrder();
        $itemId  = $this->itemId($orderNo);
        $this->advanceTo($itemId, OrderStatus::DELIVERED);
        $this->login();
        $this->assertStringContainsString("/orders/{$orderNo}/items/{$itemId}/confirm", $this->body($this->get("orders/{$orderNo}")));

        $result = $this->postWithCsrf("orders/{$orderNo}/items/{$itemId}/confirm");

        $result->assertRedirectTo("/orders/{$orderNo}?confirmed={$itemId}");
        $body = $this->body($this->get("orders/{$orderNo}?confirmed={$itemId}"));
        $this->assertStringContainsString('1,000원 적립', $body);
        $this->assertStringContainsString('구매확정', $body);
    }

    // ----- 리뷰 (3단계 Task 8) -----

    /** 구매 확정한 줄에만 "리뷰 쓰기"(레거시 화면으로). 리뷰를 쓴 뒤에는 버튼 대신 "리뷰를 썼습니다" */
    public function test_confirmed_item_links_to_review_until_written(): void
    {
        $orderNo = $this->paidOrder();
        $itemId  = $this->itemId($orderNo);
        $this->advanceTo($itemId, OrderStatus::DELIVERED);
        $this->login();
        $this->assertStringNotContainsString('/review_write.php', $this->body($this->get("orders/{$orderNo}")));   // 확정 전: 없음

        $this->postWithCsrf("orders/{$orderNo}/items/{$itemId}/confirm");
        $this->assertStringContainsString("href=\"/review_write.php?item={$itemId}\"", $this->body($this->get("orders/{$orderNo}")));

        $now = date('Y-m-d H:i:s');
        $this->database->table('reviews')->insert([
            'order_item_id' => $itemId, 'member_id' => $this->memberIds['buyer'], 'product_id' => $this->productId,
            'rating' => 5, 'content' => '조용하고 시원합니다.', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $body = $this->body($this->get("orders/{$orderNo}"));
        $this->assertStringNotContainsString('/review_write.php', $body);
        $this->assertStringContainsString('리뷰를 썼습니다', $body);
    }
}
