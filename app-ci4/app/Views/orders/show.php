<?php
/**
 * 주문 상세 (3단계 Task 7). 컨트롤러: App\Controllers\Orders::show (취소·확정 거절 때는 422로 같은 화면)
 *
 * 주문 상품 한 줄마다:
 * - 진행 막대(결제완료 → 상품준비중 → 배송중 → 배송완료 → 구매확정): 메인보드 슬롯 접점처럼 칸이 하나씩 채워진다.
 *   이 화면에서 눈에 띄는 것은 이것 하나다. 나머지(금액·버튼)는 주문서·결제 결과 화면과 같은 모양
 * - 결제완료·상품준비중이면 "이 상품 취소": 펼치면 돌려받을 금액(환불·적립금)을 먼저 보여 주고, 그다음 버튼으로 취소한다
 *   (되돌릴 수 없는 동작이라 한 번에 누르지 않게. 자바스크립트 없이 <details>로)
 * - 배송완료면 "구매 확정": 적립될 금액(실결제액 1%)을 버튼 옆에 미리 보여 준다
 * - 취소한 줄은 그 줄의 환불·적립금 복구 기록(payment_cancels)을 보여 준다. 관리자 취소·환불이면 관리자가 적은 사유도 (4단계 Task 4)
 *
 * @var \CodeIgniter\View\View $this
 * @var array<string, mixed>   $order   Checkout::order() 결과 (items, payment 포함)
 * @var array{status: string, partial_cancel: bool} $summary
 * @var array<int|string, array<string, mixed>> $cancels 주문 상품 번호 => 취소 기록
 * @var array<string, mixed>|null $notice 방금 한 취소·확정 결과
 * @var string|null $error  거절 이유
 */

use App\Services\OrderCancellation;
use App\Services\OrderStatus;
use App\Services\PointLedger;

// 진행 막대의 칸 (취소·환불은 막대 대신 기록으로 보여 준다)
$steps   = [OrderStatus::PAID, OrderStatus::PREPARING, OrderStatus::SHIPPING, OrderStatus::DELIVERED, OrderStatus::CONFIRMED];
$base    = '/orders/' . esc($order['order_no'], 'url');
$refunds = array_sum(array_map(static fn ($c) => (int) $c['amount'], $cancels));
$restore = array_sum(array_map(static fn ($c) => (int) $c['points_restored'], $cancels));
?>
<?= $this->extend('layouts/shop') ?>

