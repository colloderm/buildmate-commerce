<?php

namespace App\Repositories;

use App\Libraries\Like;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * 화면에 보여 줄 회원 정보 읽기 (13단계 Task 2). 사용: service('memberRepository')
 * 계층 규칙은 OrderRepository와 같다: 읽기만 하고, 개인정보를 가리는 일은 컨트롤러가 한다.
 */
final class MemberRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 장바구니에 담긴 상품 종류 수 (머리글 배지).
     * 장바구니 규칙 클래스(shared/src/Cart)에 두지 않은 이유: 그쪽은 DB 연결을 하나 더 여는데, 이 숫자는 모든 화면이 읽는다
     */
    public function cartCount(int $memberId): int
    {
        return (int) $this->db->table('cart_items')->where('member_id', $memberId)->countAllResults();
    }

    /** 회원이 적어 둔 전화번호 (주문서 연락처 기본값). 없으면 null */
    public function phone(int $memberId): ?string
    {
        return $this->db->table('members')->select('phone')->where('id', $memberId)->get()->getRow()?->phone;
    }

    // ----- 관리자 회원 화면 -----

    /**
     * 회원 목록, 새 회원부터 + 쓸 수 있는 적립금(balance)과 결제한 주문 수(orders)
     *
     * @param string $query     이메일·이름의 앞부분. 빈 글자 = 모두
     * @param bool   $wholeOnly 전체가 같을 때만 찾는다: 이메일·이름을 가려서 보는 역할이 앞부분 검색으로 가린 글자를 알아낼 수 없게
     * @return array{total: int, rows: list<array{id: string, email: string, name: string, created_at: string, balance: int, orders: int}>}
     */
    public function search(string $query, int $limit, int $offset, bool $wholeOnly = false): array
    {
        $builder = $this->db->table('members')->select('id, email, name, created_at');
        if ($query !== '' && $wholeOnly) {
            $builder->groupStart()->where('email', $query)->orWhere('name', $query)->groupEnd();
        } elseif ($query !== '') {
            // %·_는 글자 그대로 (Like::literal: CI4 like()는 이스케이프하지 않는다)
            $builder->groupStart()
                ->like('email', Like::literal($query), 'after')
                ->orLike('name', Like::literal($query), 'after')
                ->groupEnd();
        }
        $total   = (int) $builder->countAllResults(false);
        $members = $builder->orderBy('id', 'DESC')->limit($limit, $offset)->get()->getResultArray();

        // 잔액·결제한 주문 수는 이 페이지 회원 것만 묶어서 두 번에 읽는다 (회원마다 쿼리하지 않게)
        $ids      = array_map('intval', array_column($members, 'id'));
        $balances = $ids === [] ? [] : array_column($this->db->table('point_entries')->select('member_id, SUM(remaining) AS balance')
            ->whereIn('member_id', $ids)->where('type', 'earn')->where('expires_at >', date('Y-m-d H:i:s'))
            ->groupBy('member_id')->get()->getResultArray(), 'balance', 'member_id');
        $orders = $ids === [] ? [] : array_column($this->db->table('orders o')->select('o.member_id, COUNT(*) AS orders')
            ->join('payments p', 'p.order_id = o.id')->where('p.status', 'approved')->whereIn('o.member_id', $ids)
            ->groupBy('o.member_id')->get()->getResultArray(), 'orders', 'member_id');

        return ['total' => $total, 'rows' => array_map(static fn (array $member): array => $member + [
            'balance' => (int) ($balances[$member['id']] ?? 0),
            'orders'  => (int) ($orders[$member['id']] ?? 0),
        ], $members)];
    }

    /** 회원 기본 정보 (비밀번호 해시는 읽지 않는다). 없으면 null */
    public function find(int $id): ?array
    {
        return $this->db->table('members')->select('id, email, name, phone, created_at')->where('id', $id)->get()->getRowArray();
    }

    /** @return array{count: int, total: int} 결제한 주문 수와 결제 금액 합계 */
    public function paidSummary(int $id): array
    {
        $row = $this->paidOrders($id)->select('COUNT(*) AS count, COALESCE(SUM(o.paid_total), 0) AS total')->get()->getRowArray();

        return ['count' => (int) $row['count'], 'total' => (int) $row['total']];
    }

    /** 결제한 주문, 새 주문부터 (order_no, paid_total, created_at) */
    public function recentOrders(int $id, int $limit): array
    {
        return $this->paidOrders($id)->select('o.order_no, o.paid_total, o.created_at')->orderBy('o.id', 'DESC')->limit($limit)->get()->getResultArray();
    }

    /**
     * 적립금 원장, 새 줄부터. 어느 주문·상품 때문인지와 손으로 바꾼 관리자 이름을 함께 읽는다
     *
     * @return array{total: int, rows: list<array>}
     */
    public function ledger(int $id, int $limit, int $offset): array
    {
        $entries = $this->db->table('point_entries e')->where('e.member_id', $id);
        $total   = (int) $entries->countAllResults(false);

        return ['total' => $total, 'rows' => $entries->select('e.id, e.type, e.amount, e.remaining, e.expires_at, e.reason, e.admin_id, e.created_at, a.name AS admin_name, oi.product_name, COALESCE(o.order_no, io.order_no) AS order_no')
            ->join('admins a', 'a.id = e.admin_id', 'left')
            ->join('order_items oi', 'oi.id = e.order_item_id', 'left')
            ->join('orders io', 'io.id = oi.order_id', 'left')
            ->join('orders o', 'o.id = e.order_id', 'left')
            ->orderBy('e.created_at', 'DESC')->orderBy('e.id', 'DESC')
            ->limit($limit, $offset)
            ->get()->getResultArray()];
    }

    /** 결제가 승인된 주문만 (결제 실패·대기 주문은 고객 주문 내역에도 안 보인다) */
    private function paidOrders(int $id): BaseBuilder
    {
        return $this->db->table('orders o')->join('payments p', 'p.order_id = o.id')->where('p.status', 'approved')->where('o.member_id', $id);
    }
}
