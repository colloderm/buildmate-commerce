<?php

namespace App\Controllers;

use BuildMate\Shared\Cart as CartRules;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 장바구니 (10단계 Task 2, 레거시 cart.php에서 이관). 주소는 예전과 같은 /cart.php다 (nginx가 CI4로 보낸다).
 *
 * GET:  담긴 상품, 상품별 금액, 합계 (주문할 수 없는 항목은 이유를 보여 주고 합계에서 뺀다)
 * POST: action=update(수량 변경) | delete(빼기). 처리 후 /cart.php?cart=이유 로 303 이동(PRG, 새로고침해도 반복 안 됨)
 *
 * "주문할 수 있나"와 "몇 개까지 살 수 있나"는 주문서와 같은 Checkout::cartLines가 판단한다 (예전에는 레거시가 따로 계산했다).
 * 회원 확인은 라우트의 member 필터가, CSRF는 전역 필터가 먼저 했다.
 */
class Cart extends BaseController
{
    public function index(): string
    {
        helper('member');
        $member = current_member();

        $items     = service('checkout')->cartLines((int) $member['id'], true);
        $total     = 0;
        $orderable = 0;
        foreach ($items as &$item) {
            $item['line_total'] = $item['unit_price'] * $item['quantity'];
            $item['limit']      = max(1, self::limit($item));   // 품절이어도 수량 칸의 최대값은 1 (min보다 작아지지 않게)
            if ($item['issue'] === null) {
                $total += $item['line_total'];
                $orderable++;
            }
        }
        unset($item);   // 참조 반복 뒤에 남는 참조를 끊는다

        return view('cart/index', $this->shopLayoutData($member) + [
            'pageTitle'  => '장바구니',
            'items'      => $items,
            'total'      => $total,
            'orderable'  => $orderable,
            'shopNotice' => $this->notice(),
        ]);
    }

    public function change(): RedirectResponse
    {
        helper('member');
        $memberId = (int) current_member()['id'];
        $action   = $this->request->getPost('action');
        $itemId   = filter_var($this->request->getPost('item_id'), FILTER_VALIDATE_INT);

        // 내 장바구니 줄에서만 찾는다: 다른 회원의 항목 번호를 보내면 여기서 "없는 항목"이 된다
        $item = array_column(service('checkout')->cartLines($memberId, true), null, 'id')[$itemId] ?? null;
        if ($item === null) {
            return self::back('missing');
        }
        // 바꾸고 지우는 쿼리에도 member_id 조건을 둔다 (확인과 변경 사이에 무슨 일이 있어도 남의 줄은 못 건드리게)
        $row = db_connect()->table('cart_items')->where(['id' => $itemId, 'member_id' => $memberId]);

        if ($action === 'delete') {
            $row->delete();

            return self::back('deleted');
        }
        if ($action !== 'update') {
            return self::back('unknown');
        }

        $limit = self::limit($item);
        if ($item['status'] !== 'on_sale' || $limit < 1) {
            return self::back('blocked');
        }
        $quantity = filter_var($this->request->getPost('quantity'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $limit]]);
        if ($quantity === false) {
            return self::back("quantity&max={$limit}");
        }
        $row->update(['quantity' => $quantity, 'updated_at' => date('Y-m-d H:i:s')]);

        return self::back('updated');
    }

    /** 이 줄에 담을 수 있는 최대 수량: 담기와 같은 규칙(min(99, 살 수 있는 수량), 특가 1개) */
    private static function limit(array $item): int
    {
        return CartRules::limit($item['available'], $item['deal'] !== null);
    }

    private static function back(string $reason): RedirectResponse
    {
        return redirect()->to("/cart.php?cart={$reason}", 303);
    }

    /**
     * 주소의 ?cart= 이유 코드 → 결과 안내 (레거시 일회성 안내와 같은 문구). 정해 둔 코드만 알아보고, 한도(max)는 1~99만 믿는다.
     */
    private function notice(): ?array
    {
        $reason = $this->request->getGet('cart');
        $max    = filter_var($this->request->getGet('max'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => CartRules::MAX_QUANTITY]]);

        $message = match ($reason) {
            'updated'  => '수량을 바꿨습니다.',
            'deleted'  => '장바구니에서 뺐습니다.',
            'missing'  => '장바구니 항목을 찾을 수 없습니다. 장바구니를 다시 확인해 주세요.',
            'blocked'  => '판매 중지되었거나 품절된 상품은 수량을 바꿀 수 없습니다. 장바구니에서 빼 주세요.',
            'quantity' => $max === false ? null : "수량은 1~{$max}개로 입력해 주세요.",
            'unknown'  => '알 수 없는 요청입니다.',
            default    => null,
        };

        return $message === null ? null : ['type' => in_array($reason, ['updated', 'deleted'], true) ? 'success' : 'error', 'message' => $message];
    }
}
