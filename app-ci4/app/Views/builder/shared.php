<?php
/**
 * 저장한 견적의 공유 화면 /builder/s/{토큰} (5단계 Task 10, 설계 5.1 "링크로 공유"). 로그인 없이 누구나 읽는다.
 *
 * 견적 화면(builder/index)과 같은 재료: 칸 = 메인보드 슬롯(세로 금색 접점 띠), 오른쪽 그래파이트 요약 칸.
 * 다른 점: 고르기·바꾸기·빼기 버튼이 없다 (고치려면 "이 견적으로 시작"이 견적 화면으로 옮겨 준다).
 * 가격·호환성은 저장할 때가 아니라 지금 기준으로 다시 계산한 값이다 (숨김이 된 부품은 빈칸 + 안내).
 *
 * 받는 값 (Controllers\Builder::shared): 레이아웃 값($member 포함) + $build (Builds::byToken), $review (PcBuilder::review),
 *   $shareUrl (전체 주소), $isOwner (내 견적인지)
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\PcBuilder;
use BuildMate\Shared\ShopFormat;

$parts     = $review['parts'];
$problems  = $review['problems'];
$chosen    = count($review['query']);
$stateText = ['ok' => '맞음', 'problem' => '바꿔야 함', 'unknown' => '확인 불가', 'empty' => ''];
$startUrl  = '/builder' . ($chosen > 0 ? '?' . http_build_query($review['query']) : '');

$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap builder-page">
    <div class="crumb"><a href="/">홈</a> &gt; <a href="/builder">PC 견적</a> &gt; 공유한 견적</div>

    <div class="list-head">
        <div>
            <h1><?= esc($build['name']) ?></h1>
            <p class="builder-lead"><?= date('Y년 n월 j일', strtotime($build['created_at'])) ?>에 저장한 견적입니다. 가격과 호환성은 지금 기준으로 다시 확인한 결과입니다.</p>
        </div>
        <?php if ($isOwner): ?>
            <a class="btn small ghost" href="/builder/saved">내 견적 목록</a>
        <?php endif; ?>
    </div>

    <!-- 공유 주소: 읽기 전용 칸 (JS가 없어도 선택해 복사할 수 있다), 복사 버튼은 builds.js가 보이게 한다 -->
    <div class="share-strip">
        <label for="share-url">공유 주소</label>
        <input id="share-url" class="share-url" value="<?= esc($shareUrl) ?>" readonly>
        <button class="btn small ghost" type="button" data-copy="<?= esc($shareUrl) ?>" hidden>주소 복사</button>
    </div>

    <?php foreach ($review['notices'] as $notice): ?>
        <p class="flash" role="status"><?= esc($notice) ?></p>
    <?php endforeach; ?>

    <div class="builder">
        <ol class="builder-slots" aria-label="견적 부품">
            <?php foreach (PcBuilder::SLOTS as $slot => [$name, $required]):
                $part  = $parts[$slot];
                $state = $review['slots'][$slot]['state'];
                ?>
                <li class="build-slot is-<?= $state ?>">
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
                    <?php if ($part !== null && $part['sold_out']): ?>
                        <span class="build-note">지금 품절인 부품입니다. 재입고되면 주문할 수 있습니다.</span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>

        <aside class="builder-summary" aria-label="견적 요약">
            <p class="summary-total"><span>합계</span> <strong><?= ShopFormat::price($review['total']) ?><small>원</small></strong></p>
            <p class="summary-verdict">
                <?php if ($chosen === 0): ?>
                    지금 판매 중인 부품이 남아 있지 않습니다.
                <?php elseif ($problems !== []): ?>
                    <strong class="is-problem">문제 <?= count($problems) ?>건</strong> 이 견적으로 시작하면 바꿀 부품을 추천합니다.
                <?php else: ?>
                    <strong class="is-ok">문제 없음</strong> 고른 부품끼리 맞습니다.
                <?php endif; ?>
            </p>
            <?php if ($review['unknown'] !== []): ?>
                <p class="summary-line">확인할 수 없음 <?= count($review['unknown']) ?>건 (스펙 정보 부족)</p>
            <?php endif; ?>
            <?php if ($chosen > 0 && $review['missing'] !== []): ?>
                <p class="summary-line">아직 고르지 않은 필수 부품: <?= esc(implode(', ', $review['missing'])) ?></p>
            <?php endif; ?>

            <?php if ($chosen > 0): ?>
                <!-- 버튼 둘이 한 폼: "바로 주문"은 then=checkout을 함께 보내 다 담기면 주문서로 간다 (Controllers\Builder::cart) -->
                <form class="builder-cart" method="post" action="/builder/cart">
                    <?= csrf_field() ?>
                    <?php foreach ($review['query'] as $slot => $id): ?>
                        <input type="hidden" name="<?= $slot ?>" value="<?= $id ?>">
                    <?php endforeach; ?>
                    <button class="btn" type="submit" name="then" value="checkout">바로 주문</button>
                    <p class="summary-line">장바구니에 다른 상품이 있으면 주문서에 함께 나옵니다.</p>
                    <button class="btn on-dark" type="submit">견적 부품 <?= $chosen ?>개 장바구니에 담기</button>
                    <?php if ($member === null): ?>
                        <p class="summary-line">누르면 로그인 화면으로 갑니다. 로그인하면 이어서 진행합니다.</p>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            <p class="builder-save"><a class="summary-link" href="<?= esc($startUrl) ?>">이 견적으로 시작</a></p>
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
        </section>
    <?php endif; ?>
</main>
<script src="/assets/js/builds.js?v=<?= esc((string) filemtime(ROOTPATH . '../legacy/public/assets/js/builds.js'), 'attr') ?>" defer></script>
<?php $this->endSection(); ?>
