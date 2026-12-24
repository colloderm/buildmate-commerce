<?php

namespace Tests\Feature\Admin;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\AdminLogin;
use Tests\Support\ResetTables;

/**
 * 관리자 주문 처리 화면 (4단계 Task 4): 일괄 진행, 상품 한 줄 진행·취소·환불. 구현보다 먼저 썼다.
 * 금액·재고·적립금 계산은 서비스 테스트(OrderCancellationTest)가 보고, 여기서는 화면 경계를 본다:
 * - viewer의 POST는 403, 아무것도 안 바뀜. 버튼도 안 보임
 * - 일괄 진행: 고른 단계인 상품만, 결과 "N건 변경, M건 건너뜀(이유)", 100건 초과·빈 선택은 422
 * - 한 줄 처리: 성공 303 + 결과 안내, 거절 422 + 이유, 주문 번호와 맞지 않는 상품은 404
 * - 돌아갈 주소(return)는 /admin/orders로 시작할 때만 (다른 사이트로 보내지 않음)
 * - 작업 로그 화면에 "관리자 취소"와 대상(주문 번호 · 상품명)
 */
final class AdminOrderActionsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $productId;
    private int $memberId;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => '테스트 상품', 'brand' => '테스트', 'price' => 1000,
            'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '구매자', 'created_at' => $now, 'updated_at' => $now]);
        $this->memberId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role, array $extraSession = []): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(AdminLogin::session($id) + $extraSession);

        return $id;
    }

    /**
     * 결제된 주문 하나 (결제 흐름 없이 표에 직접. 선점이 없어 재고 되돌림은 서비스 테스트에서 본다)
     *
     * @param list<array{0: string, 1: string}> $items [상품명, 상태]
     * @return array{id: int, no: string, items: list<int>}
     */
    private function order(array $items): array
    {
        $this->sequence++;
        $no  = sprintf('BM-T%05d', $this->sequence);
        $now = date('Y-m-d H:i:s', time() - 3600);
        $this->database->table('orders')->insert([
            'order_no' => $no, 'member_id' => $this->memberId, 'order_key' => hash('sha256', $no),
            'items_total' => 1000 * count($items), 'paid_total' => 1000 * count($items),
            'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000', 'address' => '서울', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $orderId = (int) $this->database->insertID();
        $ids     = [];
        foreach ($items as [$name, $status]) {
            $this->database->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $this->productId, 'product_name' => $name, 'unit_price' => 1000,
                'quantity' => 1, 'line_total' => 1000, 'paid_amount' => 1000, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $ids[] = (int) $this->database->insertID();
        }
        $this->database->table('payments')->insert([
            'order_id' => $orderId, 'provider' => 'mock', 'tid' => 'TID-' . $no, 'amount' => 1000 * count($items),
            'status' => 'approved', 'approved_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return ['id' => $orderId, 'no' => $no, 'items' => $ids];
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        // 실제 폼처럼 모든 값을 글자로 보낸다 (번호를 정수로 넘기는 테스트가 있다)
        array_walk_recursive($fields, static function (mixed &$value): void {
            $value = (string) $value;
        });

        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function itemStatus(int $itemId): string
    {
        return $this->database->table('order_items')->select('status')->where('id', $itemId)->get()->getRow()->status;
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function logCount(string $action): int
    {
        return $this->database->table('admin_action_logs')->where('action', $action)->countAllResults();
    }

    // ----- 권한 -----

    public function test_viewer_sees_no_buttons_and_cannot_post(): void
    {
        $this->loginAs('viewer');
        $order = $this->order([['RTX 4060 Ti', 'paid']]);
        $item  = $order['items'][0];

        $this->assertStringNotContainsString('/items/' . $item . '/', $this->body($this->get('/admin/orders/' . $order['no'])));
        $this->assertStringNotContainsString('/admin/orders/advance', $this->body($this->get('/admin/orders')));

        $this->postWithCsrf('/admin/orders/advance', ['order_ids' => [$order['id']], 'from' => 'paid'])->assertStatus(403);
        $this->postWithCsrf("/admin/orders/{$order['no']}/items/{$item}/advance", ['from' => 'paid'])->assertStatus(403);
        $this->postWithCsrf("/admin/orders/{$order['no']}/items/{$item}/cancel", ['reason' => '몰래'])->assertStatus(403);
        $this->postWithCsrf("/admin/orders/{$order['no']}/items/{$item}/refund", ['reason' => '몰래'])->assertStatus(403);

        $this->assertSame('paid', $this->itemStatus($item));
        $this->assertSame(0, $this->database->table('admin_action_logs')->like('action', 'order_item.', 'after')->countAllResults());
    }

    // ----- 일괄 진행 -----

    public function test_bulk_advance_moves_only_items_in_the_chosen_step(): void
    {
        $this->loginAs('operator');
        $a = $this->order([['RTX 4060 Ti', 'paid'], ['DDR5 32GB', 'shipping']]);   // 결제완료 줄만 움직인다
        $b = $this->order([['SSD 1TB', 'paid']]);
        $c = $this->order([['케이스', 'delivered']]);                               // 고른 단계 상품이 없다

        $result = $this->postWithCsrf('/admin/orders/advance', [
            'order_ids' => [$a['id'], $b['id'], $c['id']], 'from' => 'paid', 'return' => '/admin/orders?status=paid',
        ]);

        $result->assertStatus(303);
        $this->assertStringEndsWith('/admin/orders?status=paid', $result->response()->getHeaderLine('Location'));
        $this->assertSame(['preparing', 'shipping', 'preparing', 'delivered'], [
            $this->itemStatus($a['items'][0]), $this->itemStatus($a['items'][1]), $this->itemStatus($b['items'][0]), $this->itemStatus($c['items'][0]),
        ]);
        $this->assertSame(2, $this->logCount('order_item.advance'));
        $result->assertSessionHas('admin_result', [
            'message' => '2건을 상품준비중으로 바꿨습니다. 1건 건너뜀.',
            'details' => ["{$c['no']}: 결제완료인 상품이 없습니다."],
        ]);
    }

    public function test_bulk_advance_result_is_shown_on_the_list(): void
    {
        $this->loginAs('operator', [
            'admin_result' => ['message' => '2건을 상품준비중으로 바꿨습니다. 1건 건너뜀.', 'details' => ['BM-T00003: 결제완료인 상품이 없습니다.']],
        ]);

        $body = $this->body($this->get('/admin/orders'));

        $this->assertStringContainsString('2건을 상품준비중으로 바꿨습니다. 1건 건너뜀.', $body);
        $this->assertStringContainsString('BM-T00003: 결제완료인 상품이 없습니다.', $body);
    }

    public function test_bulk_advance_refuses_empty_selection_and_more_than_100_items(): void
    {
        $this->loginAs('operator');
        $big = $this->order(array_fill(0, 101, ['부품', 'paid']));

        $empty = $this->postWithCsrf('/admin/orders/advance', ['from' => 'paid']);
        $empty->assertStatus(422);
        $this->assertStringContainsString('주문을 하나 이상', $this->body($empty));

        $tooMany = $this->postWithCsrf('/admin/orders/advance', ['order_ids' => [$big['id']], 'from' => 'paid']);
        $tooMany->assertStatus(422);
        $this->assertStringContainsString('100건', $this->body($tooMany));
        $this->assertSame('paid', $this->itemStatus($big['items'][0]));
    }

    public function test_return_address_must_stay_in_the_order_list(): void
    {
        $this->loginAs('operator');
        $order = $this->order([['RTX 4060 Ti', 'paid']]);

        $result = $this->postWithCsrf('/admin/orders/advance', ['order_ids' => [$order['id']], 'from' => 'paid', 'return' => 'https://evil.example/admin/orders']);

        $result->assertStatus(303);
        $this->assertStringEndsWith('/admin/orders', $result->response()->getHeaderLine('Location'));
        $this->assertStringNotContainsString('evil.example', $result->response()->getHeaderLine('Location'));
    }

    // ----- 상품 한 줄 -----

    public function test_single_item_advance_cancel_and_refund(): void
    {
        $adminId = $this->loginAs('operator');
        $order   = $this->order([['RTX 4060 Ti', 'paid'], ['DDR5 32GB', 'paid'], ['SSD 1TB', 'delivered']]);
        [$gpu, $ram, $ssd] = $order['items'];
        $detail  = "/admin/orders/{$order['no']}";

        $this->assertStringContainsString("/items/{$gpu}/advance", $this->body($this->get($detail)));

        $advanced = $this->postWithCsrf("{$detail}/items/{$gpu}/advance", ['from' => 'paid']);
        $advanced->assertStatus(303);
        $this->assertStringEndsWith($detail, $advanced->response()->getHeaderLine('Location'));
        $this->assertSame('preparing', $this->itemStatus($gpu));
        $advanced->assertSessionHas('admin_result', ['message' => 'RTX 4060 Ti: 상품준비중으로 바꿨습니다.', 'details' => []]);

        $cancelled = $this->postWithCsrf("{$detail}/items/{$ram}/cancel", ['reason' => '재고 불량']);
        $cancelled->assertStatus(303);
        $this->assertSame('cancelled', $this->itemStatus($ram));
        $cancelled->assertSessionHas('admin_result', ['message' => 'DDR5 32GB: 취소하고 1,000원을 환불했습니다.', 'details' => []]);

        $refunded = $this->postWithCsrf("{$detail}/items/{$ssd}/refund", ['reason' => '반품 입고', 'restock' => '1']);
        $refunded->assertStatus(303);
        $this->assertSame('refunded', $this->itemStatus($ssd));

        // 상태 이력의 "누가" = 이 관리자 이름, 작업 로그 화면(owner)에는 종류와 대상
        $this->assertStringContainsString('operator 관리자', $this->body($this->get($detail)));
        $this->assertSame(1, $this->logCount('order_item.cancel'));
        $this->assertSame(1, $this->logCount('order_item.refund'));
        $this->loginAs('owner');
        $logs = $this->body($this->get('/admin/logs'));
        foreach (['관리자 취소', '환불', '주문 상태 변경', "{$order['no']} · DDR5 32GB", '사유: 재고 불량', '상태: 결제완료 → 상품준비중', '재고 되돌림: 예'] as $text) {
            $this->assertStringContainsString($text, $logs, $text);
        }
        $this->assertSame($adminId, (int) $this->database->table('admin_action_logs')->where('action', 'order_item.cancel')->get()->getRow()->admin_id);
    }

    public function test_refused_item_action_shows_the_reason_with_422(): void
    {
        $this->loginAs('operator');
        $order  = $this->order([['RTX 4060 Ti', 'shipping'], ['DDR5 32GB', 'paid']]);
        $detail = "/admin/orders/{$order['no']}";

        $shipped = $this->postWithCsrf("{$detail}/items/{$order['items'][0]}/cancel", ['reason' => '고객 요청']);
        $shipped->assertStatus(422);
        $this->assertStringContainsString('환불', $this->body($shipped));

        $noReason = $this->postWithCsrf("{$detail}/items/{$order['items'][1]}/cancel", ['reason' => '']);
        $noReason->assertStatus(422);
        $this->assertStringContainsString('사유', $this->body($noReason));

        $stale = $this->postWithCsrf("{$detail}/items/{$order['items'][0]}/advance", ['from' => 'paid']);   // 예전 화면: 이미 배송중
        $stale->assertStatus(422);
        $this->assertStringContainsString('그사이', $this->body($stale));

        $this->assertSame(['shipping', 'paid'], [$this->itemStatus($order['items'][0]), $this->itemStatus($order['items'][1])]);
    }

    public function test_item_of_another_order_is_404(): void
    {
        $this->loginAs('operator');
        $mine  = $this->order([['RTX 4060 Ti', 'paid']]);
        $other = $this->order([['SSD 1TB', 'paid']]);

        $this->expectException(PageNotFoundException::class);
        $this->postWithCsrf("/admin/orders/{$mine['no']}/items/{$other['items'][0]}/cancel", ['reason' => '섞어 보내기']);
    }
}
