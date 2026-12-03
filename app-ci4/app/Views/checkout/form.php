<?php
/**
 * 원페이지 주문서 화면 (3단계 Task 4). 컨트롤러: App\Controllers\Checkout::index
 *
 * 한 화면에 주문 상품 → 배송지 → 적립금 → 결제 수단을 두고, 오른쪽 합계 칸에서 결제한다(장바구니와 같은 2단 구성).
 * 디자인은 확정된 shop.css(코발트 & 알루미늄)를 그대로 쓰고, 이 화면에만 있는 것은 "재고 확보" 띠 하나다:
 * 금색 접점 무늬(메모리 단자)로 "이 상품들은 지금 내 몫으로 꽂혀 있다"를 보여 준다.
 *
 * 결제하기를 누르면 POST /checkout(Task 5)이 주문을 만들고 모의 결제창으로 보낸다.
 * 제출이 거부되면 같은 화면을 $errors(이유)·$old(입력했던 값)와 함께 다시 그린다.
 * 모든 출력은 esc()로 이스케이프한다 (상품 이름·회원 이름은 사람이 입력한 값).
 *
 * @var \CodeIgniter\View\View $this
 * @var list<array<string, mixed>> $items   선점에 성공한 상품
 * @var list<array<string, mixed>> $blocked 주문할 수 없는 상품 (issue = 이유)
 * @var list<string>               $errors  제출이 거부된 이유 (처음 열 때는 빈 목록)
 * @var array<string, string>      $old     거부된 제출에서 고객이 입력했던 값
 */
$time = static fn (string $datetime): string => date('H:i', strtotime($datetime));
// 다시 그릴 때는 고객이 입력했던 값을, 처음에는 기본값을 채운다
$value = static fn (string $field, string $default): string => $old[$field] ?? $default;
?>
<?= $this->extend('layouts/shop') ?>

