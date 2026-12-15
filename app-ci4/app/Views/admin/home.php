<?php
/**
 * 관리자 첫 화면 = 운영 대시보드 (4단계 Task 1 "오늘 할 일" + 6단계 Task 4).
 * 받는 값은 Controllers\Admin\Home::index, 숫자의 모양·정의는 Services\Stats.
 *
 * 위: 지금 할 일과 오늘 숫자(기간과 상관없음) → 기간 고르기 → 그 기간의 매출·퍼널·주문 상태·견적·특가.
 * 모든 숫자는 여기서 표로 그린다. admin-charts.js가 있으면 매출·퍼널 차트를 더하고 긴 매출 표를 접는다(없으면 표가 펼쳐진 채).
 * data-count(오늘 할 일)·data-stat(나머지)은 테스트가 숫자를 찾는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\OrderStatus;
use App\Services\Stats;

/** @var array{from: string, to: string, unit: value-of<Stats::UNITS>} $period */
$this->extend('admin/layout');
$this->section('content');

// 네 번째 값: 숫자를 누르면 갈 목록 (Task 3 주문 목록). 주문 목록은 기간이 최대 1년이라 1년 전부터 본다.
// 숫자는 "주문 상품" 줄 수, 목록은 그 상품이 든 "주문" 수라 둘이 다를 수 있다 (한 주문에 상품 여러 개)
$work = [
    ['awaiting-shipment', '배송을 시작할 주문 상품', '결제완료·상품준비중인 줄', $awaitingShipment,
        '/admin/orders?status=awaiting&from=' . date('Y-m-d', strtotime('-1 year'))],
    ['low-stock', "재고 {$lowStockLimit}개 이하 상품", '판매 중인 상품만', $lowStock, '/admin/products?stock=low'],   // 상품 목록 (Task 5)
    ['unanswered-reviews', '답변 없는 리뷰', '쇼핑몰에 보이는 리뷰만', $unansweredReviews, '/admin/reviews?state=shown&reply=none'],   // 리뷰 목록 (Task 10)
    // 숫자는 기간 없이 전부라 목록도 기간 "전체"(days=0)로 연다 (8단계 Task 3)
    ['waiting-questions', '답변 대기 Q&A', '공개·비공개 모두', $waitingQuestions, '/admin/questions?days=0'],
];

$won     = static fn (int $amount): string => number_format($amount) . '원';
$percent = static fn (?float $rate): string => $rate === null ? '—' : round($rate * 100, 1) . '%';
// 어제 대비: 어제가 0이면 나눌 수 없으므로 "—"
$change  = static fn (int $now, int $before): string => $before === 0 ? '—' : sprintf('%+d%%', (int) round(($now - $before) / $before * 100));
$minutes = static fn (int $m): string => trim(($m >= 60 ? number_format(intdiv($m, 60)) . '시간 ' : '') . ($m % 60 > 0 || $m < 60 ? ($m % 60) . '분' : ''));

$unitNames = ['day' => '일', 'week' => '주', 'month' => '월'];
$dateLabel = static fn (string $date): string => match ($period['unit']) {
    'day'   => $date,
    'week'  => $date . ' 시작 주',
    'month' => min(date('Y-m-t', strtotime($date)), $period['to']),   // 그 달의 말일. 덜 끝난 마지막 달은 기간의 끝 날짜
};
// 월별 표의 날짜 → 그 달을 하루씩 보는 주소 (차트 막대를 눌러도 같은 곳: admin-charts.js). 잘린 첫 달은 기간의 시작일부터
$monthUrl    = static fn (string $date): string => '/admin?' . http_build_query(['from' => max($date, $period['from']), 'to' => $dateLabel($date), 'unit' => 'day']);
$stepNames   = ['product_view' => '상품 조회', 'cart_add' => '장바구니 담기', 'checkout_enter' => '주문서 열기', 'payment_approved' => '결제 완료'];
$statuses    = [...Stats::WORK_STATUSES, OrderStatus::CONFIRMED, OrderStatus::CANCELLED, OrderStatus::REFUNDED];
$periodItems = array_sum($orders['period']);
$dealLimit   = 10;
$jsVersion   = (string) filemtime(ROOTPATH . '../legacy/public/assets/js/admin-charts.js');
?>
<div class="dash-pair">
    <section aria-labelledby="dash-work">
        <h2 class="dash-h2" id="dash-work">오늘 할 일</h2>
        <ul class="worklist">
            <?php foreach ($work as [$key, $what, $rule, $count, $href]): ?>
                <li>
                    <div class="what"><strong><?= esc($what) ?></strong><span><?= esc($rule) ?></span></div>
                    <a class="count-link" href="<?= esc($href) ?>"><span class="count<?= $count === 0 ? ' is-zero' : '' ?>" data-count="<?= esc($key, 'attr') ?>"><?= number_format($count) ?></span></a>
                    <span class="unit">건</span>
                </li>
            <?php endforeach ?>
        </ul>
    </section>
    <section aria-labelledby="dash-today">
        <h2 class="dash-h2" id="dash-today">오늘 지금까지</h2>
        <ul class="worklist">
            <li>
                <div class="what"><strong>매출</strong><span>어제 하루 <?= $won($todaySales['yesterday']['revenue']) ?> 대비 <b data-stat="today-revenue-change"><?= $change($todaySales['today']['revenue'], $todaySales['yesterday']['revenue']) ?></b></span></div>
                <span class="count" data-stat="today-revenue"><?= number_format($todaySales['today']['revenue']) ?><small>원</small></span>
            </li>
            <li>
                <div class="what"><strong>주문</strong><span>어제 하루 <?= number_format($todaySales['yesterday']['orders']) ?>건 대비 <b data-stat="today-orders-change"><?= $change($todaySales['today']['orders'], $todaySales['yesterday']['orders']) ?></b></span></div>
                <span class="count" data-stat="today-orders"><?= number_format($todaySales['today']['orders']) ?><small>건</small></span>
            </li>
            <li>
                <div class="what"><strong>고객이 아직 안 쓴 적립금</strong><span>30일 안에 소멸 <?= $won($points['expiring_30d']) ?>, 10분마다 다시 계산</span></div>
                <span class="count" data-stat="points-unused"><?= number_format($points['unused']) ?><small>원</small></span>
            </li>
        </ul>
    </section>
