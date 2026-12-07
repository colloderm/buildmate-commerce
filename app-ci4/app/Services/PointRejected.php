<?php

namespace App\Services;

use RuntimeException;

/**
 * 관리자 적립금 지급·회수 입력이 틀렸다 (4단계 Task 9). $errors = 칸 이름(amount, reason) => 화면에 그대로 보여 줄 이유.
 * 이때 원장도 작업 로그도 바뀌지 않는다. 모양은 ProductRejected와 같다(칸 옆에 이유를 붙이는 폼).
 */
final class PointRejected extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
