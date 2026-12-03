<?php

namespace App\Services\Payment;

/**
 * 모의 PG (3단계 Task 5). 실제 돈은 오가지 않는다.
 *
 * 거래 번호만 만들고 승인·취소는 항상 성공한다. "결제 실패"는 모의 결제창(/checkout/pay)의 실패 버튼으로 흉내 낸다.
 */
class MockPaymentGateway implements PaymentGateway
{
    public function prepare(string $orderNo, int $amount): string
    {
        return 'MOCK-' . bin2hex(random_bytes(16));
    }

    public function approve(string $tid, int $amount): void
    {
    }

    public function cancel(string $tid, int $amount, string $reason): void
    {
    }
}
