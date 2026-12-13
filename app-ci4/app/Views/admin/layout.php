<?php
/**
 * 관리자 공통 레이아웃 (4단계 Task 1): 왼쪽 메뉴 + 윗줄(화면 이름, 관리자 이름·역할, 로그아웃) + 본문.
 *
 * CSS는 쇼핑몰 shop.css(색·글꼴·버튼 토큰) 다음에 admin.css(관리자 전용)를 읽는다. 둘 다 레거시 웹 루트에 있다.
 * 메뉴는 아래 $menu 한 곳에 적고, 그 역할이 권한을 가진 항목만 보인다. 숨기는 것은 보기 편하라는 것뿐이고
 * 진짜 검사는 경로 필터(AdminFilter)가 한다. 새 관리자 화면을 만들면 경로와 함께 여기에 한 줄 더한다.
 *
 * 받는 값: $pageTitle, $admin ['id','email','name','role'] (AdminAuth::current)
 * 화면은 $this->extend('admin/layout') 후 'content' 구역을 채운다.
 *
 * @var \CodeIgniter\View\View $this
 */

use Config\AdminPermissions;

$legacyRoot = ROOTPATH . '../legacy';
$version    = static fn (string $file): string => (string) filemtime($legacyRoot . '/public/assets/css/' . $file);

/** [주소, 메뉴 이름, 필요한 권한] */
$menu = [
    ['/admin', '대시보드', 'dashboard.view'],
    ['/admin/orders', '주문', 'orders.view'],
    ['/admin/products', '상품', 'products.view'],   // Task 5
    ['/admin/deals', '특가', 'products.view'],      // Task 8
    ['/admin/members', '회원', 'members.view'],     // Task 9
    ['/admin/reviews', '리뷰', 'reviews.view'],     // Task 10
    ['/admin/questions', 'Q&A', 'questions.view'],  // 8단계 Task 3 상품 Q&A
    ['/admin/rules', '호환성 규칙', 'rules.view'],  // 5단계 Task 8
    ['/admin/admins', '관리자 계정', 'admins.manage'],
    ['/admin/logs', '작업 로그', 'logs.view'],
    ['/admin/password', '내 비밀번호', 'dashboard.view'],
];
$here = '/' . trim(service('request')->getPath(), '/');
?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= esc($pageTitle) ?> - BuildMate 관리자</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+KR:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/css/shop.css?v=<?= esc($version('shop.css'), 'attr') ?>">
    <link rel="stylesheet" href="/assets/css/admin.css?v=<?= esc($version('admin.css'), 'attr') ?>">
</head>
<body class="admin">
<?php include $legacyRoot . '/inc/icons.php'; ?>

<div class="admin-shell">
    <nav class="admin-nav" aria-label="관리자 메뉴">
        <a class="logo" href="/admin"><svg aria-hidden="true"><use href="#i-logo"/></svg>BuildMate <small>관리자</small></a>
        <ul>
            <?php foreach ($menu as [$href, $label, $permission]): ?>
                <?php if (AdminPermissions::allows($admin['role'], $permission)): ?>
                    <?php // 주소는 위 $menu의 상수라 HTML 이스케이프로 충분하다 ('attr'은 /까지 &#x2F;로 바꿔 소스가 읽기 어려워짐) ?>
                    <?php // 하위 화면(/admin/admins/5)에서도 그 메뉴를 켠다. /admin은 모든 주소의 앞부분이라 정확히 같을 때만 ?>
                    <?php $_navCurrent = $here === $href || ($href !== '/admin' && str_starts_with($here, $href . '/')) ?>
                    <li><a href="<?= esc($href) ?>"<?= $_navCurrent ? ' aria-current="page"' : '' ?>><?= esc($label) ?></a></li>
                <?php endif ?>
            <?php endforeach ?>
        </ul>
    </nav>

    <div class="admin-main">
        <header class="admin-top">
            <h1><?= esc($pageTitle) ?></h1>
            <div class="admin-who">
                <strong><?= esc($admin['name']) ?></strong>
                <span class="role-tag role-<?= esc($admin['role'], 'attr') ?>"><?= esc(AdminPermissions::ROLES[$admin['role']] ?? $admin['role']) ?></span>
                <form method="post" action="/admin/logout">
                    <?= csrf_field() ?>
                    <button class="btn ghost small" type="submit">로그아웃</button>
                </form>
            </div>
        </header>

        <main class="admin-content">
            <?= $this->renderSection('content') ?>
            <!-- 저작권 한 줄 (2026-12-11 사용자 요청). 쇼핑몰 바닥글과 같은 문구 -->
            <p class="admin-copy">© 2026 BuildMate. All Rights Reserved.</p>
        </main>
    </div>
</div>
</body>
</html>
