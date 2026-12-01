<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * GET /api/me 테스트 (1단계 Task 4).
 *
 * CI4가 bm_auth 쿠키로 공유 로그인(SharedAuth)을 알아보는지 HTTP 요청 단위로 확인한다.
 * FeatureTestTrait는 실제 웹서버 없이 CI4의 라우팅 → 컨트롤러 → 응답 전체를 실행한다.
 */
final class ApiMeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    // App 마이그레이션(members, auth_tokens)으로 테스트 DB를 준비하고, 실행당 한 번만 만든다
    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private int $memberId;

    protected function setUp(): void
    {
        parent::setUp();

        // SharedAuthTest와 같은 방식으로 데이터를 비우고 테스트 회원 1명을 넣는다
        $pdo = Db::connect(getenv('DB_TEST_NAME'));
        $pdo->exec('DELETE FROM auth_tokens');
        $pdo->exec('DELETE FROM members');

        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)')
            ->execute(['a@test.local', password_hash('pass1234!', PASSWORD_DEFAULT), '테스터', $now, $now]);
        $this->memberId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        // 다음 테스트에 쿠키가 남지 않게 지운다
        service('superglobals')->unsetCookie('bm_auth');

        parent::tearDown();
    }

    /**
     * 요청에 보낼 쿠키를 설정한다.
     *
     * 왜 $_COOKIE에 직접 넣지 않나: CI4 4.7부터 요청 객체는 $_COOKIE를 직접 읽지 않고
     * superglobals 서비스가 복사해 둔 값을 읽는다. 이 서비스로 넣어야 요청에 전달된다.
     * (계획서의 $_COOKIE 방식은 4.6 이하 기준)
     */
    private function sendCookie(array|string $value): void
    {
        service('superglobals')->setCookie('bm_auth', $value);
    }

    /** 쿠키가 없으면 비로그인: 401과 {"member":null} */
    public function test_returns_401_without_cookie(): void
    {
        $result = $this->get('api/me');

        $result->assertStatus(401);
        $result->assertJSONExact(['member' => null]);
    }

    /** 유효한 토큰 쿠키면 그 회원의 id·이름 (이메일은 응답에 없음) */
    public function test_returns_member_for_valid_cookie(): void
    {
        $this->sendCookie(service('sharedAuth')->attempt('a@test.local', 'pass1234!'));

        $result = $this->get('api/me');

        $result->assertStatus(200);
        $result->assertJSONExact(['member' => ['id' => $this->memberId, 'name' => '테스터']]);
    }

    /** 형식은 맞지만 발급한 적 없는 토큰(위조)이면 비로그인 */
    public function test_returns_401_for_forged_cookie(): void
    {
        $this->sendCookie(str_repeat('f', 64));

        $this->get('api/me')->assertStatus(401);
    }

    /**
     * (계획서에 추가) PHP는 "bm_auth[]=x" 쿠키를 배열로 받는다.
     * 문자열만 받는 memberFromToken()에 그대로 넘기면 타입 에러(500)가 나므로, 비로그인(401)이어야 한다.
     */
    public function test_returns_401_for_array_cookie(): void
    {
        $this->sendCookie(['x']);

        $result = $this->get('api/me');

        $result->assertStatus(401);
        $result->assertJSONExact(['member' => null]);
    }
}
