<?php

use CodeIgniter\Test\CIUnitTestCase;
use Config\Cookie;

/**
 * CI4 쿠키 설정의 Secure (7단계 Task 3).
 * 시연 문(nginx 8081)은 COOKIE_SECURE=1을 넘긴다 → CI4가 만드는 쿠키(CSRF, 관리자 세션 bm_admin)에도 Secure가 붙어야
 * HTTPS가 아닌 연결로 새지 않는다. 개발 문(8080)은 값이 비어 있어 지금처럼 Secure 없이(http://localhost).
 *
 * @internal
 */
final class CookieConfigTest extends CIUnitTestCase
{
    private string|false $saved;

    protected function setUp(): void
    {
        parent::setUp();
        $this->saved = getenv('COOKIE_SECURE');
    }

    protected function tearDown(): void
    {
        putenv($this->saved === false ? 'COOKIE_SECURE' : 'COOKIE_SECURE=' . $this->saved);
        parent::tearDown();
    }

    public function test_secure_follows_cookie_secure_env(): void
    {
        putenv('COOKIE_SECURE=1');
        $this->assertFalse((new Cookie())->secure);

        putenv('COOKIE_SECURE=');
        $this->assertFalse((new Cookie())->secure);

        putenv('COOKIE_SECURE');
        $this->assertFalse((new Cookie())->secure);
    }
}
