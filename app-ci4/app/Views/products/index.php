<?php
/**
 * 상품 목록·검색 화면 (5단계 Task 4, 레거시 products.php에서 CI4로 이관).
 *
 * 레거시와 같은 HTML 구조·클래스·문구를 그대로 쓴다 (화면이 바뀌지 않았다는 것을 scripts/compare-migration.sh로 확인).
 * 레거시와 다른 점은 담기 폼뿐이다: 주소가 /products/{id}/cart, 토큰이 CI4 CSRF (ADR 002: POST는 화면을 만든 쪽이 검증).
 *
 * 받는 값 (Controllers\Products::index): 레이아웃 값 + $heading, $category(['slug','name']|null), $query, $sort, $page,
 *   $total, $totalPages, $products, $deals [상품 번호 => 특가], $listUrl(array 바꿀 값): string 지금 조건의 목록 주소
 *   Task 6 스펙 필터: $filterDefinitions(필터 항목, 카테고리 없으면 빈 배열), $spec [코드 => 고른 선택지 번호 목록 | 구간 값],
 *   $facets [코드 => [선택지 번호 | 구간 값 => 개수]]
 *   Task 7 비교: $compareBox (비교함: ids, products, category) → 줄마다 "비교 담기/빼기", 아래 비교함 막대
 *
 * 스펙 필터 칸은 카테고리를 골랐을 때만 붙는다. 그 밖의 마크업은 이관 때(레거시와 같은 HTML) 그대로다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\ProductSearch;
use BuildMate\Shared\ShopFormat;

$hasFilters = $filterDefinitions !== [];
/** 숫자 구간 이름: "300mm 이하", "1,000GB 이상" (정의의 op: max = 이하, min = 이상) */
$rangeLabel = static fn (array $definition, int $bound): string
    => number_format($bound) . ($definition['unit'] ?? '') . ($definition['ranges']['op'] === 'max' ? ' 이하' : ' 이상');

