<?php
/**
 * 레거시 마이페이지 틀 (2단계 Task 7). 로그인 회원만. 레거시로 유지하는 화면이다 (설계 6.1).
 *
 * - 회원 정보: 이름, 이메일, 가입일 (본인에게만 보이는 화면이라 이메일을 보여 준다)
 * - 장바구니 요약: 담긴 상품 종류 수
 * - 주문 내역·적립금: 3단계(주문/결제)에서 채운다. 지금은 숨기지 않고 "준비 중"으로 분명히 표시한다 (설계 2.3)
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$member = require_member('/mypage.php', '마이페이지는 로그인한 뒤 볼 수 있습니다.');

// 로그인 판단(SharedAuth)은 이름·이메일만 돌려주므로 가입일은 따로 조회한다. 쿠키로 확인한 본인 번호로만 조회
$stmt = db()->prepare('SELECT name, email, created_at FROM members WHERE id = ?');
$stmt->execute([$member['id']]);
$profile = $stmt->fetch();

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
        </section>

        <section class="panel">
            <h2>장바구니</h2>
            <p class="panel-figure">담긴 상품 <strong><?= cart_count((int) $member['id']) ?></strong>종</p>
            <a class="btn ghost" href="/cart.php">장바구니 보기</a>
        </section>

        <!-- 아직 없는 기능: 점선 테두리로 "준비 중"임을 구조로도 보여 준다 -->
        <section class="panel is-pending">
            <h2>주문 내역</h2>
            <p>주문 기능과 함께 열립니다. 주문한 상품의 배송 상태와 취소를 여기에서 확인할 수 있게 됩니다.</p>
        </section>

        <section class="panel is-pending">
            <h2>적립금</h2>
            <p>주문 기능과 함께 열립니다. 구매를 확정하면 결제 금액의 1%가 쌓이고, 다음 주문에서 쓸 수 있습니다.</p>
        </section>
    </div>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
