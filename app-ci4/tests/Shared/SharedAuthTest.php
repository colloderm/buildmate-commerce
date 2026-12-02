<?php

namespace Tests\Shared;

use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use PDO;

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

        // 이전 테스트가 남긴 데이터를 비운다. members는 외래 키가 걸려 있어 TRUNCATE가 안 되므로
        // DELETE를 쓰고, 자식 테이블(auth_tokens)부터 지운다.
        // 로그인 실패 기록(2단계 Task 8)도 비운다: 쌓이면 다른 테스트가 잠김 상태로 시작할 수 있다
        $this->pdo->exec('DELETE FROM login_attempts');
        $this->pdo->exec('DELETE FROM auth_tokens');
        $this->pdo->exec('DELETE FROM members');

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
}
