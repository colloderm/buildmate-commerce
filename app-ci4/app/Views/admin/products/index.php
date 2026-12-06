<?php
/**
 * 관리자 상품 목록 (4단계 Task 5). 모든 역할이 들어온다(admin:products.view).
 * 받는 값: $products(id, name, brand, price, stock, status, category_name), $filters(category, status, q, stock),
 *          $categories(번호 → 이름), $statuses(on_sale·hidden → 이름), $lowStock(재고 적음 기준 5),
 *          $canManage(등록·엑셀로 등록 버튼), $result(엑셀 등록 결과 안내|null, Task 7), $total, $page, $pages + 레이아웃 값
 *
 * 이 화면에서 눈에 띄는 것은 재고 칸 하나다: 판매 중인데 곧 떨어지는 상품(재고 적음, 호박색)과 다 떨어진 상품(품절, 빨강).
 * 숨긴 상품은 다시 들여올 대상이 아니라 재고 표시 없이 흐리게 둔다. 색은 shop.css의 재고 색(--amber, --red) 그대로.
 * 검색은 GET 폼이라 주소에 남고, 페이지 링크도 지금 조건을 이어 받는다. data-product는 테스트가 보인 상품을 세는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$query   = array_filter($filters, static fn ($v) => $v !== '');
$pageUrl = static fn (int $n): string => '/admin/products?' . http_build_query($query + ($n > 1 ? ['page' => $n] : []));
?>
<?= view('admin/_result', ['result' => $result, 'error' => null]) /* 엑셀 등록 뒤 "N개 상품을 등록했습니다" (Task 7) */ ?>
<form class="filter-bar" method="get" action="/admin/products">
    <label>카테고리
        <select name="category">
            <option value="">모든 카테고리</option>
            <?php foreach ($categories as $id => $name): ?>
                <option value="<?= (int) $id ?>"<?= $filters['category'] === (string) $id ? ' selected' : '' ?>><?= esc($name) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>판매 상태
        <select name="status">
            <option value="">모두</option>
            <?php foreach ($statuses as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>"<?= $filters['status'] === $key ? ' selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>이름·브랜드 <input type="search" name="q" value="<?= esc($filters['q'], 'attr') ?>"></label>
    <label class="filter-check"><input type="checkbox" name="stock" value="low"<?= $filters['stock'] === 'low' ? ' checked' : '' ?>> 판매 중 <?= (int) $lowStock ?>개 이하만</label>
    <button class="btn small" type="submit">찾기</button>
    <span class="filter-count"><?= number_format($total) ?>개</span>
    <?php if ($canManage): ?>
        <a class="btn small" href="/admin/products/new">상품 등록</a>
        <a class="btn small ghost" href="/admin/products/import">엑셀로 등록</a>
    <?php endif ?>
</form>

<?php if ($products === []): ?>
    <p class="admin-empty">이 조건에 맞는 상품이 없습니다. 검색어를 줄이거나 다른 카테고리를 골라 보세요.</p>
<?php else: ?>
    <table class="admin-table product-table">
        <thead>
            <tr><th class="num">번호</th><th>상품</th><th>카테고리</th><th class="num">가격</th><th class="num">재고</th><th>판매 상태</th></tr>
        </thead>
        <tbody>
            <?php foreach ($products as $product): ?>
                <?php $hidden = $product['status'] === 'hidden'; ?>
                <tr data-product="<?= esc($product['name'], 'attr') ?>"<?= $hidden ? ' class="is-hidden"' : '' ?>>
                    <td class="num muted"><?= (int) $product['id'] ?></td>
                    <td class="product-name">
                        <span class="muted"><?= esc($product['brand']) ?></span>
                        <a href="/admin/products/<?= (int) $product['id'] ?>"><?= esc($product['name']) ?></a>
                    </td>
                    <td class="nowrap"><?= esc($product['category_name']) ?></td>
                    <td class="num nowrap"><?= number_format((int) $product['price']) ?>원</td>
                    <td class="num nowrap">
                        <?= number_format((int) $product['stock']) ?>개
                        <?php if (! $hidden && (int) $product['stock'] === 0): ?>
                            <span class="stock-tag is-out">품절</span>
                        <?php elseif (! $hidden && (int) $product['stock'] <= $lowStock): ?>
                            <span class="stock-tag is-low">재고 적음</span>
                        <?php endif ?>
                    </td>
                    <td class="nowrap<?= $hidden ? ' muted' : '' ?>"><?= esc($statuses[$product['status']] ?? $product['status']) ?></td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="상품 목록 페이지">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<p class="admin-note">숨긴 상품은 쇼핑몰 목록·검색·상세·장바구니에 보이지 않습니다. 재고는 판매로 줄고 취소·반품으로 늘어납니다.</p>
<?php $this->endSection() ?>
