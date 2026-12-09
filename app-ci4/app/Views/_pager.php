<?php
/**
 * 페이지 번호 (공용 조각, 6단계): 10개 묶음 + 이전·다음. 계산은 Libraries\Pagination::block
 * 쇼핑몰·관리자 목록이 같이 쓴다. 모양(.pager, 현재 쪽 aria-current)은 예전과 같아 shop.css·admin.css 그대로.
 *
 * 받는 값: $page(지금 쪽), $pages(전체 쪽 수), $url(fn(int 쪽): 주소), $label(화면 읽기 프로그램용 이름)
 * 한 쪽뿐이면 아무것도 그리지 않는다.
 */

use App\Libraries\Pagination;

if ($pages <= 1) {
    return;
}
$block = Pagination::block($page, $pages);
?>
<nav class="pager" aria-label="<?= esc($label) ?>">
    <?php if ($block['prev'] !== null): ?>
        <a href="<?= esc($url($block['prev'])) ?>">이전</a>
    <?php endif ?>
    <?php for ($n = $block['first']; $n <= $block['last']; $n++): ?>
        <a href="<?= esc($url($n)) ?>"<?= $n === $page ? ' aria-current="page"' : '' ?>><?= $n ?></a>
    <?php endfor ?>
    <?php if ($block['next'] !== null): ?>
        <a href="<?= esc($url($block['next'])) ?>">다음</a>
    <?php endif ?>
</nav>
