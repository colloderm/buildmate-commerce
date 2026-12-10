<?php
/**
 * PC 견적의 부품 고르기 목록 (6단계 Task 7, builder/index의 열린 칸 안에 그린다).
 *
 * 이름 검색(GET 폼)·정렬·쪽·고르기가 모두 주소라 JS 없이 동작하고, 새로고침·뒤로가기를 해도 고른 부품이 남는다.
 * 고르기 = 그 칸만 바뀐 견적 주소(pick 없음) → 목록이 닫히고 바로 검사 결과가 나온다.
 *
 * 받는 값 (이름 앞 picker: 조각에 넘긴 값은 레이아웃에도 보이므로 겹치지 않게)
 *   $picker      Controllers\Builder::picker (slot, q, sort, page, pages, total, products, deals)
 *   $pickerName  칸의 화면 이름, $pickerBuild 지금 견적 [칸 => 상품 번호], $pickerSwap fn(칸, 번호): 견적 주소
 */

use App\Services\ProductSearch;
use BuildMate\Shared\ShopFormat;

/** 목록 조건만 바꾼 주소 (조건을 바꾸면 1쪽부터). 기본값과 같은 조건은 주소에 쓰지 않는다 */
$pickerUrl = static function (array $change) use ($picker, $pickerBuild): string {
    $state = array_replace(['q' => $picker['q'], 'sort' => $picker['sort'], 'page' => 1], $change);
    $state = array_diff_assoc($state, ['q' => '', 'sort' => 'new', 'page' => 1]);

    return '/builder?' . http_build_query($pickerBuild + ['pick' => $picker['slot']] + $state) . "#slot-{$picker['slot']}";
};
?>
<div class="picker">
    <div class="picker-head">
        <form class="picker-search" method="get" action="/builder#slot-<?= $picker['slot'] ?>" role="search">
            <?php foreach ($pickerBuild as $pickerSlot => $pickerId): ?>
                <input type="hidden" name="<?= $pickerSlot ?>" value="<?= $pickerId ?>">
            <?php endforeach; ?>
            <input type="hidden" name="pick" value="<?= $picker['slot'] ?>">
            <?php if ($picker['sort'] !== 'new'): ?>
                <input type="hidden" name="sort" value="<?= esc($picker['sort']) ?>">
            <?php endif; ?>
            <label class="sr-only" for="picker-q"><?= esc($pickerName) ?> 이름이나 브랜드</label>
            <input id="picker-q" type="search" name="q" value="<?= esc($picker['q']) ?>" maxlength="50" autocomplete="off" placeholder="이름이나 브랜드로 찾기">
            <button class="btn small" type="submit">찾기</button>
        </form>
        <nav class="sort" aria-label="<?= esc($pickerName) ?> 정렬">
            <?php foreach (ProductSearch::SORTS as $key => [$label]): ?>
                <a href="<?= esc($pickerUrl(['sort' => $key])) ?>"<?= $key === $picker['sort'] ? ' aria-current="true"' : '' ?>><?= esc($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

    <?php if ($picker['products'] === []): ?>
        <p class="picker-none">
            <?php if ($picker['total'] > 0): ?>
                이 쪽에는 상품이 없습니다. <a href="<?= esc($pickerUrl([])) ?>">첫 쪽으로</a>
            <?php elseif ($picker['q'] !== ''): ?>
                '<?= esc($picker['q']) ?>'에 맞는 <?= esc($pickerName) ?>가 없습니다. 검색어를 줄여 보세요. <a href="<?= esc($pickerUrl(['q' => ''])) ?>">전체 보기</a>
            <?php else: ?>
                지금 판매 중인 <?= esc($pickerName) ?>가 없습니다.
            <?php endif; ?>
        </p>
    <?php else: ?>
        <p class="picker-count"><?= $picker['q'] === '' ? '판매 중인 ' . esc($pickerName) : "'" . esc($picker['q']) . "'(으)로 찾은 " . esc($pickerName) ?> <?= number_format($picker['total']) ?>개</p>
        <ul class="picker-list">
            <?php foreach ($picker['products'] as $product):
                $id                       = (int) $product['id'];
                $deal                     = $picker['deals'][$id] ?? null;
                [$stockClass, $stockText] = ShopFormat::stockStatus((int) $product['stock']);
                ?>
                <li>
                    <a class="picker-name" href="/products/<?= $id ?>"><span class="brand"><?= esc($product['brand']) ?></span> <?= esc($product['name']) ?></a>
                    <span class="stock<?= $stockClass !== '' ? ' ' . $stockClass : '' ?>"><?= esc($stockText) ?></span>
                    <span class="picker-price">
                        <?php if ($deal !== null): ?><span class="deal-tag">특가</span><?php endif; ?>
                        <?= ShopFormat::price($deal['price'] ?? (int) $product['price']) ?><small>원</small>
                    </span>
                    <?php if ($id === ($pickerBuild[$picker['slot']] ?? null)): ?>
                        <span class="picker-chosen">지금 고른 부품</span>
                    <?php elseif ((int) $product['stock'] > 0): ?>
                        <a class="btn small ghost" href="<?= esc($pickerSwap($picker['slot'], $id)) ?>" aria-label="<?= esc($product['name']) ?> 고르기">고르기</a>
                    <?php else: ?>
                        <button class="btn small ghost" type="button" disabled>품절</button>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?= view('_pager', ['page' => $picker['page'], 'pages' => $picker['pages'], 'url' => static fn (int $n): string => $pickerUrl(['page' => $n]), 'label' => "{$pickerName} 목록 쪽"]) ?>
    <?php endif; ?>
</div>
