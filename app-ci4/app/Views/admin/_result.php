<?php
/**
 * 관리자 처리 결과 안내 + 거절 이유 (4단계 Task 4에서 만듦). 주문 목록·상세(Task 4), 상품 화면(Task 5)이 맨 위에 넣는다.
 * 받는 값: $result (세션 admin_result: message, details[] | null), $error (거절 이유 | null)
 *
 * 성공 안내는 완료 안내 줄(.admin-flash, 코발트), 건너뛴 줄은 그 아래 목록으로. 거절은 오류 줄(.admin-error, 빨강).
 */
?>
<?php if ($error !== null): ?>
    <p class="admin-error" role="alert"><?= esc($error) ?></p>
<?php endif ?>
<?php if (is_array($result)): ?>
    <div class="admin-flash" role="status">
        <?= esc($result['message']) ?>
        <?php if ($result['details'] !== []): ?>
            <ul class="flash-details">
                <?php foreach ($result['details'] as $line): ?>
                    <li><?= esc($line) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>
<?php endif ?>
