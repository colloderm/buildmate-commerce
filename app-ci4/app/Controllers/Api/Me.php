<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 로그인 회원 확인 API (1단계 Task 4).
 *
 * 레거시에서 로그인해도 CI4가 같은 회원을 알아본다는 증거이자, 이후 CI4 화면·JavaScript가
 * 로그인 상태를 확인할 때 쓰는 API다. 판단은 레거시와 같은 SharedAuth가 한다.
 */
class Me extends BaseController
{
    /**
     * GET /api/me
     *   로그인:   200 {"member":{"id":1,"name":"데모회원"}}
     *   비로그인: 401 {"member":null}  (쿠키 없음·만료·위조·형식 오류 모두)
     */
    public function show(): ResponseInterface
    {
        $token = $this->request->getCookie(SharedAuth::COOKIE_NAME);

        // PHP는 "bm_auth[]=x" 같은 쿠키를 배열로 만든다. 문자열이 아니면 비로그인으로 본다.
        // (그대로 넘기면 문자열만 받는 memberFromToken()에서 타입 에러 → 500이 난다)
        $member = service('sharedAuth')->memberFromToken(is_string($token) ? $token : null);

        if ($member === null) {
            return $this->response->setStatusCode(401)->setJSON(['member' => null]);
        }

        // 이메일은 화면에 필요 없는 개인정보라 응답에 넣지 않는다
        return $this->response->setJSON(['member' => ['id' => $member['id'], 'name' => $member['name']]]);
    }
}
