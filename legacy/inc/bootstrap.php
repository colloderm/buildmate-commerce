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
require_once __DIR__ . '/../../shared/src/LoginThrottle.php';   // SharedAuth가 쓰는 로그인 실패 제한 (4단계 Task 1에서 분리)
require_once __DIR__ . '/../../shared/src/SharedAuth.php';
require_once __DIR__ . '/../../shared/src/SpecialDeals.php';
require_once __DIR__ . '/../../shared/src/CartResult.php';   // 장바구니 담기 규칙 (5단계 Task 3, cart_add.php에서 옮김)
require_once __DIR__ . '/../../shared/src/Cart.php';
require_once __DIR__ . '/csrf.php';

use BuildMate\Shared\Cart;
use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;
use BuildMate\Shared\SpecialDeals;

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
 * 폼으로 받은 값(POST)을 정수로만 꺼낸다. 정수가 아니면(abc, 1.5, 배열 등) $default (2단계 Task 6).
 */
function post_int(string $key, int $default): int
{
    $value = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT);

    return $value === false ? $default : $value;
}

/**
 * 주소의 쿼리 값(GET)을 문자열로만 꺼낸다. 없거나 배열(?q[]=x)이면 $default. 앞뒤 공백은 지운다.
 * post_string()과 같은 이유로 입구에서 형식을 걸러 낸다 (2단계 Task 3).
 */
function get_string(string $key, string $default = ''): string
{
    $value = $_GET[$key] ?? null;

    return is_string($value) ? trim($value) : $default;
}

/**
 * 주소의 쿼리 값(GET)을 정수로만 꺼낸다. 정수가 아니면(abc, 1.5, 배열 등) $default (2단계 Task 3).
 * FILTER_VALIDATE_INT: "12abc"처럼 앞부분만 숫자인 값도 정수로 인정하지 않는다.
 */
function get_int(string $key, int $default): int
{
    $value = filter_var($_GET[$key] ?? null, FILTER_VALIDATE_INT);

    return $value === false ? $default : $value;
}

/**
 * 로그인·회원가입 후 돌아갈 주소를 검사한다 (2단계 Task 5). 안전하지 않으면 메인('/').
 *
 * 왜: 돌아갈 주소를 검사 없이 쓰면 "우리 사이트 로그인 화면 → 공격자 사이트"로 보내는 링크를 만들 수 있다
 * (오픈 리다이렉트: 진짜 사이트 주소로 시작해서 피싱에 악용된다). 그래서 우리 사이트 안 경로만 허용한다.
 *   허용: /products/4, /products?category=gpu
 *   거부: https://evil.com, javascript:…   ('/'로 시작하지 않음)
 *         //evil.com, /\evil.com           (브라우저가 다른 사이트 주소로 해석함)
 *         줄바꿈 등 제어 문자                  (응답 헤더를 조작하려는 시도)
 */
function safe_return_path(?string $path): string
{
    if ($path === null || $path === '' || $path[0] !== '/') {
        return '/';
    }
    if (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\')) {
        return '/';
    }
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $path) === 1) {
        return '/';
    }

    return $path;
}

/**
 * 공통 404 화면을 보여 주고 끝낸다 (2단계 Task 3). 없는 카테고리·상품 등에서 쓴다.
 * 에러 상태 코드(404)를 정확히 돌려줘야 검색 엔진·검증 스크립트가 "없는 페이지"로 알아본다.
 */
