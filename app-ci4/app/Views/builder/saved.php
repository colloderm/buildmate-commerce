<?php
/**
 * 내 견적 /builder/saved (5단계 Task 10). 로그인 회원만 (member 필터). 최근 저장 순, 회원당 Builds::MAX_PER_MEMBER개.
 *
 * 줄 하나 = 견적 하나. 견적 화면의 슬롯과 같은 왼쪽 세로 접점 띠가 지금 검사 결과를 말한다
 * (금색 = 문제 없음, 빨강 = 문제 있음, 회색 = 판매 중인 부품이 남지 않음). 결과는 글자로도 적는다.
 * 합계·문제 수는 저장할 때 값이 아니라 지금 기준 (Controllers\Builder::saved가 견적마다 다시 검사).
 *
 * 받는 값: 레이아웃 값 + $builds (list<{id, name, token, created_at, query, review}>)
 *
 * @var \CodeIgniter\View\View $this
 */

use App\Services\Builds;
use BuildMate\Shared\ShopFormat;

$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap builder-page">
    <div class="crumb"><a href="/">홈</a> &gt; <a href="/builder">PC 견적</a> &gt; 내 견적</div>

    <div class="list-head">
        <div>
            <h1>내 견적</h1>
            <p class="builder-lead">저장한 견적 <?= count($builds) ?>/<?= Builds::MAX_PER_MEMBER ?>개. 합계와 검사 결과는 지금 가격·재고 기준입니다.</p>
        </div>
        <a class="btn small ghost" href="/builder">새 견적 만들기</a>
    </div>

    <?php if ($builds === []): ?>
        <div class="empty-builds">
            <p>저장한 견적이 없습니다. PC 견적에서 부품을 고른 뒤 요약 칸의 "저장"을 누르면 여기에 남습니다.</p>
            <a class="btn" href="/builder">PC 견적 만들기</a>
        </div>
    <?php else: ?>
        <ol class="saved-builds">
            <?php foreach ($builds as $build):
                $review   = $build['review'];
                $count    = count($review['query']);
                $problems = count($review['problems']);
                $state    = $count === 0 ? 'empty' : ($problems > 0 ? 'problem' : 'ok');
                $url      = base_url("builder/s/{$build['token']}");
                ?>
                <li class="saved-build is-<?= $state ?>">
                    <span class="saved-name">
                        <a href="/builder/s/<?= esc($build['token']) ?>"><?= esc($build['name']) ?></a>
                        <small><?= date('Y.m.d', strtotime($build['created_at'])) ?> 저장, 부품 <?= $count ?>개</small>
                    </span>
                    <span class="saved-total"><?= ShopFormat::price($review['total']) ?><small>원</small></span>
                    <span class="saved-state">
                        <?php if ($state === 'empty'): ?>판매 중인 부품 없음<?php elseif ($state === 'problem'): ?>문제 <?= $problems ?>건<?php else: ?>문제 없음<?php endif; ?>
                    </span>
                    <span class="saved-actions">
                        <button class="btn small ghost" type="button" data-copy="<?= esc($url) ?>" hidden>주소 복사</button>
                        <form method="post" action="/builder/saved/<?= $build['id'] ?>/delete" data-confirm="'<?= esc($build['name']) ?>' 견적을 지울까요? 공유한 주소도 더는 열리지 않습니다.">
                            <?= csrf_field() ?>
                            <button class="btn small ghost danger" type="submit">지우기</button>
                        </form>
                    </span>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</main>
<script src="/assets/js/builds.js?v=<?= esc((string) filemtime(ROOTPATH . '../legacy/public/assets/js/builds.js'), 'attr') ?>" defer></script>
<?php $this->endSection(); ?>
