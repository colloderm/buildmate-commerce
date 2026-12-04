<?php
/**
 * 관리자 주문 상세 (4단계 Task 3). 모든 역할이 들어온다(admin:orders.view). 상태 변경 버튼은 Task 4에서 더한다.
 * 받는 값: $order(orders 줄 + email, member_name. 조회 전용이면 개인정보는 이미 가려져 옴), $summary(OrderStatus::summarize),
 *          $items(order_items 줄 + history[at, change, actor]), $payment(payments 줄|null), $cancels(payment_cancels 줄 + product_name),
 *          $masked + 레이아웃 값
 *          (Task 4) $canManage(처리 버튼), $steps(단계 → "상품준비중으로"), $result(처리 결과|null), $error(거절 이유|null)
 *
 * 주문 상품마다 상태 이력을 "배선"처럼 세로로 그린다(.trace): 결제대기 → 결제완료 → … 가 실제로 순서 있는 일이라서.
 * 마지막 점만 코발트로 칠해 "지금 여기"를 보여 준다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\OrderStatus;

$this->extend('admin/layout');
$this->section('content');

$won = static fn ($n): string => number_format((int) $n) . '원';
$paymentStatus = ['ready' => '결제 준비', 'processing' => '승인 중', 'approved' => '승인', 'failed' => '실패'];
?>
<p class="admin-back"><a href="/admin/orders">주문 목록으로</a></p>
<?= view('admin/orders/_result', ['result' => $result, 'error' => $error]) ?>

<div class="order-facts">
    <section>
        <h2>주문</h2>
        <dl>
            <dt>주문 일시</dt><dd><?= esc(substr($order['created_at'], 0, 16)) ?></dd>
            <dt>상태</dt><dd><?= esc(OrderStatus::label($summary['status'])) ?><?= $summary['partial_cancel'] ? ' (일부 취소)' : '' ?></dd>
            <dt>회원</dt><dd><?= esc($order['member_name']) ?> <span class="muted"><?= esc($order['email']) ?></span></dd>
            <dt>상품 합계</dt><dd><?= $won($order['items_total']) ?></dd>
            <dt>적립금 사용</dt><dd><?= $won($order['points_used']) ?></dd>
            <dt>결제 금액</dt><dd><strong><?= $won($order['paid_total']) ?></strong></dd>
        </dl>
    </section>
    <section>
        <h2>받는 사람</h2>
        <dl>
            <dt>이름</dt><dd><?= esc($order['receiver_name']) ?></dd>
            <dt>연락처</dt><dd><?= esc($order['receiver_phone']) ?></dd>
            <dt>주소</dt><dd><?= esc($order['address']) ?></dd>
        </dl>
        <?php if ($masked): ?>
            <p class="admin-note">조회 전용 계정이라 개인정보 일부를 가렸습니다.</p>
        <?php endif ?>
    </section>
</div>

<h2 class="admin-h2">주문 상품과 상태 이력</h2>
<ol class="order-lines">
    <?php foreach ($items as $item): ?>
        <li>
            <div class="line-head">
                <strong><?= esc($item['product_name']) ?></strong>
                <span class="muted"><?= $won($item['unit_price']) ?> × <?= (int) $item['quantity'] ?></span>
                <span class="line-paid"><?= $won($item['paid_amount']) ?></span>
                <span class="line-state<?= in_array($item['status'], [OrderStatus::CANCELLED, OrderStatus::REFUNDED], true) ? ' state-off' : '' ?>"><?= esc(OrderStatus::label($item['status'])) ?></span>
            </div>
            <?php if ($item['history'] === []): ?>
                <p class="muted trace-empty">상태 이력이 없습니다.</p>
            <?php else: ?>
                <ol class="trace">
                    <?php foreach ($item['history'] as $step): ?>
                        <li>
                            <span class="trace-at"><?= esc($step['at']) ?></span>
                            <span class="trace-change"><?= esc($step['change']) ?></span>
                            <span class="trace-who"><?= esc($step['actor']) ?></span>
                        </li>
                    <?php endforeach ?>
                </ol>
            <?php endif ?>

            <?php // 처리 버튼 (Task 4, orders.manage만). 취소·환불은 되돌릴 수 없어 <details>로 한 번 더 펼친 뒤 금액을 보고 누른다 ?>
            <?php $itemBase = '/admin/orders/' . rawurlencode($order['order_no']) . '/items/' . (int) $item['id']; ?>
            <?php $paid = $won($item['paid_amount']); ?>
            <?php $pointsNote = (int) $item['points_used'] > 0 ? ' 쓴 적립금 ' . $won($item['points_used']) . '은 원래 만료일 그대로 돌려주고, 이미 만료된 몫은 소멸합니다.' : ''; ?>
            <?php if ($canManage && (isset($steps[$item['status']]) || in_array($item['status'], [OrderStatus::PAID, OrderStatus::PREPARING, OrderStatus::DELIVERED], true))): ?>
                <div class="item-actions">
                    <?php if (isset($steps[$item['status']])): ?>
                        <form method="post" action="<?= esc($itemBase) ?>/advance">
                            <?= csrf_field() ?>
                            <input type="hidden" name="from" value="<?= esc($item['status'], 'attr') ?>">
                            <button class="btn small" type="submit"><?= esc($steps[$item['status']]) ?></button>
                        </form>
                    <?php endif ?>

                    <?php if (in_array($item['status'], [OrderStatus::PAID, OrderStatus::PREPARING], true)): ?>
                        <details class="line-action">
                            <summary class="btn ghost small">취소</summary>
                            <form method="post" action="<?= esc($itemBase) ?>/cancel">
                                <?= csrf_field() ?>
                                <p><?= $paid ?>을 환불하고 재고를 되돌립니다.<?= esc($pointsNote) ?></p>
                                <label>취소 사유 <span class="muted">(고객 주문 상세에 보임)</span>
                                    <input type="text" name="reason" required maxlength="200">
                                </label>
                                <button class="btn small" type="submit">취소하고 <?= $paid ?> 환불</button>
                            </form>
                        </details>
                    <?php elseif ($item['status'] === OrderStatus::DELIVERED): ?>
                        <details class="line-action">
                            <summary class="btn ghost small">환불</summary>
                            <form method="post" action="<?= esc($itemBase) ?>/refund">
                                <?= csrf_field() ?>
                                <p><?= $paid ?>을 환불합니다.<?= esc($pointsNote) ?></p>
                                <label>환불 사유 <span class="muted">(고객 주문 상세에 보임)</span>
                                    <input type="text" name="reason" required maxlength="200">
                                </label>
                                <label class="check"><input type="checkbox" name="restock" value="1"> 반품이 정상 입고됐으면 재고 <?= (int) $item['quantity'] ?>개를 되돌리기</label>
                                <button class="btn small" type="submit"><?= $paid ?> 환불</button>
                            </form>
                        </details>
                    <?php endif ?>
                </div>
            <?php endif ?>
        </li>
    <?php endforeach ?>
</ol>

<h2 class="admin-h2">결제와 취소</h2>
<?php if ($payment === null): ?>
    <p class="admin-empty">결제 기록이 없습니다.</p>
<?php else: ?>
    <table class="admin-table">
        <thead>
            <tr><th>언제</th><th>무엇</th><th>대상</th><th class="num">금액</th><th>내용</th></tr>
        </thead>
        <tbody>
            <tr>
                <td class="muted nowrap"><?= esc(substr($payment['approved_at'] ?? $payment['created_at'], 0, 16)) ?></td>
                <td class="nowrap">결제 <?= esc($paymentStatus[$payment['status']] ?? $payment['status']) ?></td>
                <td class="tid">거래 번호 <?= esc($payment['tid']) ?></td>
                <td class="num nowrap"><?= $won($payment['amount']) ?></td>
                <td><?= $payment['fail_reason'] === null ? '' : esc($payment['fail_reason']) ?></td>
            </tr>
            <?php foreach ($cancels as $cancel): ?>
                <tr>
                    <td class="muted nowrap"><?= esc(substr($cancel['created_at'], 0, 16)) ?></td>
                    <td class="nowrap state-off"><?= $cancel['item_status'] === OrderStatus::REFUNDED ? '환불' : '부분 취소' ?></td>
                    <td><?= esc($cancel['product_name'] ?? '주문 전체') ?></td>
                    <td class="num nowrap">-<?= $won($cancel['amount']) ?></td>
                    <td>
                        <?= esc($cancel['reason']) ?>
                        <?php if ((int) $cancel['points_restored'] > 0): ?><span class="muted">, 적립금 <?= $won($cancel['points_restored']) ?> 돌려줌</span><?php endif ?>
                        <?php if ((int) $cancel['points_forfeited'] > 0): ?><span class="muted">, 적립금 <?= $won($cancel['points_forfeited']) ?> 기한 지나 소멸</span><?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
<?php $this->endSection() ?>
