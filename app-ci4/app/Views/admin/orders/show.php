<?php
/**
 * 관리자 주문 상세 (4단계 Task 3). 모든 역할이 들어온다(admin:orders.view). 상태 변경 버튼은 Task 4에서 더한다.
 * 받는 값: $order(orders 줄 + email, member_name. 조회 전용이면 개인정보는 이미 가려져 옴), $summary(OrderStatus::summarize),
 *          $items(order_items 줄 + history[at, change, actor]), $payment(payments 줄|null), $cancels(payment_cancels 줄 + product_name),
 *          $masked + 레이아웃 값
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
                    <td class="nowrap state-off">부분 취소</td>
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
