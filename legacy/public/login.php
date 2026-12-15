<?php
/**
 * 레거시 로그인 페이지 (1단계 Task 5).
 *
 * GET:  로그인 폼을 보여 준다.
 * POST: CSRF 확인 → SharedAuth로 로그인 시도 → 성공하면 bm_auth 쿠키를 굽고 돌아갈 주소로 이동.
 *       여기서 구운 쿠키를 CI4(/api/me 등)도 그대로 알아본다 (레거시·CI4 로그인 공유).
 * 돌아갈 주소(return): 머리글의 로그인 링크가 지금 보던 주소를 담아 준다 (2단계 Task 5).
 *       우리 사이트 안 경로만 허용한다 (safe_return_path, 오픈 리다이렉트 방지).
 */
require_once __DIR__ . '/../inc/bootstrap.php';

// 처음엔 주소(?return=)에서, 폼을 보낸 뒤엔 숨은 필드에서 받는다
$return = safe_return_path(post_string('return') ?? get_string('return'));

// 이메일이 없을 때와 비밀번호가 틀렸을 때 같은 메시지를 쓴다 (어느 쪽인지 알려 주면 가입 여부가 드러남)
$error = null;
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (! csrf_verify(post_string('_csrf'))) {
        http_response_code(400);
        echo '잘못된 요청입니다. 로그인 페이지를 새로고침한 뒤 다시 시도해 주세요.';
        exit;
    }

    $email = post_string('email') ?? '';
    $token = auth()->attempt($email, post_string('password') ?? '');

    if ($token !== null) {
        set_auth_cookie($token, time() + AUTH_TTL);
        // 로그인 직후 세션 ID를 새로 바꾼다. 로그인 전 세션 ID가 새어 나갔더라도 쓸모없게 만든다.
        session_regenerate_id(true);
        header('Location: ' . $return, true, 302);
        exit;
    }

    // 5번 틀려 잠겼으면(2단계 Task 8) 언제 다시 할 수 있는지 알려 준다. 없는 이메일도 똑같이 잠기므로
    // 이 문구로 가입 여부가 드러나지는 않는다
    $error = auth()->isLocked($email)
        ? '로그인 시도가 너무 많습니다. 10분 뒤에 다시 시도해 주세요.'
        : '이메일 또는 비밀번호가 올바르지 않습니다.';
}
?>
<?php
// 화면: 공통 머리글·바닥글 안에 로그인 상자 (2단계 Task 2에서 레이아웃 적용, 위의 처리 로직은 그대로)
$page_title = '로그인';
// CI4 상품 목록에서 비로그인으로 담기를 누르면 ?reason=cart로 온다 (5단계 Task 4). CI4는 레거시 flash를 못 남기므로
// 레거시 담기(require_member)가 보여 주던 안내를 여기서 같은 문구로 보여 준다. 정해 둔 값만 알아보고 문구는 주소에서 받지 않는다.
// 비로그인으로 장바구니를 열었을 때도 같은 안내 (10단계 Task 2부터 장바구니도 CI4: 돌아갈 주소가 /cart.php인 것으로 안다)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && (get_string('reason') === 'cart' || parse_url($return, PHP_URL_PATH) === '/cart.php')) {
    flash('info', '로그인하면 장바구니를 쓸 수 있습니다.');
}
// CI4 PC 견적에서 비로그인으로 "견적 저장"을 누르면 ?reason=build (5단계 Task 10). 로그인하면 보던 견적 화면으로 돌아가 다시 누른다
if ($_SERVER['REQUEST_METHOD'] === 'GET' && get_string('reason') === 'build') {
    flash('info', '로그인하면 견적을 저장할 수 있습니다. 로그인하면 보던 견적으로 돌아갑니다.');
}
// 비로그인으로 "찜하기"를 누르면 ?reason=wish (12단계 Task 2). 로그인하면 보던 화면으로 돌아가 다시 누른다
if ($_SERVER['REQUEST_METHOD'] === 'GET' && get_string('reason') === 'wish') {
    flash('info', '로그인하면 상품을 찜할 수 있습니다. 로그인하면 보던 화면으로 돌아갑니다.');
}
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <section class="auth">
        <h1>로그인</h1>

        <?php if ($error !== null): ?>
            <p class="error" role="alert"><?= e($error) ?></p>
        <?php endif; ?>

        <form method="post" action="/login.php">
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="return" value="<?= e($return) ?>">
            <label>이메일
                <!-- 실패해도 입력한 이메일을 다시 채운다. 사용자가 입력한 값이므로 반드시 이스케이프 -->
                <input type="email" name="email" value="<?= e($email) ?>" required autocomplete="username">
            </label>
            <label>비밀번호
                <input type="password" name="password" required autocomplete="current-password">
            </label>
            <button class="btn" type="submit">로그인</button>
        </form>

        <p class="switch">처음이신가요? <a href="/register.php<?= $return !== '/' ? '?return=' . e(rawurlencode($return)) : '' ?>">회원가입</a></p>
        <p class="hint">체험용 계정: demo@buildmate.local / demo1234!</p>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
