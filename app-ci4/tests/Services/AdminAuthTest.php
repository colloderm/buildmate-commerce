<?php

namespace Tests\Services;

use App\Services\AdminAccounts;
use App\Services\AdminAuth;
use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 로그인 서비스 (4단계 Task 1). 보안 로직이라 구현보다 먼저 썼다.
 *
 * 확인하는 규칙:
 * - 로그인: 성공하면 세션 번호를 새로 발급(세션 고정 방지), 실패 문구는 이유를 가리지 않음, 비활성 계정 거부
 * - 실패 제한: 고객과 같은 규칙(10분 안에 5번 → 잠금)이지만 기록은 서로 섞이지 않음
 * - 세션 시간: 30분 동안 요청이 없거나 로그인한 지 8시간이 지나면 로그아웃
 *
 * 세션은 CIUnitTestCase가 넣어 주는 MockSession($_SESSION 배열)을 쓴다. 시간이 지난 상황은 세션에 든 시각을
 * 과거로 바꿔서 만든다 (실제로 30분을 기다리지 않는다).
 */
final class AdminAuthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const PASSWORD = 'admin-pass-1234';

    private BaseConnection $database;
    private AdminAuth $auth;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->auth     = Services::adminAuth(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function adminRow(string $email): array
    {
        return $this->database->table('admins')->where('email', $email)->get()->getRowArray();
    }

    /** 계정 만들기 규칙은 Tests\Services\AdminAccountsTest가 확인한다 (4단계 Task 2에서 AdminAccounts로 옮김) */
    private function createAdmin(string $email, string $name, string $role, string $password): int
    {
        return Services::adminAccounts(false)->create(null, $email, $name, $role, $password);
    }

    // ----- 로그인 -----

    public function test_successful_login_starts_a_fresh_session(): void
    {
        $id = $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);

        $admin = $this->auth->attempt('boss@test.local', self::PASSWORD);

        $this->assertSame(['id' => $id, 'email' => 'boss@test.local', 'name' => '대표', 'role' => 'owner'], $admin);
        $this->assertSame($id, session('admin_id'));
        // 세션 고정 공격 방지: 로그인 전에 받은 세션 번호를 로그인 뒤에 쓰지 않는다
        $this->assertTrue(session()->didRegenerate);
        $this->assertNotNull($this->adminRow('boss@test.local')['last_login_at']);
    }

    public function test_wrong_password_and_unknown_email_fail_the_same_way(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);

        $this->assertNull($this->auth->attempt('boss@test.local', 'wrong-password-123'));
        $this->assertNull($this->auth->attempt('nobody@test.local', self::PASSWORD));
        $this->assertNull(session('admin_id'));
    }

    public function test_inactive_admin_cannot_log_in_even_with_the_right_password(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->database->table('admins')->where('email', 'boss@test.local')->update(['is_active' => 0]);

        $this->assertNull($this->auth->attempt('boss@test.local', self::PASSWORD));
        $this->assertNull(session('admin_id'));
        // 비밀번호는 맞았으므로 실패로 세지 않는다
        $this->assertSame(0, $this->database->table('login_attempts')->countAllResults());
    }

    public function test_five_failures_lock_the_admin_even_with_the_right_password(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);

        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($this->auth->attempt('boss@test.local', 'wrong-password-123'));
        }

        $this->assertTrue($this->auth->isLocked('boss@test.local'));
        $this->assertNull($this->auth->attempt('boss@test.local', self::PASSWORD));
    }

    /** 비밀번호를 공개한 체험 관리자는 남이 5번 틀려도 잠기지 않는다 (11단계 Task 1). 다른 관리자는 위 테스트처럼 잠긴다 */
    public function test_trial_admin_is_not_locked_by_email(): void
    {
        $this->createAdmin(AdminAccounts::TRIAL_EMAIL, '체험 관리자', 'viewer', self::PASSWORD);

        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt(AdminAccounts::TRIAL_EMAIL, 'wrong-password-123');
        }

        $this->assertFalse($this->auth->isLocked(AdminAccounts::TRIAL_EMAIL));
        $this->assertNotNull($this->auth->attempt(AdminAccounts::TRIAL_EMAIL, self::PASSWORD));
    }

    /** 관리자 로그인도 IP 기준으로 센다: service('adminAuth')가 요청의 접속 주소를 넘긴다 (11단계 Task 1) */
    public function test_twenty_failures_from_one_ip_lock_admin_login(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        service('superglobals')->setServer('REMOTE_ADDR', '203.0.113.7');
        Services::resetSingle('request');
        $auth = Services::adminAuth(false);

        for ($i = 0; $i < 20; $i++) {
            $auth->attempt("victim{$i}@test.local", 'wrong-password-123');
        }

        $this->assertNull($auth->attempt('boss@test.local', self::PASSWORD));
        $this->assertSame(20, $this->database->table('login_attempts')->where(['scope' => 'admin', 'ip' => '203.0.113.7'])->countAllResults());
    }

    public function test_admin_failures_do_not_lock_the_customer_with_the_same_email_and_vice_versa(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => 'same@test.local', 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
            'name' => '고객', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->createAdmin('same@test.local', '관리자', 'owner', self::PASSWORD);
        $shared = new SharedAuth(Db::connect(getenv('DB_TEST_NAME')));

        // 관리자 쪽 5번 실패 → 관리자만 잠김
        for ($i = 0; $i < 5; $i++) {
            $this->auth->attempt('same@test.local', 'wrong-password-123');
        }
        $this->assertTrue($this->auth->isLocked('same@test.local'));
        $this->assertFalse($shared->isLocked('same@test.local'));
        $this->assertNotNull($shared->attempt('same@test.local', 'pass1234!'));

        // 반대로: 고객 쪽 5번 실패는 관리자 잠금과 상관없다 (관리자 기록을 비우고 확인)
        $this->database->table('login_attempts')->where('scope', 'admin')->delete();
        for ($i = 0; $i < 5; $i++) {
            $shared->attempt('same@test.local', 'wrong');
        }
        $this->assertTrue($shared->isLocked('same@test.local'));
        $this->assertFalse($this->auth->isLocked('same@test.local'));
        $this->assertNotNull($this->auth->attempt('same@test.local', self::PASSWORD));
    }

    // ----- 세션 시간 -----

    public function test_current_returns_the_logged_in_admin(): void
    {
        $id = $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);

        $this->assertSame($id, $this->auth->current()['id']);
    }

    public function test_current_is_null_without_login(): void
    {
        $this->assertNull($this->auth->current());
    }

    public function test_thirty_minutes_without_a_request_logs_out(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);
        $_SESSION['admin_seen_at'] = time() - AdminAuth::IDLE_SECONDS - 1;

        $this->assertNull($this->auth->current());
        $this->assertNull(session('admin_id'));   // 세션에서도 지워져 다음 요청도 로그아웃 상태
    }

    public function test_a_request_within_thirty_minutes_keeps_the_session_alive(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);
        $_SESSION['admin_seen_at'] = time() - AdminAuth::IDLE_SECONDS + 60;

        $this->assertNotNull($this->auth->current());
        // 요청할 때마다 마지막 활동 시각이 지금으로 바뀐다
        $this->assertGreaterThanOrEqual(time() - 1, session('admin_seen_at'));
    }

    public function test_eight_hours_after_login_logs_out_even_when_active(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);
        $_SESSION['admin_login_at'] = time() - AdminAuth::MAX_SESSION_SECONDS - 1;
        $_SESSION['admin_seen_at']  = time();

        $this->assertNull($this->auth->current());
    }

    public function test_deactivated_admin_is_logged_out_on_the_next_request(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);
        $this->database->table('admins')->where('email', 'boss@test.local')->update(['is_active' => 0]);

        $this->assertNull($this->auth->current());
        $this->assertNull(session('admin_id'));
    }

    /** 비밀번호를 바꾸는 흔한 이유는 "누가 내 계정을 쓰는 것 같아서"다. 예전 비밀번호로 연 다른 기기의 로그인은 끊겨야 한다 (14단계) */
    public function test_a_session_opened_with_the_old_password_ends_after_a_change(): void
    {
        $id = $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);

        Services::adminAccounts(false)->changePassword($id, self::PASSWORD, 'new-password-5678');

        $this->assertNull($this->auth->current());
        $this->assertNull(session('admin_id'));
    }

    /** 바꾼 본인의 기기는 로그인이 그대로다. 세션 번호는 새로 받는다 */
    public function test_the_device_that_changed_the_password_stays_logged_in(): void
    {
        $id = $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);
        Services::adminAccounts(false)->changePassword($id, self::PASSWORD, 'new-password-5678');
        session()->didRegenerate = false;

        $this->auth->keepAfterPasswordChange($id);

        $this->assertSame($id, $this->auth->current()['id']);
        $this->assertTrue(session()->didRegenerate);
    }

    /** 비밀번호 표시가 없는 세션(이 규칙이 생기기 전에 로그인한 것)은 다시 로그인해야 한다 */
    public function test_a_session_without_the_password_mark_is_logged_out(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);
        unset($_SESSION['admin_mark']);

        $this->assertNull($this->auth->current());
    }

    public function test_logout_clears_the_session(): void
    {
        $this->createAdmin('boss@test.local', '대표', 'owner', self::PASSWORD);
        $this->auth->attempt('boss@test.local', self::PASSWORD);

        $this->auth->logout();

        $this->assertNull($this->auth->current());
    }
}
