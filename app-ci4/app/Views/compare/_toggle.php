<?php
/**
 * "비교 담기 / 비교 빼기" 버튼 하나 (5단계 Task 7). 상품 목록 줄과 상세가 $this->include로 쓴다.
 * 담긴 상품이면 빼기, 아니면 담기. 결과는 Controllers\Compare가 돌아갈 주소(return)에 ?compare=이유를 붙여 알려 준다.
 * 품절 상품도 비교에는 담을 수 있다 (스펙을 보고 고르는 일은 재고와 상관없다).
 *
 * 받는 값: $compareProduct ['id', 'name'], $compareIds (지금 비교함 번호 목록), $compareReturn (돌아올 주소)
 *
 * @var \CodeIgniter\View\View $this
 */
$inBox = in_array((int) $compareProduct['id'], $compareIds, true);
?>
<form class="compare-form" method="post" action="/compare/<?= $inBox ? 'remove' : 'add' ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="product" value="<?= (int) $compareProduct['id'] ?>">
    <input type="hidden" name="return" value="<?= esc($compareReturn) ?>">
    <button class="btn ghost small compare-toggle" type="submit" aria-pressed="<?= $inBox ? 'true' : 'false' ?>" aria-label="<?= esc($compareProduct['name']) ?> <?= $inBox ? '비교함에서 빼기' : '비교함에 담기' ?>"><?= $inBox ? '비교 빼기' : '비교 담기' ?></button>
</form>