</div>

<?php if ($periodError !== null): ?>
    <p class="admin-error dash-error" role="alert"><?= esc($periodError) ?></p>
<?php endif ?>
<form class="filter-bar dash-period" method="get" action="/admin">
    <nav class="period-links" aria-label="기간 바로 가기">
        <?php foreach ($presets as $preset): ?>
            <a href="<?= esc($preset['href']) ?>"<?= $preset['current'] ? ' aria-current="true"' : '' ?>><?= esc($preset['label']) ?></a>
        <?php endforeach ?>
    </nav>
    <label>시작일 <input type="date" name="from" value="<?= esc($period['from'], 'attr') ?>"></label>
    <label>끝일 <input type="date" name="to" value="<?= esc($period['to'], 'attr') ?>"></label>
    <label>묶음
        <select name="unit">
            <?php foreach ($unitNames as $key => $name): ?>
                <option value="<?= $key ?>"<?= $period['unit'] === $key ? ' selected' : '' ?>><?= $name ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <button class="btn small" type="submit">보기</button>
</form>
<p class="dash-note">
    <strong>시뮬레이션 데이터</strong>
    실제 고객의 주문과 방문이 아니라 시험용으로 만든 기록입니다.
    <?= $rolledAt === null
        ? '모든 숫자는 지금 계산한 값입니다.'
        : '지난 날은 ' . esc(date('n월 j일 H:i', strtotime($rolledAt))) . '에 집계한 값이고, 오늘과 아직 집계하지 않은 날은 지금 계산한 값입니다.' ?>
</p>

<section class="dash-panel" aria-labelledby="dash-sales">
    <div class="panel-head">
        <h2 id="dash-sales">기간 매출</h2>
        <p><strong data-stat="period-revenue"><?= $won($sales['total']['revenue']) ?></strong> <span data-stat="period-orders"><?= number_format($sales['total']['orders']) ?>건</span></p>
    </div>
    <div class="chart sales-chart" data-chart="sales" data-today="<?= esc($today, 'attr') ?>" data-query="<?= esc(http_build_query($period)) ?>" hidden></div>
    <details class="chart-table" open>
        <summary>표로 보기</summary>
        <div class="table-scroll">
            <table class="admin-table">
                <thead><tr><th><?= $unitNames[$period['unit']] ?></th><th class="num">매출</th><th class="num">주문</th></tr></thead>
                <tbody>
                    <?php foreach ($sales['series'] as $row): ?>
                        <tr><td><?php if ($period['unit'] === 'month'): ?><a href="<?= esc($monthUrl($row['date'])) ?>"><?= $dateLabel($row['date']) ?></a><?php else: ?><?= $dateLabel($row['date']) ?><?php endif ?></td><td class="num" data-stat="sales-<?= $row['date'] ?>"><?= $won($row['revenue']) ?></td><td class="num"><?= number_format($row['orders']) ?>건</td></tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </details>
    <p class="panel-note">매출은 결제가 승인된 상품 금액에서 취소·환불한 상품을 뺀 값입니다.<?= $period['unit'] === 'month' ? ' 월별은 말일까지 합친 값이고, 날짜는 그 달의 말일입니다.' : '' ?></p>
</section>