function not_found(string $message): never
{
    http_response_code(404);
    $page_title = '찾을 수 없음';
    require __DIR__ . '/layout_header.php';
    echo '<main class="wrap"><section class="empty"><h1>' . e($message) . '</h1>'
        . '<p><a class="btn ghost" href="/products">전체 상품 보기</a></p></section></main>';
    require __DIR__ . '/layout_footer.php';
    exit;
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

// ===== 쇼핑몰 화면 공통 (2단계 Task 2) =====

/** 재고가 이 수 이하면 "N개 남음"으로 강조한다 */
const LOW_STOCK = 5;

/**
 * 카테고리 목록과 카테고리별 "판매 중" 상품 수 [['slug', 'name', 'product_count'], ...] (메뉴 순서).
 * 머리글의 카테고리 줄과 메인 슬롯이 함께 쓴다. 요청 하나에서 여러 번 불러도 DB 조회는 한 번만 한다.
 * 숨김 상품은 개수에서 뺀다 (LEFT JOIN 조건에 status를 넣어서, 상품이 0개인 카테고리도 목록에 남게).
 */
function categories(): array
{
    static $list = null;

    // 사용자 입력이 들어가지 않는 고정 SQL이라 바인딩할 값이 없다
    return $list ??= db()->query(
        "SELECT c.slug, c.name, COUNT(p.id) AS product_count
           FROM categories c
           LEFT JOIN products p ON p.category_id = c.id AND p.status = 'on_sale'
          GROUP BY c.id, c.slug, c.name, c.sort_order
          ORDER BY c.sort_order"
    )->fetchAll();
}

/** 가격을 세 자리마다 쉼표로 (899000 → "899,000"). "원"은 화면에서 작은 글씨로 붙인다 */
function format_price(int $price): string
{
    return number_format($price);
}

/** 특가 규칙 (3단계 Task 6). CI4 주문서의 service('specialDeals')와 같은 클래스라 화면 가격 = 결제 가격 */
function deals(): SpecialDeals
{
    static $deals = null;

    return $deals ??= new SpecialDeals(db());
}

/** 장바구니 담기 규칙 (5단계 Task 3). CI4의 service('cart')와 같은 클래스라 레거시·CI4 담기 버튼이 같은 규칙을 쓴다 */
function cart(): Cart
{
    static $cart = null;

    return $cart ??= new Cart(db(), deals());
}

/**
 * 특가 남은 시간 글자: "6일 23:59:12", 하루 미만이면 "23:59:12".
 * 처음 화면은 서버가 이 글자로 그리고, 이후 1초마다 assets/js/deal-countdown.js가 같은 모양으로 바꾼다.
 */
function deal_remaining_text(int $seconds): string
{
    $seconds = max(0, $seconds);
    $clock   = sprintf('%02d:%02d:%02d', intdiv($seconds % 86400, 3600), intdiv($seconds % 3600, 60), $seconds % 60);

    return $seconds >= 86400 ? intdiv($seconds, 86400) . '일 ' . $clock : $clock;
}

/**
 * 가격 표시 HTML. 특가 중이면 정가(취소선)·할인율·특가 가격·남은 시간(초 단위로 줄어듦), 아니면 가격만.
 * 메인·목록·상세·장바구니가 같은 모양을 쓰게 한 곳에 둔다. 숫자와 날짜만 들어가지만 출력 규칙대로 e()를 거친다.
 *
 * @param array{price: int, ends_at: string}|null $deal deals()->active()의 한 항목
 */
function price_html(int $price, ?array $deal, string $tag = 'span'): string
{
    if ($deal === null) {
        return "<{$tag} class=\"price\">" . e(format_price($price)) . '<small>원</small></' . $tag . '>';
    }

    $off       = (int) floor(($price - $deal['price']) * 100 / $price);   // 할인율은 내림 (실제보다 크게 보이지 않게)
    $until     = date('n월 j일 H:i', strtotime($deal['ends_at']));
    // 남은 초는 서버 시계로 계산해 넘긴다: 고객 PC 시계가 틀려도 서버 기준으로 0이 된다 (JS는 여기서부터 센다)
    $remaining = strtotime($deal['ends_at']) - time();

    // 한 요소 안에 모두 넣는다: 목록·장바구니의 격자 칸 배치가 특가 여부와 상관없이 같게
    return "<{$tag} class=\"price is-deal\">"
        . '<span class="was"><s><span class="sr-only">정가 </span>' . e(format_price($price)) . '원</s> <b class="off">' . $off . '%</b></span>'
        . '<span class="now"><span class="sr-only">특가 </span>' . e(format_price($deal['price'])) . '<small>원</small></span>'
        // 화면 읽기 프로그램에는 1초마다 바뀌는 숫자 대신 끝나는 시각을 한 번 읽어 준다
        . '<span class="deal-until" title="' . e($until) . '까지"><span class="deal-tag">특가</span>'
        . '<span class="sr-only">' . e($until) . '까지</span>'
        . '<span class="deal-clock" aria-hidden="true" data-deal-remaining="' . $remaining . '">' . e(deal_remaining_text($remaining)) . '</span>'
        . '<span aria-hidden="true">남음</span></span>'
        . "</{$tag}>";
}

/**
 * 재고 표시용 [CSS 클래스, 문구]. 모든 화면이 같은 기준을 쓰게 한 곳에 둔다.
 *   0          → ['out', '품절']
 *   1~LOW_STOCK → ['low', 'N개 남음']
 *   그 이상     → ['',    '재고 있음']
 *
 * @return array{0: string, 1: string}
 */
function stock_status(int $stock): array
{
    if ($stock <= 0) {
        return ['out', '품절'];
    }

    if ($stock <= LOW_STOCK) {
        return ['low', "{$stock}개 남음"];
    }

    return ['', '재고 있음'];
}

// ===== 로그인 필요 화면·일회성 안내·장바구니 (2단계 Task 6) =====

/**
 * 리뷰 사진 (3단계 Task 8). 저장은 review_write.php, 내려 주기는 review_photo.php.
 * 폴더는 웹 루트(legacy/public) 밖이라 주소로 직접 열 수 없다. 파일은 무작위 이름으로만 저장한다.
 * 형식은 확장자가 아니라 파일 내용으로 판별한 값만 받고, 내려 줄 때 그 값으로 Content-Type을 고정한다.
 */
const REVIEW_PHOTO_DIR   = __DIR__ . '/../storage/review-photos';
const REVIEW_PHOTO_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/**
 * 로그인한 회원을 돌려준다. 로그인하지 않았으면 로그인 화면으로 보내고 끝낸다.
 * $return: 로그인한 뒤 돌아올 주소 (safe_return_path()로 다시 검사한다)
 * $reason: 로그인 화면에 보여 줄 안내 (화면마다 왜 로그인이 필요한지 다르게 알려 준다, 2단계 Task 7)
 */
function require_member(string $return, string $reason = '로그인한 뒤 이용할 수 있습니다.'): array
{
    $member = current_member();
    if ($member === null) {
        flash('info', $reason);
        header('Location: /login.php?return=' . rawurlencode(safe_return_path($return)), true, 302);
        exit;
    }

    return $member;
}

/**
 * 다음 화면에 한 번만 보여 줄 안내를 남긴다 (일회성 메시지).
 *
 * 왜: 담기·변경·삭제 같은 POST 요청은 처리한 뒤 다른 주소로 이동시킨다(PRG: Post → Redirect → Get).
 * 그래야 새로고침해도 같은 요청이 다시 실행되지 않는다. 이동한 화면에서 결과를 알려 주려면
 * 안내 문구를 세션에 잠깐 맡겨 두었다가 다음 화면에서 꺼내 보여 줘야 한다.
 *
 * @param string $type success | error | info (화면 색이 달라진다)
 */
function flash(string $type, string $message, ?string $link = null, ?string $link_text = null): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message, 'link' => $link, 'link_text' => $link_text];
}

/** 남겨 둔 안내를 꺼내고 지운다 (한 번 보여 주면 사라짐). 없으면 null */
function flash_take(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);

    return is_array($flash) ? $flash : null;
}

/** 회원의 장바구니에 담긴 상품 종류 수 (머리글 배지). 요청당 한 번만 조회한다 */
function cart_count(int $member_id): int
{
    static $counts = [];

    if (! isset($counts[$member_id])) {
        $stmt = db()->prepare('SELECT COUNT(*) FROM cart_items WHERE member_id = ?');
        $stmt->execute([$member_id]);
        $counts[$member_id] = (int) $stmt->fetchColumn();
    }

    return $counts[$member_id];
}
