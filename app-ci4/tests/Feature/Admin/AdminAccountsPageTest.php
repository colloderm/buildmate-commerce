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
 * 관리자 계정 관리·작업 로그·내 비밀번호 화면 (4단계 Task 2). 규칙 자체는 Tests\Services\AdminAccountsTest가 확인하고,
 * 여기서는 웹 경계를 본다:
 * - owner: 만들기·수정 성공 303, 거부·입력 오류 422 + 이유 (작업 로그 화면에 그 줄이 보임)
 * - operator·viewer: 계정 POST는 403이고 아무것도 바뀌지 않음(로그도 없음), 작업 로그 화면도 403
 * - 꺼진 관리자의 세션은 다음 요청에서 로그인 화면으로
 * - 작업 로그 필터(기간·관리자·종류), 50건 페이지
 */
final class AdminAccountsPageTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const PASSWORD = 'admin-pass-1234';

    private BaseConnection $database;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function createAdmin(string $role, ?string $email = null): int
    {
        return Services::adminAccounts(false)->create(null, $email ?? "{$role}@test.local", "{$role} 관리자", $role, self::PASSWORD);
    }

    private function loginAs(string $role): int
    {
        $id = $this->createAdmin($role);
        $this->withSession(AdminLogin::session($id));

        return $id;
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 작업 로그 표(<tbody>) 부분만 (필터 선택 상자에 든 글자와 섞이지 않게) */
    private function tableOf(string $body): string
    {
        return preg_match('#<tbody>(.*?)</tbody>#s', $body, $m) === 1 ? $m[1] : '';
    }

    /** 표에서 그 글자가 든 줄만 이어 붙인다 */
    private function rowsWith(string $body, string $text): string
    {
        preg_match_all('#<tr data-log[^>]*>.*?</tr>#s', $this->tableOf($body), $m);

        return implode("\n", array_filter($m[0], static fn (string $row) => str_contains($row, $text)));
    }

    private function logCount(): int
    {
        return $this->database->table('admin_action_logs')->countAllResults();
    }

    private function row(int $id): array
    {
        return $this->database->table('admins')->where('id', $id)->get()->getRowArray();
    }

    // ----- 만들기 -----

    public function test_owner_creates_an_admin_and_sees_it_in_the_log(): void
    {
        $this->loginAs('owner');

        $result = $this->postWithCsrf('/admin/admins', [
            'email' => 'staff@test.local', 'name' => '새 운영자', 'role' => 'operator', 'password' => self::PASSWORD,
        ]);

        $result->assertStatus(303);
        $created = $this->database->table('admins')->where('email', 'staff@test.local')->get()->getRowArray();
        $this->assertNotNull($created);
        $this->assertSame('/admin/admins', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
        $this->assertSame('created=' . $created['id'], parse_url($result->getRedirectUrl(), PHP_URL_QUERY));

        $row = $this->rowsWith($this->body($this->get('/admin/logs')), '새 운영자');
        $this->assertStringContainsString('owner 관리자', $row);
        $this->assertStringContainsString('계정 만들기', $row);
    }

    public function test_create_with_bad_input_redraws_the_form_with_the_reason(): void
    {
        $this->loginAs('owner');
        $before = $this->logCount();

        $result = $this->postWithCsrf('/admin/admins', [
            'email' => 'staff@test.local', 'name' => '새 운영자', 'role' => 'operator', 'password' => 'short-pass',
        ]);

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('12자', $body);
        $this->assertStringContainsString('value="staff@test.local"', $body);   // 다시 치지 않게 남겨 둔다
        $this->assertStringNotContainsString('short-pass', $body);              // 비밀번호는 되돌려 보내지 않는다
        $this->assertSame($before, $this->logCount());
    }

    // ----- 역할·활성 변경 -----

    public function test_owner_changes_role_and_deactivates_another_admin(): void
    {
        $this->loginAs('owner');
        $staff = $this->createAdmin('operator');

        $this->get("/admin/admins/{$staff}")->assertOK();
        $result = $this->postWithCsrf("/admin/admins/{$staff}", ['role' => 'viewer']);   // 체크 안 한 상자 = 꺼짐

        $result->assertStatus(303);
        $this->assertSame('updated=' . $staff, parse_url($result->getRedirectUrl(), PHP_URL_QUERY));
        $this->assertSame('viewer', $this->row($staff)['role']);
        $this->assertSame('0', (string) $this->row($staff)['is_active']);

        $row = $this->rowsWith($this->body($this->get('/admin/logs')), '계정 수정');
        $this->assertStringContainsString('역할: 운영자 → 조회 전용', $row);
        $this->assertStringContainsString('상태: 사용 중 → 꺼짐', $row);
    }

    public function test_deactivating_yourself_is_refused_with_422(): void
    {
        $me = $this->loginAs('owner');
        $this->createAdmin('owner', 'second@test.local');

        $result = $this->postWithCsrf("/admin/admins/{$me}", ['role' => 'owner']);

        $result->assertStatus(422);
        $this->assertStringContainsString('자기 계정', $this->body($result));
        $this->assertSame('1', (string) $this->row($me)['is_active']);
    }

    public function test_edit_form_of_a_missing_admin_is_404(): void
    {
        $this->loginAs('owner');

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/admins/999999');
    }

    public function test_deactivated_admin_session_goes_back_to_login(): void
    {
        $staff = $this->loginAs('operator');
        Services::adminAccounts(false)->update($this->createAdmin('owner'), $staff, 'operator', false);

        $result = $this->get('/admin');

        $result->assertRedirect();
        $this->assertSame('/admin/login', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
    }

    // ----- 권한 -----

    public function test_operator_and_viewer_cannot_change_accounts_or_read_the_log(): void
    {
        $target = $this->createAdmin('viewer', 'target@test.local');

        foreach (['operator', 'viewer'] as $role) {
            $this->loginAs($role);
            $before = $this->logCount();

            $this->postWithCsrf('/admin/admins', [
                'email' => "made-by-{$role}@test.local", 'name' => '몰래', 'role' => 'owner', 'password' => self::PASSWORD,
            ])->assertStatus(403);
            $this->postWithCsrf("/admin/admins/{$target}", ['role' => 'owner', 'is_active' => '1'])->assertStatus(403);
            $this->get('/admin/logs')->assertStatus(403);

            $this->assertSame($before, $this->logCount(), $role);
            $this->assertSame('viewer', $this->row($target)['role'], $role);
            $this->assertSame(0, $this->database->table('admins')->where('email', "made-by-{$role}@test.local")->countAllResults());
        }
    }

    public function test_menu_shows_log_only_to_owner_and_password_to_everyone(): void
    {
        $this->loginAs('viewer');
        $viewer = $this->body($this->get('/admin'));
        $this->assertStringContainsString('href="/admin/password"', $viewer);
        $this->assertStringNotContainsString('href="/admin/logs"', $viewer);

        $this->loginAs('owner');
        $this->assertStringContainsString('href="/admin/logs"', $this->body($this->get('/admin')));
    }

    // ----- 내 비밀번호 -----

    public function test_viewer_changes_own_password(): void
    {
        $me = $this->loginAs('viewer');

        $this->get('/admin/password')->assertOK();
        $wrong = $this->postWithCsrf('/admin/password', [
            'current' => 'wrong-password-1', 'password' => 'new-password-5678', 'password_confirm' => 'new-password-5678',
        ]);
        $wrong->assertStatus(422);
        $this->assertStringContainsString('현재 비밀번호', $this->body($wrong));

        $mismatch = $this->postWithCsrf('/admin/password', [
            'current' => self::PASSWORD, 'password' => 'new-password-5678', 'password_confirm' => 'new-password-0000',
        ]);
        $mismatch->assertStatus(422);
        $this->assertStringContainsString('두 번', $this->body($mismatch));

        $result = $this->postWithCsrf('/admin/password', [
            'current' => self::PASSWORD, 'password' => 'new-password-5678', 'password_confirm' => 'new-password-5678',
        ]);
        $result->assertStatus(303);
        $this->assertSame('/admin/password', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
        $this->assertTrue(password_verify('new-password-5678', $this->row($me)['password_hash']));
        // 바꾼 화면은 로그인이 그대로 (다른 기기가 끊기는 것은 AdminAuthTest)
        $this->withSession($_SESSION)->get('/admin/password?changed=1')->assertOK();
    }

    // ----- 작업 로그 화면 -----

    public function test_log_filters_by_admin_action_and_period(): void
    {
        $me       = $this->loginAs('owner');
        $other    = $this->createAdmin('owner', 'other@test.local');
        $accounts = Services::adminAccounts(false);
        $staff    = $accounts->create($me, 'staff@test.local', '직원', 'operator', self::PASSWORD);
        $accounts->update($other, $staff, 'viewer', true);
        // 직원 만들기 로그를 40일 전으로: 기본 기간(최근 30일)에는 안 보인다
        $this->database->table('admin_action_logs')->where('target_id', $staff)->where('action', 'admin.create')
            ->update(['created_at' => date('Y-m-d H:i:s', strtotime('-40 days'))]);

        $default = $this->body($this->get('/admin/logs'));
        $this->assertStringContainsString('계정 수정', $this->tableOf($default));
        $this->assertStringNotContainsString('staff@test.local', $this->rowsWith($default, '계정 만들기'));

        $byAdmin = $this->tableOf($this->body($this->get('/admin/logs?admin=' . $other)));
        $this->assertStringContainsString('조회 전용', $byAdmin);
        $this->assertStringNotContainsString('계정 만들기', $byAdmin);

        $old = $this->tableOf($this->body($this->get('/admin/logs?action=admin.create&from=' . date('Y-m-d', strtotime('-60 days')))));
        $this->assertStringContainsString('staff@test.local', $old);
        $this->assertStringNotContainsString('계정 수정', $old);
    }

    public function test_log_shows_50_rows_per_page_newest_first(): void
    {
        $this->loginAs('owner');
        $now  = time();
        $rows = [];
        for ($i = 1; $i <= 55; $i++) {
            $rows[] = [
                'admin_id' => null, 'action' => 'admin.password', 'target_type' => 'admin', 'target_id' => $i,
                'created_at' => date('Y-m-d H:i:s', $now - (60 - $i)),
            ];
        }
        $this->database->table('admin_action_logs')->insertBatch($rows);

        $first  = $this->tableOf($this->body($this->get('/admin/logs')));
        $second = $this->tableOf($this->body($this->get('/admin/logs?page=2')));

        // owner 계정을 만든 로그 1줄 + 55줄 = 56줄 → 50 + 6
        $this->assertSame(50, substr_count($first, '<tr data-log'));
        $this->assertSame(6, substr_count($second, '<tr data-log'));

        preg_match_all('/data-log="(\d+)"/', $first, $m);
        $ids    = array_map('intval', $m[1]);
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids, '새 로그가 위에');
    }
}
