<?php
/**
 * 리뷰 쓰기 (3단계 Task 8). 주소: /review_write.php?item={주문 상품 번호}. CI4 주문 상세의 "리뷰 쓰기"에서 온다.
 *
 * 규칙
 * - 내 주문 상품만. 남의 것·없는 번호는 같은 404 (남의 주문 상품 번호가 있는지 드러내지 않음)
 * - 구매 확정(confirmed)한 상품만, 주문 상품 하나에 리뷰 하나. 안 되면 422 + 이유 (폼 없음)
 * - 별점 1~5, 글 10~2,000자, 사진은 골라도 되고 안 골라도 된다 (최대 3장, 한 장 5MB, jpg·png·webp)
 *
 * 사진을 안전하게 받는 법 (설계 9 "파일 업로드")
 * - 확장자·브라우저가 보낸 형식은 믿지 않는다. 파일 내용으로 형식을 판별하고(finfo), 진짜 이미지로 읽히는지(getimagesize) 한 번 더
 *   (PHP 컨테이너에 GD가 없어 다시 그려 저장하는 재인코딩은 하지 않는다. 대신 웹 루트 밖 저장 + 형식 고정 + nosniff로 내려 준다)
 * - 원래 파일 이름은 버리고 무작위 이름으로 저장한다 (경로 조작·덮어쓰기·이름으로 실행되는 일을 막음)
 * - 파일을 먼저 옮기고 DB에 저장한다. DB가 실패하면 옮긴 파일을 지워 주인 없는 파일을 남기지 않는다
 *
 * 동시에 두 번 보내면(연타) 둘 다 "아직 안 썼음" 검사를 지날 수 있다. 그때는 reviews.order_item_id UNIQUE가 한 건만 남기고,
 * 진 쪽은 "이미 리뷰를 쓴 상품"으로 안내한다 (옮겨 둔 사진 파일도 지운다).
 */
require_once __DIR__ . '/../inc/bootstrap.php';

const REVIEW_MIN_LENGTH      = 10;
const REVIEW_MAX_LENGTH      = 2000;
const REVIEW_MAX_PHOTOS      = 3;
const REVIEW_MAX_PHOTO_BYTES = 5 * 1024 * 1024;   // php.ini upload_max_filesize(5M)와 같다
const RATING_WORDS           = [1 => '별로예요', 2 => '아쉬워요', 3 => '보통이에요', 4 => '좋아요', 5 => '아주 좋아요'];
const ALREADY_REVIEWED       = '이미 리뷰를 쓴 상품입니다. 주문한 상품 하나에 리뷰는 한 번만 쓸 수 있습니다.';

// 주문 상품 번호는 POST 때도 주소에 둔다: 보낸 내용이 post_max_size를 넘으면 PHP가 $_POST를 비우기 때문
$item_id = get_int('item', 0);
$member  = require_member('/review_write.php?item=' . $item_id, '리뷰는 로그인한 뒤 쓸 수 있습니다.');

$stmt = db()->prepare(
    'SELECT i.id, i.status, i.product_id, i.product_name, o.order_no, r.id AS review_id
       FROM order_items i
       JOIN orders o ON o.id = i.order_id
       LEFT JOIN reviews r ON r.order_item_id = i.id
      WHERE i.id = ? AND o.member_id = ?'
);
$stmt->execute([$item_id, $member['id']]);
$item = $stmt->fetch();
if ($item === false) {
    not_found('찾는 주문 상품이 없습니다.');
}

$refusal = match (true) {
    $item['review_id'] !== null      => ALREADY_REVIEWED,
    $item['status'] !== 'confirmed'  => '구매를 확정한 상품만 리뷰를 쓸 수 있습니다. 배송이 끝나면 주문 상세에서 구매 확정을 눌러 주세요.',
    default                          => null,
};

/**
 * 올라온 사진을 검사해 [임시 경로, 형식, 크기] 목록을 돌려준다. 문제는 $errors에 쌓는다 (사진마다 이유를 알려 준다).
 * 사진을 안 골랐으면 빈 목록.
 */
