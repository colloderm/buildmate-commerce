<?php
/**
 * 호환성 규칙 추가·보기·수정 (5단계 Task 8). 추가는 rules.manage만, 보기는 모든 역할(viewer는 <fieldset disabled>로 읽기만).
 * 받는 값: $rule(규칙 | null = 추가), $kind, $kinds, $attributes(RuleRepository::attributes()), $values(칸 → 채울 값),
 *          $errors(칸 → 이유), $canManage, $result + 레이아웃 값
 *
 * 폼의 가운데는 "비교 식" 한 줄이다: [앞 항목] 기호 [뒤 항목]. 규칙 이름이 화면에서 읽히는 모양(CPU 소켓 ↔ 메인보드 소켓) 그대로
 * 칸을 늘어놓아, 무엇과 무엇을 비교하는지 칸 이름을 읽지 않아도 보이게 했다. 파워 규칙은 뒤 항목 대신 계산식이 온다.
 * 항목 선택 상자는 카테고리별 묶음(optgroup)이고, 종류에 맞는 항목만 보여 준다 (선택지 일치 = 선택지 항목, 크기 = 숫자 항목,
 * 파워 = W 단위 숫자 항목). 진짜 검사는 RuleCatalog가 한다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Repositories\RuleRepository;
use App\Services\Compatibility\RuleCatalog;

/** @var key-of<RuleRepository::KINDS> $kind */
$this->extend('admin/layout');
$this->section('content');

$isNew   = $rule === null;
$isPower = $kind === 'power_capacity';
[$op, $help] = RuleRepository::KIND_HELP[$kind];
$action  = $isNew ? '/admin/rules' : '/admin/rules/' . $rule['id'];
$invalid = static fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
$why     = static fn (string $field): string => isset($errors[$field])
    ? '<span class="field-error" id="err-' . $field . '">' . esc($errors[$field]) . '</span>' : '';
$watt    = static fn (array $a): bool => $a['type'] === 'number' && $a['unit'] === 'W';
$fits    = match ($kind) {   // 앞·뒤 항목 선택 상자에 보일 항목
    'option_match'   => static fn (array $a): bool => $a['type'] === 'option',
    'size_fit'       => static fn (array $a): bool => $a['type'] === 'number',
    'power_capacity' => $watt,
};
// 카테고리별 묶음으로 항목 선택 상자를 그린다. 고른 값은 폼 값(글자) 그대로 비교한다
$select = static function (string $name, string $label, callable $fits) use ($attributes, $values, $invalid): string {
    $groups = [];
    foreach ($attributes as $a) {
        if ($fits($a)) {
            $groups[$a['category']][] = $a;
        }
    }
    $html = '<select name="' . $name . '" aria-label="' . esc($label, 'attr') . '"' . $invalid($name) . '><option value="">항목 고르기</option>';
    foreach ($groups as $category => $items) {
        $html .= '<optgroup label="' . esc($category, 'attr') . '">';
        foreach ($items as $a) {
            $html .= '<option value="' . $a['id'] . '"' . ((string) ($values[$name] ?? '') === (string) $a['id'] ? ' selected' : '') . '>'
                . esc($a['label'] . ($a['unit'] === null ? '' : " ({$a['unit']})")) . '</option>';
        }
        $html .= '</optgroup>';
    }

    return $html . '</select>';
};
// 대체 추천 라디오 이름: 고른 항목이 있으면 그 카테고리 이름("메인보드"), 없으면 "앞 항목의 부품"
$side = static fn (string $field, string $fallback): string => isset($attributes[(int) ($values[$field] ?? 0)])
    ? $attributes[(int) $values[$field]]['category'] : $fallback;
$leftSlot = $attributes[(int) ($values['left'] ?? 0)]['slot'] ?? null;
?>
<p class="admin-back"><a class="btn small ghost" href="/admin/rules">규칙 목록으로</a></p>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>

