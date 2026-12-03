<?php

namespace App\Services\Payment;

use RuntimeException;

/** PG가 결제 승인을 거절했다 (돈은 빠져나가지 않았다). 메시지 = 고객에게 보여 줄 거절 이유 */
final class PaymentDeclined extends RuntimeException
{
}
