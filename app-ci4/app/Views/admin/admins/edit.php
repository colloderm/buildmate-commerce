<?php
/**
 * 관리자 계정 역할·사용 여부 수정 (4단계 Task 2). owner만 들어온다(admin:admins.manage).
 * 받는 값: $target(수정할 계정), $isSelf(내 계정인지), $error(거부 이유|null) + 레이아웃 값
 *
 * 역할마다 "할 수 있는 일"을 한 줄로 붙여, 고르는 순간 무엇을 주고 뺏는지 보이게 한다.
 * 자기 계정 끄기·마지막 대표 낮추기는 서버(AdminAccounts)가 막고 이유를 $error로 돌려준다. 화면은 안내만 한다.
 *
 * @var \CodeIgniter\View\View $this
 */

use Config\AdminPermissions;

/** 역할 설명 (Config\AdminPermissions 표를 사람 말로 줄인 것. 표가 바뀌면 같이 고친다) */
$roleNotes = [
    'owner'    => '모든 일 + 관리자 계정 관리, 작업 로그 보기',
    'operator' => '주문·상품·적립금·리뷰를 처리하고 바꾼다. 계정 관리는 못 한다',
    'viewer'   => '모든 화면을 보기만 한다. 아무것도 바꿀 수 없다',
];

$this->extend('admin/layout');
$this->section('content');
?>
<p class="admin-back"><a href="/admin/admins">관리자 계정 목록</a></p>

<form class="admin-form narrow" method="post" action="/admin/admins/<?= (int) $target['id'] ?>">
    <h2><?= esc($target['name']) ?> <span class="muted"><?= esc($target['email']) ?></span></h2>
    <?php if ($error !== null): ?>
        <p class="form-error" role="alert"><?= esc($error) ?></p>
    <?php endif ?>
    <?= csrf_field() ?>

    <fieldset class="role-choice">
        <legend>역할</legend>
        <?php foreach (AdminPermissions::ROLES as $role => $label): ?>
            <label>
                <input type="radio" name="role" value="<?= esc($role, 'attr') ?>"<?= $role === $target['role'] ? ' checked' : '' ?>>
                <span class="role-tag role-<?= esc($role, 'attr') ?>"><?= esc($label) ?></span>
                <span class="role-note"><?= esc($roleNotes[$role] ?? '') ?></span>
            </label>
        <?php endforeach ?>
    </fieldset>

    <label class="check">
        <input type="checkbox" name="is_active" value="1"<?= (int) $target['is_active'] === 1 ? ' checked' : '' ?>>
        사용 중 <span class="muted">(끄면 이 계정은 로그인할 수 없고, 열려 있던 화면도 다음 클릭에서 끊깁니다)</span>
    </label>
    <?php if ($isSelf): ?>
        <p class="admin-note">내 계정입니다. 내 계정은 끌 수 없습니다.</p>
    <?php endif ?>

    <button class="btn" type="submit">저장</button>
    <p class="admin-note">바꾼 내용은 작업 로그에 남습니다. 사용 중인 대표는 한 명 이상 있어야 합니다.</p>
</form>
<?php $this->endSection() ?>