/** 고른 조건 칩: [보이는 항목 이름, 값 이름, 그 조건만 뺀 목록 주소] (정의 순서대로) */
$chips = [];
foreach ($filterDefinitions as $definition) {
    $picked = $spec[$definition['code']] ?? null;
    if ($picked === null) {
        continue;
    }
    if ($definition['type'] === 'number') {
        $without = $spec;
        unset($without[$definition['code']]);
        $chips[] = [$definition['name'], $rangeLabel($definition, $picked), $listUrl(['spec' => $without, 'page' => 1])];
        continue;
    }
    foreach ($picked as $optionId) {
        $without                      = $spec;
        $without[$definition['code']] = array_values(array_diff($picked, [$optionId]));
        if ($without[$definition['code']] === []) {
            unset($without[$definition['code']]);
        }
        $chips[] = [$definition['name'], $definition['options'][$optionId], $listUrl(['spec' => $without, 'page' => 1])];
    }
}
$resetUrl = $listUrl(['spec' => [], 'page' => 1]);   // 스펙 조건만 지우고 카테고리·검색어·정렬은 유지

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

    <?php if ($hasFilters): ?>
    <div class="list-layout">
        <!-- 스펙 필터 칸 (Task 6). GET 폼이라 결과 주소를 공유·새로고침할 수 있다.
             JS가 있으면 고르는 즉시 적용(filter-form.js), 없으면 "적용" 버튼. 좁은 화면에서는 JS가 처음에 접어 둔다 -->
        <details class="filters" open>
            <summary>필터<?php if ($chips !== []): ?> <span class="filter-picked"><?= count($chips) ?>개 적용</span><?php endif; ?></summary>
            <form class="filter-form" method="get" action="/products">
                <input type="hidden" name="category" value="<?= esc($category['slug']) ?>">
                <?php if ($query !== ''): ?>
                    <input type="hidden" name="q" value="<?= esc($query) ?>">
                <?php endif; ?>
                <?php if ($sort !== 'new'): ?>
                    <input type="hidden" name="sort" value="<?= esc($sort) ?>">
                <?php endif; ?>
                <?php foreach ($filterDefinitions as $definition): ?>
                    <?php $code = $definition['code']; $counts = $facets[$code]; ?>
                    <fieldset class="facet">
                        <legend><?= esc($definition['name']) ?></legend>
                        <?php if ($definition['type'] === 'option'): ?>
                            <?php foreach ($definition['options'] as $optionId => $optionName): ?>
                                <?php
                                $checked = in_array($optionId, $spec[$code] ?? [], true);
                                // 개수 0은 골라도 결과가 없으니 누를 수 없게 (이미 고른 것은 뺄 수 있게 그대로 둔다)
                                $empty = $counts[$optionId] === 0 && ! $checked;
                                ?>
                                <label class="facet-option<?= $empty ? ' is-empty' : '' ?>">
                                    <input type="checkbox" name="spec[<?= esc($code) ?>][]" value="<?= $optionId ?>"<?= $checked ? ' checked' : '' ?><?= $empty ? ' disabled' : '' ?>>
                                    <span class="facet-name"><?= esc($optionName) ?></span>
                                    <span class="facet-count"><?= $counts[$optionId] ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <!-- 숫자 항목은 구간 하나만 (겹치는 구간이라 여러 개 고를 의미가 없다) -->
                            <label class="facet-option">
                                <input type="radio" name="spec[<?= esc($code) ?>]" value=""<?= isset($spec[$code]) ? '' : ' checked' ?>>
                                <span class="facet-name">제한 없음</span>
                            </label>
                            <?php foreach ($definition['ranges']['values'] as $bound): ?>
                                <?php $checked = ($spec[$code] ?? null) === $bound; $empty = $counts[$bound] === 0 && ! $checked; ?>
                                <label class="facet-option<?= $empty ? ' is-empty' : '' ?>">
                                    <input type="radio" name="spec[<?= esc($code) ?>]" value="<?= (int) $bound ?>"<?= $checked ? ' checked' : '' ?><?= $empty ? ' disabled' : '' ?>>
                                    <span class="facet-name"><?= esc($rangeLabel($definition, $bound)) ?></span>
                                    <span class="facet-count"><?= $counts[$bound] ?></span>
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </fieldset>
                <?php endforeach; ?>
                <button class="btn small filter-apply" type="submit">적용</button>
            </form>
        </details>
        <script src="/assets/js/filter-form.js?v=<?= esc((string) filemtime(ROOTPATH . '../legacy/public/assets/js/filter-form.js'), 'attr') ?>" defer></script>

        <div class="list-main">
            <?php if ($chips !== []): ?>
                <!-- 고른 조건: 칩을 누르면 그 조건만 빠진다 -->
                <div class="filter-chips">
                    <?php foreach ($chips as [$chipAttribute, $chipValue, $chipUrl]): ?>
                        <a class="filter-chip" href="<?= esc($chipUrl) ?>" aria-label="<?= esc("{$chipAttribute} {$chipValue} 조건 빼기") ?>"><span class="chip-attr"><?= esc($chipAttribute) ?></span> <?= esc($chipValue) ?> <span class="chip-x" aria-hidden="true">×</span></a>
                    <?php endforeach; ?>
                    <a class="filter-reset" href="<?= esc($resetUrl) ?>">필터 초기화</a>
                </div>
            <?php endif; ?>
    <?php endif; ?>

    <?php if ($products === []): ?>
        <section class="empty">
            <?php if ($total === 0 && $chips !== []): ?>
                <p>고른 조건에 맞는 상품이 없습니다. 조건을 하나씩 빼 보세요.</p>
                <a class="btn ghost" href="<?= esc($resetUrl) ?>">필터 초기화</a>
            <?php elseif ($total === 0 && $query !== ''): ?>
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
                <div class="row" id="p<?= (int) $product['id'] ?>">
                    <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($product['category_slug']) ?>"/></svg></div>
                    <div>
                        <div class="brand"><?= esc($product['brand']) ?></div>
                        <a class="name" href="/products/<?= (int) $product['id'] ?>"><?= esc($product['name']) ?></a>
                        <div><span class="stock<?= $stockClass !== '' ? ' ' . $stockClass : '' ?>"><?= esc($stockText) ?></span></div>
                    </div>
                    <?= ShopFormat::priceHtml((int) $product['price'], $deals[(int) $product['id']] ?? null, 'p') ?>
                    <!-- 담기(또는 품절) 다음에 비교 담기 (Task 7). 담기 폼이 먼저여야 이관 비교 스크립트가 보는 값이 그대로다 -->
                    <div class="row-actions">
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
                    <?php
                    // 줄마다 부르는 조각은 view() 대신 include: view()는 부를 때마다 파일을 찾아 20줄이면 목록이 0.07초 느려진다 (12단계 Task 2에서 측정)
                    $compareProduct = $product;
                    $compareIds     = $compareBox['ids'];
                    $compareReturn  = $listUrl([]);
                    include APPPATH . 'Views/compare/_toggle.php';
                    ?>
                    </div>
                    <!-- 하트 (12단계 Task 2): 순서는 맨 뒤, 자리는 CSS로 그림 위. 이관 비교가 각 줄의 첫 버튼을 담기로 읽는다 -->
                    <?php
                    $wishProduct = $product;
                    $wished      = in_array((int) $product['id'], $wishedIds, true);
                    $wishReturn  = $listUrl([]);
                    $wishClass   = 'wish-toggle';
                    include APPPATH . 'Views/wishlist/_toggle.php';
                    ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?= view('_pager', ['page' => $page, 'pages' => $totalPages, 'url' => static fn (int $n): string => $listUrl(['page' => $n]), 'label' => '페이지']) /* 10개 묶음 (6단계) */ ?>

    <?php if ($hasFilters): ?>
        </div>
    </div>
    <?php endif; ?>

    <?= view('compare/_bar', ['compareBox' => $compareBox]) /* 비교함 막대 (Task 7, 비교함이 비면 없음) */ ?>
</main>
<?php $this->endSection(); ?>
