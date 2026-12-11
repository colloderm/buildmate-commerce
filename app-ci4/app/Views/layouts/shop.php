<?php
/**
 * CI4 쇼핑몰 공통 레이아웃 (3단계 Task 4). CI4 화면도 레거시와 같은 쇼핑몰로 보이게 한다.
 *
 * 레거시 inc/layout_header.php·layout_footer.php와 같은 HTML 구조·클래스를 쓰고, CSS도 같은 파일
 * (/assets/css/shop.css, 레거시 웹 루트에 있고 nginx가 그대로 내준다)을 쓴다. 디자인을 고치면 두 쪽이 함께 바뀐다.
 * 아이콘 묶음도 레거시 파일 하나(legacy/inc/icons.php)를 그대로 불러온다: 복사본을 두면 언젠가 어긋난다.
 *
 * 레거시 머리글과 다른 점: 로그아웃 버튼이 없다. 레거시 로그아웃은 레거시 세션의 CSRF 토큰(_csrf)이 있어야 하는데
 * CI4는 그 토큰을 만들 수 없다(ADR 002: 상태를 바꾸는 POST는 그 화면을 만든 쪽이 검증).
 *
 * 받는 값 (BaseController::shopLayoutData + 화면별):
 *   $pageTitle, $member ['id','name'] 또는 null(비로그인), $cartCount, $categories [['id','slug','name'], ...], $loginUrl
 *   선택 (5단계 Task 4, 상품 목록 이관): $currentCategory 강조할 카테고리 slug, $searchQuery 검색 칸에 다시 채울 검색어,
 *   $shopNotice ['type' => success|error|info, 'message', 'link', 'linkText'] 결과 안내 한 줄 (레거시 flash와 같은 모양)
 * 화면은 $this->extend('layouts/shop') 후 'content' 구역을 채운다.
 *
 * @var \CodeIgniter\View\View $this
 */
$legacyRoot = ROOTPATH . '../legacy';
// CSS를 고치면 주소가 바뀌어 브라우저가 예전 CSS를 캐시에서 쓰지 않는다 (레거시 머리글과 같은 방식)
$cssVersion = (string) filemtime($legacyRoot . '/public/assets/css/shop.css');
$jsVersion  = (string) filemtime($legacyRoot . '/public/assets/js/deal-countdown.js');   // 같은 이유 (특가 남은 시간)
$currentCategory ??= null;
$searchQuery     ??= '';
$shopNotice      ??= null;   // shop 접두사: 화면 변수와 이름이 겹치지 않게 (주문 상세가 $notice를 따로 쓴다)
// 따옴표 안의 값은 esc() 기본(html) 문맥으로 쓴다: 레거시 e()와 같은 결과라 이관 전후 HTML이 같다 ('attr'은 공백까지 &#x20;로 바꿈)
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
    <!-- 특가 남은 시간 카운트다운 (레거시 머리글과 같은 파일). defer: 화면을 다 그린 뒤 실행 -->
    <script src="/assets/js/deal-countdown.js?v=<?= esc($jsVersion, 'attr') ?>" defer></script>
</head>
<body>
<?php include $legacyRoot . '/inc/icons.php'; ?>

<header class="site-head">
    <div class="wrap">
        <a class="logo" href="/"><svg aria-hidden="true"><use href="#i-logo"/></svg>BuildMate</a>

        <form class="search" role="search" method="get" action="/products">
            <input type="search" name="q" value="<?= esc($searchQuery) ?>" maxlength="50"
                   placeholder="찾는 부품 이름을 입력하세요" aria-label="상품 검색">
            <button type="submit">검색</button>
        </form>

        <nav class="head-links" aria-label="회원 메뉴">
            <?php if ($member !== null): ?>
                <span><?= esc($member['name']) ?>님</span>
                <a href="/mypage.php">마이페이지</a>
                <a href="/cart.php">장바구니<?php if ($cartCount > 0): ?><span class="cart-count"><?= (int) $cartCount ?></span><?php endif; ?></a>
            <?php else: ?>
                <!-- 비로그인 (상품 목록처럼 누구나 보는 화면): 로그인하면 지금 보던 주소로 돌아온다. 레거시 머리글과 같은 주소 -->
                <a href="<?= esc($loginUrl) ?>">로그인</a>
                <a href="/register.php">회원가입</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<nav class="cat-strip" aria-label="카테고리">
    <div class="wrap">
        <?php foreach ($categories as $category): ?>
            <a href="/products?category=<?= esc($category['slug'], 'url') ?>"<?= $category['slug'] === $currentCategory ? ' aria-current="page"' : '' ?>><?= esc($category['name']) ?></a>
        <?php endforeach; ?>
        <!-- PC 견적 (5단계 Task 9): 레거시 머리글과 같은 마크업. 견적 화면에서는 지금 화면으로 표시 -->
        <a class="cat-builder" href="/builder"<?= $currentCategory === 'builder' ? ' aria-current="page"' : '' ?>>PC 견적</a>
    </div>
</nav>

<?php if ($shopNotice !== null): ?>
    <!-- 결과 안내 (레거시 일회성 안내와 같은 모양). 오류는 화면 낭독기가 바로 읽도록 role="alert" -->
    <div class="wrap">
        <p class="flash flash-<?= esc($shopNotice['type']) ?>" role="<?= $shopNotice['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= esc($shopNotice['message']) ?>
            <?php if (($shopNotice['link'] ?? null) !== null): ?>
                <a href="<?= esc($shopNotice['link']) ?>"><?= esc($shopNotice['linkText']) ?></a>
            <?php endif; ?>
        </p>
    </div>
<?php endif; ?>

<?= $this->renderSection('content') ?>

<!-- 바닥글: 레거시 inc/layout_footer.php와 같은 HTML (저작권 줄 포함, 2026-12-11 사용자 요청) -->
<footer class="site-foot">
    <div class="wrap">
        <strong>BuildMate</strong>는 포트폴리오용 가상 쇼핑몰입니다. 상품과 가격은 샘플 데이터이며 실제로 판매하지 않습니다.
        <p class="copyright">© 2026 BuildMate. All Rights Reserved.</p>
    </div>
</footer>
</body>
</html>
