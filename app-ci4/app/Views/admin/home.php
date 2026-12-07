<?php
/**
 * 관리자 첫 화면 "오늘 할 일" (4단계 Task 1). 받는 값: $awaitingShipment, $lowStock, $lowStockLimit (+ 레이아웃 값)
 *
 * 큰 숫자 카드 대신 포장 작업표처럼 "할 일 / 기준 / 건수" 한 줄씩: 운영자가 위에서부터 처리할 일을 읽어 내려간다.
 * data-count는 테스트(AdminAccessTest)가 숫자를 찾는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */
$this->extend('admin/layout');
$this->section('content');

// 네 번째 값: 숫자를 누르면 갈 목록 (Task 3 주문 목록). 주문 목록은 기간이 최대 1년이라 1년 전부터 본다.
// 숫자는 "주문 상품" 줄 수, 목록은 그 상품이 든 "주문" 수라 둘이 다를 수 있다 (한 주문에 상품 여러 개)
$rows = [
    ['awaiting-shipment', '배송을 시작할 주문 상품', '결제완료·상품준비중인 줄', $awaitingShipment,
        '/admin/orders?status=awaiting&from=' . date('Y-m-d', strtotime('-1 year'))],
    ['low-stock', "재고 {$lowStockLimit}개 이하 상품", '판매 중인 상품만', $lowStock, '/admin/products?stock=low'],   // 상품 목록 (Task 5)
    ['unanswered-reviews', '답변 없는 리뷰', '쇼핑몰에 보이는 리뷰만', $unansweredReviews, '/admin/reviews?state=shown&reply=none'],   // 리뷰 목록 (Task 10)
];
?>
<ul class="worklist">
    <?php foreach ($rows as [$key, $what, $rule, $count, $href]): ?>
        <li>
            <div class="what"><strong><?= esc($what) ?></strong><span><?= esc($rule) ?></span></div>
            <?php $_count = '<span class="count' . ($count === 0 ? ' is-zero' : '') . '" data-count="' . esc($key, 'attr') . '">' . number_format($count) . '</span>' ?>
            <?= $href === null ? $_count : '<a class="count-link" href="' . esc($href) . '">' . $_count . '</a>' ?>
            <span class="unit">건</span>
        </li>
    <?php endforeach ?>
</ul>
<p class="admin-note">숫자는 이 화면을 연 순간 기준입니다. 새로고침하면 다시 셉니다.</p>
<?php $this->endSection() ?>
