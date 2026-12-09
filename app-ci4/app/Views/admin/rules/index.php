<?php
/**
 * 관리자 호환성 규칙 목록 (5단계 Task 8). 모든 역할이 들어온다(admin:rules.view).
 * 받는 값: $rules(RuleRepository::all() 모양), $kinds(종류 → 이름), $canManage, $result + 레이아웃 값
 *   $builds {total: 저장된 견적 수, checked: 다시 검사한 최근 견적 수, hits: 규칙 번호 → 걸린 견적 수} (5단계 Task 10)
 *
 * 한 줄 = 규칙 하나: 이름(비교 식 그대로 "CPU 소켓 ↔ 메인보드 소켓")과 그 아래 고객에게 보일 안내 문구,
 * 종류, 값(파워 규칙의 여유율·기본 전력 / 나머지는 대체 부품을 추천할 칸), 사용 여부.
 * 꺼진 규칙은 끝난 특가처럼 흐리게(점선 표시): 지우지 않고 남아 있지만 검사에서 빠진다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\Compatibility\RuleRepository;

$this->extend('admin/layout');
$this->section('content');
?>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>
<div class="rule-head">
    <div>
        <p class="admin-note">견적의 부품끼리 맞는지 이 규칙들로 검사합니다. 고친 값은 다음 검사부터 바로 적용됩니다.</p>
        <p class="admin-note">저장된 견적 <?= number_format($builds['total']) ?>개<?= $builds['checked'] < $builds['total'] ? ' 중 최근 ' . number_format($builds['checked']) . '개' : '' ?>를 지금 규칙으로 검사해, 규칙마다 걸린 견적 수를 "걸린 견적"에 적었습니다.</p>
    </div>
    <?php if ($canManage): ?>
        <a class="btn small" href="/admin/rules/new">규칙 추가</a>
    <?php endif ?>
</div>

<?php if ($rules === []): ?>
    <p class="admin-empty">규칙이 없습니다. 견적 검사가 아무것도 걸러 내지 않습니다.<?= $canManage ? ' 규칙 추가로 첫 규칙을 만드세요.' : '' ?></p>
<?php else: ?>
    <table class="admin-table rule-table">
        <thead>
            <tr><th class="num">번호</th><th>규칙</th><th>종류</th><th>값</th><th class="num">걸린 견적</th><th>사용</th></tr>
        </thead>
        <tbody>
            <?php foreach ($rules as $rule): ?>
                <tr data-rule="<?= $rule['id'] ?>"<?= $rule['enabled'] ? '' : ' class="is-off"' ?>>
                    <td class="num muted"><?= $rule['id'] ?></td>
                    <td class="rule-cell">
                        <a href="/admin/rules/<?= $rule['id'] ?>"><?= esc($rule['name']) ?></a>
                        <span class="rule-message"><?= esc($rule['message']) ?></span>
                    </td>
                    <td class="nowrap"><?= esc($kinds[$rule['kind']]) ?></td>
                    <td class="nowrap rule-values">
                        <?php if ($rule['kind'] === 'power_capacity'): ?>
                            여유율 <?= esc(RuleRepository::margin($rule['margin_percent'])) ?>, 기본 <?= number_format($rule['base_watt']) ?>W
                        <?php else: ?>
                            <?php $suggest = $rule['suggest'] === 'left' ? $rule['left'] : $rule['right'] ?>
                            <?= esc($suggest['category']) ?> 바꾸기 추천
                        <?php endif ?>
                    </td>
                    <td class="num rule-hits"><?= number_format($builds['hits'][$rule['id']] ?? 0) ?>건</td>
                    <td><span class="deal-state <?= $rule['enabled'] ? 'is-active' : 'is-ended' ?>"><?= $rule['enabled'] ? '켜짐' : '꺼짐' ?></span></td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
<?php $this->endSection() ?>
