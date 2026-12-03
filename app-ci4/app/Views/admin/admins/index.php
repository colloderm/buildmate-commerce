<?php
/**
 * 관리자 계정 목록 (4단계 Task 1, 조회만). 받는 값: $admins (+ 레이아웃 값). owner만 들어온다(admin:admins.manage).
 * 만들기·역할 바꾸기·비활성화 버튼은 Task 2에서 더한다.
 *
 * @var \CodeIgniter\View\View $this
 */

use Config\AdminPermissions;

$this->extend('admin/layout');
$this->section('content');
?>
<table class="admin-table">
    <thead>
        <tr><th>이름</th><th>이메일</th><th>역할</th><th>상태</th><th>마지막 로그인</th><th>만든 날</th></tr>
    </thead>
    <tbody>
        <?php foreach ($admins as $row): ?>
            <tr>
                <td><?= esc($row['name']) ?></td>
                <td><?= esc($row['email']) ?></td>
                <td><span class="role-tag role-<?= esc($row['role'], 'attr') ?>"><?= esc(AdminPermissions::ROLES[$row['role']] ?? $row['role']) ?></span></td>
                <td><?= (int) $row['is_active'] === 1 ? '사용 중' : '<span class="state-off">꺼짐</span>' ?></td>
                <td class="muted"><?= $row['last_login_at'] === null ? '아직 없음' : esc(substr($row['last_login_at'], 0, 16)) ?></td>
                <td class="muted"><?= esc(substr($row['created_at'], 0, 10)) ?></td>
            </tr>
        <?php endforeach ?>
    </tbody>
</table>
<p class="admin-note">계정은 지금 <code>php spark admin:create</code> 명령으로만 만들 수 있습니다.</p>
<?php $this->endSection() ?>
