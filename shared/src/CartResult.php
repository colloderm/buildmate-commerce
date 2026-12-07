<?php

declare(strict_types=1);

namespace BuildMate\Shared;

/**
 * 장바구니 담기 결과 (5단계 Task 3). Cart::add()가 돌려준다.
 *
 * 문구(message)는 고객 화면에 그대로 보여 준다. 이유 코드(reason)는 화면이 아니라 코드가 판단할 때 쓴다
 * (견적 전체 담기(Task 10)에서 "어느 부품이 왜 안 담겼는지" 묶어 보여 주기 등).
 */
final class CartResult
{
    /**
     * @param string|null $reason 담겼으면 null. 아니면 quantity(수량 범위) | unavailable(판매 중 아님·없음) |
     *                            sold_out(품절) | limit(한도 초과) | deal_limit(특가 1인 1개)
     * @param int $limit reason이 limit일 때 그 상품의 한도 수량 (CI4 목록이 돌아갈 주소에 ?cart=limit&max=3으로 넘긴다)
     */
    public function __construct(
        public readonly bool $added,
        public readonly ?string $reason,
        public readonly string $message,
        public readonly int $limit = 0,
    ) {
    }
}
