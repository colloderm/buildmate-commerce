<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AdminActionRejected;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 내 비밀번호 바꾸기 (4단계 Task 2). 경로 필터: admin:dashboard.view (모든 관리자, 자기 비밀번호만).
 *
 * 대표가 만들어 준 처음 비밀번호를 본인이 바꾸는 화면. 현재 비밀번호를 다시 받아, 열어 둔 화면을 남이 쓰는 경우를 막는다.
 * 규칙(12자, 현재 비밀번호 확인)과 작업 로그는 AdminAccounts::changePassword에 있고, 여기서는 "두 번 똑같이"만 본다.
 */
class Password extends BaseController
{
    public function form(): string
    {
        return $this->page(null, $this->request->getGet('changed') === '1');
    }

    public function change(): RedirectResponse|string
    {
        $new = self::text($this->request->getPost('password'));

        try {
            if ($new !== self::text($this->request->getPost('password_confirm'))) {
                throw new AdminActionRejected('새 비밀번호를 두 번 똑같이 적어 주세요.');
            }
            service('adminAccounts')->changePassword(
                service('adminAuth')->current()['id'], self::text($this->request->getPost('current')), $new,
            );
        } catch (AdminActionRejected $e) {
            $this->response->setStatusCode(422);

            return $this->page($e->getMessage(), false);
        }

        return redirect()->to('/admin/password?changed=1', 303);
    }

    private function page(?string $error, bool $changed): string
    {
        return view('admin/password', [
            'pageTitle' => '내 비밀번호',
            'admin'     => service('adminAuth')->current(),
            'error'     => $error,
            'changed'   => $changed,
        ]);
    }
}
