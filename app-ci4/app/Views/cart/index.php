<?php
/**
 * 장바구니 화면 (10단계 Task 2). 컨트롤러: App\Controllers\Cart::index
 *
 * 레거시 cart.php와 같은 HTML이다 (shop.css 그대로, 디자인 변경 없음). 같은지는 scripts/compare-migration.sh의 cart 묶음이 확인한다.
 * 레거시와 다른 것은 CSRF 칸 이름뿐이다 (_csrf → csrf_field()).
 *
 * @var \CodeIgniter\View\View $this
 * @var list<array<string, mixed>> $items     Checkout::cartLines 줄 + line_total(줄 금액), limit(수량 칸 최대값)
 * @var int                        $total     주문할 수 있는 상품의 합계
 * @var int                        $orderable 주문할 수 있는 상품 종류 수
 */
use BuildMate\Shared\ShopFormat;

?>
<?= $this->extend('layouts/shop') ?>

<?= $this->section('content') ?>
<main class="wrap">
    <div class="list-head">
        <h1>장바구니 <span class="total">상품 <?= count($items) ?>종</span></h1>
    </div>

    <?php if ($items === []): ?>
        <section class="empty">
            <p>장바구니가 비어 있습니다. 상품을 둘러보고 담아 보세요.</p>
            <a class="btn" href="/products">상품 보러 가기</a>
        </section>
    <?php else: ?>
        <div class="cart">
            <div class="rows cart-rows">
                <?php foreach ($items as $item): ?>
                    <div class="cart-row<?= $item['issue'] !== null ? ' is-blocked' : '' ?>">
                        <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($item['category_slug']) ?>"/></svg></div>

                        <div class="cart-info">
                            <div class="brand"><?= esc($item['brand']) ?></div>
                            <?php if ($item['status'] === 'on_sale'): ?>
                                <a class="name" href="/products/<?= (int) $item['product_id'] ?>"><?= esc($item['name']) ?></a>
                            <?php else: ?>
                                <!-- 판매 중지 상품은 상세가 404라 링크를 걸지 않는다 -->
                                <span class="name"><?= esc($item['name']) ?></span>
                            <?php endif; ?>
                            <?php if ($item['deal'] === null): ?>
                                <div class="unit-price"><?= ShopFormat::price((int) $item['price']) ?>원</div>
                            <?php else: ?>
                                <?= ShopFormat::priceHtml((int) $item['price'], $item['deal'], 'div') ?>
                            <?php endif; ?>
                            <?php if ($item['issue'] !== null): ?>
                                <p class="cart-issue"><?= esc($item['issue']) ?></p>
                            <?php endif; ?>
                        </div>

                        <form class="cart-qty" method="post" action="/cart.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                            <label class="sr-only" for="qty-<?= (int) $item['id'] ?>">수량</label>
                            <input id="qty-<?= (int) $item['id'] ?>" class="qty-input" type="number" name="quantity"
                                   value="<?= (int) $item['quantity'] ?>" min="1" max="<?= (int) $item['limit'] ?>">
                            <button class="btn ghost small" type="submit">변경</button>
                        </form>

                        <p class="line-total"><?= ShopFormat::price($item['line_total']) ?><small>원</small></p>

                        <form method="post" action="/cart.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                            <button class="text-button" type="submit">빼기</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>

            <aside class="cart-summary" aria-label="합계">
                <p class="summary-line">주문할 수 있는 상품 <?= (int) $orderable ?>종</p>
                <p class="summary-total">합계 <strong class="cart-total"><?= ShopFormat::price($total) ?><small>원</small></strong></p>
                <?php if ($orderable > 0): ?>
                    <!-- 주문서를 여는 순간 재고를 30분 잡아 두므로, 그 사실을 미리 알려 준다 -->
                    <a class="btn pay" href="/checkout">주문하기</a>
                    <p class="summary-note">주문서를 열면 담은 상품의 재고를 30분 동안 잡아 둡니다.</p>
                <?php else: ?>
                    <p class="summary-note">지금 주문할 수 있는 상품이 없습니다. 위 안내에 따라 장바구니를 정리해 주세요.</p>
                <?php endif; ?>
            </aside>
        </div>
    <?php endif; ?>
</main>
<?= $this->endSection() ?>
