<?php
/**
 * 레거시 상품 상세 (2단계 Task 4). 주소: /products/{id} (nginx가 product.php?id={id}로 연결)
 *
 * 판매 중(on_sale)인 상품만 보여 준다. 숨김 상품과 없는 번호는 같은 404 문구로 답한다.
 * "판매 중지된 상품"이라고 따로 알려 주면, 번호를 하나씩 넣어 보며 숨겨 둔 상품이 있는지 알아낼 수 있다.
 *
 * 수량 선택·"장바구니 담기"는 장바구니가 생기는 Task 6에서 추가한다 (동작하지 않는 버튼을 미리 만들지 않음).
 * 5단계에서 CI4로 이관할 대상이다 (scripts/check-legacy-shop.sh 22~26단계가 지금 동작의 기록).
 */
require_once __DIR__ . '/../inc/bootstrap.php';

// 정수가 아니거나(abc, 너무 큰 수) 1보다 작으면 조회하지 않고 404
$id = get_int('id', 0);
if ($id < 1) {
    not_found('찾는 상품이 없습니다.');
}

$stmt = db()->prepare(
    "SELECT p.id, p.name, p.brand, p.price, p.stock, p.description,
            c.slug AS category_slug, c.name AS category_name
       FROM products p
       JOIN categories c ON c.id = p.category_id
      WHERE p.id = ? AND p.status = 'on_sale'"
);
$stmt->execute([$id]);
$product = $stmt->fetch();

if ($product === false) {
    not_found('찾는 상품이 없습니다.');
}

[$stock_class, $stock_text] = stock_status((int) $product['stock']);

$page_title       = $product['name'];
$current_category = $product['category_slug'];   // 카테고리 메뉴에서 이 상품의 카테고리를 강조
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <div class="crumb"><a href="/">홈</a> &gt; <a href="/products?category=<?= e($product['category_slug']) ?>"><?= e($product['category_name']) ?></a></div>

    <div class="detail">
        <!-- 상품 사진이 없으므로 카테고리 아이콘을 보여 준다 -->
        <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= e($product['category_slug']) ?>"/></svg></div>

        <div class="buy">
            <div class="brand"><?= e($product['brand']) ?></div>
            <h1><?= e($product['name']) ?></h1>
            <p class="price"><?= format_price((int) $product['price']) ?><small>원</small></p>
            <span class="stock<?= $stock_class !== '' ? ' ' . $stock_class : '' ?>"><?= e($stock_text) ?></span>
        </div>
    </div>

    <?php if ($product['description'] !== null && $product['description'] !== ''): ?>
        <section class="desc">
            <h2>상품 설명</h2>
            <!-- 줄바꿈은 살리되, 내용은 이스케이프해서 HTML로 해석되지 않게 한다 -->
            <p><?= nl2br(e($product['description'])) ?></p>
        </section>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
