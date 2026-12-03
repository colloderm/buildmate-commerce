<?php
/**
 * 결제 결과 화면 (3단계 Task 5). 컨트롤러: App\Controllers\Checkout::complete
 *
 * 결제 상태마다 제목 한 줄로 결과를 말하고, 그다음 할 일을 버튼으로 준다.
 * - approved: 주문 상품과 금액 (상품별 상태 이름은 OrderStatus::label 한 곳에서)
 * - failed: 실패 이유 + 잡아 둔 재고를 풀었고 장바구니는 그대로라는 사실 → 장바구니로
 * - processing: 다른 요청이 승인 중 (연타·동시 요청) → 잠시 뒤 새로고침
 *
 * @var \CodeIgniter\View\View $this
 * @var array<string, mixed>   $order Checkout::order() 결과 (items, payment 포함)
 */

use App\Services\OrderStatus;

$status = $order['payment']['status'];
?>
<?= $this->extend('layouts/shop') ?>

<?= $this->section('content') ?>
<main class="wrap result">
    <?php if ($status === 'approved'): ?>
        <div class="list-head">
            <h1>결제가 완료되었습니다</h1>
        </div>
        <p class="flash flash-success" role="status">주문 번호 <strong><?= esc($order['order_no']) ?></strong>. 상품 준비가 시작되면 상태가 바뀝니다.</p>

        <div class="cart checkout">
            <section class="panel" aria-labelledby="items-title">
                <h2 id="items-title">주문 상품</h2>
                <div class="rows">
                    <?php foreach ($order['items'] as $item): ?>
                        <div class="order-row">
                            <div>
                                <span class="name"><?= esc($item['product_name']) ?></span>
                                <div class="unit-price"><?= number_format((int) $item['unit_price']) ?>원 × <?= (int) $item['quantity'] ?>개, <?= esc(OrderStatus::label($item['status'])) ?></div>
                            </div>
                            <p class="line-total"><?= number_format((int) $item['line_total']) ?><small>원</small></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <aside class="cart-summary" aria-label="결제 금액">
                <p class="summary-row"><span>상품 금액</span><span><?= number_format((int) $order['items_total']) ?>원</span></p>
                <p class="summary-row"><span>배송비</span><span>무료</span></p>
                <p class="summary-row"><span>적립금 사용</span><span><?= number_format((int) $order['points_used']) ?>원</span></p>
                <p class="summary-total">결제 금액 <strong><?= number_format((int) $order['paid_total']) ?><small>원</small></strong></p>
                <a class="btn pay" href="/orders/<?= esc($order['order_no'], 'url') ?>">주문 상세 보기</a>
                <a class="btn ghost pay" href="/products">쇼핑 계속하기</a>
            </aside>
        </div>
    <?php elseif ($status === 'failed'): ?>
        <div class="list-head">
            <h1>결제하지 못했습니다</h1>
        </div>
        <p class="flash flash-error" role="alert">이유: <?= esc($order['payment']['fail_reason'] ?? '알 수 없음') ?></p>
        <section class="empty">
            <p>주문 <?= esc($order['order_no']) ?>은 취소되었고, 잡아 두었던 재고는 풀었습니다. 장바구니는 그대로 있으니 다시 주문할 수 있습니다.</p>
            <a class="btn" href="/cart.php">장바구니로 돌아가기</a>
        </section>
    <?php else: ?>
        <div class="list-head">
            <h1>결제를 처리하고 있습니다</h1>
        </div>
        <section class="empty">
            <p>같은 주문의 결제 요청이 먼저 처리되는 중입니다. 잠시 뒤 이 화면을 새로고침해 결과를 확인해 주세요.</p>
            <a class="btn" href="/checkout/complete/<?= esc($order['order_no'], 'url') ?>">결과 다시 보기</a>
        </section>
    <?php endif; ?>
</main>
<?= $this->endSection() ?>
