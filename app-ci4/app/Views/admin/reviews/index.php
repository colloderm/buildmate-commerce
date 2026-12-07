<?php
/**
 * 관리자 리뷰 목록 (4단계 Task 10). 모든 역할이 들어온다(admin:reviews.view).
 * 받는 값: $reviews(id, rating, content, is_hidden, hidden_reason, reply, created_at, product_id, brand, product_name, author, photos),
 *          $filters(state, reply, rating, q), $total, $page, $pages + 레이아웃 값
 *
 * 이 목록은 "손볼 리뷰"를 찾는 곳이라 맨 앞 칸이 별점이다: 쇼핑몰과 같은 금색 접점이라 낮은 별점(불만·문제 글)이 줄 첫머리에서 바로 보인다.
 * 리뷰 칸은 상품(브랜드/이름 두 줄, 상품 목록과 같다) → 내용 두 줄 → 사진 썸네일. 숨긴 줄은 흐리게, 상태 칸에 숨긴 이유.
 * data-review·data-hidden·data-replied는 테스트가 보인 리뷰를 읽는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$query   = array_filter($filters, static fn ($v): bool => $v !== '' && $v !== 0);
$pageUrl = static fn (int $n): string => '/admin/reviews?' . http_build_query($query + ($n > 1 ? ['page' => $n] : []));
?>
<form class="filter-bar" method="get" action="/admin/reviews">
    <label>쇼핑몰
        <select name="state">
            <?php foreach (['' => '전체', 'shown' => '보이는 리뷰', 'hidden' => '숨긴 리뷰'] as $value => $label): ?>
                <option value="<?= $value ?>"<?= $filters['state'] === $value ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>답변
        <select name="reply">
            <?php foreach (['' => '전체', 'none' => '답변 없음', 'done' => '답변함'] as $value => $label): ?>
                <option value="<?= $value ?>"<?= $filters['reply'] === $value ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>별점
        <select name="rating">
            <option value="">전체</option>
            <?php for ($i = 1; $i <= 5; $i++): ?>
                <option value="<?= $i ?>"<?= $filters['rating'] === $i ? ' selected' : '' ?>><?= $i ?>점</option>
            <?php endfor ?>
        </select>
    </label>
    <label>상품 <input type="search" name="q" value="<?= esc($filters['q'], 'attr') ?>" placeholder="이름·브랜드"></label>
    <button class="btn small" type="submit">찾기</button>
    <span class="filter-count"><?= number_format($total) ?>건</span>
</form>

<?php if ($reviews === []): ?>
    <p class="admin-empty">이 조건에 맞는 리뷰가 없습니다. 거르기 조건을 "전체"로 바꿔 보세요.</p>
<?php else: ?>
    <table class="admin-table review-table">
        <thead>
            <tr><th>별점</th><th>리뷰</th><th>작성자</th><th>쓴 날</th><th>상태</th></tr>
        </thead>
        <tbody>
            <?php foreach ($reviews as $review): ?>
                <?php $hidden = (int) $review['is_hidden'] === 1; ?>
                <tr data-review="<?= (int) $review['id'] ?>" data-hidden="<?= $hidden ? 1 : 0 ?>" data-replied="<?= $review['reply'] === null ? 0 : 1 ?>"<?= $hidden ? ' class="is-hidden"' : '' ?>>
                    <td class="nowrap review-rating"><?= view('admin/reviews/_pins', ['rating' => $review['rating']]) ?> <span><?= (int) $review['rating'] ?></span></td>
                    <td class="review-cell">
                        <span class="review-product muted"><?= esc($review['brand']) ?><br><?= esc($review['product_name']) ?></span>
                        <a class="review-excerpt" href="/admin/reviews/<?= (int) $review['id'] ?>"><?= esc($review['content']) ?></a>
                        <?php if ($review['photos'] !== []): ?>
                            <span class="review-thumbs">
                                <?php foreach ($review['photos'] as $n => $photoId): ?>
                                    <img src="/admin/reviews/photos/<?= $photoId ?>" alt="리뷰 사진 <?= $n + 1 ?>" width="40" height="40" loading="lazy">
                                <?php endforeach ?>
                            </span>
                        <?php endif ?>
                    </td>
                    <td class="nowrap"><?= esc($review['author']) ?></td>
                    <td class="nowrap muted"><?= esc(substr($review['created_at'], 0, 10)) ?></td>
                    <td class="review-flags">
                        <?php if ($hidden): ?>
                            <span class="deal-state is-ended">숨김</span>
                            <span class="review-why"><?= esc($review['hidden_reason'] ?? '') ?></span>
                        <?php endif ?>
                        <span class="<?= $review['reply'] === null ? 'state-off' : 'muted' ?>"><?= $review['reply'] === null ? '답변 없음' : '답변함' ?></span>
                    </td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="리뷰 목록 페이지">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<p class="admin-note">숨긴 리뷰는 쇼핑몰 상품 상세의 목록·평균 별점·사진에서 빠집니다. 리뷰를 누르면 숨기거나 답변할 수 있습니다.</p>
<?php $this->endSection() ?>