<?= $this->section('content') ?>
<main class="wrap result order-detail">
    <p class="crumb"><a href="/mypage.php">마이페이지</a> / <a href="/orders">주문 내역</a> / <?= esc($order['order_no']) ?></p>
    <div class="list-head">
        <h1>주문 <?= esc($order['order_no']) ?></h1>
        <p class="search-note"><?= esc(date('Y.m.d H:i', strtotime($order['created_at']))) ?> 주문, <?= esc(OrderStatus::label($summary['status'])) ?><?= $summary['partial_cancel'] ? ' (일부 취소)' : '' ?></p>
    </div>

    <?php if ($error !== null): ?>
        <p class="flash flash-error" role="alert"><?= esc($error) ?></p>
    <?php elseif ($notice !== null && $notice['kind'] === 'cancelled'): ?>
        <div class="flash flash-success" role="status">
            <p><strong><?= esc($notice['item']['product_name']) ?></strong>을(를) 취소했습니다.</p>
            <p><?= number_format((int) $notice['cancel']['amount']) ?>원 환불<?php if ((int) $notice['cancel']['points_restored'] > 0): ?>, 적립금 <?= number_format((int) $notice['cancel']['points_restored']) ?>원 복구<?php endif; ?><?php if ((int) $notice['cancel']['points_forfeited'] > 0): ?>, 기간이 지난 적립금 <?= number_format((int) $notice['cancel']['points_forfeited']) ?>원은 소멸<?php endif; ?>. 환불은 모의 결제라 실제 돈은 오가지 않습니다.</p>
        </div>
    <?php elseif ($notice !== null && $notice['kind'] === 'confirmed'): ?>
        <div class="flash flash-success" role="status">
            <p><strong><?= esc($notice['item']['product_name']) ?></strong> 구매를 확정했습니다.</p>
            <p>적립금 <?= number_format($notice['earned']) ?>원 적립 (1년 동안 쓸 수 있습니다).</p>
        </div>
    <?php endif; ?>

    <div class="cart checkout">
        <section class="panel" aria-labelledby="items-title">
            <h2 id="items-title">주문 상품</h2>
            <ul class="rows order-lines">
                <?php foreach ($order['items'] as $item): ?>
                    <?php
                    $itemBase = $base . '/items/' . (int) $item['id'];
                    $at       = array_search($item['status'], $steps, true);   // 취소·환불이면 false
                    ?>
                    <li class="order-line">
                        <div class="order-row">
                            <div>
                                <span class="name"><?= esc($item['product_name']) ?></span>
                                <div class="unit-price">
                                    <?= number_format((int) $item['unit_price']) ?>원 × <?= (int) $item['quantity'] ?>개<?php if ((int) $item['points_used'] > 0): ?>, 적립금 <?= number_format((int) $item['points_used']) ?>원 사용<?php endif; ?>
                                </div>
                            </div>
                            <p class="line-total"><?= number_format((int) $item['paid_amount']) ?><small>원</small></p>
                        </div>

                        <?php if ($at !== false): ?>
                            <ol class="track" aria-label="진행 상태: <?= esc(OrderStatus::label($item['status']), 'attr') ?>">
                                <?php foreach ($steps as $i => $step): ?>
                                    <li class="<?= $i <= $at ? 'is-done' : '' ?>"<?= $i === $at ? ' aria-current="step"' : '' ?>><?= esc(OrderStatus::label($step)) ?></li>
                                <?php endforeach; ?>
                            </ol>
                        <?php else: ?>
                            <?php $cancel = $cancels[$item['id']] ?? null; ?>
                            <p class="line-closed">
                                <strong><?= esc(OrderStatus::label($item['status'])) ?></strong>
                                <?php if ($cancel !== null): ?>
                                    <?= number_format((int) $cancel['amount']) ?>원 환불<?php if ((int) $cancel['points_restored'] > 0): ?>, 적립금 <?= number_format((int) $cancel['points_restored']) ?>원 복구<?php endif; ?><?php if ((int) $cancel['points_forfeited'] > 0): ?>, 적립금 <?= number_format((int) $cancel['points_forfeited']) ?>원 소멸<?php endif; ?>
                                    (<?= esc(date('Y.m.d H:i', strtotime($cancel['created_at']))) ?>)
                                    <?php // 관리자 취소·환불(4단계 Task 4)은 관리자가 적은 사유를 그대로 보여 준다. 본인 취소는 사유 줄 없음 ?>
                                    <?php if ($cancel['reason'] !== OrderCancellation::CUSTOMER_REASON): ?>
                                        <br>사유: <?= esc($cancel['reason']) ?>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </p>
                        <?php endif; ?>

                        <?php if (in_array($item['status'], [OrderStatus::PAID, OrderStatus::PREPARING], true)): ?>
                            <details class="line-action">
                                <summary class="btn ghost small">이 상품 취소</summary>
                                <form method="post" action="<?= $itemBase ?>/cancel">
                                    <?= csrf_field() ?>
                                    <p>
                                        <?= number_format((int) $item['paid_amount']) ?>원을 환불합니다<?php if ((int) $item['points_used'] > 0): ?>. 쓴 적립금 <?= number_format((int) $item['points_used']) ?>원은 원래 만료일 그대로 돌려드리고, 이미 만료된 몫은 돌려드리지 못합니다<?php endif; ?>.
                                    </p>
                                    <button type="submit" class="btn small">취소하고 환불받기</button>
                                </form>
                            </details>
                        <?php elseif ($item['status'] === OrderStatus::DELIVERED): ?>
                            <form class="line-action" method="post" action="<?= $itemBase ?>/confirm">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn small">구매 확정</button>
                                <span class="field-note">적립금 <?= number_format(PointLedger::earnAmountFor((int) $item['paid_amount'])) ?>원이 쌓입니다. 확정한 뒤에는 취소할 수 없습니다.</span>
                            </form>
                        <?php elseif ($item['status'] === OrderStatus::CONFIRMED): ?>
                            <!-- 리뷰 (3단계 Task 8): 쓰는 화면은 레거시. 구매 확정한 상품 하나에 리뷰 하나 -->
                            <div class="line-action">
                                <?php if (isset($reviewed[$item['id']])): ?>
                                    <span class="field-note">리뷰를 썼습니다. <a href="/products/<?= (int) $item['product_id'] ?>#reviews">상품 페이지에서 보기</a></span>
                                <?php else: ?>
                                    <a class="btn ghost small" href="/review_write.php?item=<?= (int) $item['id'] ?>">리뷰 쓰기</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <aside class="cart-summary" aria-label="결제 금액">
            <p class="summary-row"><span>상품 금액</span><span><?= number_format((int) $order['items_total']) ?>원</span></p>
            <p class="summary-row"><span>배송비</span><span>무료</span></p>
            <p class="summary-row"><span>적립금 사용</span><span><?= number_format((int) $order['points_used']) ?>원</span></p>
            <p class="summary-total">결제 금액 <strong><?= number_format((int) $order['paid_total']) ?><small>원</small></strong></p>
            <?php if ($cancels !== []): ?>
                <p class="summary-row"><span>취소 환불</span><span>-<?= number_format($refunds) ?>원</span></p>
                <p class="summary-row"><span>적립금 복구</span><span><?= number_format($restore) ?>원</span></p>
            <?php endif; ?>
            <p class="summary-note">받는 분 <?= esc($order['receiver_name']) ?>, <?= esc($order['address']) ?></p>
        </aside>
    </div>
</main>
<?= $this->endSection() ?>
