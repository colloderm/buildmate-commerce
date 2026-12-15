<?php
/**
 * 상품 상세 화면 (5단계 Task 5, 레거시 product.php에서 CI4로 이관 + 스펙표).
 *
 * 레거시와 같은 HTML 구조·클래스·문구를 그대로 쓴다 (scripts/compare-migration.sh detail로 이관 전후 비교).
 * 레거시와 다른 점: 담기 폼의 주소(/products/{id}/cart)·토큰(CI4 CSRF, ADR 002), 그리고 새로 붙인 스펙표.
 * 리뷰 사진은 레거시 /review_photo.php, 리뷰 쓰기는 레거시 review_write.php(주문 상세에서) 그대로다.
 *
 * 받는 값 (Controllers\Products::show): 레이아웃 값 + $product, $deal(특가|null), $maxQuantity,
 *   $reviewTotal, $reviewAverage, $reviews(한 쪽 20건), $reviewPage, $reviewPages, $pageUrls [구역 => fn(쪽): 주소] (9단계 Task 3), $reviewPhotos [리뷰 번호 => 사진 번호 목록], $reviewWritten (방금 리뷰를 쓰고 돌아왔나), $specs [묶음 이름(주요 스펙|상세 스펙) => [[항목 이름, 값 글자], …]] (빈 묶음 없음)
 *   Task 7: $compareBox (비교함) → 아래 비교함 막대 (상세의 "비교 담기" 버튼은 8단계에서 뺌)
 *   8단계 Task 2: $priceSeries (PriceHistory::series, 가격 변동 구역 products/_price_history)
 * 변수 이름은 레이아웃($member, $categories, $category …)과 겹치지 않게 짓는다 (Task 4의 $notice 충돌 참고)
 *
 * @var \CodeIgniter\View\View $this
 */

use BuildMate\Shared\ShopFormat;

/** 별점을 슬롯 접점 5개로 그린다 (채운 접점 = 점수). 화면 읽기 프로그램에는 글로 알려 준다. 레거시 rating_pins와 같은 마크업 */
$ratingPins = static function (float $score, string $label): string {
    $pins = '';
    for ($i = 1; $i <= 5; $i++) {
        $pins .= '<span class="' . ($i <= (int) round($score) ? 'is-on' : '') . '"></span>';
    }

    return '<span class="pins" role="img" aria-label="' . esc($label) . '">' . $pins . '</span>';
};

[$stockClass, $stockText] = ShopFormat::stockStatus((int) $product['stock']);

