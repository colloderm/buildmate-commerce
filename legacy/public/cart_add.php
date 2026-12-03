<?php
/**
 * 장바구니 담기 (2단계 Task 6). POST만 받는다: _csrf, product_id, quantity(기본 1), return(돌아갈 주소)
 *
 * 처리 후에는 항상 다른 주소로 이동한다(PRG). 결과는 flash()로 다음 화면에 한 번 보여 준다.
 * 진짜 재고 확보는 3단계 주문서(재고 선점)에서 한다. 여기서는 "담을 때 재고 이하인지"만 확인한다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo '장바구니 담기는 버튼으로만 할 수 있습니다.';
    exit;
}

$product_id = post_int('product_id', 0);
// 기본값 0: 숫자가 아닌 수량(abc 등)을 1로 바꿔 담지 않고 아래 범위 검사에서 거부한다 (폼은 항상 수량을 보낸다)
$quantity   = post_int('quantity', 0);
// 돌아갈 주소는 우리 사이트 안 경로만 (오픈 리다이렉트 방지). 상품 상세에서 왔다면 그 페이지
$return = safe_return_path(post_string('return'));

// 비로그인: 로그인 화면으로 보내고, 로그인하면 보던 페이지로 돌아온다 (담기는 그때 다시 누른다)
$member = require_member($return, '로그인하면 장바구니를 쓸 수 있습니다.');

if (! csrf_verify(post_string('_csrf'))) {
    http_response_code(400);
    echo '잘못된 요청입니다. 페이지를 새로고침한 뒤 다시 시도해 주세요.';
    exit;
}

/** 안내를 남기고 돌아갈 주소로 이동하며 끝낸다 */
function back(string $return, string $type, string $message): never
{
    $type === 'success'
        ? flash($type, $message, '/cart.php', '장바구니 보기')
        : flash($type, $message);
    header('Location: ' . $return, true, 302);
    exit;
}

if ($quantity < 1 || $quantity > MAX_CART_QTY) {
    back($return, 'error', '수량은 1~' . MAX_CART_QTY . '개로 입력해 주세요.');
}

// 판매 중인 상품만 담는다. 숨김 상품과 없는 번호는 같은 문구 (숨긴 상품의 존재를 드러내지 않음)
$stmt = db()->prepare("SELECT id, stock FROM products WHERE id = ? AND status = 'on_sale'");
$stmt->execute([$product_id]);
$product = $stmt->fetch();

if ($product === false) {
    back($return, 'error', '담을 수 없는 상품입니다.');
}
if ((int) $product['stock'] <= 0) {
    back($return, 'error', '품절된 상품입니다.');
}

// 한 상품의 장바구니 수량 한도: 99개와 재고 중 작은 값. 특가 중이면 1개 (3단계 Task 6, 1인 1개)
$is_deal = deals()->active([$product_id]) !== [];
$limit   = min($is_deal ? \BuildMate\Shared\SpecialDeals::MAX_PER_MEMBER : MAX_CART_QTY, (int) $product['stock']);
$now   = date('Y-m-d H:i:s');   // 시간은 PHP에서 계산 (프로젝트 규칙)

/*
 * 수량 합치기를 "읽고 → 계산하고 → 쓰기" 대신 조건부 UPDATE 한 번으로 한다.
 * 담기 버튼을 빠르게 두 번 누르면 두 요청이 같은 수량을 읽고 각자 써서 하나가 사라질 수 있다.
 * "지금 수량 + 추가 수량이 한도 이하일 때만 더한다"를 SQL에 넣으면 DB가 한 번에 판단해서 그런 일이 없다.
 *   - 바뀐 줄 1개: 이미 담겨 있었고 한도 안이라 더함
 *   - 바뀐 줄 0개: 처음 담는 상품이거나, 한도를 넘음 → INSERT를 시도해서 구분한다
 *     (INSERT가 중복 오류면 이미 담겨 있다는 뜻 = 한도 초과)
 * 드물게 UPDATE와 INSERT 사이에 다른 요청이 먼저 INSERT했다면, 한 번만 UPDATE를 다시 시도한다.
 */
$update = db()->prepare(
    'UPDATE cart_items SET quantity = quantity + ?, updated_at = ?
      WHERE member_id = ? AND product_id = ? AND quantity + ? <= ?'
);

for ($attempt = 1; $attempt <= 2; $attempt++) {
    $update->execute([$quantity, $now, $member['id'], $product_id, $quantity, $limit]);
    if ($update->rowCount() === 1) {
        back($return, 'success', '장바구니에 담았습니다.');
    }

    if ($quantity > $limit) {
        break;   // 처음 담더라도 한도를 넘는다
    }

    try {
        db()->prepare(
            'INSERT INTO cart_items (member_id, product_id, quantity, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$member['id'], $product_id, $quantity, $now, $now]);
        back($return, 'success', '장바구니에 담았습니다.');
    } catch (PDOException $e) {
        // 1062 = 유일 제약(회원, 상품) 위반 = 이미 담겨 있음. 그 밖의 DB 오류는 숨기지 않고 그대로 던진다
        if (($e->errorInfo[1] ?? null) !== 1062) {
            throw $e;
        }
    }
}

back($return, 'error', $is_deal
    ? '특가 상품은 1인 1개만 살 수 있습니다. 이미 장바구니에 담겨 있습니다.'
    : "더 담을 수 없습니다. 이 상품은 장바구니에 최대 {$limit}개까지 담을 수 있습니다.");
