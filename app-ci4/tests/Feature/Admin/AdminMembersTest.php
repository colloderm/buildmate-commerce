<?php

namespace Tests\Feature\Admin;

use App\Services\PointLedger;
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
 * 관리자 회원·적립금 화면 (4단계 Task 9). 구현보다 먼저 썼다.
 * 지급·회수 규칙과 로그 값은 서비스 테스트(PointAdjustmentTest, PointLedgerTest)가 보고, 여기서는 화면 경계를 본다:
 * - 목록: 이메일·이름 앞부분 검색, 잔액·결제한 주문 수. viewer에게는 이메일·이름을 가린다
 * - 회원 화면: 잔액, 원장(관리자 지급·회수는 누가·왜), 결제한 주문 요약
 * - 지급·회수: owner·operator만. 성공 303 + 안내, 틀린 입력 422 + 칸별 이유 + 입력값 유지. viewer는 폼이 없고 POST 403
 * - 작업 로그 화면에 "적립금 지급"과 대상 회원
 */
final class AdminMembersTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->memberId = $this->member('kim.saver@test.local', '김적립', '010-1234-5678');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(AdminLogin::session($id));

        return $id;
    }

    private function member(string $email, string $name, ?string $phone = null): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => $email, 'password_hash' => 'x', 'name' => $name, 'phone' => $phone, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 결제가 승인된 주문 한 건 (주문 요약·주문 수에 세는 것) */
    private function paidOrder(int $memberId, string $orderNo, int $paid): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('orders')->insert([
            'order_no' => $orderNo, 'member_id' => $memberId, 'order_key' => bin2hex(random_bytes(32)),
            'items_total' => $paid, 'points_used' => 0, 'paid_total' => $paid,
            'receiver_name' => '테스트', 'receiver_phone' => '010-0000-0000', 'address' => '시뮬레이션', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->database->table('payments')->insert([
            'order_id' => $this->database->insertID(), 'provider' => 'mock', 'tid' => 'T' . bin2hex(random_bytes(8)), 'amount' => $paid, 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 목록에 나온 회원 번호들 (줄마다 data-member="번호"), 정렬해서 */
    private function listed(string $query = ''): array
    {
        preg_match_all('/data-member="(\d+)"/', (string) $this->get('/admin/members' . $query)->getBody(), $m);
        $ids = array_map('intval', $m[1]);
        sort($ids);

        return $ids;
    }

    private function balance(): int
    {
        return (new PointLedger($this->database))->balance($this->memberId);
    }

    // ----- 목록 -----

    public function test_list_searches_by_email_or_name_prefix(): void
    {
        $this->loginAs('operator');
        $lee = $this->member('lee@test.local', '이구매');

        $this->assertSame([$this->memberId, $lee], $this->listed());
        $this->assertSame([$this->memberId], $this->listed('?q=kim.s'));
        $this->assertSame([$lee], $this->listed('?q=이구'));
        $this->assertSame([], $this->listed('?q=saver'));   // 가운데 글자는 찾지 않는다 (앞부분만: 색인을 타게)
        $this->assertSame([], $this->listed('?q=%25'));     // %는 글자 그대로 (모든 회원이 나오면 안 됨)
    }

    /**
     * 조회 전용은 이메일·이름을 가려서 본다. 앞부분 검색이 되면 한 글자씩 늘려 가며 가린 글자를 알아낼 수 있으므로,
     * 전체를 정확히 적었을 때만 찾는다 (14단계)
     */
    public function test_viewer_finds_a_member_only_by_the_whole_email_or_name(): void
    {
        $this->loginAs('viewer');
        $this->member('lee@test.local', '이구매');

        $this->assertSame([], $this->listed('?q=kim.s'));
        $this->assertSame([], $this->listed('?q=kim.saver@test.loca'));
        $this->assertSame([], $this->listed('?q=김적'));
        $this->assertSame([], $this->listed('?q=%25'));
        $this->assertSame([$this->memberId], $this->listed('?q=KIM.saver@test.local'));   // 대소문자는 DB처럼 구분하지 않는다
        $this->assertSame([$this->memberId], $this->listed('?q=김적립'));
        $this->assertStringContainsString('전체를 적어', $this->body($this->get('/admin/members')));
    }

    public function test_list_shows_balance_and_paid_order_count(): void
    {
        $adminId = $this->loginAs('operator');
        (new PointLedger($this->database))->grant($this->memberId, 1500, $adminId, '보상');
        $this->paidOrder($this->memberId, 'BM-T0001', 50000);

        $body = $this->body($this->get('/admin/members'));

        $this->assertMatchesRegularExpression('/data-member="' . $this->memberId . '"[^>]*data-balance="1500"[^>]*data-orders="1"/', $body);
        $this->assertStringContainsString('kim.saver@test.local', $body);
    }

    /** viewer(체험 관리자)에게는 이메일·이름·전화를 가린다. 지급·회수 폼은 없고 POST는 403, 아무것도 안 바뀜 */
    public function test_viewer_sees_masked_member_and_cannot_change_points(): void
    {
        $this->loginAs('viewer');

        $list = $this->body($this->get('/admin/members'));
        $this->assertStringContainsString('k***@test.local', $list);
        $this->assertStringNotContainsString('kim.saver@test.local', $list);

        $page = $this->body($this->get("/admin/members/{$this->memberId}"));
        $this->assertStringContainsString('김**', $page);
        $this->assertStringContainsString('010-****-5678', $page);
        $this->assertStringNotContainsString('김적립', $page);
        $this->assertStringNotContainsString('/points/grant', $page);

        $this->postWithCsrf("/admin/members/{$this->memberId}/points/grant", ['amount' => '1000', 'reason' => '보상'])->assertStatus(403);
        $this->postWithCsrf("/admin/members/{$this->memberId}/points/revoke", ['amount' => '1', 'reason' => '회수'])->assertStatus(403);
        $this->assertSame(0, $this->database->table('point_entries')->countAllResults());
    }

    // ----- 회원 화면 -----

    public function test_member_page_shows_balance_ledger_and_orders(): void
    {
        $adminId = $this->loginAs('owner');
        (new PointLedger($this->database))->grant($this->memberId, 3000, $adminId, '배송 지연 보상');
        (new PointLedger($this->database))->revoke($this->memberId, 1000, $adminId, '중복 지급 회수');
        $this->paidOrder($this->memberId, 'BM-T0001', 50000);

        $body = $this->body($this->get("/admin/members/{$this->memberId}"));

        $this->assertStringContainsString('김적립', $body);
        $this->assertStringContainsString('010-1234-5678', $body);
        $this->assertMatchesRegularExpression('/data-balance="2000"/', $body);
        $this->assertStringContainsString('관리자 지급', $body);
        $this->assertStringContainsString('배송 지연 보상', $body);
        $this->assertStringContainsString('관리자 회수', $body);
        $this->assertStringContainsString('중복 지급 회수', $body);
        $this->assertStringContainsString('owner 관리자', $body);       // 누가
        $this->assertStringContainsString('/admin/orders/BM-T0001', $body);
        $this->assertStringContainsString('/points/grant', $body);
    }

    public function test_unknown_member_is_404(): void
    {
        $this->loginAs('owner');

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/members/' . ($this->memberId + 999));
    }

    // ----- 지급·회수 -----

    public function test_grant_redirects_with_result_and_changes_balance(): void
    {
        $this->loginAs('operator');

        $result = $this->postWithCsrf("/admin/members/{$this->memberId}/points/grant", ['amount' => '5000', 'reason' => '배송 지연 보상']);

        $result->assertStatus(303);
        $result->assertRedirectTo("/admin/members/{$this->memberId}");
        $result->assertSessionHas('admin_result');
        $this->assertStringContainsString('5,000원', session('admin_result')['message']);
        $this->assertSame(5000, $this->balance());
    }

    /** 틀린 입력은 422로 같은 화면에 칸별 이유, 입력한 값은 그대로. 원장은 그대로 */
    public function test_bad_grant_is_422_with_reasons_and_values_kept(): void
    {
        $this->loginAs('operator');

        $result = $this->postWithCsrf("/admin/members/{$this->memberId}/points/grant", ['amount' => '1,000', 'reason' => '']);

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('쉼표 없이', $body);
        $this->assertStringContainsString('사유를', $body);
        $this->assertStringContainsString('value="1,000"', $body);
        $this->assertSame(0, $this->database->table('point_entries')->countAllResults());
    }

    public function test_revoke_over_balance_is_422_with_current_balance(): void
    {
        $adminId = $this->loginAs('operator');
        (new PointLedger($this->database))->grant($this->memberId, 1000, $adminId, '보상');

        $result = $this->postWithCsrf("/admin/members/{$this->memberId}/points/revoke", ['amount' => '1500', 'reason' => '회수']);

        $result->assertStatus(422);
        $this->assertStringContainsString('잔액(1,000원)', $this->body($result));
        $this->assertSame(1000, $this->balance());

        $this->postWithCsrf("/admin/members/{$this->memberId}/points/revoke", ['amount' => '400', 'reason' => '일부 회수'])->assertStatus(303);
        $this->assertSame(600, $this->balance());
    }

    public function test_logs_page_shows_point_grant_with_member(): void
    {
        $this->loginAs('owner');
        $this->postWithCsrf("/admin/members/{$this->memberId}/points/grant", ['amount' => '2000', 'reason' => '이벤트 당첨'])->assertStatus(303);

        $body = $this->body($this->get('/admin/logs'));

        $this->assertStringContainsString('적립금 지급', $body);
        $this->assertStringContainsString("회원 #{$this->memberId} 김적립", $body);
        $this->assertStringContainsString('잔액: 0원 → 2,000원', $body);
        $this->assertStringContainsString('사유: 이벤트 당첨', $body);
    }
}
