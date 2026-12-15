<?php
/**
 * 레거시 메인 페이지 (2단계 Task 2).
 *
 * - 카테고리 슬롯 7개: 메인보드 확장 슬롯 모양의 카테고리 바로가기 + 판매 중 상품 수
 * - 진행 중인 특가 (3단계 Task 6): 특가가 있을 때만 보인다. 가격·기간 판단은 공용 SpecialDeals (주문서와 같은 규칙)
 * - 새로 들어온 부품 8개: 판매 중 상품을 들어온 순서(created_at) 최신순으로
 * - 베스트 4개 (12단계 Task 1): 최근 30일에 많이 팔린 순. 순위는 CI4 명령(spark stats:rollup, 매일 새벽)이 best_sellers 표에
 *   계산해 두고 여기서는 읽기만 한다. 4개가 안 되면 구역을 숨긴다 (없는 데이터를 꾸며 보여 주지 않음)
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

// 베스트 (12단계 Task 1). 표에는 40개가 있고, 그사이 숨긴 상품을 빼고 앞 4개만 쓴다 → 카드 한 줄. 품절은 품절이라고 보여 준다
$best_products = db()->query(
    "SELECT p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug
       FROM best_sellers b
       JOIN products p ON p.id = b.product_id
       JOIN categories c ON c.id = p.category_id
      WHERE p.status = 'on_sale'
      ORDER BY b.quantity DESC, b.product_id
      LIMIT 4"
)->fetchAll();
if (count($best_products) < 4) {
    $best_products = [];
}

// 진행 중인 특가 상품. 물음표 개수만 만들고 상품 번호는 바인딩한다
$deals         = deals()->active();
$deal_products = [];
if ($deals !== []) {
    $stmt = db()->prepare(
        "SELECT p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug
           FROM products p
           JOIN categories c ON c.id = p.category_id
          WHERE p.status = 'on_sale' AND p.id IN (" . implode(',', array_fill(0, count($deals), '?')) . ')
          ORDER BY p.id'
    );
    $stmt->execute(array_keys($deals));
    $deal_products = $stmt->fetchAll();
}
// 베스트·새로 들어온 부품 중 특가인 것도 특가 가격으로 보여 준다 (주문서 금액과 같게)
$card_deals = deals()->active(array_map('intval', array_column(array_merge($best_products, $new_products), 'id')));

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

    <?php if ($deal_products !== []): ?>
        <!-- data-deal-section·data-deal-card: 남은 시간이 0이 되면 deal-countdown.js가 카드를, 다 끝나면 구역째 지운다 -->
        <div data-deal-section>
        <div class="section-title">
            <h2>진행 중인 특가</h2>
            <span class="section-note">한 사람이 1개씩 살 수 있습니다 (시뮬레이션 특가)</span>
        </div>
        <div class="grid">
            <?php foreach ($deal_products as $product): ?>
                <?php [$stock_class, $stock_text] = stock_status((int) $product['stock']); ?>
                <a class="card is-deal" data-deal-card href="/products/<?= (int) $product['id'] ?>">
                    <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= e($product['category_slug']) ?>"/></svg></div>
                    <div class="card-body">
                        <span class="brand"><?= e($product['brand']) ?></span>
                        <span class="card-name"><?= e($product['name']) ?></span>
                        <span class="stock<?= $stock_class !== '' ? ' ' . $stock_class : '' ?>"><?= e($stock_text) ?></span>
                        <?= price_html((int) $product['price'], $deals[(int) $product['id']]) ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
        </div>
    <?php endif; ?>

    <?php if ($best_products !== []): ?>
        <div class="section-title">
            <h2>베스트</h2>
            <span class="section-note">최근 30일 판매 순위 (시뮬레이션 주문)</span>
        </div>
        <div class="grid">
            <?php foreach ($best_products as $index => $product): ?>
                <?php [$stock_class, $stock_text] = stock_status((int) $product['stock']); ?>
                <a class="card is-best" href="/products/<?= (int) $product['id'] ?>">
                    <div class="thumb"><span class="rank"><?= $index + 1 ?>위</span><svg aria-hidden="true"><use href="#i-<?= e($product['category_slug']) ?>"/></svg></div>
                    <div class="card-body">
                        <span class="brand"><?= e($product['brand']) ?></span>
                        <span class="card-name"><?= e($product['name']) ?></span>
                        <span class="stock<?= $stock_class !== '' ? ' ' . $stock_class : '' ?>"><?= e($stock_text) ?></span>
                        <?= price_html((int) $product['price'], $card_deals[(int) $product['id']] ?? null) ?>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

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
                    <?= price_html((int) $product['price'], $card_deals[(int) $product['id']] ?? null) ?>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
