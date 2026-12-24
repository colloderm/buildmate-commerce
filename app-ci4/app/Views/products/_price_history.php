<?php
/**
 * 상품 상세 "가격 변동" 구역 (8단계 Task 2). products/show.php가 구매 상자 아래·스펙 위에 넣는다.
 *
 * 받는 값: $priceSeries = PriceHistory::series() 결과 (null이면 아무것도 그리지 않는다)
 * 그래프는 서버가 SVG로 그린다(라이브러리 없음, 관리자 대시보드와 같은 방식). 계단선 = 그때 실제 판매가.
 * 특가 기간은 금색 접점 띠(--gold-wash 바탕 + --gold 윗선): 슬롯·특가에만 쓰는 금색이라 "특가"로 읽힌다.
 * 색만으로 알리지 않게 같은 내용을 요약(dl)과 "날짜별 가격" 표로도 보여 준다. 마우스를 올리면 price-chart.js가 말풍선을 띄운다.
 *
 * @var \CodeIgniter\View\View $this
 */

if ($priceSeries === null) {
    return;
}

$segments = $priceSeries['segments'];
$low      = $priceSeries['low'];
$high     = $priceSeries['high'];
$won      = static fn (int $price): string => number_format($price) . '원';
$day      = static fn (string $at): string => date('Y.m.d', strtotime($at));

// 판 크기(viewBox 단위). 오른쪽 여백은 "지금 1,234,000원" 글자 자리, 아래는 월 눈금 자리
[$width, $height, $left, $right, $top, $bottom] = [960, 240, 8, 116, 20, 30];   // 가로 960: 넓은 카드에서 글자가 거의 제 크기
$t0   = strtotime($segments[0]['from']);
$span = max(1, strtotime($segments[array_key_last($segments)]['to']) - $t0);
// 위아래 여유: 값 범위의 15% (값이 하나뿐이면 가격의 2%) → 평평한 선도 판 가운데에 온다
$pad  = max(($high['price'] - $low['price']) * 0.15, $high['price'] * 0.02);
$yMin = $low['price'] - $pad;
$yMax = $high['price'] + $pad;
$x    = static fn (string $at): float => round($left + (strtotime($at) - $t0) / $span * ($width - $left - $right), 1);
$y    = static fn (int $price): float => round($top + ($yMax - $price) / ($yMax - $yMin) * ($height - $top - $bottom), 1);
$plotBottom = $height - $bottom;

// 계단선: 구간마다 수평으로 가다가 다음 구간 가격으로 수직 이동
$path = 'M' . $x($segments[0]['from']) . ' ' . $y($segments[0]['price']);
foreach ($segments as $i => $segment) {
    $path .= ($i > 0 ? ' V' . $y($segment['price']) : '') . ' H' . $x($segment['to']);
}

// 월 눈금: 기간 안 3개월마다 1일. 왼쪽 끝에 너무 붙은 눈금은 글자가 잘려 뺀다
$ticks = [];
for ($month = strtotime(date('Y-m-01', $t0) . ' +1 month'); $month < $t0 + $span; $month = strtotime('+3 months', $month)) {
    if ($x(date('Y-m-d H:i:s', $month)) >= $left + 70) {   // 70: 좁은 화면에서 키운 눈금 글자 반 폭
        $ticks[] = [$x(date('Y-m-d H:i:s', $month)), date('Y.m', $month)];
    }
}

