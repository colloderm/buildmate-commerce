<?php
/**
 * 별점 = 슬롯 접점 5개 (4단계 Task 10). 쇼핑몰 상품 상세의 $ratingPins(Views/products/show.php, 레거시 product.php에서 이관)와 같은 모양·클래스(shop.css .pins).
 * 받는 값: $rating (1~5). 화면 읽기 프로그램에는 "별점 5점 중 N점"으로 알려 준다.
 */
$rating = (int) $rating;
?>
<span class="pins" role="img" aria-label="별점 5점 중 <?= $rating ?>점"><?php for ($i = 1; $i <= 5; $i++): ?><span<?= $i <= $rating ? ' class="is-on"' : '' ?>></span><?php endfor ?></span>
