<?php
/**
 * 권한 없음 (403, 4단계 Task 1). AdminFilter가 역할에 없는 권한의 경로를 막을 때 보여 준다. 받는 값: 레이아웃 값만.
 * 메뉴에 없는 화면을 주소로 직접 연 경우다. 무엇이 막혔는지와 어떻게 하면 되는지만 알린다.
 *
 * @var \CodeIgniter\View\View $this
 */

use Config\AdminPermissions;

$this->extend('admin/layout');
$this->section('content');
?>
<div class="forbidden">
    <h2>이 화면을 열 권한이 없습니다</h2>
    <p>지금 계정의 역할은 <strong><?= esc(AdminPermissions::ROLES[$admin['role']] ?? $admin['role']) ?></strong>입니다. 필요하면 대표 계정에 역할 변경을 요청하세요.</p>
    <a class="btn ghost small" href="/admin">오늘 할 일로 가기</a>
</div>
<?php $this->endSection() ?>
