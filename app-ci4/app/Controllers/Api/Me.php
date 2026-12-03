<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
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
        // 쿠키 확인(배열 쿠키 방어 포함)은 로그인 필터·주문서와 같은 도우미 하나로 한다 (3단계 Task 4)
        helper('member');
        $member = current_member();

        if ($member === null) {
            return $this->response->setStatusCode(401)->setJSON(['member' => null]);
        }

        // 이메일은 화면에 필요 없는 개인정보라 응답에 넣지 않는다
        return $this->response->setJSON(['member' => ['id' => $member['id'], 'name' => $member['name']]]);
    }
}
