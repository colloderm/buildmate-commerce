<?php
/**
 * 레거시 로그아웃 (1단계 Task 5). POST만 받는다.
 *
 * 왜 GET을 막나: GET 로그아웃이면 다른 사이트에 <img src="/logout.php"> 한 줄만 넣어도
 * 방문자를 몰래 로그아웃시킬 수 있다. 상태를 바꾸는 요청은 POST + CSRF 토큰으로만 받는다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

use BuildMate\Shared\SharedAuth;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo '로그아웃은 버튼으로만 할 수 있습니다.';
    exit;
}

if (! csrf_verify(post_string('_csrf'))) {
    http_response_code(400);
    echo '잘못된 요청입니다. 페이지를 새로고침한 뒤 다시 시도해 주세요.';
    exit;
}

// 1) 서버: 토큰을 DB에서 지운다. 쿠키 값이 어딘가에 남아 있어도 더는 로그인되지 않는다.
$token = $_COOKIE[SharedAuth::COOKIE_NAME] ?? null;
if (is_string($token)) {
    auth()->logout($token);
}

// 2) 브라우저: 만료 시각을 과거로 바꿔 쿠키를 지운다 (로그인 때와 같은 속성이어야 지워진다)
set_auth_cookie('', time() - 3600);

// 3) 레거시 세션 ID도 새로 바꾼다 (로그아웃 전 세션을 이어 쓰지 못하게)
session_regenerate_id(true);

header('Location: /', true, 302);
exit;
