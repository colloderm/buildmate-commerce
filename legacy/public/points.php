<?php
/**
 * 적립금 내역 (3단계 Task 7 추가, 2026-12-03 사용자 요청). 로그인 회원만. 마이페이지 영역이라 레거시 화면이다 (설계 6.1).
 *
 * 무엇을 보여 주나
 * - 요약: 쓸 수 있는 적립금, 30일 안에 소멸 예정인 금액과 가장 빠른 소멸일
 * - 내역(최근 순): 구매 확정 적립 / 주문에 사용 / 취소로 돌려받음 / 기간 만료 소멸 / 취소했지만 이미 소멸일이 지나 돌려받지 못함
 *   적립 줄에는 남은 금액 막대와 소멸일. 30일 안에 소멸하면 막대가 주황(재고 적음과 같은 색)
 * - 적립금 정책
 *
 * 계산은 CI4 PointLedger와 같은 규칙을 레거시에 한 번 더 쓴 것이다 (레거시는 CI4 클래스를 부르지 않는다).
 * 잔액이 CI4와 같은지는 scripts/check-checkout.sh가 확인한다. 원장(point_entries)은 쓰지 않고 읽기만 한다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$member = require_member('/points.php', '적립금 내역은 로그인한 뒤 볼 수 있습니다.');
$now    = date('Y-m-d H:i:s');
$soon   = date('Y-m-d H:i:s', strtotime('+30 days'));   // 소멸 예정 안내 메일과 같은 기준 (PointExpiryNotice::DAYS_BEFORE)

$stmt = db()->prepare("SELECT COALESCE(SUM(remaining), 0) FROM point_entries WHERE member_id = ? AND type = 'earn' AND expires_at > ?");
$stmt->execute([$member['id'], $now]);
$balance = (int) $stmt->fetchColumn();

$stmt = db()->prepare(
    "SELECT COALESCE(SUM(remaining), 0) AS amount, MIN(expires_at) AS first_at FROM point_entries
      WHERE member_id = ? AND type = 'earn' AND remaining > 0 AND expires_at > ? AND expires_at <= ?"
);
$stmt->execute([$member['id'], $now, $soon]);
$expiring = $stmt->fetch();

// 원장 줄 + 어느 주문·상품 때문인지 (적립 줄은 주문 상품, 사용·복구 줄은 주문, 소멸 줄은 원래 적립 건)
// 관리자 지급(적립 건에 admin_id)·회수(revoke) 줄은 사유를 그대로 보여 준다 (4단계 Task 9: 관리자 폼에 "고객에게 보입니다" 안내)
$stmt = db()->prepare(
    'SELECT e.type, e.amount, e.remaining, e.expires_at, e.created_at, e.admin_id, e.reason,
            oi.product_name AS earn_product, eo.order_no AS earn_order_no,
            o.order_no, src.created_at AS earned_at
       FROM point_entries e
       LEFT JOIN order_items oi ON oi.id = e.order_item_id
       LEFT JOIN orders eo ON eo.id = oi.order_id
       LEFT JOIN orders o ON o.id = e.order_id
       LEFT JOIN point_entries src ON src.id = e.earn_entry_id
      WHERE e.member_id = ?
      ORDER BY e.created_at DESC, e.id DESC
      LIMIT 100'
);
$stmt->execute([$member['id']]);
$rows = $stmt->fetchAll();

// 취소했는데 쓴 적립금이 이미 소멸일을 지나 돌려받지 못한 몫: 원장에는 줄이 없고 취소 기록(payment_cancels)에 있다
$stmt = db()->prepare(
    'SELECT c.points_forfeited AS amount, c.created_at, o.order_no, oi.product_name
       FROM payment_cancels c
       JOIN order_items oi ON oi.id = c.order_item_id
       JOIN orders o ON o.id = oi.order_id
      WHERE o.member_id = ? AND c.points_forfeited > 0'
);
$stmt->execute([$member['id']]);
foreach ($stmt->fetchAll() as $forfeit) {
    $rows[] = ['type' => 'forfeit'] + $forfeit;
}
// shortcut: 최근 100건만 보여 준다(쪽 나누기 없음). 내역이 많은 회원이 생기면 목록 화면처럼 page를 붙인다
usort($rows, static fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));
$rows = array_slice($rows, 0, 100);

$page_title = '적립금 내역';
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <p class="crumb"><a href="/mypage.php">마이페이지</a> / 적립금 내역</p>
    <div class="list-head">
        <h1>적립금 내역</h1>
    </div>

    <div class="mypage">
        <section class="panel">
            <h2>쓸 수 있는 적립금</h2>
            <p class="panel-figure"><strong><?= format_price($balance) ?></strong>원</p>
            <p>주문서에서 결제 금액까지 쓸 수 있습니다.</p>
        </section>
        <section class="panel">
            <h2>30일 안에 소멸 예정</h2>
            <?php if ((int) $expiring['amount'] > 0): ?>
                <p class="panel-figure is-expiring"><strong><?= format_price((int) $expiring['amount']) ?></strong>원</p>
                <p>가장 빠른 소멸일은 <?= e(date('Y.m.d', strtotime($expiring['first_at']))) ?>입니다. 소멸 30일 전에 가입한 이메일로 안내해 드립니다.</p>
            <?php else: ?>
                <p class="panel-figure"><strong>0</strong>원</p>
                <p>30일 안에 소멸하는 적립금이 없습니다.</p>
            <?php endif; ?>
        </section>
    </div>

    <?php if ($rows === []): ?>
        <section class="empty">
            <p>아직 적립금 내역이 없습니다. 주문한 상품을 구매 확정하면 결제 금액의 1%가 쌓입니다.</p>
            <a class="btn" href="/orders">주문 내역 보기</a>
        </section>
    <?php else: ?>
        <ul class="point-rows">
            <?php foreach ($rows as $row): ?>
                <?php $plus = in_array($row['type'], ['earn', 'restore'], true); ?>
                <li class="point-row">
                    <span class="point-date"><?= e(date('Y.m.d', strtotime($row['created_at']))) ?></span>
                    <div class="point-body">
                        <?php if ($row['type'] === 'earn'): ?>
                            <?php
                            $expired = $row['expires_at'] <= $now;
                            $left    = $expired ? 0 : (int) $row['remaining'];
                            $isSoon  = ! $expired && $left > 0 && $row['expires_at'] <= $soon;
                            $state   = $expired ? '기간 만료' : ($left === 0 ? '모두 사용' : ($isSoon ? '소멸 예정' : '사용 가능'));
                            ?>
                            <?php if ($row['admin_id'] !== null): ?>
                                <strong>관리자 지급</strong>
                                <span class="point-desc"><?= e($row['reason'] ?? '') ?></span>
                            <?php else: ?>
                                <strong>구매 확정 적립</strong>
                                <span class="point-desc"><?= $row['earn_product'] !== null ? e($row['earn_product']) . ' (' . e($row['earn_order_no']) . ')' : '적립금 지급' ?></span>
                            <?php endif; ?>
                            <div class="lot<?= $isSoon ? ' is-soon' : '' ?>">
                                <span class="lot-gauge" aria-hidden="true"><span style="width: <?= (int) round($left * 100 / max(1, (int) $row['amount'])) ?>%"></span></span>
                                <span class="lot-text"><?= e($state) ?>: 남은 <?= format_price($left) ?>원, <?= e(date('Y.m.d', strtotime($row['expires_at']))) ?> 소멸</span>
                            </div>
                        <?php elseif ($row['type'] === 'use'): ?>
                            <strong>주문에 사용</strong>
                            <span class="point-desc">주문 <?= e($row['order_no'] ?? '') ?></span>
                        <?php elseif ($row['type'] === 'restore'): ?>
                            <strong>취소로 돌려받음</strong>
                            <span class="point-desc">주문 <?= e($row['order_no'] ?? '') ?> 취소, 원래 소멸일 그대로</span>
                        <?php elseif ($row['type'] === 'revoke'): ?>
                            <strong>관리자 회수</strong>
                            <span class="point-desc"><?= e($row['reason'] ?? '') ?></span>
                        <?php elseif ($row['type'] === 'expire'): ?>
                            <strong>기간 만료 소멸</strong>
                            <span class="point-desc"><?= $row['earned_at'] !== null ? e(date('Y.m.d', strtotime($row['earned_at']))) . ' 적립분, ' : '' ?>받은 지 1년이 지났습니다</span>
                        <?php else: ?>
                            <strong>취소했지만 돌려받지 못함</strong>
                            <span class="point-desc">주문 <?= e($row['order_no']) ?>의 <?= e($row['product_name']) ?> 취소 때 이미 소멸일이 지난 적립금</span>
                        <?php endif; ?>
                    </div>
                    <span class="point-amount<?= $plus ? ' is-plus' : '' ?>"><?= $plus ? '+' : '-' ?><?= format_price((int) $row['amount']) ?>원</span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <section class="point-policy" aria-labelledby="policy-title">
        <h2 id="policy-title">적립금 정책</h2>
        <ul>
            <li>구매 확정한 상품의 실제 결제 금액(적립금으로 낸 부분 제외)의 1%를 적립합니다. 원 단위 아래는 버립니다.</li>
            <li>적립금은 계속 쌓이지만, 받은 날부터 1년 동안만 쓸 수 있습니다. 적립받은 건마다 소멸일이 따로 있습니다.</li>
            <li>쓸 때는 소멸일이 가까운 적립금부터 씁니다.</li>
            <li>소멸 30일 전에 가입한 이메일로 소멸 예정 안내를 한 번 보내 드립니다.</li>
            <li>주문을 취소하면 쓴 적립금을 원래 소멸일 그대로 돌려 드립니다. 취소할 때 이미 소멸일이 지난 몫은 돌려 드리지 못합니다.</li>
        </ul>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
