<?php
/**
 * 관리자 특가 만들기·보기·수정 (4단계 Task 8). 만들기는 products.manage만, 보기는 모든 역할(viewer는 읽기만).
 * 받는 값: $deal(특가 줄 | null = 만들기), $state(active·upcoming·ended | null), $product(id, label, price, status),
 *          $values(칸 → 채울 글자), $errors(칸 → 이유, 'deal' = 특가 전체에 대한 이유), $others(이 상품의 진행 중·예정 특가),
 *          $now, $canManage, $result + 레이아웃 값
 *
 * 상태에 따라 고칠 수 있는 칸이 다르다 (규칙은 DealCatalog):
 * - 예정: 세 칸 모두 + 오른쪽 "특가 취소"
 * - 진행 중: 끝 시각만. 가격·시작 칸은 disabled라 브라우저가 보내지 않는다 + 오른쪽 "지금 끝내기"
 * - 끝남, 조회 전용: <fieldset disabled>로 잠가 보여 주고 버튼을 그리지 않는다 (진짜 막기는 경로 필터·서비스)
 *
 * 맨 위 기간 막대: 시작부터 끝까지 중 지금 어디쯤인지. 지나간 부분은 금색 접점 줄(관리자 메뉴·쇼핑몰 슬롯과 같은 무늬)로 채운다:
 * "지금 쇼핑몰에 꽂혀 있는 특가"라는 뜻. 끝난 특가는 회색으로 다 채운다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\DealCatalog;

$this->extend('admin/layout');
$this->section('content');

$isNew       = $deal === null;
$locked      = ! $canManage || $state === 'ended';   // 전부 잠금
$lockStart   = ! $isNew && $state === 'active';       // 진행 중: 가격·시작 잠금
$action      = $isNew ? '/admin/deals' : '/admin/deals/' . (int) $deal['id'];
$fieldErrors = array_diff_key($errors, ['deal' => true]);
$invalid     = static fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
$why         = static fn (string $field): string => isset($errors[$field])
    ? '<span class="field-error" id="err-' . $field . '">' . esc($errors[$field]) . '</span>' : '';
// 남은 시간을 사람 말로: 1일 3시간, 5시간 20분, 12분
$span = static function (int $seconds): string {
    $seconds = max(60, $seconds);

    return match (true) {
        $seconds >= 86400 => intdiv($seconds, 86400) . '일' . (($h = intdiv($seconds % 86400, 3600)) > 0 ? " {$h}시간" : ''),
        $seconds >= 3600  => intdiv($seconds, 3600) . '시간' . (($m = intdiv($seconds % 3600, 60)) > 0 ? " {$m}분" : ''),
        default           => intdiv($seconds, 60) . '분',
    };
};
?>
<p class="admin-back"><a class="btn small ghost" href="/admin/deals">특가 목록으로</a></p>
<?= view('admin/_result', ['result' => $result, 'error' => $errors['deal'] ?? null]) ?>

<div class="product-edit">
    <form class="admin-form deal-form" method="post" action="<?= esc($action) ?>">
        <h2><?= esc($product['label']) ?></h2>

        <?php if (! $isNew): ?>
            <?php
            $start   = strtotime($deal['starts_at']);
            $end     = strtotime($deal['ends_at']);
            $nowTime = strtotime($now);
            $percent = $state === 'ended' ? 100 : ($state === 'upcoming' ? 0 : (int) floor(($nowTime - $start) * 100 / max(1, $end - $start)));
            $caption = match ($state) {
                'active'   => $span($end - $nowTime) . ' 남음',
                'upcoming' => $span($start - $nowTime) . ' 뒤 시작',
                default    => '쇼핑몰은 정가로 돌아갔습니다',
            };
            ?>
            <div class="deal-rail is-<?= esc($state, 'attr') ?>">
                <p class="deal-rail-caption"><span class="deal-state is-<?= esc($state, 'attr') ?>"><?= esc(DealCatalog::STATES[$state]) ?></span> <?= esc($caption) ?></p>
                <div class="deal-rail-track" role="img" aria-label="<?= esc('특가 기간 중 ' . $percent . '% 지남', 'attr') ?>">
                    <i style="width: <?= $percent ?>%"></i>
                </div>
                <p class="deal-rail-ends"><span>시작 <?= esc(substr($deal['starts_at'], 0, 16)) ?></span><span>끝 <?= esc(substr($deal['ends_at'], 0, 16)) ?></span></p>
            </div>
        <?php endif ?>

        <?php if ($fieldErrors !== []): ?>
            <p class="form-error" role="alert">고칠 칸이 <?= count($fieldErrors) ?>개 있습니다. 칸 아래 이유를 보고 다시 저장하세요.</p>
        <?php endif ?>
        <?php if (! $canManage): ?>
            <p class="admin-note read-only-note">조회 전용 계정이라 볼 수만 있습니다.</p>
        <?php elseif ($state === 'ended'): ?>
            <p class="admin-note read-only-note">끝난 특가는 기록으로만 남습니다. 같은 상품에 다시 특가를 하려면 새로 만드세요.</p>
        <?php endif ?>
        <?= csrf_field() ?>
        <?php if ($isNew): ?>
            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
        <?php endif ?>

        <fieldset class="deal-fields"<?= $locked ? ' disabled' : '' ?>>
            <label>특가 가격
                <span class="money"><input type="text" name="deal_price" inputmode="numeric" value="<?= esc($values['deal_price'], 'attr') ?>"<?= $invalid('deal_price') ?><?= $lockStart ? ' disabled' : '' ?>><span>원</span></span>
                <?php if (! $locked && ! $lockStart): ?><span class="field-hint">정가 <?= number_format($product['price']) ?>원보다 낮게</span><?php endif ?>
                <?= $why('deal_price') ?>
            </label>
            <label>시작
                <input type="datetime-local" name="starts_at" value="<?= esc($values['starts_at'], 'attr') ?>"<?= $invalid('starts_at') ?><?= $lockStart ? ' disabled' : '' ?>>
                <?php if (! $locked && ! $lockStart): ?><span class="field-hint">비워 두면 저장하는 순간 시작</span><?php endif ?>
                <?= $why('starts_at') ?>
            </label>
            <label>끝 <span class="muted">(이 시각부터 정가)</span>
                <input type="datetime-local" name="ends_at" value="<?= esc($values['ends_at'], 'attr') ?>"<?= $invalid('ends_at') ?>>
                <?= $why('ends_at') ?>
            </label>
        </fieldset>

        <?php if (! $locked): ?>
            <button class="btn" type="submit"><?= $isNew ? '특가 만들기' : '저장' ?></button>
            <p class="admin-note">
                <?= $lockStart
                    ? '시작된 특가는 끝 시각만 바꿀 수 있습니다. 가격을 바꾸려면 지금 끝내고 새로 만드세요.'
                    : '시작된 뒤에는 가격과 시작 시각을 바꿀 수 없습니다.' ?>
                바꾼 내용은 작업 로그에 남습니다.
            </p>
        <?php endif ?>
    </form>

    <aside class="product-side deal-side">
        <h2>상품</h2>
        <dl>
            <dt>정가</dt><dd><?= number_format($product['price']) ?>원</dd>
            <dt>판매 상태</dt><dd><?= $product['status'] === 'on_sale' ? '판매중' : '숨김 (쇼핑몰에 안 보임)' ?></dd>
        </dl>
        <p class="deal-links"><a class="btn small ghost" href="/admin/products/<?= (int) $product['id'] ?>">상품 화면</a> <a class="btn small ghost" href="/admin/deals?product=<?= (int) $product['id'] ?>">이 상품 특가 모두 보기</a></p>

        <h2>이 상품의 다른 특가</h2>
        <?php if ($others === []): ?>
            <p class="admin-note">진행 중이거나 예정된 다른 특가가 없습니다.</p>
        <?php else: ?>
            <ul class="deal-others">
                <?php foreach ($others as $other): ?>
                    <li>
                        <a href="/admin/deals/<?= (int) $other['id'] ?>"><?= number_format((int) $other['deal_price']) ?>원</a>
                        <span><?= esc(substr($other['starts_at'], 0, 16)) ?> ~ <?= esc(substr($other['ends_at'], 0, 16)) ?></span>
                    </li>
                <?php endforeach ?>
            </ul>
            <p class="admin-note">기간이 겹치게는 만들 수 없습니다.</p>
        <?php endif ?>

        <?php if ($canManage && $state === 'active'): ?>
            <form class="deal-action" method="post" action="/admin/deals/<?= (int) $deal['id'] ?>/end">
                <?= csrf_field() ?>
                <button class="btn ghost danger" type="submit">지금 끝내기</button>
                <p class="admin-note">누르는 순간부터 쇼핑몰과 주문서가 정가로 계산합니다. 이미 결제한 주문은 그대로입니다.</p>
            </form>
        <?php elseif ($canManage && $state === 'upcoming'): ?>
            <form class="deal-action" method="post" action="/admin/deals/<?= (int) $deal['id'] ?>/cancel">
                <?= csrf_field() ?>
                <button class="btn ghost danger" type="submit">특가 취소</button>
                <p class="admin-note">시작 전이라 이 특가로 산 사람이 없습니다. 지운 값은 작업 로그에 남습니다.</p>
            </form>
        <?php endif ?>
    </aside>
</div>
<?php $this->endSection() ?>
