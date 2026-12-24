<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * CI4 폼의 CSRF 토큰은 화면마다 다른 모양 (14단계).
 * 압축해서 보내는 HTTPS 화면에 늘 같은 비밀 값이 있으면, 응답 크기의 차이로 그 값을 짐작할 수 있다(BREACH).
 * 그래서 폼에는 무작위 값으로 가린 토큰을 넣는다 (Config\Security의 tokenRandomize).
 * 가린 토큰을 받아 주고 틀린 토큰을 거절하는지는 화면 테스트가, 레거시 폼(inc/csrf.php)은 scripts/check-shared-login.sh가 확인한다.
 *
 * @internal
 */
final class CsrfTokenTest extends CIUnitTestCase
{
    public function test_form_token_changes_every_time(): void
    {
        $this->assertNotSame(service('security')->getHash(), service('security')->getHash());
    }
}
