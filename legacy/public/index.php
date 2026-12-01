<?php
/**
 * 레거시 메인 페이지 (1단계 Task 5: 로그인 상태 표시만. 배너·상품 등은 2단계에서 만든다).
 *
 * 로그인 여부는 bm_auth 쿠키로 SharedAuth에 묻는다 → CI4와 같은 판단 결과가 나온다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$member = current_member();
?>
<!doctype html>
<html lang="ko">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BuildMate</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 640px; margin: 48px auto; padding: 0 16px; }
        .badge { display: inline-block; font-size: 12px; color: #666; border: 1px solid #ccc; padding: 2px 6px; }
        form { display: inline; }
    </style>
</head>
<body>
    <h1>BuildMate <span class="badge">레거시 (이관 전)</span></h1>

    <?php if ($member !== null): ?>
        <!-- 회원 이름도 DB에서 온 값이므로 출력할 때 이스케이프한다 -->
        <p><strong><?= e($member['name']) ?></strong>님, 환영합니다.</p>
        <!-- 로그아웃은 상태를 바꾸므로 링크(GET)가 아니라 POST 폼 + CSRF 토큰 -->
        <form method="post" action="/logout.php">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <button type="submit">로그아웃</button>
        </form>
    <?php else: ?>
        <p>로그인하지 않았습니다. <a href="/login.php">로그인</a></p>
    <?php endif; ?>

    <p>CI4에서 본 로그인 상태: <a href="/api/me">/api/me</a></p>
</body>
</html>
