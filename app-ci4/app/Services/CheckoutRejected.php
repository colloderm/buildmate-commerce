<?php

namespace App\Services;

use RuntimeException;

/**
 * 주문을 만들 수 없다 (3단계 Task 5). 메시지 = 고객에게 그대로 보여 줄 이유.
 * 예: 주문서를 연 뒤 장바구니·재고·가격이 바뀜, 보유 적립금 초과. 이때 주문은 하나도 생기지 않는다.
 */
final class CheckoutRejected extends RuntimeException
{
}
