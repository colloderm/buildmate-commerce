<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 관리자 로그인·로그아웃 (4단계 Task 1). 이 컨트롤러의 경로만 admin 필터 없이 열린다(AdminAccessTest의 예외 목록).
 *
 * 로그인 규칙(실패 제한·비활성·세션 번호 새로 발급)은 AdminAuth에 있고, 여기서는 화면과 돌아갈 주소만 다룬다.
 * POST는 전역 CSRF 필터(Filters::$methods)가 먼저 검사한다.
 */
class Auth extends BaseController
{
    public function form(): string
    {
        return view('admin/login', [
            'pageTitle' => '관리자 로그인',
            'email'     => '',
            'return'    => $this->safeReturn(self::text($this->request->getGet('return'))),
            'error'     => null,
        ]);
    }

    public function login(): RedirectResponse|string
    {
        $email  = trim(self::text($this->request->getPost('email')));
        $return = $this->safeReturn(self::text($this->request->getPost('return')));
        $auth   = service('adminAuth');

        if ($auth->attempt($email, self::text($this->request->getPost('password'))) !== null) {
            return redirect()->to($return, 303);
        }

        // 실패 이유는 하나로만 알린다. 잠김만 따로 알려 주는 것은 고객 로그인과 같다(없는 이메일도 똑같이 잠기므로 계정 여부가 드러나지 않음)
        $this->response->setStatusCode(422);

        return view('admin/login', [
            'pageTitle' => '관리자 로그인',
            'email'     => $email,
            'return'    => $return,
            'error'     => $auth->isLocked($email)
                ? '로그인을 여러 번 잘못해서 10분 동안 잠겼습니다. 10분 뒤에 다시 시도해 주세요.'
                : '이메일 또는 비밀번호가 맞지 않습니다.',
        ]);
    }

    public function logout(): RedirectResponse
    {
        service('adminAuth')->logout();

        return redirect()->to('/admin/login', 303);
    }

    /**
     * 로그인 뒤 돌아갈 주소. /admin 안쪽 경로만 받고 나머지는 /admin.
     * 다른 사이트(//evil, https://…)나 쇼핑몰 경로로 보내는 데 로그인 화면이 쓰이지 않게 한다(열린 리디렉트 방지).
     * 백슬래시·공백도 거부: 브라우저가 \ 를 / 로 바꿔 읽어 //evil 이 되는 경우가 있다.
     */
    private function safeReturn(string $return): string
    {
        return preg_match('#\A/admin(/[^\\\\\s]*)?\z#', $return) === 1 && ! str_contains($return, '//')
            ? $return
            : '/admin';
    }
}
