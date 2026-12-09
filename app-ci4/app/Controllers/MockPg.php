<?php

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;

/**
 * 모의 결제창 (3단계 Task 5). 실제 PG의 결제 화면(카드 정보 입력 → 결제) 자리를 흉내 낸다.
 *
 * 실제 돈·카드 정보는 다루지 않는다. 고객은 "결제하기"(승인) 또는 "결제 실패 흉내"(잔액 부족) 중 하나를 누른다.
 * 둘 다 POST + CSRF이고, 결과는 PRG(처리 후 결과 화면으로 이동)로 보여 준다: 새로고침해도 다시 결제되지 않는다.
 * 같은 결제를 두 번 승인하지 않는 것은 서비스(App\Services\Checkout::approve)가 DB 조건으로 보장한다.
 */
class MockPg extends BaseController
{
    /** 실패 버튼이 흉내 내는 PG 거절 이유 */
    private const FAIL_REASON = '잔액 부족 (모의 결제 실패)';

    /** 결제창 (GET /checkout/pay/주문번호). 결제가 이미 끝났으면 결과 화면으로 (뒤로 가기로 다시 결제 시도 방지) */
    public function show(string $orderNo): string|RedirectResponse
    {
        helper('member');
        $member = current_member();
        $order  = service('checkout')->order((int) $member['id'], $orderNo);   // 남의 주문이면 404

        if ($order['payment']['status'] !== 'ready') {
            return redirect()->to("/checkout/complete/{$orderNo}");
        }

        return view('checkout/pay', ['pageTitle' => '모의 결제', 'order' => $order]);
    }

    /** 결제창 버튼 (POST /checkout/pay/주문번호): outcome = approve | fail */
    public function submit(string $orderNo): RedirectResponse
    {
        helper('member');
        $memberId = (int) current_member()['id'];
        $outcome  = $this->request->getPost('outcome');

        $response = redirect()->to($outcome === 'approve' || $outcome === 'fail' ? "/checkout/complete/{$orderNo}" : "/checkout/pay/{$orderNo}");

        match ($outcome) {
            // 방문자 번호를 넘기면 승인이 커밋됐을 때만 payment_approved 이벤트를 남긴다 (6단계 Task 1)
            'approve' => service('checkout')->approve($memberId, $orderNo, $this->visitorId($response)),
            'fail'    => service('checkout')->fail($memberId, $orderNo, self::FAIL_REASON),
            // 알 수 없는 값: 아무것도 하지 않고 결제창으로 (내 주문인지는 결제창이 다시 확인한다)
            default   => null,
        };

        return $response;
    }
}