function uploaded_photos(array &$errors): array
{
    $files = $_FILES['photos'] ?? null;
    if (! is_array($files) || ! is_array($files['error'] ?? null)) {
        return [];
    }
    $chosen = array_keys(array_filter($files['error'], static fn ($error) => $error !== UPLOAD_ERR_NO_FILE));
    if (count($chosen) > REVIEW_MAX_PHOTOS) {
        $errors[] = '사진은 ' . REVIEW_MAX_PHOTOS . '장까지 올릴 수 있습니다.';
        return [];
    }

    $photos = [];
    $finfo  = new finfo(FILEINFO_MIME_TYPE);
    foreach ($chosen as $i) {
        $name  = mb_strimwidth((string) $files['name'][$i], 0, 40, '…');   // 안내용. 저장에는 쓰지 않는다 (출력은 e()로)
        $error = $files['error'][$i];
        $tmp   = (string) $files['tmp_name'][$i];
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || (int) $files['size'][$i] > REVIEW_MAX_PHOTO_BYTES) {
            $errors[] = "{$name}: 5MB보다 큰 사진은 올릴 수 없습니다.";
            continue;
        }
        if ($error !== UPLOAD_ERR_OK || ! is_uploaded_file($tmp)) {
            $errors[] = "{$name}: 파일을 받지 못했습니다. 다시 골라 주세요.";
            continue;
        }
        $mime = $finfo->file($tmp);
        // getimagesize는 이미지가 아니면 false와 함께 경고를 낸다. 경고는 판정에 필요 없어 숨긴다
        $image = @getimagesize($tmp);
        if (! isset(REVIEW_PHOTO_TYPES[$mime]) || $image === false || $image['mime'] !== $mime) {
            $errors[] = "{$name}: jpg·png·webp 사진만 올릴 수 있습니다.";
            continue;
        }
        $photos[] = ['tmp' => $tmp, 'mime' => $mime, 'size' => (int) $files['size'][$i]];
    }

    return $photos;
}

/** 사진 파일을 옮기고 리뷰·사진 줄을 한 트랜잭션으로 저장한다. 실패하면 옮긴 파일을 지우고 예외를 그대로 던진다 */
function save_review(array $item, int $member_id, int $rating, string $content, array $photos): void
{
    $moved = [];
    try {
        if (! is_dir(REVIEW_PHOTO_DIR) && ! mkdir(REVIEW_PHOTO_DIR, 0775, true) && ! is_dir(REVIEW_PHOTO_DIR)) {
            throw new RuntimeException('리뷰 사진 폴더를 만들 수 없습니다: ' . REVIEW_PHOTO_DIR);
        }
        foreach ($photos as $k => $photo) {
            $file = bin2hex(random_bytes(16)) . '.' . REVIEW_PHOTO_TYPES[$photo['mime']];
            if (! move_uploaded_file($photo['tmp'], REVIEW_PHOTO_DIR . '/' . $file)) {
                throw new RuntimeException('리뷰 사진을 저장하지 못했습니다.');
            }
            $moved[]            = $file;
            $photos[$k]['file'] = $file;
        }

        $now = date('Y-m-d H:i:s');
        db()->beginTransaction();
        db()->prepare(
            'INSERT INTO reviews (order_item_id, member_id, product_id, rating, content, is_hidden, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?)'
        )->execute([$item['id'], $member_id, $item['product_id'], $rating, $content, $now, $now]);
        $review_id = (int) db()->lastInsertId();
        $insert    = db()->prepare('INSERT INTO review_photos (review_id, file_name, mime, size, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_values($photos) as $order => $photo) {
            $insert->execute([$review_id, $photo['file'], $photo['mime'], $photo['size'], $order + 1, $now]);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        foreach ($moved as $file) {
            if (is_file(REVIEW_PHOTO_DIR . '/' . $file)) {
                unlink(REVIEW_PHOTO_DIR . '/' . $file);
            }
        }
        throw $e;
    }
}

$errors  = [];
$rating  = 0;
$content = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $refusal === null) {
    if ($_POST === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        // post_max_size(16M)를 넘으면 PHP가 내용을 모두 버린다 → 토큰도 없으므로 저장하지 않고 이유만 알려 준다
        $errors[] = '보낸 내용이 너무 큽니다. 사진은 한 장 5MB, ' . REVIEW_MAX_PHOTOS . '장까지 올릴 수 있습니다.';
    } elseif (! csrf_verify(post_string('_csrf'))) {
        http_response_code(400);
        echo '잘못된 요청입니다. 페이지를 새로고침한 뒤 다시 시도해 주세요.';
        exit;
    } else {
        $rating  = post_int('rating', 0);
        $content = trim(post_string('content') ?? '');
        if ($rating < 1 || $rating > 5) {
            $errors[] = '별점을 1~5점 중에서 골라 주세요.';
        }
        $length = mb_strlen($content);
        if ($length < REVIEW_MIN_LENGTH) {
            $errors[] = '리뷰 내용을 ' . REVIEW_MIN_LENGTH . '자 이상 써 주세요.';
        } elseif ($length > REVIEW_MAX_LENGTH) {
            $errors[] = '리뷰 내용은 ' . number_format(REVIEW_MAX_LENGTH) . '자까지 쓸 수 있습니다.';
        }
        $photos = uploaded_photos($errors);

        if ($errors === []) {
            try {
                save_review($item, (int) $member['id'], $rating, $content, $photos);
                // 안내는 주소로 넘긴다: 상세는 CI4라 레거시 세션 안내(flash)를 못 읽고, 남은 안내가 다음 레거시 화면에 뒤늦게 뜬다
                header('Location: /products/' . (int) $item['product_id'] . '?review=written#reviews', true, 303);
                exit;
            } catch (PDOException $e) {
                // 1062 = UNIQUE 위반: 같은 주문 상품의 리뷰가 그사이 먼저 저장됨 (동시 제출)
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
                $refusal = ALREADY_REVIEWED;
            }
        }
    }
}

