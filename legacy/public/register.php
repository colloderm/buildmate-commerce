<?php
/**
 * 레거시 회원가입 (2단계 Task 5). 레거시로 유지하는 화면이다 (설계 6.1).
 *
 * GET:  가입 폼
 * POST: CSRF 확인 → 입력 검사(칸별 오류) → 저장(password_hash) → 바로 로그인(SharedAuth) → 돌아갈 주소로 이동
 *
 * 중복 가입은 "먼저 조회하고 없으면 저장"이 아니라 DB의 유일 제약(UNIQUE email)으로 막는다.
 * 조회와 저장 사이에 같은 이메일로 동시에 가입하면 둘 다 "없음"으로 통과할 수 있기 때문이다.
 * 저장을 바로 시도하고, DB가 내는 중복 오류(1062)를 "이미 가입된 이메일"로 바꿔 보여 준다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

// 이미 로그인했으면 가입할 이유가 없으므로 메인으로
if (current_member() !== null) {
    header('Location: /', true, 302);
    exit;
}

// 돌아갈 주소: 처음엔 주소(?return=)에서, 폼을 보낸 뒤엔 숨은 필드에서. 항상 safe_return_path()를 거친다
$return = safe_return_path(post_string('return') ?? get_string('return'));

$errors = [];   // ['칸 이름' => '오류 문구']
$email  = '';
$name   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (! csrf_verify(post_string('_csrf'))) {
        http_response_code(400);
        echo '잘못된 요청입니다. 회원가입 페이지를 새로고침한 뒤 다시 시도해 주세요.';
        exit;
    }

    $email    = trim(post_string('email') ?? '');
    $password = post_string('password') ?? '';
    $confirm  = post_string('password_confirm') ?? '';
    $name     = trim(post_string('name') ?? '');

    // ----- 입력 검사: 무엇이 틀렸고 어떻게 고치면 되는지 칸마다 알려 준다 -----
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
        $errors['email'] = '이메일 형식이 올바르지 않습니다.';
    }
    if (mb_strlen($password) < 8) {
        $errors['password'] = '비밀번호는 8자 이상이어야 합니다.';
    } elseif (strlen($password) > 72) {
        // bcrypt(password_hash 기본값)는 72바이트 뒤를 버린다. 길이 제한이 없으면 뒷부분이 달라도 로그인되어 버린다
        $errors['password'] = '비밀번호가 너무 깁니다. 영문 기준 72자 이하로 입력해 주세요.';
    }
    if ($confirm !== $password) {
        $errors['password_confirm'] = '비밀번호가 서로 다릅니다.';
    }
    if ($name === '') {
        $errors['name'] = '이름을 입력해 주세요.';
    } elseif (mb_strlen($name) > 50) {
        $errors['name'] = '이름은 50자 이하로 입력해 주세요.';
    }

    if ($errors === []) {
        try {
            $now = date('Y-m-d H:i:s');   // 시간은 PHP에서 계산 (프로젝트 규칙)
            db()->prepare(
                'INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
            )->execute([$email, password_hash($password, PASSWORD_DEFAULT), $name, $now, $now]);
        } catch (PDOException $e) {
            // 1062 = 유일 제약 위반. 정렬 규칙상 대소문자만 다른 이메일도 같은 값이라 여기서 걸린다
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }
            $errors['email'] = '이미 가입된 이메일입니다.';
        }
    }

    if ($errors === []) {
        // 가입 직후 바로 로그인: 1단계의 공유 로그인으로 쿠키를 구워서 CI4(/api/me)도 새 회원을 알아본다
        $token = auth()->attempt($email, $password);
        if ($token === null) {
            // 가입 전에 누군가 이 이메일로 5번 틀려 잠겨 있으면(2단계 Task 8) 자동 로그인이 거절된다.
            // 가입은 끝났으므로 오류 화면 대신 로그인 화면으로 보내 잠금이 풀린 뒤 로그인하게 한다
            flash('error', '가입되었습니다. 로그인 시도가 많았던 이메일이라 10분 뒤에 로그인해 주세요.');
            header('Location: /login.php?return=' . rawurlencode($return), true, 302);
            exit;
        }
        set_auth_cookie($token, time() + AUTH_TTL);
        session_regenerate_id(true);
        header('Location: ' . $return, true, 302);
        exit;
    }
}

/**
 * 입력 칸에 붙일 접근성 속성. 오류가 있는 칸은 화면 낭독기가 "잘못된 칸"으로 읽고 오류 문구와 연결되며,
 * 첫 번째로 틀린 칸에 커서가 바로 가 있게 한다.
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

$page_title = '회원가입';
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <section class="auth">
        <h1>회원가입</h1>

        <form method="post" action="/register.php" novalidate>
            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="return" value="<?= e($return) ?>">

            <div class="field<?= isset($errors['email']) ? ' has-error' : '' ?>">
                <label for="email">이메일</label>
                <input id="email" type="email" name="email" value="<?= e($email) ?>" maxlength="190" required autocomplete="email"<?= field_attrs($errors, 'email') ?>>
                <?= field_error($errors, 'email') ?>
            </div>

            <div class="field<?= isset($errors['password']) ? ' has-error' : '' ?>">
                <label for="password">비밀번호</label>
                <!-- 비밀번호는 오류가 나도 다시 채우지 않는다 (화면 소스에 남지 않게) -->
                <input id="password" type="password" name="password" required autocomplete="new-password"<?= field_attrs($errors, 'password', 'password-hint') ?>>
                <p class="field-hint" id="password-hint">8자 이상</p>
                <?= field_error($errors, 'password') ?>
            </div>

            <div class="field<?= isset($errors['password_confirm']) ? ' has-error' : '' ?>">
                <label for="password_confirm">비밀번호 확인</label>
                <input id="password_confirm" type="password" name="password_confirm" required autocomplete="new-password"<?= field_attrs($errors, 'password_confirm') ?>>
                <?= field_error($errors, 'password_confirm') ?>
            </div>

            <div class="field<?= isset($errors['name']) ? ' has-error' : '' ?>">
                <label for="name">이름</label>
                <input id="name" type="text" name="name" value="<?= e($name) ?>" maxlength="50" required autocomplete="name"<?= field_attrs($errors, 'name') ?>>
                <?= field_error($errors, 'name') ?>
            </div>

            <button class="btn" type="submit">가입하기</button>
        </form>

        <p class="switch">이미 회원이신가요? <a href="/login.php<?= $return !== '/' ? '?return=' . e(rawurlencode($return)) : '' ?>">로그인</a></p>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
