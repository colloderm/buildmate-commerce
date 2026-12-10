<?php
/**
 * PC 견적 화면 (5단계 Task 9, 설계 5.1, 와이어프레임 ①). 처음부터 CI4 화면, 공통 쇼핑몰 레이아웃을 쓴다.
 *
 * 견적 = 주소. 부품을 고르기·바꾸기·빼기는 모두 "그 칸만 바뀐 견적 주소" 링크라 서버가 다시 검사해 그린다 (JS 없음).
 * 고르기를 누르면 그 칸이 아래로 열려 상품 목록(builder/_picker)이 나온다 (6단계 Task 7). 요약 칸 아래에 장바구니 담기(Task 9)와 견적 저장(Task 10).
 *
 * 디자인 (새 색 없음): 칸 하나 = 메인보드 슬롯 하나. 왼쪽 가장자리의 금색 접점 띠가 상태를 말한다
 *   맞음 = 금색, 바꿔야 함 = 빨강, 확인 불가 = 호박색, 비었음 = 빈 테두리.
 *   고르는 중인 칸은 띠가 열린 목록 끝까지 이어진다 (이 자리에 꽂을 부품을 고르는 중).
 *   색만으로 알리지 않도록 상태는 항상 글자로도 적는다. 오른쪽 요약 칸은 머리글과 같은 그래파이트(비교함 막대와 같은 재료).
 *
 * 받는 값 (Controllers\Builder::index): 레이아웃 값($member 포함) + $review (PcBuilder::review), $picker (열린 칸의 목록, 없으면 null)
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\PcBuilder;
use BuildMate\Shared\ShopFormat;

$parts    = $review['parts'];
$problems = $review['problems'];
$unknown  = $review['unknown'];
$chosen   = count($review['query']);
// 칸 상태 → 표시 글자 (빈 칸은 글자 없음: 테두리만으로 충분하고, 필수 여부는 요약 칸이 말한다)
$stateText = ['ok' => '맞음', 'problem' => '바꿔야 함', 'unknown' => '확인 불가', 'empty' => ''];

/** 이 칸만 바꾼 견적 주소 ($id가 null이면 그 칸을 뺀 주소). 칸 순서는 항상 화면 순서 */
$swapUrl = static function (string $slot, ?int $id) use ($review): string {
    $query = array_filter(array_replace(array_fill_keys(array_keys(PcBuilder::SLOTS), null), $review['query'], [$slot => $id]));

    return '/builder' . ($query === [] ? '' : '?' . http_build_query($query));
};
/** 이 칸을 연 주소 (#slot-…: 열린 칸이 바로 보이게) */
$pickUrl = static fn (string $slot): string => '/builder?' . http_build_query($review['query'] + ['pick' => $slot]) . "#slot-{$slot}";

