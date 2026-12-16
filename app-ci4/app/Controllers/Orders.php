<?php

namespace App\Controllers;

use App\Libraries\Pagination;
use App\Services\OrderActionRejected;
use App\Services\OrderStatus;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 주문 내역·주문 상세·부분 취소·구매 확정 화면 (3단계 Task 7).
 *
 * 돈·재고·적립금 규칙은 App\Services\OrderCancellation이 맡고, 이 컨트롤러는 화면과 결과 안내만 다룬다.
 * 취소·확정은 POST + CSRF(전역 필터)이고, 끝나면 상세 화면으로 돌려보낸다(PRG: 새로고침해도 다시 취소되지 않는다).
 * 돌아온 화면의 안내(환불액·적립액)는 주소의 번호로 DB 기록(payment_cancels, point_entries)을 읽어서 보여 준다:
 * 세션에 숫자를 들고 다니지 않으므로 화면 숫자와 실제 처리 금액이 어긋날 수 없다.
 * 회원 확인은 라우트의 member 필터가 먼저 했다.
 */
class Orders extends BaseController
{
    private const PER_PAGE = 10;

    /** 주문 내역 (GET /orders?page=N). 결제가 승인된 주문만 보인다: 결제 실패·포기한 시도는 그 자리의 결과 화면에서 이미 봤다 */
    public function index(): string
    {
        helper('member');
        $member = current_member();
        $page   = Pagination::page($this->request->getGet('page'));
        $orders = service('orderRepository')->approved((int) $member['id'], self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return view('orders/index', $this->shopLayoutData($member) + [
            'pageTitle' => '주문 내역',
            'orders'    => $orders['rows'],
            'page'      => $page,
            'pages'     => max(1, (int) ceil($orders['total'] / self::PER_PAGE)),
        ]);
    }

    /** 주문 상세 (GET /orders/주문번호). 남의 주문이면 404 */
    public function show(string $orderNo): string|RedirectResponse
    {
        return $this->detail($orderNo);
    }

    /** 주문 상품 한 줄 취소 (POST /orders/주문번호/items/번호/cancel) */
    public function cancel(string $orderNo, string $itemId): string|RedirectResponse
    {
        helper('member');
        try {
            service('orders')->cancelItem((int) current_member()['id'], $orderNo, (int) $itemId);
        } catch (OrderActionRejected $e) {
            return $this->rejected($orderNo, $e->getMessage());
        }

        return redirect()->to("/orders/{$orderNo}?cancelled={$itemId}", 303);   // 303: POST 처리 후 GET으로 (PRG)
    }

    /** 주문 상품 한 줄 구매 확정 (POST /orders/주문번호/items/번호/confirm) */
    public function confirm(string $orderNo, string $itemId): string|RedirectResponse
    {
        helper('member');
        try {
            service('orders')->confirmItem((int) current_member()['id'], $orderNo, (int) $itemId);
        } catch (OrderActionRejected $e) {
            return $this->rejected($orderNo, $e->getMessage());
        }

        return redirect()->to("/orders/{$orderNo}?confirmed={$itemId}", 303);
    }

    /** 할 수 없는 동작: 이유와 함께 상세 화면을 다시 그린다 (422, 아무것도 바뀌지 않았다) */
    private function rejected(string $orderNo, string $reason): string|RedirectResponse
    {
        $this->response->setStatusCode(422);

        return $this->detail($orderNo, $reason);
    }

    private function detail(string $orderNo, ?string $error = null): string|RedirectResponse
    {
        helper('member');
        $member = current_member();
        $order  = service('checkout')->order((int) $member['id'], $orderNo);   // 남의 주문이면 404

        if ($order['payment']['status'] !== 'approved') {
            return redirect()->to("/checkout/complete/{$orderNo}");   // 결제 전·실패한 주문은 결제 결과 화면이 맡는다
        }

        $cancels = service('orderRepository')->cancelsByItem((int) $order['payment']['id']);   // 줄별 취소 기록

        // 리뷰를 이미 쓴 주문 상품 (3단계 Task 8): 구매 확정한 줄에 "리뷰 쓰기" 대신 "리뷰를 썼습니다"
        $reviewed = array_flip(service('orderRepository')->reviewedItemIds(array_column($order['items'], 'id')));

        return view('orders/show', $this->shopLayoutData($member) + [
            'pageTitle' => "주문 {$orderNo}",
            'order'     => $order,
            'summary'   => OrderStatus::summarize(array_column($order['items'], 'status')),
            'cancels'   => $cancels,
            'reviewed'  => $reviewed,
            'notice'    => $this->notice($order, $cancels, (int) $member['id']),
            'error'     => $error,
        ]);
    }

    /**
     * 취소·확정 직후 안내 (주소의 ?cancelled=번호 / ?confirmed=번호). 이 주문의 상품이고 기록이 있을 때만.
     *
     * @return array{kind: string, item: array, cancel?: array, earned?: int}|null
     */
    private function notice(array $order, array $cancels, int $memberId): ?array
    {
        $items = array_column($order['items'], null, 'id');

        $cancelled = (int) $this->request->getGet('cancelled');
        if (isset($items[$cancelled], $cancels[$cancelled])) {
            return ['kind' => 'cancelled', 'item' => $items[$cancelled], 'cancel' => $cancels[$cancelled]];
        }

        $confirmed = (int) $this->request->getGet('confirmed');
        if (isset($items[$confirmed]) && $items[$confirmed]['status'] === OrderStatus::CONFIRMED) {
            return ['kind' => 'confirmed', 'item' => $items[$confirmed], 'earned' => service('orderRepository')->earnedPoints($memberId, $confirmed)];
        }

        return null;
    }
}
