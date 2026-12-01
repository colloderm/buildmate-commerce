<?php
/**
 * 레거시 공통 초기화 파일 (1단계 Task 5). 모든 레거시 페이지가 맨 위에서 require_once 한다.
 *
 * "이관 전 레거시" 모습을 보여 주려고 일부러 프레임워크·composer 없이 include와 전역 함수로 만든다.
 * 단, 보안 처리(SQL 바인딩, 출력 이스케이프, CSRF, 쿠키 속성)는 빠짐없이 한다 (프로젝트 규칙).
 * 이 폴더(legacy/inc)는 웹 루트(legacy/public) 밖이라 브라우저로 직접 열 수 없다.
 */

// 레거시는 composer 자동 로딩을 쓰지 않으므로 공유 클래스를 직접 불러온다 (CI4와 같은 파일)
require_once __DIR__ . '/../../shared/src/Db.php';
require_once __DIR__ . '/../../shared/src/SharedAuth.php';
require_once __DIR__ . '/csrf.php';

use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;

/** 로그인 유지 시간(초): 12시간 고정 만료. 토큰(DB)과 쿠키(브라우저)의 만료를 같은 값으로 맞춘다. */
const AUTH_TTL = 43200;

// 레거시 세션은 CSRF 토큰 보관용이다. "누가 로그인했나"는 세션이 아니라 bm_auth 쿠키(SharedAuth)로 판단한다.
session_name('BMLEGACY');
session_start([
    // 서버가 만든 적 없는 세션 ID는 받지 않는다 (공격자가 미리 정한 ID를 심는 세션 고정 공격 방지)
    'use_strict_mode' => 1,
    // JavaScript가 세션 쿠키를 읽지 못하게 (XSS로 세션 탈취 방지)
    'cookie_httponly' => 1,
    // 다른 사이트에서 보내는 POST에는 쿠키를 붙이지 않는다 (CSRF 방어를 한 겹 더함)
    'cookie_samesite' => 'Lax',
    // 배포(HTTPS)에서는 COOKIE_SECURE=1로 HTTPS에서만 쿠키 전송
    'cookie_secure' => getenv('COOKIE_SECURE') === '1',
]);

/** DB 연결. 요청 하나에서 여러 번 불러도 연결은 한 번만 만든다. */
function db(): PDO
{
    static $pdo = null;

    return $pdo ??= Db::connect((string) getenv('DB_NAME'));
}

/** 공유 로그인 판단 객체 (CI4의 service('sharedAuth')와 같은 클래스) */
function auth(): SharedAuth
{
    static $auth = null;

    return $auth ??= new SharedAuth(db(), AUTH_TTL);
}

/**
 * 지금 로그인한 회원 ['id', 'email', 'name'] 또는 null.
 * 한 페이지에서 여러 번 불러도 DB 조회는 요청당 한 번만 한다.
 */
function current_member(): ?array
{
    static $loaded = false;
    static $member = null;

    if (! $loaded) {
        $token = $_COOKIE[SharedAuth::COOKIE_NAME] ?? null;
        // "bm_auth[]=x"처럼 배열로 온 쿠키는 비로그인으로 본다 (문자열만 받는 함수에 넘기면 500 에러)
        $member = auth()->memberFromToken(is_string($token) ? $token : null);
        $loaded = true;
    }

    return $member;
}

/**
 * 화면 출력용 이스케이프 (htmlspecialchars 단축 함수). 화면에 찍는 값은 전부 이 함수를 거친다.
 * <, >, ", ' 등을 바꿔서 사용자가 입력한 값이 HTML·스크립트로 실행되지 않게 한다 (XSS 방지).
 */
function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * POST로 받은 값을 문자열로만 꺼낸다. 없거나 배열(email[]=x)이면 null.
 * 배열이 그대로 흘러가면 문자열을 기대하는 함수에서 에러(500)가 나므로 입구에서 걸러 낸다.
 */
function post_string(string $key): ?string
{
    $value = $_POST[$key] ?? null;

    return is_string($value) ? $value : null;
}

/**
 * 로그인 쿠키(bm_auth)를 굽거나 지운다. 로그인·로그아웃이 같은 속성을 쓰게 한 곳에 모았다.
 * 브라우저는 이름·Path가 같아야 같은 쿠키로 보고 지우기 때문에, 속성이 어긋나면 로그아웃이 안 될 수 있다.
 */
function set_auth_cookie(string $value, int $expires): void
{
    setcookie(SharedAuth::COOKIE_NAME, $value, [
        'expires'  => $expires,
        'path'     => '/',                                  // 레거시·CI4 모든 경로에 쿠키를 보낸다
        'httponly' => true,                                 // JavaScript로 읽을 수 없음 (XSS로 토큰 탈취 방지)
        'samesite' => 'Lax',                                // 다른 사이트의 POST에는 쿠키를 붙이지 않음
        'secure'   => getenv('COOKIE_SECURE') === '1',      // 배포(HTTPS)에서만 true
    ]);
}
