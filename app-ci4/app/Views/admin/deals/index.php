<?php
/**
 * 관리자 특가 목록 (4단계 Task 8). 모든 역할이 들어온다(admin:products.view).
 * 받는 값: $deals(id, product_id, deal_price, starts_at, ends_at, brand, name, price, sold, state), $filters(state, product),
 *          $states(active·upcoming·ended → 이름), $product(상품 필터의 상품 | null), $canManage, $result, $total, $page, $pages + 레이아웃 값
 *
 * 특가 가격은 쇼핑몰 특가 표시와 같은 금색 글자(--gold-ink)로, 정가는 그 앞에 지운 줄로 둔다: 같은 특가가 두 화면에서 같은 모양.
 * 상태 표시: 진행 중 = 금색(쇼핑몰에 지금 보이는 것), 예정 = 코발트 테두리, 끝남 = 흐린 점선.
 * 상품은 번호로 고른다 (상품 수정 화면의 "특가 만들기"가 주된 입구, 여기 "상품 번호로 만들기"는 보조).
 * data-deal·data-sold는 테스트가 보인 특가와 팔린 수를 세는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$query   = array_filter($filters, static fn ($v) => $v !== '');
$pageUrl = static fn (int $n): string => '/admin/deals?' . http_build_query($query + ($n > 1 ? ['page' => $n] : []));
?>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>
<form class="filter-bar" method="get" action="/admin/deals">
    <label>상태
        <select name="state">
            <option value="">모두</option>
            <?php foreach ($states as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>"<?= $filters['state'] === $key ? ' selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <?php if ($filters['product'] !== ''): ?>
        <input type="hidden" name="product" value="<?= esc($filters['product'], 'attr') ?>">
    <?php endif ?>
    <button class="btn small" type="submit">찾기</button>
    <span class="filter-count"><?= number_format($total) ?>개</span>
</form>
<?php if ($canManage): ?>
    <form class="filter-bar deal-start" method="get" action="/admin/deals/new">
        <label>상품 번호 <input type="text" name="product" inputmode="numeric" required value="<?= esc($filters['product'], 'attr') ?>"></label>
        <button class="btn small ghost" type="submit">특가 만들기</button>
        <span class="filter-note">상품 화면의 "특가 만들기"로도 들어올 수 있습니다.</span>
    </form>
<?php endif ?>

<?php if ($filters['product'] !== ''): ?>
    <p class="deal-scope">
        <?= $product === null ? '없는 상품 #' . esc($filters['product']) : esc($product['label']) ?>의 특가만 보고 있습니다.
        <a class="btn small ghost" href="/admin/deals<?= $filters['state'] === '' ? '' : '?state=' . esc($filters['state'], 'url') ?>">모든 상품 특가 보기</a>
    </p>
<?php endif ?>

<?php if ($deals === []): ?>
    <p class="admin-empty">이 조건에 맞는 특가가 없습니다.<?= $canManage ? ' 위에서 상품 번호를 넣어 새 특가를 만드세요.' : '' ?></p>
<?php else: ?>
    <table class="admin-table deal-table">
        <thead>
            <tr><th class="num">번호</th><th>상품</th><th class="num">가격</th><th>기간</th><th>상태</th><th class="num">팔린 수</th></tr>
        </thead>
        <tbody>
            <?php foreach ($deals as $deal): ?>
                <?php $off = (int) floor(((int) $deal['price'] - (int) $deal['deal_price']) * 100 / max(1, (int) $deal['price'])); // 쇼핑몰과 같은 내림 ?>
                <tr data-deal="<?= (int) $deal['id'] ?>" data-sold="<?= (int) $deal['sold'] ?>"<?= $deal['state'] === 'ended' ? ' class="is-ended"' : '' ?>>
                    <td class="num muted"><?= (int) $deal['id'] ?></td>
                    <td class="product-name">
                        <span class="muted"><?= esc($deal['brand']) ?></span>
                        <a href="/admin/deals/<?= (int) $deal['id'] ?>"><?= esc($deal['name']) ?></a>
                    </td>
                    <td class="num nowrap deal-price">
                        <s><span class="sr-only">정가 </span><?= number_format((int) $deal['price']) ?>원</s>
                        <strong><?= number_format((int) $deal['deal_price']) ?>원</strong>
                        <span class="off"><?= $off ?>%</span>
                    </td>
                    <td class="nowrap deal-period"><?= esc(substr($deal['starts_at'], 0, 16)) ?> ~ <?= esc(substr($deal['ends_at'], 0, 16)) ?></td>
                    <td><span class="deal-state is-<?= esc($deal['state'], 'attr') ?>"><?= esc($states[$deal['state']]) ?></span></td>
                    <td class="num"><?= number_format((int) $deal['sold']) ?>개</td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="특가 목록 페이지">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<p class="admin-note">특가는 시작 시각부터 끝 시각 전까지 쇼핑몰 가격에 바로 쓰입니다. 1인 1개, 수량은 상품 재고를 그대로 씁니다. 팔린 수는 결제까지 끝난 주문만 셉니다.</p>
<?php $this->endSection() ?>