if ($refusal !== null || $errors !== []) {
    http_response_code(422);
}

$page_title = '리뷰 쓰기';
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <p class="crumb"><a href="/orders/<?= e($item['order_no']) ?>">주문 <?= e($item['order_no']) ?></a> / 리뷰 쓰기</p>

    <section class="review-write">
        <h1>리뷰 쓰기</h1>
        <p class="review-target"><strong><?= e($item['product_name']) ?></strong> 주문 <?= e($item['order_no']) ?></p>

        <?php if ($refusal !== null): ?>
            <p class="form-error" role="alert"><?= e($refusal) ?></p>
            <a class="btn ghost" href="/orders/<?= e($item['order_no']) ?>">주문 상세로 돌아가기</a>
        <?php else: ?>
            <?php if ($errors !== []): ?>
                <div class="form-error" role="alert">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= e($error) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <p>사진을 골랐다면 다시 골라 주세요. 쓴 글과 별점은 그대로 두었습니다.</p>
                </div>
            <?php endif; ?>

            <form method="post" action="/review_write.php?item=<?= (int) $item['id'] ?>" enctype="multipart/form-data">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">

                <!-- 별점: 진짜 라디오 버튼(키보드로 고를 수 있음)에 슬롯 접점 모양을 입혔다. 고른 점수까지 금색으로 채운다 -->
                <fieldset class="rating">
                    <legend>별점</legend>
                    <div class="rating-pins">
                        <?php foreach (RATING_WORDS as $score => $word): ?>
                            <input type="radio" id="rating-<?= $score ?>" name="rating" value="<?= $score ?>" required<?= $rating === $score ? ' checked' : '' ?>>
                            <label for="rating-<?= $score ?>"><span class="pin" aria-hidden="true"></span><?= $score ?>점 <small><?= e($word) ?></small></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>

                <label class="field-label" for="content">리뷰 내용</label>
                <textarea id="content" name="content" rows="8" minlength="<?= REVIEW_MIN_LENGTH ?>" maxlength="<?= REVIEW_MAX_LENGTH ?>" required><?= e($content) ?></textarea>
                <p class="field-hint"><?= REVIEW_MIN_LENGTH ?>~<?= number_format(REVIEW_MAX_LENGTH) ?>자. 써 보니 어땠는지, 조립하거나 다른 부품과 맞출 때 알아 둘 점을 적어 주세요.</p>

                <label class="field-label" for="photos">사진 <small>(고르지 않아도 됩니다)</small></label>
                <input id="photos" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple>
                <p class="field-hint">jpg·png·webp, 한 장 5MB, <?= REVIEW_MAX_PHOTOS ?>장까지.</p>

                <div class="form-actions">
                    <button class="btn" type="submit">리뷰 등록</button>
                    <a class="btn ghost" href="/orders/<?= e($item['order_no']) ?>">취소</a>
                </div>
            </form>
        <?php endif; ?>
    </section>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
