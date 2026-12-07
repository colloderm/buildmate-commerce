<?php
/**
 * 상품 목록·검색 화면 (5단계 Task 4, 레거시 products.php에서 CI4로 이관).
 *
 * 레거시와 같은 HTML 구조·클래스·문구를 그대로 쓴다 (화면이 바뀌지 않았다는 것을 scripts/compare-migration.sh로 확인).
 * 레거시와 다른 점은 담기 폼뿐이다: 주소가 /products/{id}/cart, 토큰이 CI4 CSRF (ADR 002: POST는 화면을 만든 쪽이 검증).
 *
 * 받는 값 (Controllers\Products::index): 레이아웃 값 + $heading, $category(['slug','name']|null), $query, $sort, $page,
 *   $total, $totalPages, $products, $deals [상품 번호 => 특가], $listUrl(array 바꿀 값): string 지금 조건의 목록 주소
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\ProductSearch;
use BuildMate\Shared\ShopFormat;

$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap">
    <div class="crumb"><a href="/">홈</a> &gt; <?= esc($category['name'] ?? '전체 상품') ?></div>

    <div class="list-head">
        <div>
            <h1><?= esc($heading) ?> <span class="total">상품 <?= $total ?>개</span></h1>
            <?php if ($query !== ''): ?>
                <p class="search-note">'<?= esc($query) ?>'(으)로 찾은 상품</p>
            <?php endif; ?>
        </div>
        <nav class="sort" aria-label="정렬">
            <?php foreach (ProductSearch::SORTS as $key => [$label]): ?>
                <!-- 정렬을 바꾸면 1페이지부터 다시 본다 -->
                <a href="<?= esc($listUrl(['sort' => $key, 'page' => 1])) ?>"<?= $key === $sort ? ' aria-current="true"' : '' ?>><?= esc($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

    <?php if ($products === []): ?>
        <section class="empty">
            <?php if ($total === 0 && $query !== ''): ?>
                <p>'<?= esc($query) ?>'에 맞는 상품이 없습니다. 검색어를 줄이거나 다른 카테고리를 골라 보세요.</p>
                <a class="btn ghost" href="/products">전체 상품 보기</a>
            <?php elseif ($total === 0): ?>
                <p>이 카테고리에는 아직 판매 중인 상품이 없습니다.</p>
                <a class="btn ghost" href="/products">전체 상품 보기</a>
            <?php else: ?>
                <p>이 페이지에는 상품이 없습니다.</p>
                <a class="btn ghost" href="<?= esc($listUrl(['page' => 1])) ?>">첫 페이지로</a>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <div class="rows">
            <?php foreach ($products as $product): ?>
                <?php [$stockClass, $stockText] = ShopFormat::stockStatus((int) $product['stock']); ?>
                <div class="row">
                    <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($product['category_slug']) ?>"/></svg></div>
                    <div>
                        <div class="brand"><?= esc($product['brand']) ?></div>
                        <a class="name" href="/products/<?= (int) $product['id'] ?>"><?= esc($product['name']) ?></a>
                        <div><span class="stock<?= $stockClass !== '' ? ' ' . $stockClass : '' ?>"><?= esc($stockText) ?></span></div>
                    </div>
                    <?= ShopFormat::priceHtml((int) $product['price'], $deals[(int) $product['id']] ?? null, 'p') ?>
                    <?php if ((int) $product['stock'] > 0): ?>
                        <!-- 1개 담기. 담은 뒤 지금 보는 목록(같은 조건·페이지)으로 돌아온다 -->
                        <form method="post" action="/products/<?= (int) $product['id'] ?>/cart">
                            <?= csrf_field() ?>
                            <input type="hidden" name="quantity" value="1">
                            <input type="hidden" name="return" value="<?= esc($listUrl([])) ?>">
                            <button class="btn ghost small" type="submit" aria-label="<?= esc($product['name']) ?> 장바구니에 담기">담기</button>
                        </form>
                    <?php else: ?>
                        <button class="btn ghost small" type="button" disabled>품절</button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($totalPages > 1): ?>
        <!-- 현재 페이지 앞뒤 2쪽까지만 번호를 보여 준다 -->
        <nav class="pager" aria-label="페이지">
            <?php if ($page > 1): ?>
                <a href="<?= esc($listUrl(['page' => $page - 1])) ?>">이전</a>
            <?php endif; ?>
            <?php for ($n = max(1, $page - 2); $n <= min($totalPages, $page + 2); $n++): ?>
                <a href="<?= esc($listUrl(['page' => $n])) ?>"<?= $n === $page ? ' aria-current="page"' : '' ?>><?= $n ?></a>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
                <a href="<?= esc($listUrl(['page' => $page + 1])) ?>">다음</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
<?php $this->endSection(); ?>
