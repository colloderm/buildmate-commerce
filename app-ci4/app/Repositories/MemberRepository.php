<?php

namespace App\Repositories;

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
}
