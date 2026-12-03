<?php

namespace App\Services;

use RuntimeException;

/**
 * 주문 상품에 그 동작을 할 수 없다 (3단계 Task 7). 메시지 = 고객에게 그대로 보여 줄 이유.
 * 예: 배송이 시작된 상품 취소, 배송완료 전 구매 확정, 이미 취소한 상품을 다시 취소. 이때 아무것도 바뀌지 않는다.
 */
final class OrderActionRejected extends RuntimeException
{
}
