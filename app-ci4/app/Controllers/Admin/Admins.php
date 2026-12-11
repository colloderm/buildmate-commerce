<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\AdminActionRejected;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 관리자 계정 목록·만들기·역할/사용 여부 수정 (4단계 Task 1 목록, Task 2 만들기·수정). 경로 필터: admin:admins.manage (owner만)
 *
 * 규칙(비밀번호 12자, 자기 계정 끄기 금지, 대표 한 명 이상)과 작업 로그는 AdminAccounts에 있다. 여기서는 화면만:
 * 성공 → 303으로 목록(?created= / ?updated=), 거부 → 422로 같은 화면을 이유와 함께 다시 그린다.
 * POST는 전역 CSRF 필터(Filters::$methods)가 먼저 검사한다.
 */
class Admins extends BaseController
{
    public function index(): string
    {
        return $this->listPage();
    }

    /** POST /admin/admins: 계정 만들기 */
    public function create(): RedirectResponse|string
    {
        $old = [
            'email' => trim(self::text($this->request->getPost('email'))),
            'name'  => trim(self::text($this->request->getPost('name'))),
            'role'  => self::text($this->request->getPost('role')),
        ];

        try {
            $id = service('adminAccounts')->create(
                $this->actorId(), $old['email'], $old['name'], $old['role'], self::text($this->request->getPost('password')),
            );
        } catch (AdminActionRejected $e) {
            // 입력한 값은 남겨 두되 비밀번호는 다시 보내지 않는다
            $this->response->setStatusCode(422);

            return $this->listPage($e->getMessage(), $old);
        }

        return redirect()->to('/admin/admins?created=' . $id, 303);
    }

    /** GET /admin/admins/{id}: 역할·사용 여부 수정 화면 */
    public function edit(int $id): string
    {
        return $this->editPage($this->findOr404($id));
    }

    /** POST /admin/admins/{id}: 역할·사용 여부 저장. 체크 상자가 오지 않으면 "끄기"다 (HTML 폼은 체크 안 한 상자를 보내지 않음) */
    public function update(int $id): RedirectResponse|string
    {
        $target = $this->findOr404($id);

        try {
            service('adminAccounts')->update(
                $this->actorId(), $id, self::text($this->request->getPost('role')), $this->request->getPost('is_active') === '1',
            );
        } catch (AdminActionRejected $e) {
            $this->response->setStatusCode(422);

            return $this->editPage($target, $e->getMessage());
        }

        return redirect()->to('/admin/admins?updated=' . $id, 303);
    }

    // ----- 화면 -----

    /** @param array{email: string, name: string, role: string} $old 거부된 만들기 폼의 입력값 */
    private function listPage(?string $error = null, array $old = ['email' => '', 'name' => '', 'role' => 'operator']): string
    {
        $admins = db_connect()->table('admins')
            ->select('id, email, name, role, is_active, last_login_at, created_at')
            ->orderBy('id')
            ->get()->getResultArray();

        // 완료 안내: 방금 만들거나 바꾼 계정 이름. 목록에 없는 번호면 안내하지 않는다(주소를 손으로 바꾼 경우)
        $notice = null;
        foreach (['created' => '계정을 만들었습니다', 'updated' => '계정을 바꿨습니다'] as $key => $message) {
            $doneId = (int) $this->request->getGet($key);
            foreach ($admins as $row) {
                if ($doneId > 0 && (int) $row['id'] === $doneId) {
                    $notice = "{$message}: {$row['name']} ({$row['email']})";
                }
            }
        }

        return view('admin/admins/index', [
            'pageTitle' => '관리자 계정',
            'admin'     => service('adminAuth')->current(),
            'admins'    => $admins,
            'notice'    => $notice,
            'error'     => $error,
            'old'       => $old,
        ]);
    }

    private function editPage(array $target, ?string $error = null): string
    {
        $admin = service('adminAuth')->current();

        return view('admin/admins/edit', [
            'pageTitle' => '관리자 계정 수정',
            'admin'     => $admin,
            'target'    => $target,
            'isSelf'    => (int) $target['id'] === $admin['id'],
            'error'     => $error,
        ]);
    }

    private function findOr404(int $id): array
    {
        $row = db_connect()->table('admins')
            ->select('id, email, name, role, is_active, last_login_at, created_at')
            ->where('id', $id)->get()->getRowArray();

        if ($row === null) {
            throw PageNotFoundException::forPageNotFound('없는 관리자 계정입니다.');
        }

        return $row;
    }

    /** 지금 로그인한 관리자 번호. 경로 필터(AdminFilter)가 로그인을 이미 확인했다 */
    private function actorId(): int
    {
        return service('adminAuth')->current()['id'];
    }
}
