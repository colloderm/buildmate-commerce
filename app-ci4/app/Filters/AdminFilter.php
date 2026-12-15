<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\AdminPermissions;
use LogicException;

/**
 * 관리자 화면 필터 (4단계 Task 1). 경로마다 권한 이름을 붙여 쓴다: ['filter' => 'admin:orders.view']
 *
 * 순서: 로그인 확인(AdminAuth::current — 시간 초과·비활성 계정은 여기서 로그아웃됨) → 역할 권한 확인(AdminPermissions).
 * - 로그인 안 함: GET은 관리자 로그인으로(다 끝나면 이 주소로 돌아옴), GET이 아니면 401, /admin/api/…는 401 JSON. 어느 쪽이든 컨트롤러는 실행되지 않는다
 * - 권한 없음: 403 화면 (메뉴에서 숨긴 것과 별개로, 주소를 직접 쳐도 여기서 막힌다)
 * 고객 쿠키(bm_auth)는 보지 않는다: 고객 로그인으로는 절대 통과할 수 없다.
 *
 * 모든 /admin 경로에 이 필터가 붙어 있는지는 AdminAccessTest가 경로 목록을 훑어 확인한다.
 */
class AdminFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $permission = $arguments[0] ?? null;
        if ($permission === null) {
            // 권한 없이 'admin'만 붙이면 "로그인만 하면 누구나"가 되어 버리므로 실수로 보고 멈춘다
            throw new LogicException('admin 필터에는 권한 이름이 필요합니다. 예: admin:orders.view');
        }

        $admin = service('adminAuth')->current();

        if ($admin === null) {
            /** @var IncomingRequest $request 웹 요청에만 붙는 필터라 늘 이것이다 (getPath()는 인터페이스에 없음) */
            // API(/admin/api/…)는 화면이 아니라 JS가 부른다 → 로그인 화면 HTML 대신 401 JSON (6단계 Task 3)
            if (str_starts_with(ltrim($request->getPath(), '/'), 'admin/api/')) {
                return service('response')->setStatusCode(401)->setJSON(['error' => '관리자 로그인이 필요합니다.']);
            }
            if ($request->getMethod() === 'GET') {
                $here  = '/' . ltrim($request->getPath(), '/');
                $query = $request->getUri()->getQuery();

                return redirect()->to('/admin/login?return=' . rawurlencode($query === '' ? $here : "{$here}?{$query}"));
            }

            return service('response')->setStatusCode(401)->setBody('관리자 로그인이 필요합니다.');
        }

        if (! AdminPermissions::allows($admin['role'], $permission)) {
            return service('response')->setStatusCode(403)->setBody(view('admin/forbidden', [
                'pageTitle' => '권한 없음',
                'admin'     => $admin,
            ]));
        }

        return null;   // 통과
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
