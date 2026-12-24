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
use ZipArchive;

/**
 * 관리자 주문 목록·상세·엑셀 다운로드 (4단계 Task 3). 구현보다 먼저 썼다.
 *
 * 확인하는 것:
 * - 목록: 기본 최근 30일, 새 주문부터, 검색(상태·주문 번호·이메일·상품명), 기간은 최대 1년, 50건씩
 * - 상세: 주문 상품별 상태 이력의 "누가"(고객/시스템/관리자 이름), 결제·취소 기록
 * - viewer: 이메일·전화·받는 사람·주소를 가리고, 다운로드는 버튼도 없고 주소로 열어도 403
 * - 다운로드: 줄 수 = 목록 건수(+ 제목 줄), "="로 시작하는 값은 수식이 아닌 글자, 작업 로그 1줄
 *
 * 주문은 결제 흐름을 거치지 않고 표에 직접 넣는다 (조회 화면이라 만들어지는 과정은 관계없다).
 */
final class AdminOrdersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const PASSWORD = 'admin-pass-1234';

    private BaseConnection $database;
    private int $productId;
    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();

        $now = date('Y-m-d H:i:s');
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => '테스트 상품', 'brand' => '테스트', 'price' => 1000,
            'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, self::PASSWORD);
        $this->withSession(AdminLogin::session($id));

        return $id;
    }

    private function member(string $email, string $name = '홍길동'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => $email, 'password_hash' => 'x', 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /**
     * 주문 하나를 넣는다.
     *
     * @param list<array{0: string, 1: string}> $items [상품명, 상태]
     * @return array{id: int, no: string, items: list<int>, payment: int|null}
     */
    private function order(int $memberId, string $createdAt, array $items, array $extra = []): array
    {
        $this->sequence++;
        $no = $extra['no'] ?? sprintf('BM-T%05d', $this->sequence);
        $this->database->table('orders')->insert([
            'order_no' => $no, 'member_id' => $memberId, 'order_key' => hash('sha256', $no),
            'items_total' => 1000 * count($items), 'paid_total' => 1000 * count($items),
            'receiver_name' => $extra['receiver_name'] ?? '받는이', 'receiver_phone' => $extra['receiver_phone'] ?? '010-0000-0000',
            'address' => $extra['address'] ?? '서울', 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $orderId = (int) $this->database->insertID();

        $itemIds = [];
        foreach ($items as [$name, $status]) {
            $this->database->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $this->productId, 'product_name' => $name, 'unit_price' => 1000,
                'quantity' => 1, 'line_total' => 1000, 'paid_amount' => 1000, 'status' => $status,
                'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
            $itemIds[] = (int) $this->database->insertID();
        }

        $this->database->table('payments')->insert([
            'order_id' => $orderId, 'provider' => 'mock', 'tid' => $extra['tid'] ?? 'TID-' . $no, 'amount' => 1000 * count($items),
            'status' => 'approved', 'approved_at' => $createdAt, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return ['id' => $orderId, 'no' => $no, 'items' => $itemIds, 'payment' => (int) $this->database->insertID()];
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', strtotime("-{$days} days"));
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** @return list<string> 목록에 보인 주문 번호 (위에서부터) */
    private function listed(TestResponse $result): array
    {
        preg_match_all('/data-order="([^"]+)"/', $this->body($result), $m);

        return $m[1];
    }

    /** 다운로드 응답의 xlsx를 열어 시트 XML을 돌려준다 */
    private function downloadedSheet(TestResponse $result): string
    {
        ob_start();
        $result->response()->sendBody();
        $bytes = (string) ob_get_clean();

        $path = tempnam(sys_get_temp_dir(), 'orders-test-');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true, '내려받은 파일이 xlsx(zip)가 아님');
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);

        return $xml;
    }

    // ----- 목록 -----

    public function test_list_shows_recent_orders_newest_first_with_summary(): void
    {
        $this->loginAs('viewer');
        $buyer = $this->member('buyer@test.local');
        $a = $this->order($buyer, $this->daysAgo(2), [['RTX 4060 Ti', 'paid'], ['DDR5 32GB', 'cancelled']]);
        $b = $this->order($buyer, $this->daysAgo(1), [['SSD 1TB', 'shipping']]);
        $this->order($buyer, $this->daysAgo(40), [['오래된 주문', 'confirmed']]);   // 기본 기간(30일) 밖

        $result = $this->get('/admin/orders');

        $result->assertOK();
        $this->assertSame([$b['no'], $a['no']], $this->listed($result));
        $body = $this->body($result);
        $this->assertStringContainsString('RTX 4060 Ti 외 1건', $body);
        $this->assertStringContainsString('결제완료 (일부 취소)', $body);   // 고객 화면과 같은 요약 규칙(OrderStatus::summarize)
        $this->assertStringContainsString('배송중', $body);
    }

    public function test_search_by_status_order_number_email_and_product(): void
    {
        $this->loginAs('operator');
        $buyer = $this->member('buyer@test.local');
        $other = $this->member('other@test.local');
        $a = $this->order($buyer, $this->daysAgo(3), [['RTX 4060 Ti', 'paid'], ['DDR5 32GB', 'preparing']]);
        $b = $this->order($buyer, $this->daysAgo(2), [['SSD 1TB', 'shipping']]);
        $c = $this->order($other, $this->daysAgo(1), [['케이스', 'confirmed']]);

        $this->assertSame([$b['no']], $this->listed($this->get('/admin/orders?status=shipping')));
        // 배송 대기 = 결제완료 + 상품준비중 (첫 화면 "배송을 시작할 주문 상품"과 같은 기준)
        $this->assertSame([$a['no']], $this->listed($this->get('/admin/orders?status=awaiting')));
        $this->assertSame([$a['no']], $this->listed($this->get('/admin/orders?order_no=' . $a['no'])));
        $this->assertSame([$c['no']], $this->listed($this->get('/admin/orders?email=other@')));
        $this->assertSame([$a['no']], $this->listed($this->get('/admin/orders?product=DDR5')));
        // 모르는 상태 이름은 무시한다 (전체)
        $this->assertCount(3, $this->listed($this->get('/admin/orders?status=hacked')));
    }

    /** 이메일을 가려서 보는 역할은 이메일 전체로만 찾는다 (앞부분 검색으로 가린 글자를 알아낼 수 없게, 14단계) */
    public function test_viewer_finds_orders_only_by_the_whole_email(): void
    {
        $this->loginAs('viewer');
        $order = $this->order($this->member('buyer@test.local'), $this->daysAgo(1), [['SSD 1TB', 'paid']]);

        $this->assertSame([], $this->listed($this->get('/admin/orders?email=buyer@')));
        $this->assertSame([], $this->listed($this->get('/admin/orders?email=' . rawurlencode('buyer@test.loca%'))));
        $this->assertSame([$order['no']], $this->listed($this->get('/admin/orders?email=buyer@test.local')));
        $this->assertStringContainsString('placeholder="전체 주소"', $this->body($this->get('/admin/orders')));
    }

    /** 화면이 만드는 주소에는 사람이 고른 조건만 담는다 (이메일 찾는 방식은 역할로 정하는 값이라 주소에 없다) */
    public function test_links_carry_only_the_search_conditions(): void
    {
        $this->loginAs('operator');
        $this->order($this->member('buyer@test.local'), $this->daysAgo(1), [['SSD 1TB', 'paid']]);

        $body = $this->body($this->get('/admin/orders?product=SSD'));

        $this->assertStringContainsString('product=SSD', $body);
        $this->assertStringNotContainsString('whole_email', $body);
    }

    /** 검색어의 %·_는 LIKE의 "아무 글자" 기호가 아니라 글자 그대로 (CI4 like()는 이스케이프하지 않는다, 상품 검색과 같은 문제) */
    public function test_search_treats_percent_and_underscore_as_plain_characters(): void
    {
        $this->loginAs('operator');
        $exact = $this->order($this->member('a_b@test.local'), $this->daysAgo(2), [['RTX 4060 Ti', 'paid']]);
        $this->order($this->member('axb@test.local'), $this->daysAgo(1), [['SSD 1TB', 'paid']]);

        $this->assertSame([$exact['no']], $this->listed($this->get('/admin/orders?email=a_b')));   // axb는 나오면 안 됨
        $this->assertSame([], $this->listed($this->get('/admin/orders?product=' . rawurlencode('%'))));
        $this->assertSame([], $this->listed($this->get('/admin/orders?order_no=BM_T')));            // 주문 번호는 BM-T…
    }

    public function test_period_longer_than_a_year_is_cut_to_one_year(): void
    {
        $this->loginAs('viewer');
        $buyer  = $this->member('buyer@test.local');
        $inside = $this->order($buyer, $this->daysAgo(300), [['1년 안', 'confirmed']]);
        $this->order($buyer, $this->daysAgo(400), [['1년 밖', 'confirmed']]);

        $result = $this->get('/admin/orders?from=' . date('Y-m-d', strtotime('-3 years')) . '&to=' . date('Y-m-d'));

        $this->assertSame([$inside['no']], $this->listed($result));
        $body = $this->body($result);
        $this->assertStringContainsString('최대 1년', $body);
        $this->assertStringContainsString('value="' . date('Y-m-d', strtotime('-1 year')) . '"', $body);
    }

    public function test_list_shows_50_orders_per_page(): void
    {
        $this->loginAs('viewer');
        $buyer = $this->member('buyer@test.local');
        for ($i = 0; $i < 55; $i++) {
            $this->order($buyer, date('Y-m-d H:i:s', time() - 3600 - $i), [["상품 {$i}", 'paid']]);
        }

        $this->assertCount(50, $this->listed($this->get('/admin/orders')));
        $this->assertCount(5, $this->listed($this->get('/admin/orders?page=2')));
    }

    /** 순서는 번호(id)가 아니라 주문 시각. 상태·상품명 검색은 주문 상품 표에서 찾지만 순서는 같아야 한다 (6단계 Task 5) */
    public function test_order_is_by_time_then_id_in_every_kind_of_search(): void
    {
        $this->loginAs('operator');
        $buyer = $this->member('buyer@test.local');
        $same  = $this->daysAgo(2);
        $new   = $this->order($buyer, $this->daysAgo(1), [['SSD 1TB', 'paid']]);
        $x     = $this->order($buyer, $same, [['SSD 1TB', 'paid'], ['SSD 2TB', 'paid']]);   // 상품 두 줄이 맞아도 한 번만
        $y     = $this->order($buyer, $same, [['SSD 1TB', 'paid']]);                         // 같은 초: 나중 번호가 위
        $old   = $this->order($buyer, $this->daysAgo(3), [['SSD 1TB', 'paid']]);

        $expected = [$new['no'], $y['no'], $x['no'], $old['no']];
        foreach (['', 'status=paid', 'status=awaiting', 'product=SSD', 'status=paid&product=SSD', 'email=buyer', 'order_no=BM-T', 'email=buyer&status=paid&product=SSD'] as $query) {
            $result = $this->get('/admin/orders?' . $query);
            $this->assertSame($expected, $this->listed($result), $query);
            $this->assertStringContainsString('filter-count">4건<', $this->body($result), $query);
        }
    }

    /** 상태와 상품명을 함께 찾으면 "그 상태인 상품이 있고, 그 이름의 상품이 있는 주문": 서로 다른 줄이어도 된다 */
    public function test_combined_search_may_match_different_items_of_one_order(): void
    {
        $this->loginAs('operator');
        $buyer = $this->member('buyer@test.local');
        $hit   = $this->order($buyer, $this->daysAgo(2), [['RTX 4060 Ti', 'cancelled'], ['SSD 1TB', 'paid']]);
        $this->order($buyer, $this->daysAgo(2), [['케이스', 'cancelled']]);
        $this->order($buyer, $this->daysAgo(2), [['SSD 1TB', 'paid']]);

        $this->assertSame([$hit['no']], $this->listed($this->get('/admin/orders?status=cancelled&product=SSD')));
        $this->assertSame([$hit['no']], $this->listed($this->get('/admin/orders?status=cancelled&product=SSD&email=buyer')));
    }

    /** 기간의 첫 순간과 마지막 순간은 들어가고, 앞뒤 1초는 빠진다. 어느 표에서 찾든 같다 */
    public function test_period_edges_are_the_same_in_every_kind_of_search(): void
    {
        $this->loginAs('operator');
        $buyer = $this->member('buyer@test.local');
        $this->order($buyer, '2026-10-31 23:59:59', [['SSD 1TB', 'paid']]);
        $first = $this->order($buyer, '2026-11-01 00:00:00', [['SSD 1TB', 'paid']]);
        $last  = $this->order($buyer, '2026-11-02 23:59:59', [['SSD 1TB', 'paid']]);
        $this->order($buyer, '2026-11-03 00:00:00', [['SSD 1TB', 'paid']]);

        foreach (['', '&status=paid', '&product=SSD', '&status=paid&product=SSD', '&email=buyer&status=paid'] as $query) {
            $this->assertSame([$last['no'], $first['no']], $this->listed($this->get('/admin/orders?from=2026-11-01&to=2026-11-02' . $query)), $query);
        }
    }

    /** 같은 초에 들어온 주문이 쪽 경계에 걸려도 빠지거나 겹치지 않고, 건수는 어느 쪽에서 봐도 같다 */
    public function test_pages_never_skip_or_repeat_orders_and_show_the_same_total(): void
    {
        $this->loginAs('viewer');
        $buyer = $this->member('buyer@test.local');
        $same  = $this->daysAgo(1);
        $all   = [];
        for ($i = 0; $i < 100; $i++) {
            array_unshift($all, $this->order($buyer, $same, [['SSD 1TB', 'paid']])['no']);
        }

        foreach (['', '&status=paid', '&product=SSD'] as $query) {
            $seen = [];
            foreach ([1, 2, 3, 999] as $page) {   // 3쪽·999쪽은 비어 있지만 전체 건수는 100건
                $result = $this->get("/admin/orders?page={$page}{$query}");
                $seen   = [...$seen, ...$this->listed($result)];
                $this->assertStringContainsString('filter-count">100건<', $this->body($result), "{$page}쪽 {$query}");
            }
            $this->assertSame($all, $seen, $query);
        }
    }

    public function test_home_count_links_to_the_awaiting_shipment_list(): void
    {
        $this->loginAs('viewer');

        $this->assertStringContainsString('/admin/orders?status=awaiting', $this->body($this->get('/admin')));
    }

    // ----- 개인정보 가림 -----

    public function test_viewer_sees_masked_personal_data_and_cannot_export(): void
    {
        $this->loginAs('viewer');
        $buyer = $this->member('buyer@test.local');
        $order = $this->order($buyer, $this->daysAgo(1), [['RTX 4060 Ti', 'paid']], [
            'receiver_name' => '김철수', 'receiver_phone' => '010-1234-5678', 'address' => '서울시 강남구 테헤란로 1 101호',
        ]);

        $list = $this->body($this->get('/admin/orders'));
        $this->assertStringNotContainsString('buyer@test.local', $list);
        $this->assertStringContainsString('b***@test.local', $list);
        $this->assertStringNotContainsString('/admin/orders/export', $list);

        $detail = $this->body($this->get('/admin/orders/' . $order['no']));
        foreach (['buyer@test.local', '010-1234-5678', '김철수', '테헤란로'] as $secret) {
            $this->assertStringNotContainsString($secret, $detail, $secret);
        }
        foreach (['b***@test.local', '010-****-5678', '김**', '서울시 강남구 ***'] as $masked) {
            $this->assertStringContainsString($masked, $detail, $masked);
        }

        $this->get('/admin/orders/export')->assertStatus(403);
    }

    public function test_operator_sees_personal_data_and_the_export_button(): void
    {
        $this->loginAs('operator');
        $buyer = $this->member('buyer@test.local');
        $order = $this->order($buyer, $this->daysAgo(1), [['RTX 4060 Ti', 'paid']], ['receiver_phone' => '010-1234-5678']);

        $list = $this->body($this->get('/admin/orders?status=paid'));
        $this->assertStringContainsString('buyer@test.local', $list);
        // 다운로드 링크는 지금 검색 조건을 그대로 이어 받는다
        $this->assertMatchesRegularExpression('#/admin/orders/export\?[^"]*status=paid#', $list);
        $this->assertStringContainsString('010-1234-5678', $this->body($this->get('/admin/orders/' . $order['no'])));
    }

    // ----- 상세 -----

    public function test_detail_shows_who_changed_each_item_and_payment_records(): void
    {
        $adminId = $this->loginAs('operator');
        $buyer   = $this->member('buyer@test.local');
        $order   = $this->order($buyer, $this->daysAgo(1), [['RTX 4060 Ti', 'cancelled']], ['tid' => 'TID-ABC-123']);
        $itemId  = $order['items'][0];
        $at      = $this->daysAgo(1);
        $this->database->table('order_item_status_logs')->insertBatch([
            ['order_item_id' => $itemId, 'from_status' => 'pending_payment', 'to_status' => 'paid', 'actor_type' => 'system', 'actor_id' => null, 'created_at' => $at],
            ['order_item_id' => $itemId, 'from_status' => 'paid', 'to_status' => 'preparing', 'actor_type' => 'admin', 'actor_id' => $adminId, 'created_at' => $at],
            ['order_item_id' => $itemId, 'from_status' => 'preparing', 'to_status' => 'cancelled', 'actor_type' => 'member', 'actor_id' => $buyer, 'created_at' => $at],
        ]);
        $this->database->table('payment_cancels')->insert([
            'payment_id' => $order['payment'], 'order_item_id' => $itemId, 'amount' => 1000, 'points_restored' => 0,
            'points_forfeited' => 0, 'reason' => '고객 요청 취소', 'created_at' => $at,
        ]);

        $result = $this->get('/admin/orders/' . $order['no']);

        $result->assertOK();
        $body = $this->body($result);
        foreach (['결제대기 → 결제완료', '시스템', '결제완료 → 상품준비중', 'operator 관리자', '상품준비중 → 취소', '고객', 'TID-ABC-123', '고객 요청 취소'] as $text) {
            $this->assertStringContainsString($text, $body, $text);
        }
    }

    public function test_detail_of_an_unknown_order_is_404(): void
    {
        $this->loginAs('viewer');

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/orders/BM-NOPE');
    }

    // ----- 다운로드 -----

    public function test_export_has_one_row_per_listed_order_without_formulas_and_is_logged(): void
    {
        $adminId = $this->loginAs('operator');
        $buyer   = $this->member('buyer@test.local');
        $this->order($buyer, $this->daysAgo(3), [['RTX 4060 Ti', 'paid']], ['receiver_name' => '=HYPERLINK("http://evil.example","눌러")']);
        $this->order($buyer, $this->daysAgo(2), [['SSD 1TB', 'shipping']]);
        $this->order($buyer, $this->daysAgo(1), [['케이스', 'shipping']]);
        $this->order($buyer, $this->daysAgo(40), [['기간 밖', 'paid']]);

        $all = $this->get('/admin/orders/export');
        $all->assertStatus(200);   // assertOK는 본문이 비면 실패: 다운로드 응답은 보낼 때 파일을 흘려 써서 그 전엔 본문이 비어 있다
        $all->response()->buildHeaders();   // 다운로드 응답은 보낼 때 머리글을 만든다 → 테스트에서는 직접 만들어 본다
        $this->assertStringContainsString('.xlsx', $all->response()->getHeaderLine('Content-Disposition'));
        $sheet = $this->downloadedSheet($all);
        $this->assertSame(1 + count($this->listed($this->get('/admin/orders'))), substr_count($sheet, '<row '));   // 제목 줄 + 목록 건수
        $this->assertStringNotContainsString('<f>', $sheet);
        $this->assertStringContainsString('=HYPERLINK(', html_entity_decode($sheet, ENT_QUOTES | ENT_XML1));

        $shipping = $this->downloadedSheet($this->get('/admin/orders/export?status=shipping'));
        $this->assertSame(1 + 2, substr_count($shipping, '<row '));

        // 개인정보를 통째로 가져가는 일이라 "누가, 어떤 조건으로, 몇 줄" 받았는지 작업 로그에 남는다
        $logs = $this->database->table('admin_action_logs')->where('action', 'order.export')->orderBy('id')->get()->getResultArray();
        $this->assertCount(2, $logs);
        $this->assertSame($adminId, (int) $logs[0]['admin_id']);
        $this->assertSame(3, json_decode($logs[0]['after_data'], true)['rows']);
        $this->assertStringContainsString('배송중', json_decode($logs[1]['after_data'], true)['conditions']);

        $this->loginAs('owner');
        $logPage = $this->body($this->get('/admin/logs'));
        $this->assertStringContainsString('주문 엑셀 다운로드', $logPage);
        $this->assertStringContainsString('줄 수: 3', $logPage);
    }

    /** 엑셀은 1,000건씩 나눠 읽는다: 나누는 자리에서 빠지거나 겹치지 않고 목록과 같은 순서 */
    public function test_export_keeps_the_list_order_across_chunks(): void
    {
        $this->loginAs('operator');
        $buyer = $this->member('buyer@test.local');
        $rows  = [];
        for ($i = 1; $i <= 1001; $i++) {
            // 번호가 클수록 먼저 들어온 주문: 번호 순서와 시각 순서가 반대, 두 건씩 같은 초
            $at     = date('Y-m-d H:i:s', strtotime('-1 day') - intdiv($i, 2));
            $rows[] = [
                'order_no' => sprintf('BM-X%05d', $i), 'member_id' => $buyer, 'order_key' => hash('sha256', "x{$i}"),
                'items_total' => 1000, 'paid_total' => 1000, 'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000',
                'address' => '서울', 'created_at' => $at, 'updated_at' => $at,
            ];
        }
        $this->database->table('orders')->insertBatch($rows);
        $this->database->query("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total, paid_amount, status, created_at, updated_at)
            SELECT id, ?, 'SSD 1TB', 1000, 1, 1000, 1000, 'paid', created_at, created_at FROM orders", [$this->productId]);
        usort($rows, static fn (array $a, array $b): int => [$b['created_at'], $b['order_no']] <=> [$a['created_at'], $a['order_no']]);

        preg_match_all('/BM-X\d{5}/', $this->downloadedSheet($this->get('/admin/orders/export')), $m);

        $this->assertSame(array_column($rows, 'order_no'), $m[0]);
    }
}
