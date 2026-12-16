<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Like;
use App\Libraries\Masking;
use App\Libraries\Pagination;
use App\Services\PointLedger;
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
        $db   = db_connect();

        $builder = $db->table('members')->select('id, email, name, created_at');
        if ($q !== '') {
            // %·_는 글자 그대로 (Like::literal: CI4 like()는 이스케이프하지 않는다)
            $builder->groupStart()
                ->like('email', Like::literal($q), 'after')
                ->orLike('name', Like::literal($q), 'after')
                ->groupEnd();
        }
        $total   = $builder->countAllResults(false);
        $members = $builder->orderBy('id', 'DESC')->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)->get()->getResultArray();

        // 잔액·결제한 주문 수는 이 페이지 회원 것만 묶어서 두 번에 읽는다 (회원마다 쿼리하지 않게)
        $ids      = array_map('intval', array_column($members, 'id'));
        $balances = $ids === [] ? [] : array_column($db->table('point_entries')->select('member_id, SUM(remaining) AS balance')
            ->whereIn('member_id', $ids)->where('type', 'earn')->where('expires_at >', date('Y-m-d H:i:s'))
            ->groupBy('member_id')->get()->getResultArray(), 'balance', 'member_id');
        $orders = $ids === [] ? [] : array_column($db->table('orders o')->select('o.member_id, COUNT(*) AS orders')
            ->join('payments p', 'p.order_id = o.id')->where('p.status', 'approved')->whereIn('o.member_id', $ids)
            ->groupBy('o.member_id')->get()->getResultArray(), 'orders', 'member_id');

        $masked = $this->masked();
        foreach ($members as &$member) {
            $member['balance'] = (int) ($balances[$member['id']] ?? 0);
            $member['orders']  = (int) ($orders[$member['id']] ?? 0);
            if ($masked) {
                $member['email'] = Masking::email($member['email']);
                $member['name']  = Masking::name($member['name']);
            }
        }
        unset($member);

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
        $db     = db_connect();
        $member = $db->table('members')->select('id, email, name, phone, created_at')->where('id', $id)->get()->getRowArray();
        if ($member === null) {
            throw PageNotFoundException::forPageNotFound('없는 회원입니다.');
        }
        if ($this->masked()) {
            $member['email'] = Masking::email($member['email']);
            $member['name']  = Masking::name($member['name']);
            $member['phone'] = $member['phone'] === null ? null : Masking::phone($member['phone']);
        }

        // 결제가 승인된 주문만 센다 (결제 실패·대기 주문은 고객 주문 내역에도 안 보인다)
        $paid    = static fn () => $db->table('orders o')->join('payments p', 'p.order_id = o.id')->where('p.status', 'approved')->where('o.member_id', $id);
        $summary = $paid()->select('COUNT(*) AS count, COALESCE(SUM(o.paid_total), 0) AS total')->get()->getRowArray();
        $recent  = $paid()->select('o.order_no, o.paid_total, o.created_at')->orderBy('o.id', 'DESC')->limit(self::RECENT_ORDERS)->get()->getResultArray();

        // 원장: 새 줄부터. 어느 주문·상품 때문인지와 손으로 바꾼 관리자 이름을 함께 읽는다
        $page    = Pagination::page($this->request->getGet('page'));
        $entries = $db->table('point_entries e')->where('e.member_id', $id);
        $lines   = $entries->countAllResults(false);
        $ledger  = $entries->select('e.id, e.type, e.amount, e.remaining, e.expires_at, e.reason, e.admin_id, e.created_at, a.name AS admin_name, oi.product_name, COALESCE(o.order_no, io.order_no) AS order_no')
            ->join('admins a', 'a.id = e.admin_id', 'left')
            ->join('order_items oi', 'oi.id = e.order_item_id', 'left')
            ->join('orders io', 'io.id = oi.order_id', 'left')
            ->join('orders o', 'o.id = e.order_id', 'left')
            ->orderBy('e.created_at', 'DESC')->orderBy('e.id', 'DESC')
            ->limit(self::LEDGER_LINES, ($page - 1) * self::LEDGER_LINES)
            ->get()->getResultArray();

        return view('admin/members/show', [
            'pageTitle' => '회원',
            'admin'     => service('adminAuth')->current(),
            'member'    => $member,
            'balance'   => (new PointLedger($db))->balance($id),
            'summary'   => ['count' => (int) $summary['count'], 'total' => (int) $summary['total']],
            'recent'    => $recent,
            'ledger'    => $ledger,
            'now'       => date('Y-m-d H:i:s'),
            'form'      => $form,
            'canManage' => AdminPermissions::allows(service('adminAuth')->current()['role'], 'points.manage'),
            'result'    => session('admin_result'),
            'page'      => $page,
            'pages'     => max(1, (int) ceil($lines / self::LEDGER_LINES)),
        ]);
    }

    /** 개인정보를 가릴지: 주문 화면과 같은 기준 (주문 엑셀 권한 = 고객 연락처를 볼 수 있는 역할) */
    private function masked(): bool
    {
        return ! AdminPermissions::allows(service('adminAuth')->current()['role'], 'orders.export');
    }
}
