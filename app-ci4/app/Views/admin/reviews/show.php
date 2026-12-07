<?php
/**
 * 관리자 리뷰 화면 (4단계 Task 10). 모든 역할이 들어온다(admin:reviews.view), 폼은 reviews.manage만.
 * 받는 값: $review(reviews 칸 전부 + brand, product_name, author, author_email, order_no, replier: 조회 전용이면 작성자는 가려진 값),
 *          $photos(사진 번호들), $form(action, value, error: 거부된 폼), $canManage, $result + 레이아웃 값
 *
 * 왼쪽: 고객이 쓴 리뷰를 쇼핑몰에서 보이는 그대로(별점 접점 → 본문 → 사진) + 지금 달린 답변 미리보기.
 * 오른쪽: 쇼핑몰 노출 상태와 숨김/다시 보이기, 그 아래 답변 폼 (회원 화면의 적립금 칸과 같은 자리).
 * 고객 글·답변은 모두 esc() + 줄바꿈만 살린다(nl2br).
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$hidden = (int) $review['is_hidden'] === 1;
$id     = (int) $review['id'];
// 거부된 폼에만 입력값과 이유를 다시 보여 준다
$mine  = static fn (string $action): bool => $form['action'] === $action;
$reply = $mine('reply') ? $form['value'] : (string) ($review['reply'] ?? '');
?>
<p class="admin-back"><a class="btn small ghost" href="/admin/reviews">리뷰 목록으로</a></p>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>

<div class="product-edit review-page">
    <article class="member-card review-card<?= $hidden ? ' is-hidden' : '' ?>">
        <p class="review-card-meta">
            <?= view('admin/reviews/_pins', ['rating' => $review['rating']]) ?>
            <strong class="review-score"><?= (int) $review['rating'] ?>점</strong>
            <span><?= esc($review['author']) ?> (<?= esc($review['author_email']) ?>)</span>
            <span><?= esc(substr($review['created_at'], 0, 16)) ?></span>
        </p>
        <p class="review-text"><?= nl2br(esc($review['content'])) ?></p>
        <?php if ($photos !== []): ?>
            <div class="review-photos">
                <?php foreach ($photos as $n => $photoId): ?>
                    <a href="/admin/reviews/photos/<?= $photoId ?>" target="_blank" rel="noopener">
                        <img src="/admin/reviews/photos/<?= $photoId ?>" alt="리뷰 사진 <?= $n + 1 ?>" width="88" height="88">
                    </a>
                <?php endforeach ?>
            </div>
        <?php endif ?>
        <dl>
            <dt>상품</dt><dd><a href="/admin/products/<?= (int) $review['product_id'] ?>"><?= esc($review['brand'] . ' ' . $review['product_name']) ?></a></dd>
            <dt>주문</dt><dd><a href="/admin/orders/<?= esc($review['order_no'], 'url') ?>"><?= esc($review['order_no']) ?></a></dd>
        </dl>
        <?php if ($review['reply'] !== null): ?>
            <div class="review-reply">
                <p class="review-reply-head">BuildMate 답변 <span><?= esc($review['replier'] ?? '') ?>, <?= esc(substr((string) $review['replied_at'], 0, 16)) ?></span></p>
                <p><?= nl2br(esc($review['reply'])) ?></p>
            </div>
        <?php endif ?>
    </article>

    <aside class="product-side review-side">
        <h2>쇼핑몰에</h2>
        <p class="review-visibility<?= $hidden ? ' is-hidden' : '' ?>">
            <strong><?= $hidden ? '숨김' : '보이는 중' ?></strong>
            <?= $hidden ? '사유: ' . esc($review['hidden_reason'] ?? '') : '상품 상세의 목록·평균 별점·사진에 들어갑니다.' ?>
        </p>

        <?php if ($canManage): ?>
            <?php if ($hidden): ?>
                <form class="stock-form" method="post" action="/admin/reviews/<?= $id ?>/show">
                    <?= csrf_field() ?>
                    <?php if ($mine('show')): ?><p class="field-error" role="alert"><?= esc($form['error']) ?></p><?php endif ?>
                    <button class="btn ghost" type="submit">다시 보이기</button>
                </form>
            <?php else: ?>
                <form class="stock-form" method="post" action="/admin/reviews/<?= $id ?>/hide">
                    <?= csrf_field() ?>
                    <label>숨기는 사유
                        <input type="text" name="reason" maxlength="200" autocomplete="off" value="<?= esc($mine('hide') ? $form['value'] : '', 'attr') ?>"
                            <?= $mine('hide') ? 'aria-invalid="true" aria-describedby="err-hide"' : 'aria-describedby="hide-hint"' ?>>
                        <span class="field-hint" id="hide-hint">관리자 화면과 작업 로그에만 보입니다.</span>
                        <?php if ($mine('hide')): ?><span class="field-error" id="err-hide"><?= esc($form['error']) ?></span><?php endif ?>
                    </label>
                    <button class="btn ghost danger" type="submit">리뷰 숨기기</button>
                </form>
            <?php endif ?>

            <form class="stock-form reply-form" method="post" action="/admin/reviews/<?= $id ?>/reply">
                <?= csrf_field() ?>
                <label><?= $review['reply'] === null ? '답변 쓰기' : '답변 고치기' ?>
                    <textarea name="reply" rows="6" maxlength="1000"
                        <?= $mine('reply') ? 'aria-invalid="true" aria-describedby="err-reply"' : 'aria-describedby="reply-hint"' ?>><?= esc($reply) ?></textarea>
                    <span class="field-hint" id="reply-hint">1,000자까지. 상품 상세에 "BuildMate 답변"으로 보입니다.</span>
                    <?php if ($mine('reply')): ?><span class="field-error" id="err-reply"><?= esc($form['error']) ?></span><?php endif ?>
                </label>
                <button class="btn" type="submit"><?= $review['reply'] === null ? '답변 올리기' : '답변 고치기' ?></button>
            </form>
            <p class="admin-note">숨김·다시 보이기·답변은 작업 로그에 남습니다.</p>
        <?php else: ?>
            <p class="admin-note read-only-note">조회 전용 계정이라 리뷰를 숨기거나 답변할 수 없습니다.</p>
        <?php endif ?>
    </aside>
</div>
<?php $this->endSection() ?>