<div class="dash-pair">
    <section class="dash-panel" aria-labelledby="dash-funnel">
        <div class="panel-head"><h2 id="dash-funnel">구매까지 온 방문자</h2></div>
        <div class="chart funnel-chart" data-chart="funnel" data-query="<?= esc(http_build_query($period)) ?>" hidden></div>
        <table class="admin-table">
            <thead><tr><th>단계</th><th class="num">방문자</th><th class="num">앞 단계에서 옴</th><th class="num">이탈</th></tr></thead>
            <tbody>
                <?php foreach ($funnel as $step): ?>
                    <?php $_key = 'funnel-' . $step['type'] ?>
                    <tr>
                        <td><?= $stepNames[$step['type']] ?></td>
                        <td class="num" data-stat="<?= $_key ?>"><?= number_format($step['visitors']) ?>명</td>
                        <td class="num" data-stat="<?= $_key ?>-rate"><?= $percent($step['rate']) ?></td>
                        <?php // 단계를 건너뛴 방문자 때문에 앞 단계보다 많으면 이탈을 말할 수 없다 ?>
                        <td class="num" data-stat="<?= $_key ?>-drop"><?= $percent($step['rate'] === null || $step['rate'] > 1 ? null : 1 - $step['rate']) ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
        <p class="panel-note">날마다 센 방문자 수의 합입니다. 같은 사람이 이틀 오면 2명으로 셉니다.</p>
    </section>

    <section class="dash-panel" aria-labelledby="dash-status">
        <div class="panel-head"><h2 id="dash-status">주문 상품 상태</h2></div>
        <table class="admin-table status-table">
            <thead><tr><th>상태</th><th class="num">지금 전체</th><th class="num">기간에 결제</th><th>기간 비율</th></tr></thead>
            <tbody>
                <?php foreach ($statuses as $status): ?>
                    <?php $_items = $orders['period'][$status] ?? 0; $_share = $periodItems === 0 ? null : $_items / $periodItems ?>
                    <tr>
                        <td class="nowrap"><?= esc(OrderStatus::label($status)) ?></td>
                        <td class="num" data-stat="now-<?= $status ?>"><?= isset($orders['current'][$status]) ? number_format($orders['current'][$status]) : '' ?></td>
                        <td class="num" data-stat="period-<?= $status ?>"><?= number_format($_items) ?></td>
                        <td class="share"><span class="share-track"><span style="width:<?= round(($_share ?? 0) * 100, 2) ?>%"></span></span><?= $percent($_share) ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
        <p class="panel-note">"지금 전체"는 기간과 상관없이 아직 처리가 남은 상태만 셉니다.</p>
    </section>
</div>

<div class="dash-pair">
    <section class="dash-panel" aria-labelledby="dash-builds">
        <div class="panel-head">
            <h2 id="dash-builds">PC 견적에서 주문으로</h2>
            <p><strong data-stat="build-rate"><?= $percent($conversion['rate']) ?></strong></p>
        </div>
        <p class="panel-lead">견적을 저장한 <?= number_format($conversion['saved']) ?>명 중 <?= number_format($conversion['converted']) ?>명이 <?= (int) $conversion['window_days'] ?>일 안에 그 부품을 주문했습니다.</p>
        <h3>서로 맞지 않아 자주 걸린 조합</h3>
        <?php if ($problems === []): ?>
            <p class="admin-empty">이 기간에는 맞지 않는 조합을 고른 견적이 없습니다.</p>
        <?php else: ?>
            <ol class="combo-list">
                <?php foreach ($problems as $combo): ?>
                    <li>
                        <div>
                            <?php foreach ($combo['products'] as [$id, $name]): ?>
                                <a href="/admin/products/<?= $id ?>"><?= esc($name ?? "지운 상품 #{$id}") ?></a>
                            <?php endforeach ?>
                            <span><?= esc($combo['message'] ?? "지운 규칙 #{$combo['rule_id']}") ?></span>
                        </div>
                        <strong><?= number_format($combo['count']) ?>회</strong>
                    </li>
                <?php endforeach ?>
            </ol>
        <?php endif ?>
    </section>

    <section class="dash-panel" aria-labelledby="dash-deals">
        <div class="panel-head"><h2 id="dash-deals">특가</h2></div>
        <?php if ($deals === []): ?>
            <p class="admin-empty">이 기간에 열린 특가가 없습니다.</p>
        <?php else: ?>
            <table class="admin-table">
                <thead><tr><th>상품</th><th class="num">팔린 수</th><th>다 팔리기까지</th></tr></thead>
                <tbody>
                    <?php foreach (array_slice($deals, 0, $dealLimit) as $deal): ?>
                        <tr>
                            <td><a href="/admin/deals/<?= (int) $deal['deal_id'] ?>"><?= esc($deal['product']) ?></a>
                                <span class="deal-when"><?= esc(substr($deal['starts_at'], 0, 16)) ?> ~ <?= esc(substr($deal['ends_at'], 0, 16)) ?></span></td>
                            <td class="num" data-stat="deal-sold"><?= number_format($deal['sold']) ?>개</td>
                            <td class="nowrap"><?= $deal['sold_out'] ? $minutes($deal['sellout_minutes']) : '재고 남음' ?></td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
            <?php if (count($deals) > $dealLimit): ?>
                <p class="panel-note">최근 <?= $dealLimit ?>개만 보입니다. <a href="/admin/deals">특가 목록에서 모두 보기</a></p>
            <?php endif ?>
        <?php endif ?>
    </section>
</div>
<script src="/assets/js/admin-charts.js?v=<?= esc($jsVersion, 'attr') ?>"></script>
<?php $this->endSection() ?>
