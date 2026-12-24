<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Masking;
use App\Libraries\Pagination;
use App\Services\PointRejected;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\AdminPermissions;

/**
 * 관리자 회원 조회와 적립금 수동 지급·회수 (4단계 Task 9).
 *
 * GET  /admin/members                       목록 (admin:members.view, 모든 역할). ?q=이메일·이름 앞부분, 새 회원부터 50명씩
 * GET  /admin/members/{id}                  회원 화면: 기본 정보, 결제한 주문 요약, 적립금 잔액과 원장 (50줄씩 ?page=)
 * POST /admin/members/{id}/points/grant     적립금 지급 (admin:points.manage = owner·operator)
 * POST /admin/members/{id}/points/revoke    적립금 회수 (같은 권한)
 * 성공은 303 + 결과 안내(세션 admin_result), 거부는 422로 같은 화면에 칸별 이유와 입력값. 규칙은 PointAdjustment·PointLedger에만 있다.
 *
 * 개인정보: 주문 화면과 같은 기준으로, 주문 엑셀 권한이 없는 역할(조회 전용 = 배포 사이트 체험 계정)에게는 이메일·이름·전화를 가린다.
 * 그 역할은 검색도 이메일·이름 전체를 적었을 때만 찾는다. 나머지 역할의
 * 검색은 앞부분만 찾는다(주문 검색과 같다): email은 UNIQUE 색인을 타고, 가운데 글자 검색은 대량 데이터 성능을 보는 6단계에서 정한다.
 */
class Members extends BaseController
{
    private const PER_PAGE      = 50;
    private const LEDGER_LINES  = 50;
    private const RECENT_ORDERS = 5;

    public function index(): string
    {
        $q    = trim(self::text($this->request->getGet('q')));
        $page = Pagination::page($this->request->getGet('page'));

        $masked = $this->masked();
        // 가려서 보는 역할은 전체를 적었을 때만 찾는다: 앞부분으로 찾게 하면 한 글자씩 늘려 가며 가린 이메일을 알아낼 수 있다 (14단계)
        ['total' => $total, 'rows' => $members] = service('memberRepository')->search($q, self::PER_PAGE, ($page - 1) * self::PER_PAGE, $masked);

        if ($masked) {
            foreach ($members as &$member) {
                $member['email'] = Masking::email($member['email']);
                $member['name']  = Masking::name($member['name']);
            }
            unset($member);
        }

        return view('admin/members/index', [
            'pageTitle' => '회원',
            'admin'     => service('adminAuth')->current(),
            'members'   => $members,
            'q'         => $q,
            'masked'    => $masked,
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    public function show(int $id): string
    {
        return $this->memberPage($id);
    }

    public function grant(int $id): RedirectResponse|string
    {
        return $this->adjust($id, 'grant');
    }

    public function revoke(int $id): RedirectResponse|string
    {
        return $this->adjust($id, 'revoke');
    }

    /** 지급·회수 공통: 성공이면 303 + "N원을 지급했습니다. 지금 잔액 M원", 거부면 422로 그 폼에 이유 */
    private function adjust(int $id, string $action): RedirectResponse|string
    {
        $amount  = self::text($this->request->getPost('amount'));
        $reason  = self::text($this->request->getPost('reason'));
        $adminId = service('adminAuth')->current()['id'];

        try {
            $balance = service('pointAdjustment')->{$action}($adminId, $id, $amount, $reason);
        } catch (PointRejected $e) {
            $this->response->setStatusCode(422);

            return $this->memberPage($id, ['action' => $action, 'amount' => $amount, 'reason' => $reason, 'errors' => $e->errors]);
        }

        session()->setFlashdata('admin_result', ['message' => sprintf(
            '적립금 %s원을 %s. 지금 쓸 수 있는 잔액은 %s원입니다.',
            number_format((int) trim($amount)),
            $action === 'grant' ? '지급했습니다' : '회수했습니다',
            number_format($balance),
        ), 'details' => []]);

        return redirect()->to("/admin/members/{$id}", 303);
    }

    /**
     * 회원 화면. $form = 거부된 지급·회수 폼의 입력값과 이유 (그 폼에만 보여 준다)
     *
     * @param array{action: string|null, amount: string, reason: string, errors: array<string, string>} $form
     */
    private function memberPage(int $id, array $form = ['action' => null, 'amount' => '', 'reason' => '', 'errors' => []]): string
    {
        $members = service('memberRepository');
        $member  = $members->find($id) ?? throw PageNotFoundException::forPageNotFound('없는 회원입니다.');
        if ($this->masked()) {
            $member['email'] = Masking::email($member['email']);
            $member['name']  = Masking::name($member['name']);
            $member['phone'] = $member['phone'] === null ? null : Masking::phone($member['phone']);
        }

        $summary = $members->paidSummary($id);
        $recent  = $members->recentOrders($id, self::RECENT_ORDERS);
        $page    = Pagination::page($this->request->getGet('page'));
        $ledger  = $members->ledger($id, self::LEDGER_LINES, ($page - 1) * self::LEDGER_LINES);

        return view('admin/members/show', [
            'pageTitle' => '회원',
            'admin'     => service('adminAuth')->current(),
            'member'    => $member,
            'balance'   => service('pointLedger')->balance($id),
            'summary'   => $summary,
            'recent'    => $recent,
            'ledger'    => $ledger['rows'],
            'now'       => date('Y-m-d H:i:s'),
            'form'      => $form,
            'canManage' => AdminPermissions::allows(service('adminAuth')->current()['role'], 'points.manage'),
            'result'    => session('admin_result'),
            'page'      => $page,
            'pages'     => max(1, (int) ceil($ledger['total'] / self::LEDGER_LINES)),
        ]);
    }

    /** 개인정보를 가릴지: 주문 화면과 같은 기준 (주문 엑셀 권한 = 고객 연락처를 볼 수 있는 역할) */
    private function masked(): bool
    {
        return ! AdminPermissions::allows(service('adminAuth')->current()['role'], 'orders.export');
    }
}