<?= $this->section('content') ?>
<main class="wrap">
    <div class="list-head">
        <h1>주문서 <span class="total">상품 <?= count($items) ?>종</span></h1>
    </div>

    <?php if ($errors !== []): ?>
        <!-- 제출이 거부된 이유. 화면을 다시 그리자마자 화면 읽기 프로그램이 읽도록 alert -->
        <div class="flash flash-error" role="alert">
            <?php foreach ($errors as $error): ?>
                <p><?= esc($error) ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($holdUntil !== null): ?>
        <p class="hold-band" role="status">
            담은 상품의 재고를 <strong><?= esc($time($holdUntil)) ?>까지</strong> 잡아 두었습니다.
            이 시각이 지나면 다른 고객도 살 수 있습니다.
        </p>
    <?php endif; ?>

    <?php if ($blocked !== []): ?>
        <!-- 주문서에서 뺀 상품: 왜 빠졌는지 먼저 보여 준다 (장바구니와 같은 문구) -->
        <section class="panel checkout-blocked" aria-labelledby="blocked-title">
            <h2 id="blocked-title">주문서에서 뺀 상품 <?= count($blocked) ?>종</h2>
            <div class="rows">
                <?php foreach ($blocked as $item): ?>
                    <div class="order-row is-blocked">
                        <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($item['category_slug'], 'attr') ?>"/></svg></div>
                        <div>
                            <div class="brand"><?= esc($item['brand']) ?></div>
                            <span class="name"><?= esc($item['name']) ?></span>
                            <p class="cart-issue"><?= esc($item['issue']) ?></p>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="panel-action"><a href="/cart.php">장바구니에서 정리하기</a></p>
        </section>
    <?php endif; ?>

    <?php if ($items === []): ?>
        <section class="empty">
            <p>지금 주문할 수 있는 상품이 없습니다. 위 이유를 확인하고 장바구니를 정리해 주세요.</p>
            <a class="btn" href="/cart.php">장바구니로 돌아가기</a>
        </section>
    <?php else: ?>
        <form class="cart checkout" method="post" action="/checkout">
            <?= csrf_field() ?>
            <!-- 중복 결제 방지 키: 같은 주문서로 결제를 여러 번 눌러도 주문은 1건 (Task 5) -->
            <input type="hidden" name="order_key" value="<?= esc($orderKey, 'attr') ?>">
            <!-- 고객이 본 상품 합계: 그사이 가격·수량이 바뀌었으면 서버가 다른 금액으로 결제하지 않고 거부한다 -->
            <input type="hidden" name="items_total" value="<?= (int) $itemsTotal ?>">

            <div class="checkout-main">
                <section class="panel" aria-labelledby="items-title">
                    <h2 id="items-title">주문 상품</h2>
                    <div class="rows">
                        <?php foreach ($items as $item): ?>
                            <div class="order-row">
                                <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= esc($item['category_slug'], 'attr') ?>"/></svg></div>
                                <div>
                                    <div class="brand"><?= esc($item['brand']) ?></div>
                                    <a class="name" href="/products/<?= (int) $item['product_id'] ?>"><?= esc($item['name']) ?></a>
                                    <?php if ($item['deal'] !== null): ?>
                                        <!-- 특가 (Task 6): 레거시 화면과 같은 금색 표시. 금액은 placeOrder와 같은 cartLines 값 -->
                                        <div class="unit-price"><span class="deal-tag">특가</span> <s><span class="sr-only">정가 </span><?= number_format((int) $item['price']) ?>원</s> <?= number_format($item['unit_price']) ?>원 × <?= (int) $item['quantity'] ?>개 (1인 1개)</div>
                                    <?php else: ?>
                                        <div class="unit-price"><?= number_format($item['unit_price']) ?>원 × <?= (int) $item['quantity'] ?>개</div>
                                    <?php endif; ?>
                                    <div class="held"><?= esc($time($item['expires_at'])) ?>까지 확보</div>
                                </div>
                                <p class="line-total"><?= number_format($item['line_total']) ?><small>원</small></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="panel" aria-labelledby="ship-title">
                    <h2 id="ship-title">배송지</h2>
                    <p class="sim-note">시뮬레이션 주문입니다. 실제 이름·연락처·주소를 넣지 마세요.</p>
                    <div class="fields">
                        <label>받는 분
                            <input type="text" name="receiver_name" value="<?= esc($value('receiver_name', $receiver['name']), 'attr') ?>" maxlength="50" required autocomplete="off">
                        </label>
                        <label>연락처
                            <input type="tel" name="receiver_phone" value="<?= esc($value('receiver_phone', $receiver['phone']), 'attr') ?>" maxlength="20" required autocomplete="off">
                        </label>
                        <label class="wide">주소
                            <input type="text" name="address" value="<?= esc($value('address', $receiver['address']), 'attr') ?>" maxlength="200" required autocomplete="off">
                        </label>
                    </div>
                </section>

                <section class="panel" aria-labelledby="points-title">
                    <h2 id="points-title">적립금</h2>
                    <div class="fields">
                        <label>사용할 적립금 (원)
                            <!-- 기본값 0: 입력하지 않으면 쓰지 않는다 (2단계 교훈: "없음"을 유효한 값으로 바꾸지 않음) -->
                            <input type="number" name="points_used" value="<?= esc($value('points_used', '0'), 'attr') ?>" min="0" max="<?= min($pointBalance, $itemsTotal) ?>" step="1"
                                   inputmode="numeric" aria-describedby="points-balance">
                        </label>
                        <p id="points-balance" class="field-note">보유 적립금 <strong><?= number_format($pointBalance) ?>원</strong>. 결제 금액까지 쓸 수 있습니다.</p>
                    </div>
                </section>

                <section class="panel" aria-labelledby="pay-title">
                    <h2 id="pay-title">결제 수단</h2>
                    <label class="choice">
                        <input type="radio" name="pay_method" value="mock" checked>
                        모의 결제 <span class="field-note">시뮬레이션입니다. 실제로 돈이 나가지 않습니다.</span>
                    </label>
                </section>
            </div>

            <aside class="cart-summary" aria-label="결제 금액">
                <p class="summary-row"><span>상품 금액</span><span><?= number_format($itemsTotal) ?>원</span></p>
                <p class="summary-row"><span>배송비</span><span>무료</span></p>
                <p class="summary-row"><span>적립금 사용</span><span>입력한 만큼 빠집니다</span></p>
                <p class="summary-total">상품 합계 <strong><?= number_format($itemsTotal) ?><small>원</small></strong></p>
                <button class="btn pay" type="submit">결제하기</button>
                <p class="summary-note">다음 화면(모의 결제창)에서 적립금을 뺀 최종 금액을 확인하고 결제합니다. 재고는 <?= esc($time($holdUntil)) ?>까지 잡혀 있습니다.</p>
            </aside>
        </form>
    <?php endif; ?>
</main>
<?= $this->endSection() ?>
