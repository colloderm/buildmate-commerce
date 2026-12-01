<?php
/**
 * 레거시 로그인 페이지 (1단계 Task 5).
 *
 * GET:  로그인 폼을 보여 준다.
 * POST: CSRF 확인 → SharedAuth로 로그인 시도 → 성공하면 bm_auth 쿠키를 굽고 메인으로 이동.
 *       여기서 구운 쿠키를 CI4(/api/me 등)도 그대로 알아본다 (레거시·CI4 로그인 공유).
 */
require_once __DIR__ . '/../inc/bootstrap.php';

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
        header('Location: /', true, 302);
        exit;
    }

    $error = '이메일 또는 비밀번호가 올바르지 않습니다.';
}
?>
<?php
// 화면: 공통 머리글·바닥글 안에 로그인 상자 (2단계 Task 2에서 레이아웃 적용, 위의 처리 로직은 그대로)
$page_title = '로그인';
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
            <label>이메일
                <!-- 실패해도 입력한 이메일을 다시 채운다. 사용자가 입력한 값이므로 반드시 이스케이프 -->
                <input type="email" name="email" value="<?= e($email) ?>" required autocomplete="username">
            </label>
            <label>비밀번호
                <input type="password" name="password" required autocomplete="current-password">
            </label>
            <button class="btn" type="submit">로그인</button>
        </form>

        <p class="hint">체험용 계정: demo@buildmate.local / demo1234!</p>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
