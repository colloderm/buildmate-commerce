<?php
/**
 * 레거시 상품 상세 (2단계 Task 4). 주소: /products/{id} (nginx가 product.php?id={id}로 연결)
 *
 * 판매 중(on_sale)인 상품만 보여 준다. 숨김 상품과 없는 번호는 같은 404 문구로 답한다.
 * "판매 중지된 상품"이라고 따로 알려 주면, 번호를 하나씩 넣어 보며 숨겨 둔 상품이 있는지 알아낼 수 있다.
 *
 * 수량 선택·"장바구니 담기"는 Task 6에서 추가했다. 수량 한도는 min(99, 재고), 품절이면 버튼을 비활성으로 보여 준다.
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

// 특가 중이면 특가 가격, 수량은 1개까지 (3단계 Task 6. 진짜 검사는 cart_add.php와 주문서가 한다)
$deal    = deals()->active([(int) $product['id']])[(int) $product['id']] ?? null;
$max_qty = min($deal === null ? MAX_CART_QTY : \BuildMate\Shared\SpecialDeals::MAX_PER_MEMBER, (int) $product['stock']);

// 리뷰 (3단계 Task 8): 숨기지 않은 리뷰의 수·평균과 최근 20건, 그 사진들. 관리자 답변(4단계 Task 10)도 함께 읽는다
$stmt = db()->prepare('SELECT COUNT(*) AS total, AVG(rating) AS average FROM reviews WHERE product_id = ? AND is_hidden = 0');
$stmt->execute([$product['id']]);
$review_stats = $stmt->fetch();

// shortcut: 최근 20건만 보여 준다(쪽 나누기 없음). 리뷰가 많은 상품이 생기면 목록 화면처럼 page를 붙인다
$stmt = db()->prepare(
    'SELECT r.id, r.rating, r.content, r.created_at, r.reply, r.replied_at, m.name
       FROM reviews r
       JOIN members m ON m.id = r.member_id
      WHERE r.product_id = ? AND r.is_hidden = 0
      ORDER BY r.created_at DESC, r.id DESC
      LIMIT 20'
);
$stmt->execute([$product['id']]);
$reviews = $stmt->fetchAll();

$review_photos = [];   // 리뷰 번호 → 사진 번호 목록
if ($reviews !== []) {
    $ids  = array_column($reviews, 'id');
    $stmt = db()->prepare(
        'SELECT id, review_id FROM review_photos WHERE review_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY review_id, sort_order'
    );
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $photo) {
        $review_photos[$photo['review_id']][] = (int) $photo['id'];
    }
}

/** 별점을 슬롯 접점 5개로 그린다 (채운 접점 = 점수). 화면 읽기 프로그램에는 글로 알려 준다 */
function rating_pins(float $score, string $label): string
{
    $filled = (int) round($score);
    $pins   = '';
    for ($i = 1; $i <= 5; $i++) {
        $pins .= '<span class="' . ($i <= $filled ? 'is-on' : '') . '"></span>';
    }

    return '<span class="pins" role="img" aria-label="' . e($label) . '">' . $pins . '</span>';
}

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
            <?= price_html((int) $product['price'], $deal, 'p') ?>
            <?php if ($deal !== null): ?>
                <p class="deal-rule">특가 상품은 한 사람이 1개만 살 수 있습니다.</p>
            <?php endif; ?>
            <span class="stock<?= $stock_class !== '' ? ' ' . $stock_class : '' ?>"><?= e($stock_text) ?></span>

            <?php if ((int) $product['stock'] > 0): ?>
                <!-- 장바구니 담기 (2단계 Task 6). 비로그인이면 cart_add.php가 로그인 화면으로 보내고, 로그인 후 이 페이지로 돌아온다 -->
                <form class="buy-box" method="post" action="/cart_add.php">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                    <input type="hidden" name="return" value="/products/<?= (int) $product['id'] ?>">
                    <label for="quantity">수량</label>
                    <!-- 한도는 화면에서도 알려 주지만, 진짜 검사는 서버(cart_add.php)가 한다 -->
                    <input id="quantity" class="qty-input" type="number" name="quantity" value="1" min="1" max="<?= $max_qty ?>" required>
                    <button class="btn" type="submit">장바구니 담기</button>
                </form>
            <?php else: ?>
                <div class="buy-box">
                    <button class="btn" type="button" disabled>품절</button>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($product['description'] !== null && $product['description'] !== ''): ?>
        <section class="desc">
            <h2>상품 설명</h2>
            <!-- 줄바꿈은 살리되, 내용은 이스케이프해서 HTML로 해석되지 않게 한다 -->
            <p><?= nl2br(e($product['description'])) ?></p>
        </section>
    <?php endif; ?>

    <!-- 리뷰 (3단계 Task 8). 쓰기는 구매 확정한 고객만, 주문 상세의 "리뷰 쓰기"에서. 작성자 이름은 첫 글자만 보인다 -->
    <section class="reviews" id="reviews" aria-labelledby="reviews-title">
        <div class="reviews-head">
            <h2 id="reviews-title">리뷰 <span class="total"><?= (int) $review_stats['total'] ?></span></h2>
            <?php if ((int) $review_stats['total'] > 0): ?>
                <?php $average = number_format((float) $review_stats['average'], 1); ?>
                <p class="reviews-average"><strong><?= e($average) ?></strong><?= rating_pins((float) $review_stats['average'], "평균 별점 5점 중 {$average}점") ?></p>
            <?php endif; ?>
        </div>

        <?php if ($reviews === []): ?>
            <p class="reviews-empty">아직 리뷰가 없습니다. 이 상품을 사고 구매를 확정하면 주문 상세에서 리뷰를 쓸 수 있습니다.</p>
        <?php else: ?>
            <ul class="review-list">
                <?php foreach ($reviews as $review): ?>
                    <li class="review">
                        <p class="review-meta">
                            <?= rating_pins((float) $review['rating'], "별점 5점 중 {$review['rating']}점") ?>
                            <span class="review-score"><?= (int) $review['rating'] ?>점</span>
                            <span><?= e(mb_substr($review['name'], 0, 1)) ?>**</span>
                            <span><?= e(date('Y.m.d', strtotime($review['created_at']))) ?></span>
                        </p>
                        <p class="review-text"><?= nl2br(e($review['content'])) ?></p>
                        <?php if (isset($review_photos[$review['id']])): ?>
                            <div class="review-photos">
                                <?php foreach ($review_photos[$review['id']] as $n => $photo_id): ?>
                                    <a href="/review_photo.php?id=<?= $photo_id ?>" target="_blank" rel="noopener">
                                        <img src="/review_photo.php?id=<?= $photo_id ?>" alt="리뷰 사진 <?= $n + 1 ?>" width="88" height="88" loading="lazy">
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($review['reply'] !== null): ?>
                            <!-- 관리자 답변 (4단계 Task 10). 고객 리뷰 아래에 들여 쓴다. 답변도 이스케이프 + 줄바꿈만 -->
                            <div class="review-reply">
                                <p class="review-reply-head">BuildMate 답변 <span><?= e(date('Y.m.d', strtotime($review['replied_at']))) ?></span></p>
                                <p><?= nl2br(e($review['reply'])) ?></p>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="reviews-note">구매를 확정한 고객만 리뷰를 쓸 수 있습니다.</p>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
