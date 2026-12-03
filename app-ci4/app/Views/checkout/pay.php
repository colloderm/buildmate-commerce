<?php
/**
 * 모의 결제창 (3단계 Task 5). 컨트롤러: App\Controllers\MockPg::show
 *
 * 실제 PG 결제창은 쇼핑몰이 아닌 결제 회사의 화면이다. 그래서 쇼핑몰 머리글·카테고리 없이 따로 떠 있는 좁은 창으로 만들었다
 * (이 화면만 공통 레이아웃을 쓰지 않는다). CSS와 색은 같은 shop.css를 쓴다.
 * 강조는 한 곳: 결제 금액과 그 아래 금색 접점 띠(쇼핑몰의 슬롯 무늬)뿐이다.
 *
 * 실제 카드·돈은 다루지 않는다는 것을 창 머리와 버튼 아래 두 곳에 적는다 (설계 2.3: 시뮬레이션 표기).
 *
 * @var array<string, mixed> $order Checkout::order() 결과 (items, payment 포함)
 */
$cssVersion = (string) filemtime(ROOTPATH . '../legacy/public/assets/css/shop.css');
$items      = $order['items'];
$summary    = count($items) > 1 ? $items[0]['product_name'] . ' 외 ' . (count($items) - 1) . '건' : $items[0]['product_name'];
$amount     = number_format((int) $order['payment']['amount']);
?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($pageTitle) ?> - BuildMate</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+KR:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/shop.css?v=<?= esc($cssVersion, 'attr') ?>">
</head>
<body class="pg">
<header class="pg-bar">
    <span class="pg-name">BuildMate 모의 결제</span>
    <span class="pg-sim">시뮬레이션</span>
</header>

<main class="pg-window" aria-labelledby="pg-title">
    <h1 id="pg-title" class="sr-only">모의 결제</h1>
    <dl class="pg-order">
        <dt>주문 번호</dt><dd><?= esc($order['order_no']) ?></dd>
        <dt>상품</dt><dd><?= esc($summary) ?></dd>
        <?php if ((int) $order['points_used'] > 0): ?>
            <dt>적립금 사용</dt><dd><?= number_format((int) $order['points_used']) ?>원</dd>
        <?php endif; ?>
    </dl>

    <p class="pg-amount">결제 금액 <strong><?= $amount ?><small>원</small></strong></p>

    <!-- 두 버튼 모두 POST + CSRF. 처리 뒤 결과 화면으로 이동한다 (새로고침해도 다시 결제되지 않음) -->
    <form method="post" action="/checkout/pay/<?= esc($order['order_no'], 'url') ?>">
        <?= csrf_field() ?>
        <button class="btn pay" type="submit" name="outcome" value="approve"><?= $amount ?>원 결제하기</button>
        <button class="btn ghost pg-fail" type="submit" name="outcome" value="fail">결제 실패 흉내 (잔액 부족)</button>
    </form>
    <p class="pg-note">연습용 결제창입니다. 카드 정보를 받지 않고 실제 돈도 나가지 않습니다.</p>
</main>
</body>
</html>
