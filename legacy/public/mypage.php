<?php
/**
 * 레거시 마이페이지 틀 (2단계 Task 7). 로그인 회원만. 레거시로 유지하는 화면이다 (설계 6.1).
 *
 * - 회원 정보: 이름, 이메일, 가입일 (본인에게만 보이는 화면이라 이메일을 보여 준다)
 * - 장바구니 요약: 담긴 상품 종류 수
 * - 최근 주문 3건과 적립금 잔액 (3단계 Task 7). 주문 내역 전체·취소·구매 확정은 CI4 화면(/orders)으로 보낸다
 * - 저장한 견적 최근 3개 (5단계 Task 10). 읽기만 한다: 저장·삭제는 CI4 화면(/builder, /builder/saved)에서
 * - 찜한 상품 최근 5개 (12단계 Task 2). 읽기만 한다: 빼기·담기는 CI4 화면(/wishlist)에서
 * - 내 질문 최근 5개 (9단계 Task 4). 질문·답변 내용은 상품 화면 Q&A에서 본다(여기는 상품·답변 상태·날짜만)
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$member = require_member('/mypage.php', '마이페이지는 로그인한 뒤 볼 수 있습니다.');

// 로그인 판단(SharedAuth)은 이름·이메일만 돌려주므로 가입일은 따로 조회한다. 쿠키로 확인한 본인 번호로만 조회
$stmt = db()->prepare('SELECT name, email, created_at FROM members WHERE id = ?');
$stmt->execute([$member['id']]);
$profile = $stmt->fetch();

// 최근 주문 3건 (3단계 Task 7). 결제가 승인된 주문만: CI4 주문 내역(/orders)과 같은 기준. 전체 목록·취소는 CI4 화면에서
$stmt = db()->prepare(
    "SELECT o.order_no, o.paid_total,
            (SELECT product_name FROM order_items WHERE order_id = o.id ORDER BY id LIMIT 1) AS first_name,
            (SELECT COUNT(*) FROM order_items WHERE order_id = o.id) AS item_count
       FROM orders o
       JOIN payments p ON p.order_id = o.id
      WHERE o.member_id = ? AND p.status = 'approved'
      ORDER BY o.id DESC
      LIMIT 3"
);
$stmt->execute([$member['id']]);
$recent_orders = $stmt->fetchAll();

// 적립금 잔액: 만료되지 않은 적립 건의 남은 금액 합. CI4 PointLedger::balance()와 같은 계산을 레거시에 한 번 더 쓴다
// (레거시는 CI4 클래스를 부르지 않는다. 두 값이 같은지는 scripts/check-checkout.sh가 확인한다)
$stmt = db()->prepare("SELECT COALESCE(SUM(remaining), 0) FROM point_entries WHERE member_id = ? AND type = 'earn' AND expires_at > ?");
$stmt->execute([$member['id'], date('Y-m-d H:i:s')]);
$point_balance = (int) $stmt->fetchColumn();

// 저장한 견적 최근 3개와 전체 수 (5단계 Task 10). 표는 CI4 마이그레이션 builds·build_items. 견적 이름은 회원이 쓴 글이라 출력 때 e()
// 가격·호환성은 견적을 열 때 CI4가 다시 계산하므로 여기서는 이름·날짜·부품 수만 보여 준다
$stmt = db()->prepare(
    'SELECT b.name, b.share_token, b.created_at,
            (SELECT COUNT(*) FROM build_items WHERE build_id = b.id) AS part_count
       FROM builds b
      WHERE b.member_id = ?
      ORDER BY b.id DESC
      LIMIT 3'
);
$stmt->execute([$member['id']]);
$recent_builds = $stmt->fetchAll();
$stmt = db()->prepare('SELECT COUNT(*) FROM builds WHERE member_id = ?');
$stmt->execute([$member['id']]);
$build_count = (int) $stmt->fetchColumn();

// 찜한 상품 최근 5개와 전체 수 (12단계 Task 2). 표는 CI4 마이그레이션 wishlist_items, (member_id, created_at) 인덱스로 찾는다
$stmt = db()->prepare(
    'SELECT w.product_id, w.created_at, p.name, p.status
       FROM wishlist_items w
       JOIN products p ON p.id = w.product_id
      WHERE w.member_id = ?
      ORDER BY w.created_at DESC, w.product_id DESC
      LIMIT 5'
);
$stmt->execute([$member['id']]);
$recent_wishes = $stmt->fetchAll();
$stmt = db()->prepare('SELECT COUNT(*) FROM wishlist_items WHERE member_id = ?');
$stmt->execute([$member['id']]);
$wish_count = (int) $stmt->fetchColumn();

// 내 질문 최근 5개와 전체 수 (9단계 Task 4). 표는 CI4 마이그레이션 product_questions. member_id 인덱스(외래 키)로 찾는다
// 판매 중지 상품은 상세가 404라 링크를 빼고 이름만 보여 준다
$stmt = db()->prepare(
    'SELECT q.product_id, q.answer IS NOT NULL AS answered, q.created_at, p.name, p.status
       FROM product_questions q
       JOIN products p ON p.id = q.product_id
      WHERE q.member_id = ?
      ORDER BY q.id DESC
      LIMIT 5'
);
$stmt->execute([$member['id']]);
$recent_questions = $stmt->fetchAll();
$stmt = db()->prepare('SELECT COUNT(*) FROM product_questions WHERE member_id = ?');
$stmt->execute([$member['id']]);
$question_count = (int) $stmt->fetchColumn();

$page_title = '마이페이지';
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <div class="list-head">
        <h1>마이페이지</h1>
    </div>

    <div class="mypage">
        <section class="panel">
            <h2>회원 정보</h2>
            <dl class="info">
                <dt>이름</dt>
                <dd><?= e($profile['name']) ?></dd>
                <dt>이메일</dt>
                <dd><?= e($profile['email']) ?></dd>
                <dt>가입일</dt>
                <dd><?= e(date('Y년 n월 j일', strtotime($profile['created_at']))) ?></dd>
            </dl>
            <!-- 9단계 Task 2: 비밀번호 변경 (바꾸면 다른 기기의 로그인이 풀린다) -->
            <a class="btn ghost panel-link" href="/password.php">비밀번호 변경</a>
        </section>

        <section class="panel">
            <h2>장바구니</h2>
            <p class="panel-figure">담긴 상품 <strong><?= cart_count((int) $member['id']) ?></strong>종</p>
            <a class="btn ghost" href="/cart.php">장바구니 보기</a>
        </section>

        <section class="panel">
            <h2>최근 주문</h2>
            <?php if ($recent_orders === []): ?>
                <p class="panel-figure">아직 결제한 주문이 없습니다.</p>
            <?php else: ?>
                <ul class="mini-orders">
                    <?php foreach ($recent_orders as $order): ?>
                        <li>
                            <a href="/orders/<?= e(rawurlencode($order['order_no'])) ?>"><?= e($order['order_no']) ?></a>
                            <span><?= e($order['first_name']) ?><?= (int) $order['item_count'] > 1 ? ' 외 ' . ((int) $order['item_count'] - 1) . '건' : '' ?></span>
                            <span class="amount"><?= number_format((int) $order['paid_total']) ?>원</span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <a class="btn ghost" href="/orders">주문 내역 전체 보기</a>
        </section>

        <section class="panel">
            <h2>적립금</h2>
            <p class="panel-figure">쓸 수 있는 적립금 <strong><?= number_format($point_balance) ?></strong>원</p>
            <p>구매를 확정하면 결제 금액의 1%가 쌓이고 1년 동안 쓸 수 있습니다. 주문서에서 사용합니다.</p>
            <a class="btn ghost panel-link" href="/points.php">적립금 내역 보기</a>
        </section>

        <section class="panel">
            <h2>저장한 견적</h2>
            <?php if ($recent_builds === []): ?>
                <p class="panel-figure">저장한 견적이 없습니다.</p>
                <p>PC 견적에서 부품을 고르고 저장하면 공유 주소가 생깁니다.</p>
                <a class="btn ghost panel-link" href="/builder">PC 견적 만들기</a>
            <?php else: ?>
                <ul class="mini-orders">
                    <?php foreach ($recent_builds as $build): ?>
                        <li>
                            <a href="/builder/s/<?= e($build['share_token']) ?>"><?= e($build['name']) ?></a>
                            <span>부품 <?= (int) $build['part_count'] ?>개</span>
                            <span class="amount"><?= e(date('Y.m.d', strtotime($build['created_at']))) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <a class="btn ghost" href="/builder/saved">전체 보기 (<?= $build_count ?>개)</a>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>찜한 상품</h2>
            <?php if ($recent_wishes === []): ?>
                <p class="panel-figure">찜한 상품이 없습니다.</p>
                <p>상품 목록이나 상세에서 하트를 누르면 여기에 모입니다.</p>
            <?php else: ?>
                <ul class="mini-orders">
                    <?php foreach ($recent_wishes as $wish): ?>
                        <li>
                            <?php if ($wish['status'] === 'on_sale'): ?>
                                <a href="/products/<?= (int) $wish['product_id'] ?>"><?= e($wish['name']) ?></a>
                                <span></span>
                            <?php else: ?>
                                <span><?= e($wish['name']) ?></span>
                                <span>판매 중지</span>
                            <?php endif; ?>
                            <span class="amount"><?= e(date('Y.m.d', strtotime($wish['created_at']))) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <a class="btn ghost" href="/wishlist">전체 보기 (<?= $wish_count ?>개)</a>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>내 질문</h2>
            <?php if ($recent_questions === []): ?>
                <p class="panel-figure">남긴 질문이 없습니다.</p>
                <p>산 상품의 상세 화면 아래 "상품 Q&amp;A"에서 질문할 수 있습니다. 답변이 달리면 메일로 알려 드립니다.</p>
            <?php else: ?>
                <ul class="mini-orders">
                    <?php foreach ($recent_questions as $question): ?>
                        <li>
                            <?php if ($question['status'] === 'on_sale'): ?>
                                <a href="/products/<?= (int) $question['product_id'] ?>#qna"><?= e($question['name']) ?></a>
                            <?php else: ?>
                                <span><?= e($question['name']) ?></span>
                            <?php endif; ?>
                            <span><?= (int) $question['answered'] === 1 ? '답변 완료' : '답변 대기' ?></span>
                            <span class="amount"><?= e(date('Y.m.d', strtotime($question['created_at']))) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($question_count > count($recent_questions)): ?>
                    <p>최근 <?= count($recent_questions) ?>개만 보입니다 (전체 <?= $question_count ?>개).</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
