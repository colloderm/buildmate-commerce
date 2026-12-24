<?php
/**
 * 관리자 상품 Q&A 목록 (8단계 Task 3). 모든 역할이 들어온다(admin:questions.view), 답변 칸은 questions.manage만.
 * 받는 값: $questions(id, content, is_private, answer, answered_at, created_at, product_id, brand, product_name, author, answerer),
 *          $filters(state, visibility, days, q, whole_email), $total, $page, $pages, $pageUrl, $return(답변 뒤 돌아올 이 목록 주소),
 *          $form(거부된 답변: id, value, error | null), $canManage, $result + 레이아웃 값
 *
 * 줄마다 [답변 상태·비공개 / 상품 / 쓴 사람·날짜] → 질문 전문 → 답변 칸. 질문마다 들어가는 화면 없이 위에서 아래로 차례로 답한다.
 * 답변 상태 표시는 쇼핑몰 상세와 같은 모양(shop.css .qna-state)이라 고객이 보는 것과 같은 말로 읽힌다.
 * data-question은 테스트가 보인 질문을 읽는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Controllers\Admin\Questions;
use App\Services\ProductQuestions;

$this->extend('admin/layout');
$this->section('content');
?>
<form class="filter-bar" method="get" action="/admin/questions">
    <label>답변
        <select name="state">
            <?php foreach (['waiting' => '답변 대기', 'done' => '답변함', 'all' => '전체'] as $value => $label): ?>
                <option value="<?= $value ?>"<?= $filters['state'] === $value ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>공개
        <select name="visibility">
            <?php foreach (['' => '전체', 'public' => '공개 질문', 'private' => '비공개 질문'] as $value => $label): ?>
                <option value="<?= $value ?>"<?= $filters['visibility'] === $value ? ' selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>기간
        <select name="days">
            <?php foreach (Questions::DAYS as $value => $label): ?>
                <option value="<?= $value ?>"<?= $filters['days'] === $value ? ' selected' : '' ?>><?= $value === 0 ? $label : "최근 {$label}" ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>검색 <input type="search" name="q" value="<?= esc($filters['q'], 'attr') ?>" placeholder="상품·질문 내용·이메일 <?= $filters['whole_email'] ? '전체' : '앞부분' ?>"></label>
    <button class="btn small" type="submit">찾기</button>
    <span class="filter-count"><?= number_format($total) ?>건</span>
</form>

<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>

<?php if ($questions === []): ?>
    <p class="admin-empty">이 조건에 맞는 질문이 없습니다. 답변이나 기간을 "전체"로 바꿔 보세요.</p>
<?php else: ?>
    <ol class="qna-admin">
        <?php foreach ($questions as $question): ?>
            <?php
            $id       = (int) $question['id'];
            $answered = $question['answer'] !== null;
            $failed   = $form !== null && $form['id'] === $id;   // 이 줄의 답변이 거부됐다
            ?>
            <li class="qna-admin-item" data-question="<?= $id ?>">
                <p class="qna-admin-head">
                    <span class="qna-state <?= $answered ? 'is-answered' : 'is-waiting' ?>"><?= $answered ? '답변 완료' : '답변 대기' ?></span>
                    <?php if ((int) $question['is_private'] === 1): ?><span class="qna-flag">비공개</span><?php endif ?>
                    <a class="qna-admin-product" href="/products/<?= (int) $question['product_id'] ?>#qna" target="_blank" rel="noopener"><?= esc($question['brand']) ?> <?= esc($question['product_name']) ?></a>
                    <span class="muted"><?= esc($question['author']) ?></span>
                    <span class="muted"><?= esc(substr($question['created_at'], 0, 16)) ?></span>
                </p>
                <p class="qna-admin-text"><?= nl2br(esc($question['content'])) ?></p>

                <?php if ($canManage): ?>
                    <form class="reply-form qna-answer" method="post" action="/admin/questions/<?= $id ?>/answer">
                        <?= csrf_field() ?>
                        <input type="hidden" name="return" value="<?= esc($return) ?>">
                        <label for="answer-<?= $id ?>"><?= $answered ? '답변 고치기' : '답변 쓰기' ?>
                            <?php if ($answered): ?><span class="muted">마지막 답변 <?= esc($question['answerer'] ?? '') ?> <?= esc(substr((string) $question['answered_at'], 0, 16)) ?></span><?php endif ?>
                        </label>
                        <textarea id="answer-<?= $id ?>" name="answer" rows="3" required maxlength="<?= ProductQuestions::MAX_ANSWER ?>"
                            <?= $failed ? 'aria-invalid="true" aria-describedby="answer-err-' . $id . '"' : '' ?>><?= esc($failed ? $form['value'] : (string) $question['answer']) ?></textarea>
                        <?php if ($failed): ?><span class="field-error" id="answer-err-<?= $id ?>"><?= esc($form['error']) ?></span><?php endif ?>
                        <button class="btn small" type="submit"><?= $answered ? '답변 고치기' : '답변 올리기' ?></button>
                    </form>
                <?php elseif ($answered): ?>
                    <div class="review-reply">
                        <p class="review-reply-head">BuildMate 답변 <span><?= esc($question['answerer'] ?? '') ?> <?= esc(substr((string) $question['answered_at'], 0, 16)) ?></span></p>
                        <p><?= nl2br(esc($question['answer'])) ?></p>
                    </div>
                <?php endif ?>
            </li>
        <?php endforeach ?>
    </ol>
    <?= view('_pager', ['page' => $page, 'pages' => $pages, 'url' => $pageUrl, 'label' => 'Q&A 목록 페이지']) ?>
<?php endif ?>
<p class="admin-note">답변은 상품 상세에 "BuildMate 답변"으로 보입니다. 비공개 질문의 답변은 질문한 회원에게만 보입니다.</p>
<?php $this->endSection() ?>