$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap builder-page">
    <div class="crumb"><a href="/">홈</a> &gt; PC 견적</div>

    <div class="list-head">
        <div>
            <h1>PC 견적</h1>
            <p class="builder-lead">부품을 고르면 서로 맞는지 바로 확인합니다. 고른 부품은 이 화면 주소에 담겨 있어 그대로 공유할 수 있습니다.</p>
        </div>
        <?php if ($chosen > 0): ?>
            <a class="btn small ghost" href="/builder">처음부터 다시</a>
        <?php endif; ?>
    </div>

    <?php foreach ($review['notices'] as $notice): ?>
        <p class="flash" role="status"><?= esc($notice) ?></p>
    <?php endforeach; ?>

    <div class="builder">
        <ol class="builder-slots is-editable" aria-label="견적 부품">
            <?php foreach (PcBuilder::SLOTS as $slot => [$name, $required]):
                $part  = $parts[$slot];
                $state = $review['slots'][$slot]['state'];
                $open  = $picker !== null && $picker['slot'] === $slot;
                ?>
                <li class="build-slot is-<?= $state ?><?= $open ? ' is-open' : '' ?>" id="slot-<?= $slot ?>">
                    <svg class="build-icon" aria-hidden="true"><use href="#i-<?= $slot ?>"/></svg>
                    <span class="build-name"><?= esc($name) ?><?php if (! $required): ?> <small>선택</small><?php endif; ?></span>
                    <span class="build-part">
                        <?php if ($part !== null): ?>
                            <a href="/products/<?= $part['id'] ?>"><span class="brand"><?= esc($part['brand']) ?></span> <?= esc($part['name']) ?></a>
                        <?php else: ?>
                            <span class="build-none">고르지 않음</span>
                        <?php endif; ?>
                    </span>
                    <span class="build-price">
                        <?php if ($part !== null): ?>
                            <?php if ($part['deal']): ?><span class="deal-tag">특가</span><?php endif; ?>
                            <?= ShopFormat::price($part['unit_price']) ?><small>원</small>
                        <?php endif; ?>
                    </span>
                    <span class="build-state"><?= $stateText[$state] ?></span>
                    <span class="build-actions">
                        <?php if ($open): ?>
                            <a class="btn small ghost" href="<?= esc($swapUrl($slot, $part['id'] ?? null)) ?>" aria-label="<?= esc($name) ?> 목록 닫기">닫기</a>
                        <?php else: ?>
                            <a class="btn small ghost" href="<?= esc($pickUrl($slot)) ?>" aria-label="<?= esc($name) ?> <?= $part === null ? '고르기' : '바꾸기' ?>"><?= $part === null ? '고르기' : '바꾸기' ?></a>
                        <?php endif; ?>
                        <?php if ($part !== null): ?>
                            <a class="btn small ghost" href="<?= esc($swapUrl($slot, null)) ?>" aria-label="<?= esc($name) ?> 빼기">빼기</a>
                        <?php endif; ?>
                    </span>
                    <?php if ($part !== null && $part['sold_out']): ?>
                        <span class="build-note">지금 품절인 부품입니다. 재입고되면 주문할 수 있습니다.</span>
                    <?php endif; ?>
                    <?php if ($open): ?>
                        <?= view('builder/_picker', ['picker' => $picker, 'pickerName' => $name, 'pickerBuild' => $review['query'], 'pickerSwap' => $swapUrl]) ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>

        <aside class="builder-summary" aria-label="견적 요약">
            <p class="summary-total"><span>합계</span> <strong><?= ShopFormat::price($review['total']) ?><small>원</small></strong></p>
            <p class="summary-verdict">
                <?php if ($chosen === 0): ?>
                    부품을 하나 고르면 검사를 시작합니다.
                <?php elseif ($problems !== []): ?>
                    <strong class="is-problem">문제 <?= count($problems) ?>건</strong> 아래 추천 부품으로 바꿔 보세요.
                <?php else: ?>
                    <strong class="is-ok">문제 없음</strong> 고른 부품끼리 맞습니다.
                <?php endif; ?>
            </p>
            <?php if ($unknown !== []): ?>
                <p class="summary-line">확인할 수 없음 <?= count($unknown) ?>건 (스펙 정보 부족)</p>
            <?php endif; ?>
            <?php if ($chosen > 0 && $review['passed'] !== []): ?>
                <p class="summary-line">통과한 검사 <?= count($review['passed']) ?>건</p>
            <?php endif; ?>
            <?php if ($review['missing'] !== []): ?>
                <p class="summary-line">아직 고르지 않은 필수 부품: <?= esc(implode(', ', $review['missing'])) ?></p>
            <?php endif; ?>
            <?php if ($chosen > 0): ?>
                <!-- 견적 전체 장바구니 담기: 지금 견적의 부품 번호를 그대로 보낸다 (POST + CSRF).
                     비로그인이면 로그인 화면을 거쳐 돌아오면서 담긴다 (Controllers\Builder::cart) -->
                <form class="builder-cart" method="post" action="/builder/cart">
                    <?= csrf_field() ?>
                    <?php foreach ($review['query'] as $slot => $id): ?>
                        <input type="hidden" name="<?= $slot ?>" value="<?= $id ?>">
                    <?php endforeach; ?>
                    <button class="btn" type="submit">견적 부품 <?= $chosen ?>개 장바구니에 담기</button>
                    <?php if ($member === null): ?>
                        <p class="summary-line">누르면 로그인 화면으로 갑니다. 로그인하면 바로 담깁니다.</p>
                    <?php endif; ?>
                </form>
                <!-- 견적 저장 (Task 10): 이름을 붙여 내 견적에 남기고 공유 주소를 받는다. 비로그인은 로그인하고 이 견적으로 돌아와 다시 누른다 -->
                <?php if ($member !== null): ?>
                    <form class="builder-save" method="post" action="/builder/save">
                        <?= csrf_field() ?>
                        <?php foreach ($review['query'] as $slot => $id): ?>
                            <input type="hidden" name="<?= $slot ?>" value="<?= $id ?>">
                        <?php endforeach; ?>
                        <label for="build-name">견적 이름 <small>비우면 오늘 날짜</small></label>
                        <span class="builder-save-row">
                            <input id="build-name" name="name" maxlength="50" autocomplete="off" placeholder="예: 게임용 견적">
                            <button class="btn small" type="submit">저장</button>
                        </span>
                        <a class="summary-link" href="/builder/saved">내 견적 보기</a>
                    </form>
                <?php else: ?>
                    <p class="builder-save">
                        <a class="summary-link" href="/login.php?return=<?= rawurlencode('/builder?' . http_build_query($review['query'])) ?>&amp;reason=build">로그인하고 견적 저장하기</a>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </aside>
    </div>

    <?php if ($problems !== []): ?>
        <section class="builder-issues" aria-labelledby="issues-title">
            <h2 id="issues-title">고쳐야 할 점</h2>
            <?php foreach ($problems as $problem): ?>
                <div class="issue is-problem">
                    <h3><?= esc($problem['message']) ?></h3>
                    <p class="issue-detail"><?= esc($problem['detail']) ?></p>
                </div>
            <?php endforeach; ?>

            <?php foreach ($review['alternatives'] as $slot => $list): ?>
                <div class="swap">
                    <h3><?= esc(PcBuilder::SLOTS[$slot][0]) ?> 추천: 이 중 하나로 바꾸면 맞습니다</h3>
                    <?php if ($list === []): ?>
                        <p class="swap-none">지금 판매 중인 상품 중에는 이 칸에 맞는 것이 없습니다. 다른 칸의 부품을 바꿔 보세요.</p>
                    <?php else: ?>
                        <ul>
                            <?php foreach ($list as $alt): ?>
                                <li>
                                    <span class="swap-name"><span class="brand"><?= esc($alt['brand']) ?></span> <?= esc($alt['name']) ?></span>
                                    <span class="swap-price"><?= ShopFormat::price($alt['unit_price']) ?><small>원</small></span>
                                    <a class="btn small ghost" href="<?= esc($swapUrl($slot, $alt['id'])) ?>">이걸로 바꾸기</a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($unknown !== []): ?>
        <section class="builder-issues" aria-labelledby="unknown-title">
            <h2 id="unknown-title">확인할 수 없는 점</h2>
            <?php foreach ($unknown as $item): ?>
                <div class="issue is-unknown">
                    <h3><?= esc($item['name']) ?></h3>
                    <p class="issue-detail"><?= esc($item['detail']) ?> 맞는지 직접 확인해 주세요.</p>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
</main>
<?php $this->endSection(); ?>
