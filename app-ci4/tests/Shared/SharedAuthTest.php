<?php

namespace Tests\Shared;

use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PDO;
use Tests\Support\ResetTables;

/**
 * 레거시·CI4 공유 인증 클래스(SharedAuth) 테스트 (1단계 Task 3).
 *
 * 로그인은 보안이 걸린 로직이라 구현보다 테스트를 먼저 썼다.
 * 테스트 DB(buildmate_test)에서만 실행된다 (Config\Database: testing 환경이면 tests 그룹).
 */
final class SharedAuthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    // App 네임스페이스의 마이그레이션(members, auth_tokens)으로 테스트 DB에 테이블을 만든다.
    // CI4 기본값은 'Tests\Support'(예제 테이블)라서 직접 지정해야 한다.
    protected $namespace = 'App';

    // 테이블은 테스트 실행당 한 번만 만든다. 테스트마다 지웠다 만들면 느리기 때문에,
    // 대신 setUp()에서 데이터만 비운다.
    protected $migrateOnce = true;

    private PDO $pdo;
    private SharedAuth $auth;
    private int $memberId;

    protected function setUp(): void
    {
        parent::setUp();

        // 레거시와 똑같이 PDO로 연결한다 (SharedAuth는 CI4에 의존하지 않는 순수 PHP 클래스)
        $this->pdo = Db::connect(getenv('DB_TEST_NAME'));

        // 이전 테스트가 남긴 데이터를 비운다 (자식 → 부모 순서, 로그인 실패 기록·주문 포함. 목록은 ResetTables 한 곳)
        ResetTables::clear($this->pdo);

        $now  = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
        );
        $stmt->execute(['a@test.local', password_hash('pass1234!', PASSWORD_DEFAULT), '테스터', $now, $now]);
        $this->memberId = (int) $this->pdo->lastInsertId();

        $this->auth = new SharedAuth($this->pdo);
    }

    /** 맞는 이메일·비밀번호면 쿠키에 넣을 토큰(16진수 64자)을 돌려준다. */
    public function test_attempt_returns_64char_token_for_valid_credentials(): void
    {
        $token = $this->auth->attempt('a@test.local', 'pass1234!');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
    }

    /** 비밀번호가 틀린 경우와 없는 이메일인 경우 결과가 똑같이 null이다 (가입 여부를 드러내지 않음). */
    public function test_attempt_returns_null_for_wrong_password_and_unknown_email(): void
    {
        $this->assertNull($this->auth->attempt('a@test.local', 'wrong'));
        $this->assertNull($this->auth->attempt('nobody@test.local', 'pass1234!'));
    }

    /** DB에는 원본 토큰이 아니라 sha256 해시만 저장한다 (DB가 유출돼도 쿠키를 만들 수 없게). */
    public function test_token_is_stored_as_sha256_hash_only(): void
    {
        $token = $this->auth->attempt('a@test.local', 'pass1234!');
        $row   = $this->pdo->query('SELECT token_hash FROM auth_tokens')->fetch();

        $this->assertSame(hash('sha256', $token), $row['token_hash']);
        $this->assertNotSame($token, $row['token_hash']);
    }

    /** 유효한 토큰이면 그 회원의 id·이름을 돌려준다. */
    public function test_memberFromToken_returns_member_for_valid_token(): void
    {
        $token  = $this->auth->attempt('a@test.local', 'pass1234!');
        $member = $this->auth->memberFromToken($token);

        $this->assertSame($this->memberId, $member['id']);
        $this->assertSame('테스터', $member['name']);
    }

    /** 만료 시각이 지난 토큰은 비로그인으로 취급한다. */
    public function test_memberFromToken_returns_null_for_expired_token(): void
    {
        $token = $this->auth->attempt('a@test.local', 'pass1234!');
        $this->pdo->exec("UPDATE auth_tokens SET expires_at = '2000-01-01 00:00:00'");

        $this->assertNull($this->auth->memberFromToken($token));
    }

    /** 쿠키가 없거나, 비었거나, 위조됐거나, SQL 공격 문자열이어도 에러 없이 비로그인(null)이다. */
    public function test_memberFromToken_returns_null_for_null_empty_or_forged_token(): void
    {
        $this->assertNull($this->auth->memberFromToken(null));
        $this->assertNull($this->auth->memberFromToken(''));
        $this->assertNull($this->auth->memberFromToken(str_repeat('a', 64)));
        $this->assertNull($this->auth->memberFromToken("' OR 1=1 --"));
    }

    /** 로그아웃한 토큰은 다시 보내도 로그인되지 않는다 (DB에서 삭제되므로). */
    public function test_logout_invalidates_token(): void
    {
        $token = $this->auth->attempt('a@test.local', 'pass1234!');
        $this->auth->logout($token);

        $this->assertNull($this->auth->memberFromToken($token));
    }

    // ===== 9단계 Task 2: 비밀번호 변경 (구현보다 먼저 썼다) =====

    /** 다른 회원 한 명과 그 회원의 로그인 토큰 */
    private function otherMemberToken(): string
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute(['b@test.local', password_hash('other1234!', PASSWORD_DEFAULT), '다른회원', $now, $now]);

        return $this->auth->attempt('b@test.local', 'other1234!');
    }

    /** 지금 비밀번호가 틀리면 아무것도 바뀌지 않는다 (비밀번호도, 다른 기기 로그인도) */
    public function test_changePassword_with_wrong_current_changes_nothing(): void
    {
        $here  = $this->auth->attempt('a@test.local', 'pass1234!');
        $there = $this->auth->attempt('a@test.local', 'pass1234!');

        $this->assertSame('wrong', $this->auth->changePassword($this->memberId, $here, 'nope', 'newpass5678!'));

        $this->assertNotNull($this->auth->memberFromToken($there));
        $this->assertNotNull($this->auth->attempt('a@test.local', 'pass1234!'));
    }

    /** 성공하면 새 비밀번호로만 로그인되고, 지금 기기만 로그인이 남는다. 다른 회원 로그인은 그대로 */
    public function test_changePassword_keeps_only_current_token_and_switches_password(): void
    {
        $here  = $this->auth->attempt('a@test.local', 'pass1234!');
        $there = $this->auth->attempt('a@test.local', 'pass1234!');
        $other = $this->otherMemberToken();

        $this->assertSame('changed', $this->auth->changePassword($this->memberId, $here, 'pass1234!', 'newpass5678!'));

        $this->assertNotNull($this->auth->memberFromToken($here), '지금 기기는 로그인 유지');
        $this->assertNull($this->auth->memberFromToken($there), '다른 기기는 로그인 풀림');
        $this->assertNotNull($this->auth->memberFromToken($other), '다른 회원은 그대로');
        $this->assertNull($this->auth->attempt('a@test.local', 'pass1234!'), '옛 비밀번호는 안 됨');
        $this->assertNotNull($this->auth->attempt('a@test.local', 'newpass5678!'), '새 비밀번호로 로그인');
    }

    /** 지금 비밀번호를 5번 틀리면 로그인과 같은 규칙으로 잠긴다 (몰래 쓰는 화면에서 맞혀 보기 방지) */
    public function test_changePassword_counts_wrong_current_toward_lock(): void
    {
        $here = $this->auth->attempt('a@test.local', 'pass1234!');
        for ($i = 0; $i < 5; $i++) {
            $this->auth->changePassword($this->memberId, $here, 'nope' . $i, 'newpass5678!');
        }

        $this->assertSame('locked', $this->auth->changePassword($this->memberId, $here, 'pass1234!', 'newpass5678!'));
        $this->assertTrue($this->auth->isLocked('a@test.local'));
    }

    /** 데모 회원(시연 사이트 공개 계정)은 비밀번호를 바꿀 수 없다: 바뀌면 다음 초기화까지 다른 방문자가 못 들어온다 */
    public function test_changePassword_refuses_demo_member(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([SharedAuth::DEMO_EMAIL, password_hash('demo1234!', PASSWORD_DEFAULT), '데모회원', $now, $now]);
        $demoId = (int) $this->pdo->lastInsertId();
        $token  = $this->auth->attempt(SharedAuth::DEMO_EMAIL, 'demo1234!');

        $this->assertSame('demo', $this->auth->changePassword($demoId, $token, 'demo1234!', 'newpass5678!'));
        $this->assertNotNull($this->auth->attempt(SharedAuth::DEMO_EMAIL, 'demo1234!'));
    }
}
