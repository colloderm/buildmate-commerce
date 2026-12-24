<?php

namespace Tests\Shared;

use BuildMate\Shared\Db;
use BuildMate\Shared\LoginThrottle;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PDO;
use Tests\Support\ResetTables;

/**
 * 로그인 시도 제한과 만료 토큰 정리 테스트 (2단계 Task 8).
 *
 * 규칙: 같은 이메일로 10분 안에 5번 틀리면 10분 동안 로그인을 막는다 (맞는 비밀번호여도).
 * 같은 접속 주소(IP)에서는 이메일을 바꿔 가며 틀려도 20번이면 막는다 (11단계 Task 1).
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
        // 이전 테스트의 실패 기록·토큰·회원·주문을 비운다 (기록이 쌓이면 다른 테스트가 잠김 상태로 시작한다)
        ResetTables::clear($this->pdo);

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

        $this->failTimes('recent@test.local', 1);
        // 오래된 기록은 직접 넣는다: 실패를 적을 때도 지난 기록을 지우므로(11단계 Task 1) attempt()로는 남길 수 없다
        $this->pdo->exec("INSERT INTO login_attempts (email_hash, attempted_at) VALUES (SHA2('old', 256), '2000-01-01 00:00:00')");

        $this->assertSame(2, $this->auth->purgeExpired());   // 만료 토큰 1 + 오래된 기록 1
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM auth_tokens')->fetchColumn());
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }

    // ---- 접속 주소(IP) 기준 제한 (11단계 Task 1) ----
    // 주소는 문서용으로 정해진 값(RFC 5737·3849)을 쓴다

    /** 이메일을 바꿔 가며 $times번 틀린다 (이메일 기준 제한에는 걸리지 않는 시도) */
    private function failFromIp(string $ip, int $times): void
    {
        $auth = new SharedAuth($this->pdo, ip: $ip);
        for ($i = 0; $i < $times; $i++) {
            $auth->attempt("victim{$i}@test.local", 'wrong-password');
        }
    }

    /** 이메일을 바꿔 가며 20번 틀린 IP는 맞는 비밀번호여도 막히고, 다른 IP는 그대로 로그인된다 */
    public function test_twenty_failures_across_emails_lock_only_that_ip(): void
    {
        $this->failFromIp('203.0.113.7', 19);
        $this->assertFalse((new SharedAuth($this->pdo, ip: '203.0.113.7'))->isLocked('a@test.local'));

        $this->failFromIp('203.0.113.7', 1);
        $blocked = new SharedAuth($this->pdo, ip: '203.0.113.7');
        $this->assertTrue($blocked->isLocked('a@test.local'));
        $this->assertNull($blocked->attempt('a@test.local', 'pass1234!'));

        $this->assertNotNull((new SharedAuth($this->pdo, ip: '203.0.113.8'))->attempt('a@test.local', 'pass1234!'));
    }

    /** IP 잠금도 10분이 지나면 풀린다 */
    public function test_ip_lock_ends_after_the_window(): void
    {
        $this->failFromIp('203.0.113.7', 20);
        $this->pdo->exec("UPDATE login_attempts SET attempted_at = '2000-01-01 00:00:00'");

        $this->assertNotNull((new SharedAuth($this->pdo, ip: '203.0.113.7'))->attempt('a@test.local', 'pass1234!'));
    }

    /** 내 계정으로 한 번 로그인해도, 남의 이메일에 틀린 기록은 지워지지 않는다 (중간에 성공을 끼워 제한을 피하지 못함) */
    public function test_own_success_does_not_reset_the_ip_count(): void
    {
        $this->failFromIp('203.0.113.7', 19);
        $auth = new SharedAuth($this->pdo, ip: '203.0.113.7');
        $this->assertNotNull($auth->attempt('a@test.local', 'pass1234!'));
        $this->failFromIp('203.0.113.7', 1);

        $this->assertTrue($auth->isLocked('a@test.local'));
    }

    /** IPv6는 한 집이 앞 64비트가 같은 주소를 무수히 받으므로 하나로 센다. 앞부분이 다르면 다른 곳이다 */
    public function test_ipv6_addresses_in_the_same_64_block_count_together(): void
    {
        $this->failFromIp('2001:db8:1:2::1', 10);
        $this->failFromIp('2001:db8:1:2:ffff::9', 10);

        $this->assertTrue((new SharedAuth($this->pdo, ip: '2001:db8:1:2::5'))->isLocked('a@test.local'));
        $this->assertFalse((new SharedAuth($this->pdo, ip: '2001:db8:1:3::5'))->isLocked('a@test.local'));
    }

    /** IPv4를 IPv6 모양으로 적은 주소(::ffff:…)는 같은 IPv4로 센다. 64비트로 묶으면 모든 IPv4가 한 묶음이 된다 */
    public function test_ipv4_mapped_address_counts_as_that_ipv4(): void
    {
        $this->failFromIp('::ffff:203.0.113.7', 20);

        $this->assertTrue((new SharedAuth($this->pdo, ip: '203.0.113.7'))->isLocked('a@test.local'));
        $this->assertFalse((new SharedAuth($this->pdo, ip: '::ffff:203.0.113.8'))->isLocked('a@test.local'));
    }

    /** 비밀번호를 공개한 데모 계정은 남이 5번 틀려도 잠기지 않는다. 그래도 같은 IP 20번 제한은 받는다 */
    public function test_demo_account_is_not_locked_by_email_but_still_by_ip(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([SharedAuth::DEMO_EMAIL, password_hash('pass1234!', PASSWORD_DEFAULT), '데모', $now, $now]);
        $bad = new SharedAuth($this->pdo, ip: '203.0.113.7');

        for ($i = 0; $i < 20; $i++) {
            // 대소문자를 바꿔 적어도 같은 데모 계정이다
            $bad->attempt($i % 2 === 0 ? SharedAuth::DEMO_EMAIL : strtoupper(SharedAuth::DEMO_EMAIL), 'wrong-password');
        }

        $this->assertNotNull((new SharedAuth($this->pdo, ip: '203.0.113.8'))->attempt(SharedAuth::DEMO_EMAIL, 'pass1234!'));
    }

    /** 위와 같은 상황에서 틀린 쪽 IP는 막힌다 */
    public function test_ip_that_failed_twenty_times_on_the_demo_account_is_locked(): void
    {
        $bad = new SharedAuth($this->pdo, ip: '203.0.113.7');
        for ($i = 0; $i < 20; $i++) {
            $bad->attempt(SharedAuth::DEMO_EMAIL, 'wrong-password');
        }

        $this->assertTrue($bad->isLocked(SharedAuth::DEMO_EMAIL));
    }

    // ---- 동시에 들어온 시도 (14단계) ----

    /**
     * 비밀번호 확인은 0.2초쯤 걸린다. 그 사이에 들어온 시도도 세지 않으면, 한꺼번에 보낸 요청이 모두 "아직 5번이 안 됨"으로 통과한다.
     * 여기서는 다섯 개가 아직 확인 중인 상황을 만들고 여섯 번째를 본다 (실제 동시 요청은 check-shared-login.sh)
     */
    public function test_attempts_still_being_checked_count_toward_the_limit(): void
    {
        $throttle = new LoginThrottle($this->pdo, 'member');
        for ($i = 0; $i < 5; $i++) {
            $this->assertNotNull($throttle->begin('a@test.local'));
        }

        $this->assertNull($throttle->begin('a@test.local'));
        $this->assertNull($this->auth->attempt('a@test.local', 'pass1234!'));
        $this->assertSame(5, (int) $this->pdo->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn(), '거절된 시도는 기록하지 않아 잠금이 늘어나지 않는다');
    }

    /** IP 기준도 같다. 이메일을 바꿔 가며 한꺼번에 보내도 20개까지만 확인한다 */
    public function test_attempts_still_being_checked_count_toward_the_ip_limit(): void
    {
        $throttle = new LoginThrottle($this->pdo, 'member', '203.0.113.7');
        for ($i = 0; $i < 20; $i++) {
            $this->assertNotNull($throttle->begin("victim{$i}@test.local"));
        }

        $this->assertNull($throttle->begin('a@test.local'));
        $this->assertNotNull((new LoginThrottle($this->pdo, 'member', '203.0.113.8'))->begin('a@test.local'));
    }

    /** 실패로 세지 않을 시도(꺼진 관리자의 맞는 비밀번호)는 자기 기록만 지운다 */
    public function test_forgetting_an_attempt_removes_only_that_one(): void
    {
        $throttle = new LoginThrottle($this->pdo, 'member');
        $first    = $throttle->begin('a@test.local');
        $second   = $throttle->begin('a@test.local');

        $throttle->forget((int) $second);

        $this->assertSame([$first], array_map('intval', $this->pdo->query('SELECT id FROM login_attempts')->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** IP는 개인정보라 판단에 필요한 10분만 둔다: 새 실패를 적을 때 10분 지난 기록을 지운다 */
    public function test_recording_a_failure_deletes_rows_older_than_the_window(): void
    {
        $this->failFromIp('203.0.113.7', 3);
        $this->pdo->exec("UPDATE login_attempts SET attempted_at = '2000-01-01 00:00:00'");
        $this->failFromIp('203.0.113.8', 1);

        $this->assertSame(['203.0.113.8'], $this->pdo->query('SELECT ip FROM login_attempts')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** IP를 모르거나(명령줄) 이상한 값이면 NULL로 적고 이메일 기준만 쓴다 (모르는 곳끼리 한 묶음으로 잠그지 않음) */
    public function test_unknown_ip_is_not_counted(): void
    {
        $this->failFromIp('not-an-ip', 20);

        $this->assertFalse((new SharedAuth($this->pdo, ip: 'not-an-ip'))->isLocked('a@test.local'));
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(ip) FROM login_attempts')->fetchColumn());
    }
}
