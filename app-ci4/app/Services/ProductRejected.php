<?php

namespace App\Services;

use RuntimeException;

/**
 * 상품 등록·수정 입력이 틀렸다 (4단계 Task 5). $errors = 칸 이름 => 화면에 그대로 보여 줄 이유.
 * 이때 아무것도 바뀌지 않고 작업 로그도 없다.
 *
 * AdminActionRejected(이유 한 줄)와 나눈 이유: 상품 폼은 칸이 많아 틀린 칸마다 바로 옆에 이유를 붙인다.
 * Task 7 엑셀 일괄 등록도 이 칸별 이유를 "N번째 줄: 가격 - …"으로 바꿔 보여 줄 수 있다.
 */
final class ProductRejected extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
