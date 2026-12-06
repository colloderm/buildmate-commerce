<?php

namespace App\Services;

use RuntimeException;

/**
 * 상품 엑셀 일괄 등록이 거부됐다 (4단계 Task 7). 이때 상품은 하나도 들어가지 않고 작업 로그도 없다.
 *
 * $errors = 고칠 곳 목록. 줄마다 [row => 엑셀 줄 번호, column => 칸 이름, reason => 화면에 그대로 보여 줄 이유].
 * 파일 전체의 문제(xlsx가 아님 등)는 row·column이 null, 첫 줄(칸 이름) 문제는 row 1·column null.
 * ProductRejected(폼 칸 → 이유)와 나눈 이유: 엑셀은 같은 칸 이름이 줄마다 나와서 "몇 번째 줄"까지 있어야 고칠 수 있다.
 */
final class ImportRejected extends RuntimeException
{
    /** @param list<array{row: ?int, column: ?string, reason: string}> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(count($errors) . '곳을 고쳐야 합니다.');
    }
}
