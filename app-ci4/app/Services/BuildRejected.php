<?php

namespace App\Services;

use RuntimeException;

/**
 * 견적 저장 거부 (5단계 Task 10). $reason = 화면이 고를 이유 코드(name | parts | limit), 메시지 = 고객에게 보일 문장.
 * 거부되면 아무것도 저장되지 않는다.
 */
final class BuildRejected extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
