<?php
/**
 * 레거시 공통 머리글 (2단계 Task 2). 모든 쇼핑몰 화면이 본문 앞에서 include 한다.
 *
 * 페이지에서 미리 정해 두는 변수 (레거시다운 전역 변수 방식):
 *   $page_title       문서 제목 앞부분 (없으면 "BuildMate"만)
 *   $current_category 카테고리 줄에서 강조할 slug (상품 목록에서 사용, Task 3)
 *   $search_query     검색창에 다시 채울 검색어 (Task 3)
 *
 * 메뉴는 기능이 생길 때 추가한다 (없는 페이지로 가는 메뉴를 미리 만들지 않음):
 *   회원가입 → Task 5 (추가됨), 장바구니 → Task 6, 마이페이지 → Task 7
 */
$page_title       = $page_title ?? null;
$current_category = $current_category ?? null;
$search_query     = $search_query ?? '';
$member           = current_member();

// CSS를 고치면 파일 수정 시각이 바뀌어 주소가 달라진다 → 브라우저가 예전 CSS를 캐시에서 쓰지 않는다
$css_version = (string) filemtime(__DIR__ . '/../public/assets/css/shop.css');
$js_version  = (string) filemtime(__DIR__ . '/../public/assets/js/deal-countdown.js');   // 같은 이유 (3단계 Task 6)
?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $page_title !== null ? e($page_title) . ' - BuildMate' : 'BuildMate' ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+KR:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/shop.css?v=<?= e($css_version) ?>">
    <!-- 특가 남은 시간 카운트다운. defer: 화면을 다 그린 뒤 실행 -->
    <script src="/assets/js/deal-countdown.js?v=<?= e($js_version) ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/icons.php'; ?>

<header class="site-head">
    <div class="wrap">
        <a class="logo" href="/"><svg aria-hidden="true"><use href="#i-logo"/></svg>BuildMate</a>

        <!-- 검색은 상품 목록(/products)으로 보낸다. GET이라 검색 결과 주소를 공유할 수 있다 -->
        <form class="search" role="search" method="get" action="/products">
            <input type="search" name="q" value="<?= e($search_query) ?>" maxlength="50"
                   placeholder="찾는 부품 이름을 입력하세요" aria-label="상품 검색">
            <button type="submit">검색</button>
        </form>

        <nav class="head-links" aria-label="회원 메뉴">
            <?php if ($member !== null): ?>
                <span><?= e($member['name']) ?>님</span>
                <a href="/mypage.php">마이페이지</a>
                <?php $_nav_cart = cart_count($member['id']); /* 담긴 상품 종류 수 (2단계 Task 6) */ ?>
                <a href="/cart.php">장바구니<?php if ($_nav_cart > 0): ?><span class="cart-count"><?= $_nav_cart ?></span><?php endif; ?></a>
                <!-- 로그아웃은 상태를 바꾸므로 링크(GET)가 아니라 POST 폼 + CSRF 토큰 -->
                <form method="post" action="/logout.php">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <button type="submit">로그아웃</button>
                </form>
            <?php else: ?>
                <?php
                // 로그인 링크에 지금 보는 주소를 담아, 로그인하면 이 페이지로 돌아오게 한다 (2단계 Task 5).
                // 메인·로그인·회원가입 화면에서는 돌아올 필요가 없으므로 담지 않는다. 받는 쪽은 safe_return_path()로 검사한다.
                $_nav_here  = $_SERVER['REQUEST_URI'] ?? '/';
                $_nav_login = ($_nav_here === '/' || str_starts_with($_nav_here, '/login.php') || str_starts_with($_nav_here, '/register.php'))
                    ? '/login.php'
                    : '/login.php?return=' . rawurlencode($_nav_here);
                ?>
                <a href="<?= e($_nav_login) ?>">로그인</a>
                <a href="/register.php">회원가입</a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<nav class="cat-strip" aria-label="카테고리">
    <div class="wrap">
        <?php
        // 주의: include된 파일은 페이지와 변수를 함께 쓴다(레거시 include 방식의 함정).
        // 반복 변수를 $category처럼 흔한 이름으로 쓰면 페이지의 같은 이름 변수(선택한 카테고리)를 덮어쓴다.
        // 그래서 머리글 전용 이름(_nav_ 접두사)을 쓴다.
        foreach (categories() as $_nav_category): ?>
            <a href="/products?category=<?= e($_nav_category['slug']) ?>"<?= $_nav_category['slug'] === $current_category ? ' aria-current="page"' : '' ?>><?= e($_nav_category['name']) ?></a>
        <?php endforeach; ?>
        <!-- PC 견적 (5단계 Task 9, CI4 /builder): 카테고리가 아니라 오른쪽 끝에 따로 둔다. CI4 레이아웃과 같은 마크업 -->
        <a class="cat-builder" href="/builder">PC 견적</a>
    </div>
</nav>

<?php
// 일회성 안내 (2단계 Task 6): 담기·변경·삭제 같은 POST 처리 결과를 이동한 화면에서 한 번 보여 준다.
// 오류는 화면 낭독기가 바로 읽도록 role="alert", 그 밖에는 role="status"
$_nav_flash = flash_take();
if ($_nav_flash !== null): ?>
    <div class="wrap">
        <p class="flash flash-<?= e($_nav_flash['type']) ?>" role="<?= $_nav_flash['type'] === 'error' ? 'alert' : 'status' ?>">
            <?= e($_nav_flash['message']) ?>
            <?php if ($_nav_flash['link'] !== null): ?>
                <a href="<?= e($_nav_flash['link']) ?>"><?= e($_nav_flash['link_text']) ?></a>
            <?php endif; ?>
        </p>
    </div>
<?php endif; ?>
