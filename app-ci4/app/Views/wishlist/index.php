<?php
/**
 * 찜한 상품 화면 (12단계 Task 2). 컨트롤러: App\Controllers\Wishlist::index
 *
 * 상품 목록과 같은 줄 모양(.row)을 쓴다. 가격·재고는 찜할 때가 아니라 지금 값이다.
 *
 * @var \CodeIgniter\View\View $this
 * @var list<array<string, mixed>> $items 이 쪽의 상품 (판매 중지 포함, status)
 * @var int                        $total 찜한 상품 전체 수
 * @var int                        $page
 * @var int                        $pages
 * @var array<int, array>          $deals 상품 번호 → 진행 중인 특가
 */
use BuildMate\Shared\ShopFormat;

$pageUrl = static fn (int $n): string => $n === 1 ? '/wishlist' : "/wishlist?page={$n}";
?>
<?= $this->extend('layouts/shop') ?>

<?= $this->section('content') ?>
<main class="wrap">
    <div class="list-head">
        <h1>찜한 상품 <span class="total"><?= $total ?>개</span></h1>
    </div>

    <?php if ($items === []): ?>
        <section class="empty">
            <p>찜한 상품이 없습니다. 마음에 드는 부품의 하트를 누르면 여기에 모입니다.</p>
            <a class="btn" href="/products">상품 보러 가기</a>
        </section>
    <?php else: ?>
        <div class="rows">
            <?php foreach ($items as $item): ?>
                <?php
                $id     = (int) $item['id'];
                $onSale = $item['status'] === 'on_sale';
                [$stockClass, $stockText] = $onSale ? ShopFormat::stockStatus((int) $item['stock']) : ['out', '판매 중지'];
                ?>
                <div class="row">
                    <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($item['category_slug']) ?>"/></svg></div>
                    <div>
                        <div class="brand"><?= esc($item['brand']) ?></div>
                        <?php if ($onSale): ?>
                            <a class="name" href="/products/<?= $id ?>"><?= esc($item['name']) ?></a>
                        <?php else: ?>
                            <!-- 판매 중지 상품은 상세가 404라 링크를 걸지 않는다 (장바구니와 같음) -->
                            <span class="name"><?= esc($item['name']) ?></span>
                        <?php endif; ?>
                        <div><span class="stock<?= $stockClass !== '' ? ' ' . $stockClass : '' ?>"><?= esc($stockText) ?></span></div>
                    </div>
                    <?php if ($onSale): ?>
                        <?= ShopFormat::priceHtml((int) $item['price'], $deals[$id] ?? null, 'p') ?>
                    <?php else: ?>
                        <span></span>
                    <?php endif; ?>
                    <div class="row-actions">
                        <?php if ($onSale && (int) $item['stock'] > 0): ?>
                            <form method="post" action="/products/<?= $id ?>/cart">
                                <?= csrf_field() ?>
                                <input type="hidden" name="quantity" value="1">
                                <input type="hidden" name="return" value="<?= esc($pageUrl($page)) ?>">
                                <button class="btn ghost small" type="submit" aria-label="<?= esc($item['name']) ?> 장바구니에 담기">담기</button>
                            </form>
                        <?php elseif ($onSale): ?>
                            <button class="btn ghost small" type="button" disabled>품절</button>
                        <?php endif; ?>
                        <form method="post" action="/products/<?= $id ?>/wish">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="remove">
                            <input type="hidden" name="return" value="<?= esc($pageUrl($page)) ?>">
                            <button class="btn ghost small" type="submit" aria-label="<?= esc($item['name']) ?> 찜 빼기">찜 빼기</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?= view('_pager', ['page' => $page, 'pages' => $pages, 'url' => $pageUrl, 'label' => '찜한 상품 페이지']) ?>
    <?php endif; ?>
</main>
<?= $this->endSection() ?>
