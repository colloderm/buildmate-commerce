<?php

namespace App\Services\Payment;

/**
 * 결제 대행사(PG)와 주고받는 세 가지 요청 (3단계 Task 5).
 *
 * 실제 PG(토스페이먼츠·KG이니시스 등)도 대개 이 흐름이다: 준비(거래 번호 받기) → 고객이 결제창에서 결제 → 승인 → (필요하면) 취소.
 * 우리는 실제 PG를 연동하지 않으므로(설계 범위 밖) MockPaymentGateway 하나만 있다.
 * 인터페이스로 둔 이유: 테스트에서 "PG가 승인을 거절하는 경우"를 바꿔 끼워 확인하기 위해서다.
 */
interface PaymentGateway
{
    /** 결제 준비. 이후 승인·취소에 쓸 거래 번호(tid)를 돌려준다 */
    public function prepare(string $orderNo, int $amount): string;

    /**
     * 결제 승인 (고객 돈이 실제로 빠져나가는 단계).
     *
     * @throws PaymentDeclined PG가 거절함 (한도 초과, 잔액 부족 등). 돈은 빠져나가지 않았다.
     *                         그 밖의 예외(응답 시간 초과 등)는 "승인됐는지 모름"으로 보고 부르는 쪽이 망취소한다
     */
    public function approve(string $tid, int $amount): void;

    /**
     * 승인된 결제 취소 (망취소, 부분 취소). 취소하지 못했으면 예외를 던진다.
     *
     * 전액 취소(망취소)는 승인되지 않은 거래나 이미 취소한 거래에 다시 불러도 오류 없이 끝나야 한다:
     * 승인 결과를 모를 때도 부르고, 실패하면 다시 부르기 때문이다 (14단계). 실제 PG를 붙일 때 맞춰야 할 약속
     */
    public function cancel(string $tid, int $amount, string $reason): void;
}
