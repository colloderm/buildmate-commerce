<?php

namespace App\Services;

use RuntimeException;

/**
 * 상품 Q&A 질문 거부 (8단계 Task 3). $reason = 화면이 고를 이유 코드(content | buyer), 메시지 = 고객에게 보일 문장.
 * 거부되면 아무것도 저장되지 않는다. (견적 저장의 BuildRejected와 같은 모양)
 */
final class QuestionRejected extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
