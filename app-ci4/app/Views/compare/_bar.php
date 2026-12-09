<?php
/**
 * 비교함 막대 (5단계 Task 7). 상품 목록·상세 아래에 붙고, 화면을 내려도 아래쪽에 남는다(sticky). 비교함이 비면 그리지 않는다.
 * 슬롯 핀 4개 = 비교함 자리. 담긴 만큼 금색(메인 슬롯·별점과 같은 금도금 단자 모양). 핀은 장식이라 화면 읽기 프로그램에는 글로 알린다.
 *
 * 받는 값: $compareBox (BaseController::compareBox 결과: ids, products, category)
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\CompareList;

if ($compareBox['ids'] === []) {
    return;
}
$filled = count($compareBox['ids']);
?>
<aside class="compare-bar" aria-label="비교함">
    <span class="compare-slots" aria-hidden="true"><?php for ($i = 1; $i <= CompareList::MAX; $i++): ?><span<?= $i <= $filled ? ' class="is-on"' : '' ?>></span><?php endfor; ?></span>
    <span class="compare-bar-count">비교함 <?= $filled ?>/<?= CompareList::MAX ?></span>
    <span class="compare-bar-names"><?= esc($compareBox['category']['name']) ?>: <?= esc(implode(', ', array_column($compareBox['products'], 'name'))) ?></span>
    <a class="btn small" href="/compare">비교하기</a>
</aside>
