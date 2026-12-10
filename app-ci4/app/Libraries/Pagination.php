<?php

namespace App\Libraries;

/**
 * 쪽 번호: 10개 묶음 계산 (6단계, 사용자 요청: 카페형 페이지 번호)과 주소의 page 읽기
 *
 * 1~10, 11~20처럼 묶어 보여 준다. "이전"은 앞 묶음의 마지막 쪽, "다음"은 다음 묶음의 첫 쪽.
 * 예전에는 관리자 목록이 쪽 번호를 전부 출력해 주문 100만 건(30일 1,063쪽)에서 링크가 1,000개 넘게 나왔다.
 * 그리는 곳은 Views/_pager.php 한 곳 (쇼핑몰·관리자 목록 9곳이 같이 씀).
 */
final class Pagination
{
    public const BLOCK = 10;

    /** 주소로 받는 가장 큰 쪽. 이보다 크면 이 쪽(= 빈 목록)으로 본다 */
    public const MAX_PAGE = 1_000_000;

    /**
     * 주소의 page 값 → 쪽 번호 (쪽이 있는 모든 목록이 쓴다). 숫자가 아니거나 1보다 작으면 1쪽.
     * 상한이 있는 이유: page=9223372036854775807이면 "건너뛸 줄 수"가 정수를 넘어 소수가 되고 목록이 500이었다 (6단계 Task 7).
     */
    public static function page(mixed $value): int
    {
        $value = is_string($value) ? trim($value) : '';

        // (int)는 정수를 넘는 숫자 글자를 정수 최댓값으로 바꾸므로 min으로 충분하다
        return ctype_digit($value) ? max(1, min(self::MAX_PAGE, (int) $value)) : 1;
    }

    /** @return array{first: int, last: int, prev: ?int, next: ?int} 보여 줄 쪽 범위와 이전·다음 쪽(없으면 null) */
    public static function block(int $page, int $pages): array
    {
        $pages = max(1, $pages);
        $page  = min(max(1, $page), $pages);
        $first = intdiv($page - 1, self::BLOCK) * self::BLOCK + 1;
        $last  = min($first + self::BLOCK - 1, $pages);

        return [
            'first' => $first,
            'last'  => $last,
            'prev'  => $first > 1 ? $first - 1 : null,
            'next'  => $last < $pages ? $last + 1 : null,
        ];
    }
}
