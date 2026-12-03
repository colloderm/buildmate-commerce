<?php

namespace App\Libraries;

use CodeIgniter\Cookie\Cookie;
use CodeIgniter\Session\Session;
use Config\Session as SessionConfig;
use SessionHandlerInterface;

/**
 * 관리자 로그인 세션 (4단계 Task 1). Config\Services::session()이 기본 Session 대신 이것을 만든다.
 *
 * 왜 따로 두나: CI4 세션은 쿠키 경로·SameSite를 사이트 전체 쿠키 설정(Config\Cookie)에서 가져온다.
 * 그 설정을 Path=/admin으로 바꾸면 주문서의 CSRF 쿠키까지 /admin에서만 보내져 고장 난다.
 * 그래서 세션 쿠키만 Path=/admin, SameSite=Strict로 바꾼다(HttpOnly는 CI4가 늘 켠다).
 * - Path=/admin: 쇼핑몰 화면 요청에는 관리자 세션 쿠키가 실려 가지 않는다
 * - SameSite=Strict: 다른 사이트에서 온 링크·폼으로는 관리자 쿠키가 아예 보내지지 않는다 (CSRF 한 겹 더)
 *
 * CI4 세션은 관리자 화면에서만 시작된다(AdminAuth가 session()을 부를 때). 고객 화면은 세션을 쓰지 않는다.
 */
class AdminSession extends Session
{
    public function __construct(SessionHandlerInterface $driver, SessionConfig $config)
    {
        parent::__construct($driver, $config);

        $this->cookie = $this->cookie->withPath('/admin')->withSameSite(Cookie::SAMESITE_STRICT);
    }
}
