<?php

namespace Tests\Shared;

use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PDO;

/**
 * 로그인 시도 제한과 만료 토큰 정리 테스트 (2단계 Task 8).
 *
 * 규칙: 같은 이메일로 10분 안에 5번 틀리면 10분 동안 로그인을 막는다 (맞는 비밀번호여도).
 * 무차별 대입(비밀번호를 계속 바꿔 넣어 맞히기)을 막는 보안 로직이라 구현보다 테스트를 먼저 썼다.
 */
final class SharedAuthThrottleTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    // App 마이그레이션(members, auth_tokens, login_attempts …)으로 테스트 DB를 준비하고, 실행당 한 번만 만든다
    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private PDO $pdo;
    private SharedAuth $auth;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = Db::connect(getenv('DB_TEST_NAME'));
        // 이전 테스트의 실패 기록·토큰·회원을 비운다 (기록이 쌓이면 다른 테스트가 잠김 상태로 시작한다)
        $this->pdo->exec('DELETE FROM login_attempts');
        $this->pdo->exec('DELETE FROM auth_tokens');
        $this->pdo->exec('DELETE FROM members');

        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute(['a@test.local', password_hash('pass1234!', PASSWORD_DEFAULT), '테스터', $now, $now]);

        $this->auth = new SharedAuth($this->pdo);
    }

    /** 틀린 비밀번호로 $times번 로그인을 시도한다 (매번 실패해야 한다) */
    private function failTimes(string $email, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->assertNull($this->auth->attempt($email, 'wrong-password'));
        }
    }

    /** 5번 틀리면 잠기고, 그 뒤에는 맞는 비밀번호여도 로그인되지 않는다 */
    public function test_fifth_failure_locks_even_the_correct_password(): void
    {
        $this->failTimes('a@test.local', 5);

        $this->assertTrue($this->auth->isLocked('a@test.local'));
        $this->assertNull($this->auth->attempt('a@test.local', 'pass1234!'));
    }

    /** 4번까지는 잠기지 않는다 */
    public function test_four_failures_still_allow_login(): void
    {
        $this->failTimes('a@test.local', 4);

        $this->assertFalse($this->auth->isLocked('a@test.local'));
        $this->assertNotNull($this->auth->attempt('a@test.local', 'pass1234!'));
    }

    /** 실패 기록이 10분보다 오래되면 세지 않으므로 다시 로그인할 수 있다 */
    public function test_lock_ends_when_failures_are_older_than_window(): void
    {
        $this->failTimes('a@test.local', 5);
        $this->pdo->exec("UPDATE login_attempts SET attempted_at = '2000-01-01 00:00:00'");

        $this->assertFalse($this->auth->isLocked('a@test.local'));
        $this->assertNotNull($this->auth->attempt('a@test.local', 'pass1234!'));
    }

    /** 다른 이메일의 실패는 영향을 주지 않는다 */
    public function test_other_email_is_not_affected(): void
    {
        $this->failTimes('other@test.local', 5);

        $this->assertFalse($this->auth->isLocked('a@test.local'));
        $this->assertNotNull($this->auth->attempt('a@test.local', 'pass1234!'));
    }

    /** 대소문자만 바꾼 이메일도 같은 이메일로 센다 (DB는 대소문자를 구분하지 않으므로 우회 방지) */
    public function test_case_variant_email_counts_as_the_same(): void
    {
        $this->failTimes('A@Test.Local', 5);

        $this->assertTrue($this->auth->isLocked('a@test.local'));
        $this->assertNull($this->auth->attempt('a@test.local', 'pass1234!'));
    }

    /** 없는 이메일도 똑같이 잠긴다 (가입된 이메일만 잠기면 잠김 여부로 가입 여부가 드러난다) */
    public function test_unknown_email_is_locked_too(): void
    {
        $this->failTimes('nobody@test.local', 5);

        $this->assertTrue($this->auth->isLocked('nobody@test.local'));
    }

    /** 로그인에 성공하면 그 이메일의 실패 기록이 지워진다 (다시 4번 틀려도 잠기지 않음) */
    public function test_success_clears_failures(): void
    {
        $this->failTimes('a@test.local', 4);
        $this->assertNotNull($this->auth->attempt('a@test.local', 'pass1234!'));
        $this->failTimes('a@test.local', 4);

        $this->assertFalse($this->auth->isLocked('a@test.local'));
    }

    /** 정리: 만료된 토큰과 오래된 실패 기록만 지우고, 유효한 토큰·최근 기록은 남긴다 */
    public function test_purgeExpired_removes_only_stale_rows(): void
    {
        $this->auth->attempt('a@test.local', 'pass1234!');
        $this->auth->attempt('a@test.local', 'pass1234!');
        $this->pdo->exec("UPDATE auth_tokens SET expires_at = '2000-01-01 00:00:00' ORDER BY id LIMIT 1");

        $this->failTimes('old@test.local', 1);
        $this->pdo->exec("UPDATE login_attempts SET attempted_at = '2000-01-01 00:00:00'");
        $this->failTimes('recent@test.local', 1);

        $this->assertSame(2, $this->auth->purgeExpired());   // 만료 토큰 1 + 오래된 기록 1
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }
}
