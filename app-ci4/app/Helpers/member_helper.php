<?php

/**
 * 로그인 회원 확인 도우미 (3단계 Task 4).
 *
 * CI4에서 "지금 로그인한 회원"을 알아내는 방법을 한 곳에 둔다. 로그인 필터(MemberFilter),
 * 주문서 컨트롤러, /api/me가 같은 함수를 쓴다. 판단 자체는 레거시와 같은 SharedAuth가 한다(1단계 로그인 공유).
 * 불러오기: helper('member')
 */

use BuildMate\Shared\SharedAuth;

if (! function_exists('current_member')) {
    /**
     * bm_auth 쿠키로 로그인한 회원 ['id', 'email', 'name', ...]. 비로그인·만료·위조면 null.
     *
     * PHP는 "bm_auth[]=x" 같은 쿠키를 배열로 만든다. 문자열이 아니면 비로그인으로 본다
     * (그대로 넘기면 문자열만 받는 memberFromToken()에서 타입 에러 → 500, 1단계 Task 4에서 발견).
     */
    function current_member(): ?array
    {
        $token = service('request')->getCookie(SharedAuth::COOKIE_NAME);

        return service('sharedAuth')->memberFromToken(is_string($token) ? $token : null);
    }
}
