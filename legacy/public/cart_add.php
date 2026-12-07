<?php
/**
 * 장바구니 담기 (2단계 Task 6). POST만 받는다: _csrf, product_id, quantity(기본 1), return(돌아갈 주소)
 *
 * 처리 후에는 항상 다른 주소로 이동한다(PRG). 결과는 flash()로 다음 화면에 한 번 보여 준다.
 * 담기 규칙은 shared/src/Cart.php (5단계 Task 3). 진짜 재고 확보는 3단계 주문서(재고 선점)에서 한다.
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

// 담기 규칙(수량 1~99, 판매 중·재고, 한도 min(99, 재고)·특가 1개, 수량 합치기)은 공용 클래스 Cart에 있다
// (5단계 Task 3: CI4 상품 상세·견적 담기도 같은 규칙을 쓰도록 옮김). 이 파일은 요청 확인과 화면 이동만 한다
$result = cart()->add((int) $member['id'], $product_id, $quantity);
back($return, $result->added ? 'success' : 'error', $result->message);