<div class="product-edit">
    <form class="admin-form rule-form" method="post" action="<?= esc($action) ?>">
        <h2><?= $isNew ? esc($kinds[$kind]) . ' 규칙 추가' : esc($rule['name']) ?></h2>

        <?php if ($errors !== []): ?>
            <p class="form-error" role="alert">고칠 칸이 <?= count($errors) ?>개 있습니다. 칸 아래 이유를 보고 다시 저장하세요.</p>
        <?php endif ?>
        <?php if (! $canManage): ?>
            <p class="admin-note read-only-note">조회 전용 계정이라 볼 수만 있습니다.</p>
        <?php endif ?>
        <?= csrf_field() ?>
        <?php if ($isNew): ?>
            <input type="hidden" name="kind" value="<?= esc($kind, 'attr') ?>">
        <?php endif ?>

        <fieldset<?= $canManage ? '' : ' disabled' ?> class="rule-fields">
            <div class="rule-equation<?= $isPower ? ' is-power' : '' ?>">
                <div class="rule-term">
                    <span class="rule-term-label"><?= $isPower ? '파워 출력 항목' : '앞 항목' ?></span>
                    <?= $select('left', $isPower ? '파워 출력 항목' : '앞 항목', $fits) ?>
                    <?= $why('left') ?>
                </div>
                <span class="rule-op" aria-hidden="true"><?= $op ?></span>
                <?php if ($isPower): ?>
                    <p class="rule-formula">(소비전력 합 + 기본 전력) × 여유율</p>
                <?php else: ?>
                    <div class="rule-term">
                        <span class="rule-term-label">뒤 항목</span>
                        <?= $select('right', '뒤 항목', $fits) ?>
                        <?= $why('right') ?>
                    </div>
                <?php endif ?>
            </div>

            <?php if ($isPower): ?>
                <fieldset class="spec-multi rule-consumers">
                    <legend>소비전력 항목 <span class="muted">(1~<?= RuleCatalog::CONSUMERS_MAX ?>개, 견적에 없는 부품은 0W로 셉니다)</span></legend>
                    <?php foreach ($attributes as $a): ?>
                        <?php if ($watt($a) && $a['slot'] !== $leftSlot): ?>
                            <label class="spec-pick"><input type="checkbox" name="consumers[]" value="<?= $a['id'] ?>"<?= in_array((string) $a['id'], $values['consumers'], true) ? ' checked' : '' ?>> <?= esc($a['label']) ?></label>
                        <?php endif ?>
                    <?php endforeach ?>
                    <?= $why('consumers') ?>
                </fieldset>
                <div class="rule-numbers">
                    <label>기본 전력
                        <span class="money"><input type="text" name="base_watt" value="<?= esc($values['base_watt'], 'attr') ?>" inputmode="numeric"<?= $invalid('base_watt') ?>><span>W</span></span>
                        <?php if ($canManage): ?><span class="field-hint">메인보드·메모리·저장장치·팬 몫, 0 ~ 1,000</span><?php endif ?>
                        <?= $why('base_watt') ?>
                    </label>
                    <label>여유율
                        <span class="money"><input type="text" name="margin" value="<?= esc($values['margin'], 'attr') ?>" inputmode="decimal"<?= $invalid('margin') ?>><span>배</span></span>
                        <?php if ($canManage): ?><span class="field-hint">1.0 ~ 3.0, 예: 1.3이면 필요 전력의 1.3배 이상</span><?php endif ?>
                        <?= $why('margin') ?>
                    </label>
                </div>
            <?php else: ?>
                <fieldset class="spec-multi rule-suggest">
                    <legend>걸렸을 때 바꾸라고 추천할 부품</legend>
                    <label class="spec-pick"><input type="radio" name="suggest" value="left"<?= $values['suggest'] === 'left' ? ' checked' : '' ?>> <?= esc($side('left', '앞 항목의 부품')) ?></label>
                    <label class="spec-pick"><input type="radio" name="suggest" value="right"<?= $values['suggest'] === 'right' ? ' checked' : '' ?>> <?= esc($side('right', '뒤 항목의 부품')) ?></label>
                    <?= $why('suggest') ?>
                </fieldset>
            <?php endif ?>

            <label>고객에게 보일 안내 문구
                <textarea name="message" rows="2" maxlength="<?= RuleCatalog::MESSAGE_MAX ?>"<?= $invalid('message') ?>><?= esc($values['message']) ?></textarea>
                <?= $why('message') ?>
            </label>
            <label class="check"><input type="checkbox" name="enabled" value="1"<?= $values['enabled'] === '1' ? ' checked' : '' ?>> 사용</label>
            <p class="admin-note">끄면 견적 검사에서 빠집니다. 규칙은 지우지 않고 꺼 둡니다.</p>
        </fieldset>

        <?php if ($canManage): ?>
            <button class="btn" type="submit"><?= $isNew ? '규칙 추가' : '저장' ?></button>
            <p class="admin-note">바꾼 내용은 작업 로그에 남습니다.</p>
        <?php endif ?>
    </form>

    <aside class="product-side rule-side">
        <h2><?= esc($kinds[$kind]) ?></h2>
        <p class="rule-side-op" aria-hidden="true"><?= $op ?></p>
        <p class="admin-note"><?= esc($help) ?></p>
        <?php if ($isPower): ?>
            <p class="admin-note">계산은 정수로 해서, 필요 전력과 파워 출력이 정확히 같으면 통과합니다.</p>
        <?php endif ?>
        <p class="admin-note">부품에 그 스펙 값이 없으면 실패가 아니라 "확인할 수 없음"으로 안내합니다.</p>
    </aside>
</div>
<?php $this->endSection() ?>
