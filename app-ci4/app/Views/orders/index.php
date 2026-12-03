<?php
/**
 * 주문 내역 (3단계 Task 7). 컨트롤러: App\Controllers\Orders::index
 *
 * 한 줄 = 주문 하나: 주문일·주문 번호, 상품(첫 상품 외 N건), 주문 상태, 결제 금액.
 * 주문 상태는 상품 상태들로 계산한 값이다(OrderStatus::summarize). 일부만 취소했으면 "(일부 취소)"를 붙인다.
 *
 * @var \CodeIgniter\View\View $this
 * @var list<array<string, mixed>> $orders 주문 (title, summary 포함)
 * @var int $page
 * @var int $pages
 */

use App\Services\OrderStatus;
?>
<?= $this->extend('layouts/shop') ?>

<?= $this->section('content') ?>
<main class="wrap">
    <p class="crumb"><a href="/mypage.php">마이페이지</a> / 주문 내역</p>
    <div class="list-head">
        <h1>주문 내역</h1>
    </div>

    <?php if ($orders === []): ?>
        <section class="empty">
            <p>아직 결제한 주문이 없습니다.</p>
            <a class="btn" href="/products">상품 보러 가기</a>
        </section>
    <?php else: ?>
        <ul class="rows order-list">
            <?php foreach ($orders as $order): ?>
                <li class="order-list-row">
                    <div>
                        <a class="order-no" href="/orders/<?= esc($order['order_no'], 'url') ?>"><?= esc($order['order_no']) ?></a>
                        <div class="unit-price"><?= esc(date('Y.m.d H:i', strtotime($order['created_at']))) ?> 주문</div>
                    </div>
                    <span class="name"><?= esc($order['title']) ?></span>
                    <span class="order-state is-<?= esc($order['summary']['status'], 'attr') ?>">
                        <?= esc(OrderStatus::label($order['summary']['status'])) ?><?= $order['summary']['partial_cancel'] ? ' (일부 취소)' : '' ?>
                    </span>
                    <p class="line-total"><?= number_format((int) $order['paid_total']) ?><small>원</small></p>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($pages > 1): ?>
            <nav class="pager" aria-label="주문 내역 페이지">
                <?php for ($i = 1; $i <= $pages; $i++): ?>
                    <a href="/orders?page=<?= $i ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?= $this->endSection() ?>
