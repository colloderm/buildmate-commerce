<?php
/**
 * 관리자 상품 등록·수정 폼 (4단계 Task 5). 등록은 products.manage만, 수정 화면은 모든 역할(viewer는 읽기만).
 * 받는 값: $product(수정할 상품 줄 | null = 등록), $values(칸 → 채울 글자), $errors(칸 → 이유),
 *          $categories(번호 → 이름), $statuses(on_sale·hidden → 이름), $lowStock, $canManage, $result(저장 결과 안내|null) + 레이아웃 값
 *
 * 틀린 칸은 칸 바로 아래에 이유를 붙이고(aria-describedby로 칸과 연결), 맨 위에는 "몇 칸을 고쳐야 하는지" 한 줄만.
 * 재고는 상품 폼으로 바꾸지 않는다: 옆 재고 칸의 작은 폼으로 변화량(+5, -3)과 사유만 보낸다(Task 6, 선점과 동시에 덮어쓰지 않게).
 * $stockForm(delta, reason, errors)은 그 폼이 거부됐을 때 다시 채울 값. 조회 전용이면 폼을 그리지 않는다.
 * viewer에게는 같은 화면을 <fieldset disabled>로 잠가 보여 주고 저장 버튼을 그리지 않는다(진짜 막기는 경로 필터 403).
 * $specs(5단계 Task 2, 수정 화면만): definitions(카테고리 항목), values(코드 → 칸 값), errors(코드 → 이유). 기본 정보 아래 따로 저장하는 폼.
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$isNew  = $product === null;
$action = $isNew ? '/admin/products' : '/admin/products/' . (int) $product['id'];
// 칸 하나의 오류: 칸에 붙일 속성과 칸 아래 문구
$invalid = static fn (string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : '';
$why     = static fn (string $field): string => isset($errors[$field])
    ? '<span class="field-error" id="err-' . $field . '">' . esc($errors[$field]) . '</span>' : '';
$stock   = $isNew ? 0 : (int) $product['stock'];
?>
<p class="admin-back"><a href="/admin/products">상품 목록으로</a></p>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>

<div class="product-edit">
    <form class="admin-form product-form" method="post" action="<?= esc($action) ?>">
        <h2><?= $isNew ? '새 상품' : esc($product['brand'] . ' ' . $product['name']) ?></h2>
        <?php if ($errors !== []): ?>
            <p class="form-error" role="alert">고칠 칸이 <?= count($errors) ?>개 있습니다. 칸 아래 이유를 보고 다시 저장하세요.</p>
        <?php endif ?>
        <?php if (! $canManage): ?>
            <p class="admin-note read-only-note">조회 전용 계정이라 볼 수만 있습니다.</p>
        <?php endif ?>
        <?= csrf_field() ?>

        <fieldset class="product-fields"<?= $canManage ? '' : ' disabled' ?>>
            <label>카테고리
                <select name="category_id"<?= $invalid('category_id') ?>>
                    <option value="">고르세요</option>
                    <?php foreach ($categories as $id => $name): ?>
                        <option value="<?= (int) $id ?>"<?= $values['category_id'] === (string) $id ? ' selected' : '' ?>><?= esc($name) ?></option>
                    <?php endforeach ?>
                </select>
                <?= $why('category_id') ?>
            </label>
            <label>브랜드
                <input type="text" name="brand" maxlength="50" value="<?= esc($values['brand'], 'attr') ?>"<?= $invalid('brand') ?>>
                <?= $why('brand') ?>
            </label>
            <label class="wide">상품명
                <input type="text" name="name" maxlength="200" value="<?= esc($values['name'], 'attr') ?>"<?= $invalid('name') ?>>
                <?= $why('name') ?>
            </label>
            <label>가격
                <span class="money"><input type="text" name="price" inputmode="numeric" value="<?= esc($values['price'], 'attr') ?>"<?= $invalid('price') ?>><span>원</span></span>
                <?= $why('price') ?>
            </label>
            <fieldset class="status-choice">
                <legend>판매 상태</legend>
                <?php foreach ($statuses as $key => $label): ?>
                    <label>
                        <input type="radio" name="status" value="<?= esc($key, 'attr') ?>"<?= $values['status'] === $key ? ' checked' : '' ?>>
                        <strong><?= esc($label) ?></strong>
                        <span class="role-note"><?= $key === 'hidden' ? '쇼핑몰 어디에도 안 보임. 장바구니에 담긴 것도 주문 못 함' : '쇼핑몰에 보이고 주문할 수 있음' ?></span>
                    </label>
                <?php endforeach ?>
                <?= $why('status') ?>
            </fieldset>
            <label class="wide">설명 <span class="muted">(선택, 5,000자까지)</span>
                <textarea name="description" rows="6" maxlength="5000"<?= $invalid('description') ?>><?= esc($values['description']) ?></textarea>
                <?= $why('description') ?>
            </label>
        </fieldset>

        <?php if ($canManage): ?>
            <button class="btn" type="submit"><?= $isNew ? '등록' : '저장' ?></button>
            <p class="admin-note">
                <?= $isNew ? '새 상품은 재고 0개(품절)로 시작합니다.' : '가격을 바꿔도 이미 들어온 주문의 금액은 그대로입니다.' ?>
                바꾼 내용은 작업 로그에 남습니다.
            </p>
        <?php endif ?>
    </form>

    <?php if ($specs !== null): ?>
        <?php
        // 스펙 (5단계 Task 2): 기본 정보와 따로 저장하는 폼. 칸 이름 spec[항목 코드], 여러 값은 spec[코드][].
        // 칸 값은 저장된 값(번호·숫자) 또는 거부됐을 때 입력한 글자. 조작된 모양(한 값 칸에 배열 등)은 빈 칸으로 그린다
        $specErrors  = $specs['errors'];
        $one         = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $many        = static fn (mixed $value): array => is_array($value) ? array_map('strval', array_filter($value, 'is_scalar')) : [];
        $specInvalid = static fn (string $code): string => isset($specErrors[$code])
            ? ' aria-invalid="true" aria-describedby="err-spec-' . esc($code, 'attr') . '"' : '';
        $specWhy     = static fn (string $code): string => isset($specErrors[$code])
            ? '<span class="field-error" id="err-spec-' . esc($code, 'attr') . '">' . esc($specErrors[$code]) . '</span>' : '';
        ?>
        <form class="admin-form spec-form" method="post" action="/admin/products/<?= (int) $product['id'] ?>/specs">
            <h2>스펙</h2>
            <p class="admin-note"><?= esc($categories[$product['category_id']] ?? '') ?> 항목입니다. 카테고리를 바꾸면 저장할 때 지금 스펙이 지워지고 새 카테고리 항목이 나옵니다.</p>
            <?php if ($specErrors !== []): ?>
                <p class="form-error" role="alert">고칠 스펙이 <?= count($specErrors) ?>개 있습니다. 칸 아래 이유를 보고 다시 저장하세요.</p>
            <?php endif ?>
            <?php if ($specs['definitions'] === []): ?>
                <p class="admin-note">이 카테고리에는 스펙 항목이 없습니다.</p>
            <?php else: ?>
                <?= csrf_field() ?>
                <fieldset class="spec-fields"<?= $canManage ? '' : ' disabled' ?>>
                    <?php foreach ($specs['definitions'] as $definition): ?>
                        <?php $code = $definition['code']; $value = $specs['values'][$code] ?? null; ?>
                        <?php if ($definition['multiple']): ?>
                            <fieldset class="spec-multi">
                                <legend><?= esc($definition['name']) ?> <span class="muted">(여러 개 고를 수 있음)</span></legend>
                                <?php foreach ($definition['options'] as $optionId => $optionName): ?>
                                    <label class="spec-pick">
                                        <input type="checkbox" name="spec[<?= esc($code, 'attr') ?>][]" value="<?= (int) $optionId ?>"<?= in_array((string) $optionId, $many($value), true) ? ' checked' : '' ?>>
                                        <?= esc($optionName) ?>
                                    </label>
                                <?php endforeach ?>
                                <?= $specWhy($code) ?>
                            </fieldset>
                        <?php elseif ($definition['type'] === 'number'): ?>
                            <label><?= esc($definition['name']) ?>
                                <span class="money"><input type="text" name="spec[<?= esc($code, 'attr') ?>]" inputmode="numeric" autocomplete="off" value="<?= esc($one($value), 'attr') ?>"<?= $specInvalid($code) ?>><span><?= esc($definition['unit'] ?? '') ?></span></span>
                                <?= $specWhy($code) ?>
                            </label>
                        <?php else: ?>
                            <label><?= esc($definition['name']) ?>
                                <select name="spec[<?= esc($code, 'attr') ?>]"<?= $specInvalid($code) ?>>
                                    <option value="">모름</option>
                                    <?php foreach ($definition['options'] as $optionId => $optionName): ?>
                                        <option value="<?= (int) $optionId ?>"<?= $one($value) === (string) $optionId ? ' selected' : '' ?>><?= esc($optionName) ?></option>
                                    <?php endforeach ?>
                                </select>
                                <?= $specWhy($code) ?>
                            </label>
                        <?php endif ?>
                    <?php endforeach ?>
                </fieldset>
                <?php if ($canManage): ?>
                    <button class="btn" type="submit">스펙 저장</button>
                    <p class="admin-note">모르는 값은 비워 두세요. 바꾼 항목은 작업 로그에 남습니다.</p>
                <?php endif ?>
            <?php endif ?>
        </form>
    <?php endif ?>

    <?php if (! $isNew): ?>
        <aside class="product-side">
            <h2>재고</h2>
            <p class="stock-now">
                <strong><?= number_format($stock) ?>개</strong>
                <?php if ($product['status'] === 'on_sale' && $stock === 0): ?>
                    <span class="stock-tag is-out">품절</span>
                <?php elseif ($product['status'] === 'on_sale' && $stock <= $lowStock): ?>
                    <span class="stock-tag is-low">재고 적음</span>
                <?php endif ?>
            </p>
            <p class="admin-note">지금 팔 수 있는 수량입니다. 주문서에서 잡아 둔 수량은 이미 빠져 있습니다.</p>
            <?php if ($canManage): ?>
                <?php
                // 재고 증감 (Task 6): 숫자를 덮어쓰지 않고 변화량만 보낸다. 거부되면 입력한 값과 칸 아래 이유를 그대로 보여 준다
                $stockErrors  = $stockForm['errors'];
                $stockInvalid = static fn (string $field, string $hint = ''): string => isset($stockErrors[$field])
                    ? ' aria-invalid="true" aria-describedby="err-' . $field . '"' : ($hint === '' ? '' : ' aria-describedby="' . $hint . '"');
                $stockWhy = static fn (string $field): string => isset($stockErrors[$field])
                    ? '<span class="field-error" id="err-' . $field . '">' . esc($stockErrors[$field]) . '</span>' : '';
                ?>
                <form class="stock-form" method="post" action="/admin/products/<?= (int) $product['id'] ?>/stock">
                    <?= csrf_field() ?>
                    <label>변화량
                        <input type="text" name="delta" placeholder="+5 또는 -3" autocomplete="off"
                               value="<?= esc($stockForm['delta'], 'attr') ?>"<?= $stockInvalid('delta', 'delta-hint') ?>>
                        <span class="field-hint" id="delta-hint">+는 들어온 수량, -는 파손·분실로 빠진 수량</span>
                        <?= $stockWhy('delta') ?>
                    </label>
                    <label>사유
                        <input type="text" name="reason" maxlength="200" placeholder="입고, 파손, 실사 차이"
                               value="<?= esc($stockForm['reason'], 'attr') ?>"<?= $stockInvalid('reason') ?>>
                        <?= $stockWhy('reason') ?>
                    </label>
                    <button class="btn" type="submit">재고 반영</button>
                </form>
            <?php endif ?>
            <dl>
                <dt>등록</dt><dd><?= esc(substr($product['created_at'], 0, 16)) ?></dd>
                <dt>마지막 수정</dt><dd><?= esc(substr($product['updated_at'], 0, 16)) ?></dd>
            </dl>
            <?php // 특가 (Task 8): 이 상품의 특가 목록, 관리 권한이면 바로 만들기 ?>
            <p class="deal-links">
                <a class="btn small ghost" href="/admin/deals?product=<?= (int) $product['id'] ?>">이 상품 특가 모두 보기</a>
                <?php if ($canManage): ?>
                    <a class="btn small ghost" href="/admin/deals/new?product=<?= (int) $product['id'] ?>">특가 만들기</a>
                <?php endif ?>
            </p>
            <?php if ($product['status'] === 'on_sale'): ?>
                <p><a href="/products/<?= (int) $product['id'] ?>" target="_blank" rel="noopener">쇼핑몰에서 보기</a></p>
            <?php else: ?>
                <p class="admin-note">숨긴 상품이라 쇼핑몰에서 열리지 않습니다.</p>
            <?php endif ?>
        </aside>
    <?php endif ?>
</div>
<?php $this->endSection() ?>
