<?php
/**
 * 레거시 메인 페이지 (2단계 Task 2).
 *
 * - 카테고리 슬롯 7개: 메인보드 확장 슬롯 모양의 카테고리 바로가기 + 판매 중 상품 수
 * - 새로 들어온 부품 8개: 판매 중 상품을 들어온 순서(created_at) 최신순으로
 * 베스트·특가는 판매 데이터가 생기는 3단계 이후에 추가한다 (없는 데이터를 꾸며 보여 주지 않음).
 */
require_once __DIR__ . '/../inc/bootstrap.php';

// 사용자 입력이 들어가지 않는 고정 SQL. 숨김 상품은 제외하고, 같은 시각이면 번호가 큰(나중에 등록된) 순서
$new_products = db()->query(
    "SELECT p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug
       FROM products p
       JOIN categories c ON c.id = p.category_id
      WHERE p.status = 'on_sale'
      ORDER BY p.created_at DESC, p.id DESC
      LIMIT 8"
)->fetchAll();

$page_title = null;   // 메인은 문서 제목을 "BuildMate"만 쓴다
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <section class="hero">
        <h1>조립할 부품을 종류별로 골라 보세요</h1>
        <p>CPU부터 케이스까지 BuildMate가 직접 들여와 판매합니다. 가격과 재고를 바로 비교할 수 있습니다.</p>

        <div class="slots">
            <?php foreach (categories() as $category): ?>
                <a class="slot" href="/products?category=<?= e($category['slug']) ?>">
                    <svg aria-hidden="true"><use href="#i-<?= e($category['slug']) ?>"/></svg>
                    <span class="name"><?= e($category['name']) ?></span>
                    <span class="count">상품 <?= (int) $category['product_count'] ?>개</span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="section-title">
        <h2>새로 들어온 부품</h2>
        <a href="/products">전체 보기</a>
    </div>

    <div class="grid">
        <?php foreach ($new_products as $product): ?>
            <?php [$stock_class, $stock_text] = stock_status((int) $product['stock']); ?>
            <a class="card" href="/products/<?= (int) $product['id'] ?>">
                <!-- 상품 사진이 없으므로 카테고리 아이콘을 보여 준다 -->
                <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= e($product['category_slug']) ?>"/></svg></div>
                <div class="card-body">
                    <span class="brand"><?= e($product['brand']) ?></span>
                    <span class="card-name"><?= e($product['name']) ?></span>
                    <span class="stock<?= $stock_class !== '' ? ' ' . $stock_class : '' ?>"><?= e($stock_text) ?></span>
                    <span class="price"><?= format_price((int) $product['price']) ?><small>원</small></span>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