// 말풍선용 구간 정보 (price-chart.js가 읽는다). x는 viewBox 단위
$tips = array_map(static fn (array $s): array => [
    'x1' => $x($s['from']), 'x2' => $x($s['to']), 'y' => $y($s['price']),
    'text' => $day($s['from']) . ' ~ ' . $day($s['to']) . '  ' . $won($s['price']) . ($s['deal'] ? ' (특가)' : ''),
], $segments);
$current = $priceSeries['current'];
$label   = "최근 1년 판매가: 최저 {$won($low['price'])}, 최고 {$won($high['price'])}, 지금 {$won($current)}";
?>
<section class="price-history" aria-labelledby="price-title">
    <h2 id="price-title">가격 변동</h2>
    <p class="price-lead">최근 1년 동안 실제로 팔린 가격입니다. 특가 기간은 금색 띠로 표시합니다.</p>

    <div class="price-body">
        <dl class="price-summary">
            <div><dt>지금</dt>
                <dd><?= esc($won($current)) ?></dd></div>
            <div><dt>최저</dt>
                <dd><?= esc($won($low['price'])) ?> <?= $low['deal'] ? '<span class="price-tag">특가</span> ' : '' ?><time datetime="<?= esc(substr($low['at'], 0, 10)) ?>"><?= esc($day($low['at'])) ?></time></dd></div>
            <div><dt>최고</dt>
                <dd><?= esc($won($high['price'])) ?> <?= $high['deal'] ? '<span class="price-tag">특가</span> ' : '' ?><time datetime="<?= esc(substr($high['at'], 0, 10)) ?>"><?= esc($day($high['at'])) ?></time></dd></div>
        </dl>
        <figure class="price-figure">
            <svg class="price-chart" viewBox="0 0 <?= $width ?> <?= $height ?>" role="img" aria-label="<?= esc($label) ?>"
                 data-tips="<?= esc(json_encode($tips, JSON_UNESCAPED_UNICODE)) ?>">
                <?php foreach ($segments as $segment): ?>
                    <?php if ($segment['deal']): ?>
                        <rect class="price-deal" x="<?= $x($segment['from']) ?>" y="<?= $top ?>" width="<?= max(2, $x($segment['to']) - $x($segment['from'])) ?>" height="<?= $plotBottom - $top ?>"/>
                        <rect class="price-deal-edge" x="<?= $x($segment['from']) ?>" y="<?= $top ?>" width="<?= max(2, $x($segment['to']) - $x($segment['from'])) ?>" height="2"/>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php foreach (array_unique([$high['price'], $low['price']]) as $mark): ?>
                    <line class="price-grid" x1="<?= $left ?>" x2="<?= $width - $right ?>" y1="<?= $y($mark) ?>" y2="<?= $y($mark) ?>"/>
                    <text class="price-axis" x="<?= $left ?>" y="<?= $y($mark) - 6 ?>"><?= esc(number_format($mark)) ?></text>
                <?php endforeach; ?>
                <line class="price-base" x1="<?= $left ?>" x2="<?= $width - $right ?>" y1="<?= $plotBottom ?>" y2="<?= $plotBottom ?>"/>
                <?php foreach ($ticks as [$tickX, $tickText]): ?>
                    <text class="price-axis" x="<?= $tickX ?>" y="<?= $height - 10 ?>" text-anchor="middle"><?= esc($tickText) ?></text>
                <?php endforeach; ?>
                <path class="price-line" d="<?= esc($path) ?>"/>
                <?php if ($low['price'] !== $high['price']): ?>
                    <circle class="price-dot" cx="<?= $x($low['at']) ?>" cy="<?= $y($low['price']) ?>" r="4"/>
                <?php endif; ?>
                <circle class="price-dot" cx="<?= $width - $right ?>" cy="<?= $y($current) ?>" r="4"/>
                <text class="price-now" x="<?= $width - $right + 10 ?>" y="<?= $y($current) + 4 ?>">지금 <?= esc($won($current)) ?></text>
                <line class="price-cross" x1="0" x2="0" y1="<?= $top ?>" y2="<?= $plotBottom ?>" visibility="hidden"/>
            </svg>
            <div class="price-tip" hidden></div>
        </figure>

    </div>

    <details class="price-dates">
        <summary>날짜별 가격 (<?= count($segments) ?>구간)</summary>
        <table class="price-table">
            <thead><tr><th scope="col">바뀐 날</th><th scope="col">가격</th><th scope="col">구분</th></tr></thead>
            <tbody>
                <?php foreach (array_reverse($segments) as $segment): ?>
                <tr><td><time datetime="<?= esc(substr($segment['from'], 0, 10)) ?>"><?= esc($day($segment['from'])) ?></time></td><td><?= esc($won($segment['price'])) ?></td><td><?= $segment['deal'] ? '특가' : '정가' ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </details>
    <p class="price-note">가격 이력은 시뮬레이션 값입니다.</p>
</section>
<script src="/assets/js/price-chart.js?v=<?= esc((string) filemtime(ROOTPATH . '../legacy/public/assets/js/price-chart.js'), 'attr') ?>" defer></script>
