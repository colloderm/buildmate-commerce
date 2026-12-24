<?php
/**
 * 레거시 CSRF 방어 함수 (1단계 Task 5). bootstrap.php가 불러온다.
 *
 * CSRF: 다른 사이트가 로그인한 사용자의 브라우저를 이용해 몰래 요청(로그아웃, 주문 등)을 보내는 공격.
 * 막는 방법: 우리 페이지의 폼에만 세션에 저장한 무작위 토큰(_csrf)을 숨겨 두고, 상태를 바꾸는
 * POST 요청마다 그 값이 맞는지 확인한다. 다른 사이트는 이 값을 알 수 없다.
 */

/**
 * 폼에 넣을 CSRF 토큰(16진수 128자)을 돌려준다. 원래 값은 처음 부를 때 만들어 세션에 저장한다.
 * 폼에 <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>"> 로 넣는다.
 *
 * 부를 때마다 모양이 다르다 (14단계): 무작위 값으로 가린(XOR) 토큰 + 그 무작위 값. 압축해서 보내는 HTTPS 화면에 늘 같은
 * 비밀 값이 있으면 응답 크기의 차이로 짐작할 수 있어서다(BREACH). CI4의 tokenRandomize와 같은 방식이다.
 */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    $mask = random_bytes(32);

    return bin2hex((string) hex2bin($_SESSION['_csrf']) ^ $mask) . bin2hex($mask);
}

/**
 * 폼에서 받은 토큰을 풀어 세션의 토큰과 같은지 확인한다. 원래 값은 바뀌지 않으므로 먼저 열어 둔 다른 탭의 폼도 그대로 된다.
 * hash_equals: 글자를 앞에서부터 비교하다 다르면 바로 멈추는 일반 비교(===)와 달리 항상 같은 시간이 걸려,
 * 응답 시간으로 토큰을 한 글자씩 알아내는 공격을 막는다.
 */
function csrf_verify(?string $token): bool
{
    return $token !== null
        && isset($_SESSION['_csrf'])
        && preg_match('/\A[0-9a-f]{128}\z/', $token) === 1
        && hash_equals($_SESSION['_csrf'], bin2hex(hex2bin(substr($token, 0, 64)) ^ hex2bin(substr($token, 64))));
}
