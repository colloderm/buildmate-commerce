<?php
/**
 * 상품 비교 화면 (5단계 Task 7, 설계 5.2). 처음부터 CI4 화면이라 레거시와 맞출 마크업은 없다. 공통 쇼핑몰 레이아웃을 쓴다.
 *
 * 열 = 상품(담은 순서, 최대 4), 줄 = 스펙 항목(카테고리 항목 순서). 값이 서로 다른 줄은 강조하고 "다름"을 글로도 적는다
 * (색만으로 알리지 않는다). 같은 값 줄은 흐리게 두어 눈이 차이로 가게 한다. 모바일은 표를 옆으로 밀고 항목 이름 열은 고정.
 *
 * 받는 값 (Controllers\Compare::index): 레이아웃 값 + $box (ids, products, category), $rows (CompareList::rows),
 *   $deals [상품 번호 => 특가]
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\CompareList;
use BuildMate\Shared\ShopFormat;

$products = $box['products'];

$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap compare-page">
    <div class="crumb"><a href="/">홈</a> &gt; 상품 비교</div>

    <div class="list-head">
        <div>
            <h1>상품 비교<?php if ($products !== []): ?> <span class="total"><?= esc($box['category']['name']) ?> <?= count($products) ?>개 · 최대 <?= CompareList::MAX ?>개</span><?php endif; ?></h1>
        </div>
        <?php if ($products !== []): ?>
            <!-- 다른 카테고리를 비교하려면 먼저 비운다 -->
            <form method="post" action="/compare/clear">
                <?= csrf_field() ?>
                <button class="btn ghost small" type="submit">비교함 비우기</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($products === []): ?>
        <section class="empty">
            <p>비교할 상품이 없습니다. 상품 목록이나 상세에서 "비교 담기"를 누르면 같은 카테고리 상품을 <?= CompareList::MAX ?>개까지 나란히 볼 수 있습니다.</p>
            <a class="btn ghost" href="/products">상품 보러 가기</a>
        </section>
    <?php else: ?>
        <?php if (count($products) === 1): ?>
            <p class="compare-hint">1개 더 담으면 나란히 비교할 수 있습니다. <a href="/products?category=<?= esc($box['category']['slug']) ?>"><?= esc($box['category']['name']) ?> 더 보기</a></p>
        <?php else: ?>
            <p class="compare-hint">금색 표시와 "다름"이 붙은 줄은 상품마다 값이 다른 항목입니다.</p>
        <?php endif; ?>

        <!-- 넓은 표는 이 칸 안에서 옆으로 민다 (키보드로도 밀 수 있게 tabindex) -->
        <div class="compare-scroll" role="region" aria-label="비교표" tabindex="0">
            <table class="compare-table">
                <thead>
                    <tr>
                        <td class="compare-corner"></td>
                        <?php foreach ($products as $product): ?>
                            <?php [$stockClass, $stockText] = ShopFormat::stockStatus((int) $product['stock']); ?>
                            <th scope="col" class="compare-product">
                                <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($product['category_slug']) ?>"/></svg></div>
                                <div class="brand"><?= esc($product['brand']) ?></div>
                                <a class="name" href="/products/<?= (int) $product['id'] ?>"><?= esc($product['name']) ?></a>
                                <?= ShopFormat::priceHtml((int) $product['price'], $deals[(int) $product['id']] ?? null, 'p') ?>
                                <span class="stock<?= $stockClass !== '' ? ' ' . $stockClass : '' ?>"><?= esc($stockText) ?></span>
                                <div class="compare-actions">
                                    <?php if ((int) $product['stock'] > 0): ?>
                                        <!-- 1개 담기. 담은 뒤 비교 화면으로 돌아온다 (비로그인이면 로그인 뒤 여기로) -->
                                        <form method="post" action="/products/<?= (int) $product['id'] ?>/cart">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="quantity" value="1">
                                            <input type="hidden" name="return" value="/compare">
                                            <button class="btn small" type="submit" aria-label="<?= esc($product['name']) ?> 장바구니에 담기">담기</button>
                                        </form>
                                    <?php else: ?>
                                        <button class="btn ghost small" type="button" disabled>품절</button>
                                    <?php endif; ?>
                                    <form method="post" action="/compare/remove">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="product" value="<?= (int) $product['id'] ?>">
                                        <input type="hidden" name="return" value="/compare">
                                        <button class="btn ghost small" type="submit" aria-label="<?= esc($product['name']) ?> 비교함에서 빼기">빼기</button>
                                    </form>
                                </div>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr<?= $row['differs'] ? ' class="is-diff"' : '' ?>>
                            <th scope="row"><?= esc($row['name']) ?><?php if ($row['differs']): ?> <span class="diff-mark">다름</span><?php endif; ?></th>
                            <?php foreach ($row['values'] as $value): ?>
                                <?php if ($value === null): ?>
                                    <td class="is-missing">정보 없음</td>
                                <?php else: ?>
                                    <td><?= esc($value) ?></td>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($rows === []): ?>
            <p class="compare-hint">이 상품들에는 아직 입력된 스펙이 없습니다.</p>
        <?php endif; ?>
        <p class="specs-note">스펙은 시뮬레이션 값입니다. 실제 제품과 다를 수 있습니다.</p>
    <?php endif; ?>
</main>
<?php $this->endSection(); ?>
