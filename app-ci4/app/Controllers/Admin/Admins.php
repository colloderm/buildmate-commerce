<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;

/**
 * 관리자 계정 목록 (4단계 Task 1, 조회만). 경로 필터: admin:admins.manage (owner만)
 *
 * Task 1에서는 "owner만 들어오는 화면"이 실제로 막히는지 브라우저로 확인하려고 목록만 만든다.
 * 만들기·역할 바꾸기·비활성화는 Task 2에서 이 컨트롤러에 더한다(작업 로그와 함께).
 */
class Admins extends BaseController
{
    public function index(): string
    {
        return view('admin/admins/index', [
            'pageTitle' => '관리자 계정',
            'admin'     => service('adminAuth')->current(),
            'admins'    => db_connect()->table('admins')
                ->select('id, email, name, role, is_active, last_login_at, created_at')
                ->orderBy('id')
                ->get()->getResultArray(),
        ]);
    }
}
