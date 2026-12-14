<?php
/**
 * 레거시 회원 비밀번호 변경 (9단계 Task 2). 마이페이지 영역이라 레거시로 만든다 (설계 6.1).
 *
 * GET:  변경 폼 (로그인한 회원만)
 * POST: CSRF 확인 → 입력 검사(칸별 오류, 회원가입과 같은 규칙) → SharedAuth::changePassword → 마이페이지로
 *
 * 바꾸면 이 기기는 로그인이 그대로이고, 다른 기기(레거시·CI4 모두)의 로그인은 풀린다 (SharedAuth가 다른 토큰을 지움).
 * 지금 비밀번호를 틀리면 로그인과 같은 실패 제한에 센다. 데모 회원(시연 공개 계정)은 바꿀 수 없다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$member = require_member('/password.php');
$errors = [];   // ['칸 이름' => '오류 문구']

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (! csrf_verify(post_string('_csrf'))) {
        http_response_code(400);
        echo '잘못된 요청입니다. 비밀번호 변경 페이지를 새로고침한 뒤 다시 시도해 주세요.';
        exit;
    }

    $current  = post_string('current_password') ?? '';
    $password = post_string('password') ?? '';
    $confirm  = post_string('password_confirm') ?? '';

    // ----- 입력 검사: 새 비밀번호 규칙은 회원가입(register.php)과 같다 -----
    if ($current === '') {
        $errors['current_password'] = '지금 비밀번호를 입력해 주세요.';
    }
    if (mb_strlen($password) < 8) {
        $errors['password'] = '비밀번호는 8자 이상이어야 합니다.';
    } elseif (strlen($password) > 72) {
        // bcrypt(password_hash 기본값)는 72바이트 뒤를 버린다. 길이 제한이 없으면 뒷부분이 달라도 로그인되어 버린다
        $errors['password'] = '비밀번호가 너무 깁니다. 영문 기준 72자 이하로 입력해 주세요.';
    } elseif ($password === $current) {
        $errors['password'] = '지금 비밀번호와 다른 비밀번호를 입력해 주세요.';
    }
    if ($confirm !== $password) {
        $errors['password_confirm'] = '새 비밀번호가 서로 다릅니다.';
    }

    if ($errors === []) {
        // require_member를 통과했으니 쿠키 토큰은 있다. 이 토큰만 남기고 다른 기기의 로그인을 지운다
        $result = auth()->changePassword((int) $member['id'], (string) $_COOKIE[\BuildMate\Shared\SharedAuth::COOKIE_NAME], $current, $password);

        if ($result === 'changed') {
            flash('success', '비밀번호를 바꿨습니다. 다른 기기에서는 다시 로그인해야 합니다.');
            header('Location: /mypage.php', true, 303);
            exit;
        }
        $errors['current_password'] = match ($result) {
            'demo'   => '시연용 데모 계정은 비밀번호를 바꿀 수 없습니다.',
            'locked' => '비밀번호를 여러 번 틀려 10분 동안 바꿀 수 없습니다. 잠시 뒤 다시 시도해 주세요.',
            default  => '지금 비밀번호가 맞지 않습니다.',
        };
    }

    http_response_code(422);
}

/**
 * 입력 칸에 붙일 접근성 속성 (register.php와 같은 규칙). 오류가 있는 칸은 화면 낭독기가 "잘못된 칸"으로 읽고
 * 오류 문구와 연결되며, 첫 번째로 틀린 칸에 커서가 바로 가 있게 한다.
 */
function field_attrs(array $errors, string $field, ?string $hint_id = null): string
{
    $described = array_filter([$hint_id, isset($errors[$field]) ? "{$field}-error" : null]);
    $attrs     = $described === [] ? '' : ' aria-describedby="' . implode(' ', $described) . '"';

    if (isset($errors[$field])) {
        $attrs .= ' aria-invalid="true"';
        if (array_key_first($errors) === $field) {
            $attrs .= ' autofocus';
        }
    }

    return $attrs;
}

/** 칸 아래에 오류 문구를 보여 준다 (오류가 없으면 아무것도 출력하지 않음) */
function field_error(array $errors, string $field): string
{
    return isset($errors[$field])
        ? '<p class="field-error" id="' . $field . '-error">' . e($errors[$field]) . '</p>'
        : '';
}

$page_title = '비밀번호 변경';
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <section class="auth">
        <h1>비밀번호 변경</h1>
        <p class="field-hint">바꾸면 이 기기를 뺀 다른 기기에서는 다시 로그인해야 합니다.</p>

        <form method="post" action="/password.php" novalidate>
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">

            <!-- 비밀번호는 오류가 나도 다시 채우지 않는다 (화면 소스에 남지 않게) -->
            <div class="field<?= isset($errors['current_password']) ? ' has-error' : '' ?>">
                <label for="current_password">지금 비밀번호</label>
                <input id="current_password" type="password" name="current_password" required autocomplete="current-password"<?= field_attrs($errors, 'current_password') ?>>
                <?= field_error($errors, 'current_password') ?>
            </div>

            <div class="field<?= isset($errors['password']) ? ' has-error' : '' ?>">
                <label for="password">새 비밀번호</label>
                <input id="password" type="password" name="password" required autocomplete="new-password"<?= field_attrs($errors, 'password', 'password-hint') ?>>
                <p class="field-hint" id="password-hint">8자 이상</p>
                <?= field_error($errors, 'password') ?>
            </div>

            <div class="field<?= isset($errors['password_confirm']) ? ' has-error' : '' ?>">
                <label for="password_confirm">새 비밀번호 확인</label>
                <input id="password_confirm" type="password" name="password_confirm" required autocomplete="new-password"<?= field_attrs($errors, 'password_confirm') ?>>
                <?= field_error($errors, 'password_confirm') ?>
            </div>

            <button class="btn" type="submit">비밀번호 바꾸기</button>
        </form>

        <p class="switch"><a href="/mypage.php">마이페이지로 돌아가기</a></p>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
