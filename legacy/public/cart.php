<?php
/**
 * 장바구니 (2단계 Task 6). 로그인 회원만. 레거시로 유지하는 화면이다 (설계 6.1).
 *
 * GET:  담긴 상품, 상품별 금액, 합계 (주문할 수 없는 항목은 이유를 보여 주고 합계에서 뺀다)
 * POST: action=update(수량 변경) | delete(빼기). 처리 후 다시 /cart.php로 이동한다(PRG, 새로고침해도 반복 안 됨)
 *
 * 수정·삭제는 항상 "WHERE id = ? AND member_id = (로그인한 회원)"으로 한다.
 * 항목 번호만 바꿔 보내서 다른 회원의 장바구니를 건드리는 공격이 와도 바뀌는 줄이 0개가 된다.
 *
 * 주문하기는 CI4 주문서(/checkout)로 가는 링크다 (3단계 Task 4). 주문할 수 있는 상품이 있을 때만 보인다.
 *
 * 특가(3단계 Task 6): 특가 가격으로 계산하고, 1개 넘게 담았거나 이미 산 특가면 이유를 보여 준다.
 * 문구와 판단 순서는 CI4 주문서(App\Services\Checkout::cartLines)와 같다. 진짜 검사는 주문서와 DB 제약이 한다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$member = require_member('/cart.php', '로그인하면 장바구니를 쓸 수 있습니다.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (! csrf_verify(post_string('_csrf'))) {
        http_response_code(400);
        echo '잘못된 요청입니다. 장바구니를 새로고침한 뒤 다시 시도해 주세요.';
        exit;
    }

    $action  = post_string('action');
    $item_id = post_int('item_id', 0);

    // 내 장바구니의 항목인지 먼저 확인한다 (다른 회원의 번호면 여기서 걸러진다)
    $stmt = db()->prepare(
        "SELECT ci.id, ci.quantity, p.id AS product_id, p.stock, p.status
           FROM cart_items ci
           JOIN products p ON p.id = ci.product_id
          WHERE ci.id = ? AND ci.member_id = ?"
    );
    $stmt->execute([$item_id, $member['id']]);
    $item = $stmt->fetch();

    if ($item === false) {
        flash('error', '장바구니 항목을 찾을 수 없습니다. 장바구니를 다시 확인해 주세요.');
    } elseif ($action === 'delete') {
        db()->prepare('DELETE FROM cart_items WHERE id = ? AND member_id = ?')->execute([$item_id, $member['id']]);
        flash('success', '장바구니에서 뺐습니다.');
    } elseif ($action === 'update') {
        $quantity = post_int('quantity', 0);
        $limit    = min(MAX_CART_QTY, (int) $item['stock']);
        if (deals()->active([(int) $item['product_id']]) !== []) {
            $limit = min($limit, \BuildMate\Shared\SpecialDeals::MAX_PER_MEMBER);   // 특가는 1인 1개
        }

        if ($item['status'] !== 'on_sale' || $limit < 1) {
            flash('error', '판매 중지되었거나 품절된 상품은 수량을 바꿀 수 없습니다. 장바구니에서 빼 주세요.');
        } elseif ($quantity < 1 || $quantity > $limit) {
            flash('error', "수량은 1~{$limit}개로 입력해 주세요.");
        } else {
            // member_id 조건을 여기에도 그대로 둔다 (확인과 변경 사이에 무슨 일이 있어도 남의 줄은 못 바꾸게)
            db()->prepare('UPDATE cart_items SET quantity = ?, updated_at = ? WHERE id = ? AND member_id = ?')
                ->execute([$quantity, date('Y-m-d H:i:s'), $item_id, $member['id']]);
            flash('success', '수량을 바꿨습니다.');
        }
    } else {
        flash('error', '알 수 없는 요청입니다.');
    }

    header('Location: /cart.php', true, 302);
    exit;
}

// ----- 화면: 담긴 상품 (최근에 담은 순서) -----
$stmt = db()->prepare(
    "SELECT ci.id, ci.quantity, p.id AS product_id, p.name, p.brand, p.price, p.stock, p.status, c.slug AS category_slug
       FROM cart_items ci
       JOIN products p ON p.id = ci.product_id
       JOIN categories c ON c.id = p.category_id
      WHERE ci.member_id = ?
      ORDER BY ci.created_at DESC, ci.id DESC"
);
$stmt->execute([$member['id']]);
$items = $stmt->fetchAll();

// 담긴 상품 중 특가 중인 것과, 그중 이 회원이 이미 산 특가
$deals  = deals()->active(array_map('intval', array_column($items, 'product_id')));
$bought = deals()->purchasedBy((int) $member['id'], array_column($deals, 'id'));

// 항목마다 "주문할 수 있는지"를 정하고, 주문할 수 있는 것만 합계에 넣는다
$total     = 0;
$orderable = 0;
foreach ($items as &$item) {
    $stock = (int) $item['stock'];
    $qty   = (int) $item['quantity'];
    $deal  = $deals[(int) $item['product_id']] ?? null;

    $item['issue'] = match (true) {
        $item['status'] !== 'on_sale' => '판매 중지된 상품입니다. 장바구니에서 빼 주세요.',
        $deal !== null && in_array($deal['id'], $bought, true) => '이미 구매한 특가 상품입니다 (1인 1개). 장바구니에서 빼 주세요.',
        $deal !== null && $qty > 1    => '특가 상품은 1인 1개만 살 수 있습니다. 수량을 1개로 바꿔 주세요.',
        $stock <= 0                   => '품절된 상품입니다.',
        $qty > $stock                 => "재고가 {$stock}개 남았습니다. 수량을 줄여 주세요.",
        default                       => null,
    };
    $item['deal']       = $deal;
    $item['line_total'] = ($deal['price'] ?? (int) $item['price']) * $qty;
    $item['limit']      = max(1, min($deal === null ? MAX_CART_QTY : 1, $stock));

    if ($item['issue'] === null) {
        $total += $item['line_total'];
        $orderable++;
    }
}
unset($item);   // 참조(&$item) 반복 뒤에 남는 참조를 끊는다 (아래 반복에서 마지막 항목이 덮어써지는 PHP 함정 방지)

$page_title = '장바구니';
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <div class="list-head">
        <h1>장바구니 <span class="total">상품 <?= count($items) ?>종</span></h1>
    </div>

    <?php if ($items === []): ?>
        <section class="empty">
            <p>장바구니가 비어 있습니다. 상품을 둘러보고 담아 보세요.</p>
            <a class="btn" href="/products">상품 보러 가기</a>
        </section>
    <?php else: ?>
        <div class="cart">
            <div class="rows cart-rows">
                <?php foreach ($items as $item): ?>
                    <div class="cart-row<?= $item['issue'] !== null ? ' is-blocked' : '' ?>">
                        <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= e($item['category_slug']) ?>"/></svg></div>

                        <div class="cart-info">
                            <div class="brand"><?= e($item['brand']) ?></div>
                            <?php if ($item['status'] === 'on_sale'): ?>
                                <a class="name" href="/products/<?= (int) $item['product_id'] ?>"><?= e($item['name']) ?></a>
                            <?php else: ?>
                                <!-- 판매 중지 상품은 상세가 404라 링크를 걸지 않는다 -->
                                <span class="name"><?= e($item['name']) ?></span>
                            <?php endif; ?>
                            <?php if ($item['deal'] === null): ?>
                                <div class="unit-price"><?= format_price((int) $item['price']) ?>원</div>
                            <?php else: ?>
                                <?= price_html((int) $item['price'], $item['deal'], 'div') ?>
                            <?php endif; ?>
                            <?php if ($item['issue'] !== null): ?>
                                <p class="cart-issue"><?= e($item['issue']) ?></p>
                            <?php endif; ?>
                        </div>

                        <form class="cart-qty" method="post" action="/cart.php">
                            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                            <label class="sr-only" for="qty-<?= (int) $item['id'] ?>">수량</label>
                            <input id="qty-<?= (int) $item['id'] ?>" class="qty-input" type="number" name="quantity"
                                   value="<?= (int) $item['quantity'] ?>" min="1" max="<?= (int) $item['limit'] ?>">
                            <button class="btn ghost small" type="submit">변경</button>
                        </form>

                        <p class="line-total"><?= format_price($item['line_total']) ?><small>원</small></p>

                        <form method="post" action="/cart.php">
                            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
                            <button class="text-button" type="submit">빼기</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>

            <aside class="cart-summary" aria-label="합계">
                <p class="summary-line">주문할 수 있는 상품 <?= $orderable ?>종</p>
                <p class="summary-total">합계 <strong class="cart-total"><?= format_price($total) ?><small>원</small></strong></p>
                <?php if ($orderable > 0): ?>
                    <!-- 주문서는 CI4 화면이다. 레거시 → CI4는 링크(GET)로만 넘어간다 (ADR 002).
                         주문서를 여는 순간 재고를 30분 잡아 두므로, 그 사실을 미리 알려 준다 -->
                    <a class="btn pay" href="/checkout">주문하기</a>
                    <p class="summary-note">주문서를 열면 담은 상품의 재고를 30분 동안 잡아 둡니다.</p>
                <?php else: ?>
                    <p class="summary-note">지금 주문할 수 있는 상품이 없습니다. 위 안내에 따라 장바구니를 정리해 주세요.</p>
                <?php endif; ?>
            </aside>
        </div>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
