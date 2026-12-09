<?php
/**
 * 호환성 규칙 추가 1단계: 종류 고르기 (5단계 Task 8). /admin/rules/new 에 종류가 없거나 모르는 종류일 때.
 * 받는 값: $kinds(종류 → 이름) + 레이아웃 값
 *
 * 종류는 코드에 고정된 세 가지뿐이다(설계: 범용 규칙 엔진 아님). 고르면 그 종류의 칸만 있는 폼으로 간다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\Compatibility\RuleRepository;

$this->extend('admin/layout');
$this->section('content');
?>
<p class="admin-back"><a class="btn small ghost" href="/admin/rules">규칙 목록으로</a></p>
<h2 class="rule-kinds-title">어떤 비교를 하는 규칙인가요?</h2>
<ul class="rule-kinds">
    <?php foreach ($kinds as $kind => $name): ?>
        <?php [$op, $help] = RuleRepository::KIND_HELP[$kind] ?>
        <li>
            <a href="/admin/rules/new?kind=<?= esc($kind, 'url') ?>">
                <span class="rule-op" aria-hidden="true"><?= $op ?></span>
                <strong><?= esc($name) ?></strong>
                <span class="rule-kind-help"><?= esc($help) ?></span>
            </a>
        </li>
    <?php endforeach ?>
</ul>
<?php $this->endSection() ?>
