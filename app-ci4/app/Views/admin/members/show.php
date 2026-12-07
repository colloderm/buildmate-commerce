<?php
/**
 * 관리자 회원 화면 (4단계 Task 9). 모든 역할이 들어온다(admin:members.view), 지급·회수 폼은 points.manage만.
 * 받는 값: $member(id, email, name, phone, created_at: 조회 전용이면 가려진 값), $balance(쓸 수 있는 잔액),
 *          $summary(count, total: 결제한 주문), $recent(최근 결제 주문 5건), $ledger(원장 줄 + admin_name, product_name, order_no),
 *          $now, $form(action, amount, reason, errors: 거부된 폼), $canManage, $result, $page, $pages + 레이아웃 값
 *
 * 왼쪽: 누구인지 → 결제한 주문 → 적립금 원장(늘고 준 모든 기록). 오른쪽: 잔액과 지급·회수 폼 (상품 화면의 재고 칸과 같은 자리).
 * 원장 금액은 더하기(+)만 금색 글자(쇼핑몰의 적립금·특가 색)로, 빼기(−)는 기본 글자색으로 둔다.
 * 관리자가 손으로 바꾼 줄은 "누가"와 사유가 함께 보인다 (사유는 고객 적립금 내역에도 그대로 보임).
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

// 원장 줄 → 사람 말. 지급은 구매 확정 적립과 같은 적립 건(earn)이라 admin_id로 나눈다
$kind = static fn (array $e): string => match ($e['type']) {
    'earn'    => $e['admin_id'] === null ? '구매 확정 적립' : '관리자 지급',
    'use'     => '주문에 사용',
    'restore' => '취소로 돌려받음',
    'expire'  => '기간 만료 소멸',
    'revoke'  => '관리자 회수',
    default   => $e['type'],
};
$plus    = static fn (array $e): bool => in_array($e['type'], ['earn', 'restore'], true);
$pageUrl = static fn (int $n): string => '/admin/members/' . (int) $member['id'] . ($n > 1 ? '?page=' . $n : '');

// 거부된 폼에만 입력값과 이유를 다시 보여 준다 (지급이 거부됐는데 회수 칸에 값이 차 있지 않게)
$field = static function (string $action, string $name) use ($form): array {
    $mine = $form['action'] === $action;

    return [
        'value' => $mine ? $form[$name] : '',
        'error' => $mine ? ($form['errors'][$name] ?? null) : null,
        'id'    => "{$action}-{$name}",
    ];
};
?>
<p class="admin-back"><a class="btn small ghost" href="/admin/members">회원 목록으로</a></p>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>

<div class="product-edit member-page">
    <div class="member-main">
        <section class="member-card">
            <h2><?= esc($member['name']) ?></h2>
            <dl>
                <dt>이메일</dt><dd><?= esc($member['email']) ?></dd>
                <dt>전화</dt><dd><?= $member['phone'] === null ? '<span class="muted">없음</span>' : esc($member['phone']) ?></dd>
                <dt>가입일</dt><dd><?= esc(substr($member['created_at'], 0, 10)) ?></dd>
                <dt>결제한 주문</dt><dd><?= number_format($summary['count']) ?>건, 합계 <?= number_format($summary['total']) ?>원</dd>
            </dl>
            <?php if ($recent !== []): ?>
                <ul class="member-orders">
                    <?php foreach ($recent as $order): ?>
                        <li>
                            <a href="/admin/orders/<?= esc($order['order_no'], 'url') ?>"><?= esc($order['order_no']) ?></a>
                            <span><?= esc(substr($order['created_at'], 0, 10)) ?></span>
                            <span class="num"><?= number_format((int) $order['paid_total']) ?>원</span>
                        </li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
        </section>

        <section>
            <h2 class="member-section-title">적립금 원장</h2>
            <?php if ($ledger === []): ?>
                <p class="admin-empty">아직 적립금 기록이 없습니다. 구매 확정하면 결제 금액의 1%가 쌓이고, 오른쪽에서 직접 지급할 수도 있습니다.</p>
            <?php else: ?>
                <table class="admin-table point-table">
                    <thead>
                        <tr><th>날짜</th><th>내용</th><th class="num">금액</th><th>누가</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ledger as $entry): ?>
                            <?php $expired = $entry['type'] === 'earn' && $entry['expires_at'] <= $now; ?>
                            <tr data-entry="<?= esc($entry['type'], 'attr') ?>">
                                <td class="nowrap muted"><?= esc(substr($entry['created_at'], 0, 16)) ?></td>
                                <td class="point-what">
                                    <strong><?= esc($kind($entry)) ?></strong>
                                    <?php if ($entry['reason'] !== null): ?>
                                        <span class="point-reason"><?= esc($entry['reason']) ?></span>
                                    <?php elseif ($entry['product_name'] !== null): ?>
                                        <span class="muted"><?= esc($entry['product_name']) ?> (<?= esc($entry['order_no']) ?>)</span>
                                    <?php elseif ($entry['order_no'] !== null): ?>
                                        <span class="muted">주문 <a href="/admin/orders/<?= esc($entry['order_no'], 'url') ?>"><?= esc($entry['order_no']) ?></a></span>
                                    <?php endif ?>
                                    <?php if ($entry['type'] === 'earn'): ?>
                                        <span class="muted"><?= $expired
                                            ? esc(substr($entry['expires_at'], 0, 10)) . ' 소멸함'
                                            : '남은 ' . number_format((int) $entry['remaining']) . '원, ' . esc(substr($entry['expires_at'], 0, 10)) . ' 소멸' ?></span>
                                    <?php endif ?>
                                </td>
                                <td class="num nowrap<?= $plus($entry) ? ' point-plus' : '' ?>"><?= $plus($entry) ? '+' : '−' ?><?= number_format((int) $entry['amount']) ?>원</td>
                                <td class="nowrap<?= $entry['admin_name'] === null ? ' muted' : '' ?>"><?= $entry['admin_name'] === null ? '자동' : esc($entry['admin_name']) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
                <?php if ($pages > 1): ?>
                    <nav class="pager" aria-label="적립금 원장 페이지">
                        <?php for ($i = 1; $i <= $pages; $i++): ?>
                            <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
                        <?php endfor ?>
                    </nav>
                <?php endif ?>
            <?php endif ?>
        </section>
    </div>

    <aside class="product-side member-side">
        <h2>적립금</h2>
        <p class="member-balance" data-balance="<?= (int) $balance ?>"><strong><?= number_format($balance) ?>원</strong> 지금 쓸 수 있음</p>

        <?php if ($canManage): ?>
            <?php foreach (['grant' => ['지급', '1 ~ 100,000원. 고객 적립금처럼 1년 동안 쓸 수 있습니다.', 'btn'],
                            'revoke' => ['회수', '쓸 수 있는 잔액까지. 소멸일이 가까운 것부터 뺍니다.', 'btn ghost danger']] as $action => [$label, $hint, $button]): ?>
                <?php $amount = $field($action, 'amount'); $reason = $field($action, 'reason'); ?>
                <form class="stock-form point-form" method="post" action="/admin/members/<?= (int) $member['id'] ?>/points/<?= $action ?>">
                    <?= csrf_field() ?>
                    <h3><?= $label ?></h3>
                    <label>금액
                        <span class="money"><input type="text" name="amount" inputmode="numeric" autocomplete="off" value="<?= esc($amount['value'], 'attr') ?>"
                            aria-describedby="<?= $amount['error'] === null ? $amount['id'] . '-hint' : 'err-' . $amount['id'] ?>"<?= $amount['error'] === null ? '' : ' aria-invalid="true"' ?>><span>원</span></span>
                        <span class="field-hint" id="<?= $amount['id'] ?>-hint"><?= $hint ?></span>
                        <?php if ($amount['error'] !== null): ?><span class="field-error" id="err-<?= $amount['id'] ?>"><?= esc($amount['error']) ?></span><?php endif ?>
                    </label>
                    <label>사유
                        <input type="text" name="reason" maxlength="200" autocomplete="off" value="<?= esc($reason['value'], 'attr') ?>"
                            <?= $reason['error'] === null ? '' : 'aria-invalid="true" aria-describedby="err-' . $reason['id'] . '"' ?>>
                        <?php if ($reason['error'] !== null): ?><span class="field-error" id="err-<?= $reason['id'] ?>"><?= esc($reason['error']) ?></span><?php endif ?>
                    </label>
                    <button class="<?= $button ?>" type="submit">적립금 <?= $label ?></button>
                </form>
            <?php endforeach ?>
            <p class="admin-note">사유는 고객의 적립금 내역에도 그대로 보입니다. 지급·회수는 작업 로그에 남습니다.</p>
        <?php else: ?>
            <p class="admin-note read-only-note">조회 전용 계정이라 적립금을 지급·회수할 수 없습니다.</p>
        <?php endif ?>
    </aside>
</div>
<?php $this->endSection() ?>