$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap">
    <div class="crumb"><a href="/">홈</a> &gt; <a href="/products?category=<?= esc($product['category_slug']) ?>"><?= esc($product['category_name']) ?></a></div>

    <div class="detail">
        <!-- 상품 사진이 없으므로 카테고리 아이콘을 보여 준다 -->
        <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($product['category_slug']) ?>"/></svg></div>

        <div class="buy">
            <div class="brand"><?= esc($product['brand']) ?></div>
            <h1><?= esc($product['name']) ?></h1>
            <?= ShopFormat::priceHtml((int) $product['price'], $deal, 'p') ?>
            <?php if ($deal !== null): ?>
                <p class="deal-rule">특가 상품은 한 사람이 1개만 살 수 있습니다.</p>
            <?php endif; ?>
            <span class="stock<?= $stockClass !== '' ? ' ' . $stockClass : '' ?>"><?= esc($stockText) ?></span>

            <!-- 하트 · 수량 · 담기 한 줄 (12단계 Task 2). 폼 안에 폼을 넣을 수 없어 찜 폼과 담기 폼을 나란히 둔다 -->
            <div class="buy-row">
                <?= view('wishlist/_toggle', ['wishProduct' => $product, 'wished' => $wished, 'wishReturn' => '/products/' . (int) $product['id'], 'wishClass' => 'btn ghost wish-button']) ?>
                <?php if ((int) $product['stock'] > 0): ?>
                    <!-- 장바구니 담기. 비로그인이면 로그인 화면으로 가고, 로그인 후 이 페이지로 돌아온다 -->
                    <form class="buy-box" method="post" action="/products/<?= (int) $product['id'] ?>/cart">
                        <?= csrf_field() ?>
                        <input type="hidden" name="return" value="/products/<?= (int) $product['id'] ?>">
                        <label for="quantity">수량</label>
                        <!-- 한도는 화면에서도 알려 주지만, 진짜 검사는 서버(Cart)가 한다 -->
                        <input id="quantity" class="qty-input" type="number" name="quantity" value="1" min="1" max="<?= (int) $maxQuantity ?>" required>
                        <button class="btn" type="submit">장바구니 담기</button>
                    </form>
                <?php else: ?>
                    <div class="buy-box">
                        <button class="btn" type="button" disabled>품절</button>
                    </div>
                <?php endif; ?>
            </div>
            <!-- 비교 담기 버튼은 두지 않는다 (사용자 결정 2026-12-13): 담기는 목록에서, 아래 비교함 막대는 그대로 -->
        </div>
    </div>

    <?= $this->include('products/_price_history') ?>

    <?php if ($specs !== []): ?>
        <!-- 스펙표 (5단계 Task 5). 부품은 스펙으로 고르므로 설명보다 위에. 값이 있는 항목만 (관리자 스펙 입력, Task 2) -->
        <section class="specs" aria-labelledby="specs-title">
            <h2 id="specs-title">스펙</h2>
            <!-- 8단계 Task 4: 주요(필터 항목)·상세 두 묶음. 넓은 화면은 나란히, 묶음이 하나면 카드 폭 전체 -->
            <div class="spec-groups">
                <?php foreach ($specs as $specGroup => $specRows): ?>
                    <table class="spec-table">
                        <caption><?= esc($specGroup) ?></caption>
                        <tbody>
                            <?php foreach ($specRows as [$specName, $specValue]): ?>
                                <tr>
                                    <th scope="row"><?= esc($specName) ?></th>
                                    <td><?= esc($specValue) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endforeach; ?>
            </div>
            <p class="specs-note">스펙은 시뮬레이션 값입니다. 실제 제품과 다를 수 있습니다.</p>
        </section>
    <?php endif; ?>

    <?php if ($product['description'] !== null && $product['description'] !== ''): ?>
        <section class="desc">
            <h2>상품 설명</h2>
            <!-- 줄바꿈은 살리되, 내용은 이스케이프해서 HTML로 해석되지 않게 한다 -->
            <p><?= nl2br(esc($product['description'])) ?></p>
        </section>
    <?php endif; ?>

    <!-- 리뷰. 쓰기는 구매 확정한 고객만, 주문 상세의 "리뷰 쓰기"에서. 작성자 이름은 첫 글자만 보인다 -->
    <section class="reviews" id="reviews" aria-labelledby="reviews-title">
        <div class="reviews-head">
            <h2 id="reviews-title">리뷰 <span class="total"><?= $reviewTotal ?></span></h2>
            <?php if ($reviewTotal > 0): ?>
                <?php $average = number_format($reviewAverage, 1); ?>
                <p class="reviews-average"><strong><?= esc($average) ?></strong><?= $ratingPins($reviewAverage, "평균 별점 5점 중 {$average}점") ?></p>
            <?php endif; ?>
        </div>

        <?php if ($reviewWritten): ?>
            <p class="flash flash-success reviews-notice" role="status">리뷰를 등록했습니다.</p>
        <?php endif; ?>

        <?php if ($reviews === []): ?>
            <p class="reviews-empty">아직 리뷰가 없습니다. 이 상품을 사고 구매를 확정하면 주문 상세에서 리뷰를 쓸 수 있습니다.</p>
        <?php else: ?>
            <ul class="review-list">
                <?php foreach ($reviews as $review): ?>
                    <li class="review">
                        <p class="review-meta">
                            <?= $ratingPins((float) $review['rating'], "별점 5점 중 {$review['rating']}점") ?>
                            <span class="review-score"><?= (int) $review['rating'] ?>점</span>
                            <span><?= esc(mb_substr($review['name'], 0, 1)) ?>**</span>
                            <span><?= esc(date('Y.m.d', strtotime($review['created_at']))) ?></span>
                        </p>
                        <p class="review-text"><?= nl2br(esc($review['content'])) ?></p>
                        <?php if (isset($reviewPhotos[(int) $review['id']])): ?>
                            <div class="review-photos">
                                <?php foreach ($reviewPhotos[(int) $review['id']] as $n => $photoId): ?>
                                    <a href="/review_photo.php?id=<?= $photoId ?>" target="_blank" rel="noopener">
                                        <img src="/review_photo.php?id=<?= $photoId ?>" alt="리뷰 사진 <?= $n + 1 ?>" width="88" height="88" loading="lazy">
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($review['reply'] !== null): ?>
                            <!-- 관리자 답변 (4단계 Task 10). 고객 리뷰 아래에 들여 쓴다. 답변도 이스케이프 + 줄바꿈만 -->
                            <div class="review-reply">
                                <p class="review-reply-head">BuildMate 답변 <span><?= esc(date('Y.m.d', strtotime($review['replied_at']))) ?></span></p>
                                <p><?= nl2br(esc($review['reply'])) ?></p>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?= view('_pager', ['page' => $reviewPage, 'pages' => $reviewPages, 'url' => static fn (int $n): string => $pageUrls['reviews']($n), 'label' => '리뷰 페이지']) ?>
        <p class="reviews-note">구매를 확정한 고객만 리뷰를 쓸 수 있습니다.</p>
    </section>
    <?= $this->include('products/_questions') /* 8단계 Task 3: 상품 Q&A (리뷰 아래, 사용자 요청) */ ?>
    <?= view('compare/_bar', ['compareBox' => $compareBox]) /* 비교함 막대 (Task 7, 비교함이 비면 없음) */ ?>
</main>
<?php $this->endSection(); ?>
