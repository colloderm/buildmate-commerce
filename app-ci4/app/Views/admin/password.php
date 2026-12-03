<?php
/**
 * 내 비밀번호 바꾸기 (4단계 Task 2). 모든 관리자. 받는 값: $error(거부 이유|null), $changed(방금 바꿨는지) + 레이아웃 값
 * 비밀번호 칸은 거부되어도 다시 채우지 않는다.
 *
 * @var \CodeIgniter\View\View $this
 */
$this->extend('admin/layout');
$this->section('content');
?>
<?php if ($changed): ?>
    <p class="admin-flash" role="status">비밀번호를 바꿨습니다. 다음 로그인부터 새 비밀번호를 쓰세요.</p>
<?php endif ?>

<form class="admin-form narrow" method="post" action="/admin/password">
    <h2><?= esc($admin['email']) ?></h2>
    <?php if ($error !== null): ?>
        <p class="form-error" role="alert"><?= esc($error) ?></p>
    <?php endif ?>
    <?= csrf_field() ?>
    <label>현재 비밀번호
        <input type="password" name="current" autocomplete="current-password" required>
    </label>
    <label>새 비밀번호 <span class="muted">(12자 이상)</span>
        <input type="password" name="password" minlength="12" autocomplete="new-password" required>
    </label>
    <label>새 비밀번호 한 번 더
        <input type="password" name="password_confirm" minlength="12" autocomplete="new-password" required>
    </label>
    <button class="btn" type="submit">비밀번호 바꾸기</button>
</form>
<?php $this->endSection() ?>
