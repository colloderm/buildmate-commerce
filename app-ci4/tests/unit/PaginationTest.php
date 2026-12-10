<?php

use App\Libraries\Pagination;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * 페이지 번호 10개 묶음 (6단계, 사용자 요청: 카페형)
 * 1~10, 11~20처럼 묶어 보여 주고 "이전"은 앞 묶음의 마지막 쪽, "다음"은 다음 묶음의 첫 쪽으로 간다.
 *
 * @internal
 */
final class PaginationTest extends CIUnitTestCase
{
    public function test_first_block_has_next_but_no_prev(): void
    {
        $this->assertSame(['first' => 1, 'last' => 10, 'prev' => null, 'next' => 11], Pagination::block(7, 25));
        $this->assertSame(['first' => 1, 'last' => 10, 'prev' => null, 'next' => 11], Pagination::block(1, 25));
        $this->assertSame(['first' => 1, 'last' => 10, 'prev' => null, 'next' => 11], Pagination::block(10, 25));
    }

    public function test_middle_block_has_both_ends(): void
    {
        $this->assertSame(['first' => 11, 'last' => 20, 'prev' => 10, 'next' => 21], Pagination::block(11, 25));
        $this->assertSame(['first' => 11, 'last' => 20, 'prev' => 10, 'next' => 21], Pagination::block(20, 25));
    }

    public function test_last_block_is_cut_at_last_page(): void
    {
        $this->assertSame(['first' => 21, 'last' => 25, 'prev' => 20, 'next' => null], Pagination::block(23, 25));
        $this->assertSame(['first' => 1, 'last' => 3, 'prev' => null, 'next' => null], Pagination::block(2, 3));
        // 꼭 10쪽이면 다음 묶음이 없다
        $this->assertSame(['first' => 1, 'last' => 10, 'prev' => null, 'next' => null], Pagination::block(4, 10));
    }

    public function test_out_of_range_page_is_clamped(): void
    {
        // 컨트롤러가 이미 거르지만, 이상한 값이 와도 없는 쪽 번호를 만들지 않는다
        $this->assertSame(['first' => 21, 'last' => 25, 'prev' => 20, 'next' => null], Pagination::block(99, 25));
        $this->assertSame(['first' => 1, 'last' => 10, 'prev' => null, 'next' => 11], Pagination::block(0, 25));
    }

    public function test_partial_renders_block_links_with_existing_markup(): void
    {
        $html = view('_pager', [
            'page'  => 13,
            'pages' => 25,
            'url'   => static fn (int $n): string => '/admin/orders?status=paid&page=' . $n,
            'label' => '주문 목록 페이지',
        ]);

        $this->assertStringContainsString('<nav class="pager" aria-label="주문 목록 페이지">', $html);
        $this->assertStringContainsString('<a href="/admin/orders?status=paid&amp;page=10">이전</a>', $html);
        $this->assertStringContainsString('<a href="/admin/orders?status=paid&amp;page=13" aria-current="page">13</a>', $html);
        $this->assertStringContainsString('<a href="/admin/orders?status=paid&amp;page=21">다음</a>', $html);
        $this->assertSame(12, substr_count($html, '<a '), '이전 + 11~20 + 다음');
        $this->assertStringNotContainsString('page=9"', $html);
        $this->assertStringNotContainsString('page=22"', $html);
    }

    public function test_partial_is_empty_for_single_page(): void
    {
        // 개발 모드는 뷰 앞뒤에 DEBUG-VIEW 주석을 붙이므로 빈 문자열 대신 nav가 없는지 본다
        $this->assertStringNotContainsString('<nav', view('_pager', ['page' => 1, 'pages' => 1, 'url' => static fn (int $n): string => '/x', 'label' => 'x']));
    }

    /** 주소의 page 읽기 (6단계 Task 7): 이상한 값은 1쪽, 아주 큰 수는 상한까지만 (예전에는 건너뛸 줄 수가 정수를 넘어 500) */
    public function test_page_number_from_the_address(): void
    {
        foreach (['1' => 1, '27' => 27, ' 3 ' => 3] as $value => $page) {
            $this->assertSame($page, Pagination::page((string) $value));
        }
        foreach ([null, '', '0', '-1', 'abc', '1.5', '2abc', ['1']] as $value) {
            $this->assertSame(1, Pagination::page($value), json_encode($value));
        }
        foreach (['461168601842738791', '9223372036854775807', '99999999999999999999'] as $value) {
            $this->assertSame(Pagination::MAX_PAGE, Pagination::page($value), $value);
        }
    }
}
