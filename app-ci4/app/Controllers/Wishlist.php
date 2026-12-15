<?php

namespace App\Controllers;

use App\Libraries\Pagination;

/**
 * 찜 목록 화면 (GET /wishlist, 12단계 Task 2). 처음부터 CI4 화면이고, 회원 확인은 라우트의 member 필터가 먼저 했다.
 * 찜하기·빼기(POST)는 담기와 같은 자리인 Products::wish에 있다.
 */
class Wishlist extends BaseController
{
    public function index(): string
    {
        helper('member');
        $member = current_member();
        $list   = service('wishlist')->page((int) $member['id'], Pagination::page($this->request->getGet('page')));

        return view('wishlist/index', $this->shopLayoutData($member) + $list + [
            'pageTitle'  => '찜한 상품',
            'shopNotice' => $this->wishNotice(false) ?? $this->cartAddNotice(),
            'deals'      => service('specialDeals')->active(array_map('intval', array_column($list['items'], 'id'))),
        ]);
    }
}
