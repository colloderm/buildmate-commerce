<?php
/**
 * 상품 상세의 "상품 Q&A" 구역 (8단계 Task 3). products/show.php가 리뷰 아래에서 include한다(뷰 값 공유).
 * 받는 값: $product, $qna (ProductQuestions::forProduct: total, page, pages, questions[]), $pageUrls['qna'](9단계 Task 3 쪽 주소), $canAsk (비로그인 null | 산 적 있나),
 *          $qnaNotice (질문 결과 안내 | null), $qnaAsked (성공이면 true)
 *
 * 리뷰 구역과 같은 결(제목 + 개수, 한 장의 목록, "BuildMate 답변" 상자)로 두고, 줄 첫머리의 답변 상태만 구분한다:
 * 답변 완료는 답변 상자의 코발트 선과 같은 색, 답변 대기는 회색 테두리. 금색은 슬롯·특가 전용이라 쓰지 않는다.
 * 비공개 질문은 서비스가 이미 내용·답변을 null로 준다(쓴 사람 제외). 여기서는 그 자리에 안내만 쓴다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\ProductQuestions;

$productId = (int) $product['id'];
?>
<section class="qna" id="qna" aria-labelledby="qna-title">
    <div class="reviews-head">
        <h2 id="qna-title">상품 Q&amp;A <span class="total"><?= $qna['total'] ?></span></h2>
    </div>

    <?php if ($qnaNotice !== null): ?>
        <p class="flash <?= $qnaAsked ? 'flash-success' : 'flash-error' ?> qna-notice" role="status"><?= esc($qnaNotice) ?></p>
    <?php endif; ?>

    <?php if ($canAsk === null): ?>
        <p class="qna-gate">이 상품을 산 회원은 로그인하면 질문할 수 있습니다.
            <a href="<?= esc('/login.php?return=' . rawurlencode("/products/{$productId}")) ?>">로그인</a></p>
    <?php elseif ($canAsk === false): ?>
        <p class="qna-gate">이 상품을 구매한 회원만 질문할 수 있습니다. 결제를 마친 주문이 있으면 바로 질문할 수 있습니다.</p>
    <?php else: ?>
        <form class="qna-form" method="post" action="/products/<?= $productId ?>/questions">
            <?= csrf_field() ?>
            <label class="field-label" for="qna-content">궁금한 점 <small><?= ProductQuestions::MIN_CONTENT ?>~<?= number_format(ProductQuestions::MAX_CONTENT) ?>자</small></label>
            <textarea id="qna-content" name="content" rows="3" required
                minlength="<?= ProductQuestions::MIN_CONTENT ?>" maxlength="<?= ProductQuestions::MAX_CONTENT ?>"
                placeholder="예: 제 케이스(ATX 미들타워)에 들어갈까요?"></textarea>
            <div class="qna-form-foot">
                <label class="choice"><input type="checkbox" name="private" value="1"> 비공개로 남기기
                    <span class="field-note">나와 BuildMate만 볼 수 있습니다</span></label>
                <button class="btn small" type="submit">질문 남기기</button>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($qna['questions'] === []): ?>
        <p class="reviews-empty">아직 질문이 없습니다. 사기 전에 궁금한 점은 구매 후 여기서 물어볼 수 있습니다.</p>
    <?php else: ?>
        <ul class="review-list qna-list">
            <?php foreach ($qna['questions'] as $question): ?>
                <li class="review qna-item">
                    <p class="review-meta">
                        <span class="qna-state <?= $question['answered'] ? 'is-answered' : 'is-waiting' ?>"><?= $question['answered'] ? '답변 완료' : '답변 대기' ?></span>
                        <?php if ($question['private']): ?><span class="qna-flag">비공개</span><?php endif; ?>
                        <?php if ($question['mine']): ?><span class="qna-flag is-mine">내 질문</span><?php endif; ?>
                        <span><?= esc($question['initial']) ?>**</span>
                        <span><?= esc(date('Y.m.d', strtotime($question['created_at']))) ?></span>
                    </p>
                    <?php if ($question['content'] === null): ?>
                        <p class="review-text qna-hidden">비공개 질문입니다.</p>
                    <?php else: ?>
                        <p class="review-text"><?= nl2br(esc($question['content'])) ?></p>
                    <?php endif; ?>
                    <?php if ($question['answer'] !== null): ?>
                        <div class="review-reply">
                            <p class="review-reply-head">BuildMate 답변 <span><?= esc(date('Y.m.d', strtotime($question['answered_at']))) ?></span></p>
                            <p><?= nl2br(esc($question['answer'])) ?></p>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?= view('_pager', ['page' => $qna['page'], 'pages' => $qna['pages'], 'url' => static fn (int $n): string => $pageUrls['qna']($n), 'label' => '상품 Q&A 페이지']) ?>
    <p class="reviews-note">주문·배송·연락처가 담긴 문의는 비공개로 남겨 주세요.</p>
</section>
