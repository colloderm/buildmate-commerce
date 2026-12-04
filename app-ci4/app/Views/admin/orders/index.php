<?php
/**
 * 관리자 주문 목록 (4단계 Task 3). 모든 역할이 들어온다(admin:orders.view).
 * 받는 값: $orders(order_no, created_at, email, title, paid_total, summary, status_text …), $filters(from, to, status, order_no, email, product),
 *          $statuses(값 → 이름), $clamped(기간을 1년으로 줄였나), $canExport, $error(거절 이유|null), $total, $page, $pages + 레이아웃 값
 *          (Task 4) $canManage(일괄 진행 막대·체크 칸), $steps(단계 → "상품준비중으로"), $result(처리 결과 안내|null)
 *
 * 검색은 GET 폼이라 주소에 남는다. 엑셀 링크·페이지 링크도 지금 조건을 그대로 이어 받는다(목록에 보이는 것 = 엑셀에 담기는 것).
 * data-order는 테스트(AdminOrdersTest)가 보인 주문을 세는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\OrderStatus;

$this->extend('admin/layout');
$this->section('content');

$query   = array_filter($filters, static fn ($v) => $v !== '');
$pageUrl = static fn (int $n): string => '/admin/orders?' . http_build_query($query + ($n > 1 ? ['page' => $n] : []));
$ended   = [OrderStatus::CANCELLED, OrderStatus::REFUNDED];
// 일괄 진행의 기본 단계: 상태로 찾고 있으면 그 단계 (배송 대기 묶음은 결제완료부터)
$bulkFrom = $filters['status'] === 'awaiting' ? OrderStatus::PAID : $filters['status'];
?>
<?= view('admin/orders/_result', ['result' => $result, 'error' => $error]) ?>

<form class="filter-bar" method="get" action="/admin/orders">
    <label>시작일 <input type="date" name="from" value="<?= esc($filters['from'], 'attr') ?>"></label>
    <label>종료일 <input type="date" name="to" value="<?= esc($filters['to'], 'attr') ?>"></label>
    <label>상태
        <select name="status">
            <option value="">모든 상태</option>
            <?php foreach ($statuses as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>"<?= $filters['status'] === $key ? ' selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>주문 번호 <input type="search" name="order_no" value="<?= esc($filters['order_no'], 'attr') ?>" placeholder="앞부분"></label>
    <label>회원 이메일 <input type="search" name="email" value="<?= esc($filters['email'], 'attr') ?>" placeholder="앞부분"></label>
    <label>상품명 <input type="search" name="product" value="<?= esc($filters['product'], 'attr') ?>"></label>
    <button class="btn small" type="submit">찾기</button>
    <span class="filter-count"><?= number_format($total) ?>건</span>
    <?php if ($canExport && $total > 0): ?>
        <a class="btn ghost small" href="<?= esc('/admin/orders/export?' . http_build_query($query)) ?>">엑셀로 받기</a>
    <?php endif ?>
</form>
<?php if ($clamped): ?>
    <p class="admin-note filter-note">기간은 최대 1년까지 볼 수 있어 시작일을 <?= esc($filters['from']) ?>로 당겼습니다.</p>
<?php endif ?>

<?php if ($orders === []): ?>
    <p class="admin-empty">이 조건에 맞는 주문이 없습니다. 기간을 넓히거나 검색어를 줄여 보세요.</p>
<?php else: ?>
    <?php if ($canManage): ?>
        <?php // 배송 처리: 체크한 주문들에서 고른 단계인 상품만 한 칸. 표 전체를 이 폼으로 감싼다(체크 칸이 표 안에 있어서) ?>
        <form method="post" action="/admin/orders/advance">
            <?= csrf_field() ?>
            <input type="hidden" name="return" value="<?= esc($pageUrl($page), 'attr') ?>">
            <div class="bulk-bar">
                <label>체크한 주문에서
                    <select name="from">
                        <?php foreach ($steps as $from => $to): ?>
                            <option value="<?= esc($from, 'attr') ?>"<?= $bulkFrom === $from ? ' selected' : '' ?>><?= esc(OrderStatus::label($from)) ?>인 상품을 <?= esc($to) ?></option>
                        <?php endforeach ?>
                    </select>
                </label>
                <button class="btn small" type="submit">진행</button>
                <span class="bulk-note">그 단계인 상품만 한 칸 나아갑니다. 한 번에 <?= OrderStatus::ADVANCE_LIMIT ?>건까지.</span>
            </div>
    <?php endif ?>
    <table class="admin-table order-table<?= $canManage ? ' has-bulk' : '' ?>">
        <thead>
            <tr><?php if ($canManage): ?><th class="pick"><span class="sr-only">선택</span></th><?php endif ?><th>주문 번호</th><th>주문 일시</th><th>회원</th><th>상품</th><th class="num">결제 금액</th><th>상태</th></tr>
        </thead>
        <tbody>
            <?php foreach ($orders as $order): ?>
                <tr data-order="<?= esc($order['order_no'], 'attr') ?>">
                    <?php if ($canManage): ?>
                        <td class="pick"><input type="checkbox" name="order_ids[]" value="<?= (int) $order['id'] ?>" aria-label="<?= esc($order['order_no'], 'attr') ?> 선택"></td>
                    <?php endif ?>
                    <td class="nowrap"><a class="order-no" href="<?= esc('/admin/orders/' . rawurlencode($order['order_no'])) ?>"><?= esc($order['order_no']) ?></a></td>
                    <td class="muted"><?= esc(substr($order['created_at'], 0, 16)) ?></td><?php // 좁은 창에서는 날짜/시각 두 줄로 (체크 칸만큼 폭을 내준다) ?>
                    <td class="nowrap"><?= esc($order['email']) ?></td>
                    <td class="order-title"><?= esc($order['title']) ?></td>
                    <td class="num nowrap"><?= number_format((int) $order['paid_total']) ?>원</td>
                    <td class="nowrap<?= in_array($order['summary']['status'], $ended, true) ? ' state-off' : '' ?>"><?= esc($order['status_text']) ?></td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($canManage): ?>
        </form>
    <?php endif ?>

    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="주문 목록 페이지">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<p class="admin-note">
    상태는 주문 상품들의 상태로 정합니다(고객 주문 내역과 같은 기준). 상태로 찾으면 그 상태인 상품이 하나라도 있는 주문이 나옵니다.
    <?php if (! $canExport): ?>조회 전용 계정에는 이메일·이름·연락처·주소 일부를 가려 보여 줍니다.<?php endif ?>
</p>
<?php $this->endSection() ?>
