<?php
/**
 * 관리자 로그인 화면 (4단계 Task 1). 메뉴 없는 한 장짜리 화면. 받는 값: $pageTitle, $email, $return, $error
 *
 * 고객 로그인(레거시 /login.php)과 다른 화면·다른 계정이라는 것을 문구로 먼저 알린다.
 * 돌아갈 주소($return)는 컨트롤러가 /admin 안쪽인지 이미 확인한 값이다.
 *
 * @var \CodeIgniter\View\View $this
 */
$legacyRoot = ROOTPATH . '../legacy';
$version    = static fn (string $file): string => (string) filemtime($legacyRoot . '/public/assets/css/' . $file);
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

<main class="admin-gate">
    <form class="gate-card" method="post" action="/admin/login">
        <div class="logo"><svg aria-hidden="true"><use href="#i-logo"/></svg>BuildMate <small>관리자</small></div>
        <p>운영자 전용입니다. 쇼핑몰 회원 계정으로는 들어올 수 없습니다.</p>

        <?php if ($error !== null): ?>
            <p class="form-error" role="alert"><?= esc($error) ?></p>
        <?php endif ?>

        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= esc($return, 'attr') ?>">
        <label>이메일
            <input type="email" name="email" value="<?= esc($email, 'attr') ?>" autocomplete="username" required autofocus>
        </label>
        <label>비밀번호
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button class="btn" type="submit">로그인</button>
        <!-- 외부 시연용 공개 계정 (DemoAdminSeeder). 조회만 되고 비밀번호도 못 바꾼다. 쇼핑몰 로그인의 데모 회원 안내와 같은 방식 -->
        <p class="hint">체험용 관리자(조회 전용): <?= esc(\App\Services\AdminAccounts::TRIAL_EMAIL) ?> / <?= esc(\App\Services\AdminAccounts::TRIAL_PASSWORD) ?></p>
    </form>
</main>
<!-- 저작권 한 줄 (2026-12-11 사용자 요청). main 밖에 두어 로그인 상자는 화면 가운데 그대로 -->
<p class="admin-copy gate-copy">© 2026 BuildMate. All Rights Reserved.</p>
</body>
</html>
