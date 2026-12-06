<?php
/**
 * 관리자 계정 목록 + 만들기 폼 (4단계 Task 1 목록, Task 2 만들기·수정 링크). owner만 들어온다(admin:admins.manage).
 * 받는 값: $admins, $notice(완료 안내|null), $error(거부 이유|null), $old(거부된 입력값, 비밀번호 제외) + 레이아웃 값
 *
 * @var \CodeIgniter\View\View $this
 */

use Config\AdminPermissions;

$this->extend('admin/layout');
$this->section('content');
?>
<?php if ($notice !== null): ?>
    <p class="admin-flash" role="status"><?= esc($notice) ?></p>
<?php endif ?>

<table class="admin-table">
    <thead>
        <tr><th>이름</th><th>이메일</th><th>역할</th><th>상태</th><th>마지막 로그인</th><th>만든 날</th><th><span class="sr-only">수정</span></th></tr>
    </thead>
    <tbody>
        <?php foreach ($admins as $row): ?>
            <tr>
                <td><?= esc($row['name']) ?><?= (int) $row['id'] === $admin['id'] ? ' <span class="muted">(나)</span>' : '' ?></td>
                <td><?= esc($row['email']) ?></td>
                <td><span class="role-tag role-<?= esc($row['role'], 'attr') ?>"><?= esc(AdminPermissions::ROLES[$row['role']] ?? $row['role']) ?></span></td>
                <td class="nowrap"><?= (int) $row['is_active'] === 1 ? '사용 중' : '<span class="state-off">꺼짐</span>' ?></td>
                <td class="muted nowrap"><?= $row['last_login_at'] === null ? '아직 없음' : esc(substr($row['last_login_at'], 0, 16)) ?></td>
                <td class="muted nowrap"><?= esc(substr($row['created_at'], 0, 10)) ?></td>
                <td class="num nowrap"><a class="btn small ghost" href="/admin/admins/<?= (int) $row['id'] ?>">역할·상태 바꾸기</a></td>
            </tr>
        <?php endforeach ?>
    </tbody>
</table>

<form class="admin-form" method="post" action="/admin/admins">
    <h2>계정 만들기</h2>
    <?php if ($error !== null): ?>
        <p class="form-error" role="alert"><?= esc($error) ?></p>
    <?php endif ?>
    <?= csrf_field() ?>
    <div class="admin-form-row">
        <label>이메일
            <input type="email" name="email" value="<?= esc($old['email'], 'attr') ?>" maxlength="190" autocomplete="off" required>
        </label>
        <label>이름
            <input type="text" name="name" value="<?= esc($old['name'], 'attr') ?>" maxlength="50" autocomplete="off" required>
        </label>
        <label>역할
            <select name="role">
                <?php foreach (AdminPermissions::ROLES as $role => $label): ?>
                    <option value="<?= esc($role, 'attr') ?>"<?= $role === $old['role'] ? ' selected' : '' ?>><?= esc($label) ?></option>
                <?php endforeach ?>
            </select>
        </label>
        <label>처음 비밀번호
            <input type="password" name="password" minlength="12" autocomplete="new-password" required>
        </label>
        <button class="btn" type="submit">계정 만들기</button>
    </div>
    <p class="admin-note">비밀번호는 12자 이상입니다. 만든 뒤 본인에게 "내 비밀번호" 화면에서 바꾸라고 알려 주세요. 만든 일은 작업 로그에 남습니다.</p>
</form>
<?php $this->endSection() ?>
