<?php
/**
 * 하트 버튼 하나: 찜한 상품이면 "찜 빼기", 아니면 "찜하기" (12단계 Task 2). 상품 목록(그림 위)과 상세(수량 왼쪽)가 쓴다.
 * 보이는 글자는 없고(사용자 결정 2026-12-15) 이름은 aria-label로 화면 낭독기에 알려 준다.
 * 이름이 하는 일을 그대로 말하므로 aria-pressed는 붙이지 않는다 ("찜 빼기, 눌림"처럼 두 번 말하면 헷갈린다).
 *
 * 받는 값: $wishProduct ['id', 'name'], $wished (찜했나), $wishReturn (돌아올 주소), $wishClass (버튼 클래스)
 */
?>
<form class="wish-form" method="post" action="/products/<?= (int) $wishProduct['id'] ?>/wish">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $wished ? 'remove' : 'add' ?>">
    <input type="hidden" name="return" value="<?= esc($wishReturn) ?>">
    <button class="<?= esc($wishClass) ?><?= $wished ? ' is-on' : '' ?>" type="submit" aria-label="<?= esc($wishProduct['name']) ?> <?= $wished ? '찜 빼기' : '찜하기' ?>"><svg aria-hidden="true"><use href="#i-heart"/></svg></button>
</form>
