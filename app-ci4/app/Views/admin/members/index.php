<?php
/**
 * 관리자 회원 목록 (4단계 Task 9). 모든 역할이 들어온다(admin:members.view).
 * 받는 값: $members(id, email, name, created_at, balance, orders), $q(검색어), $masked(개인정보를 가렸나),
 *          $total, $page, $pages + 레이아웃 값
 *
 * 상품 목록처럼 이름 위·이메일 아래 두 줄. 숫자 칸은 적립금 잔액과 결제한 주문 수 두 개뿐이다:
 * 이 목록은 "누구에게 적립금을 줄까/되돌릴까"를 찾으러 오는 곳이라 잔액이 가장 중요한 숫자다.
 * data-member·data-balance·data-orders는 테스트가 보인 회원과 숫자를 읽는 표시다.
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$pageUrl = static fn (int $n): string => '/admin/members?' . http_build_query(($q === '' ? [] : ['q' => $q]) + ($n > 1 ? ['page' => $n] : []));
?>
<form class="filter-bar" method="get" action="/admin/members">
    <label>이메일·이름 <input type="search" name="q" value="<?= esc($q, 'attr') ?>" placeholder="앞부분부터"></label>
    <button class="btn small" type="submit">찾기</button>
    <span class="filter-count"><?= number_format($total) ?>명</span>
</form>

<?php if ($members === []): ?>
    <p class="admin-empty">이 조건에 맞는 회원이 없습니다. 이메일이나 이름의 앞부분으로 찾아 보세요.</p>
<?php else: ?>
    <table class="admin-table member-table">
        <thead>
            <tr><th class="num">번호</th><th>회원</th><th>가입일</th><th class="num">적립금 잔액</th><th class="num">결제한 주문</th></tr>
        </thead>
        <tbody>
            <?php foreach ($members as $member): ?>
                <tr data-member="<?= (int) $member['id'] ?>" data-balance="<?= (int) $member['balance'] ?>" data-orders="<?= (int) $member['orders'] ?>">
                    <td class="num muted"><?= (int) $member['id'] ?></td>
                    <td class="member-name">
                        <a href="/admin/members/<?= (int) $member['id'] ?>"><?= esc($member['name']) ?></a>
                        <span class="muted"><?= esc($member['email']) ?></span>
                    </td>
                    <td class="nowrap"><?= esc(substr($member['created_at'], 0, 10)) ?></td>
                    <td class="num nowrap<?= $member['balance'] > 0 ? ' point-plus' : ' muted' ?>"><?= number_format($member['balance']) ?>원</td>
                    <td class="num nowrap"><?= number_format($member['orders']) ?>건</td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="회원 목록 페이지">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<p class="admin-note">
    적립금 잔액은 지금 쓸 수 있는 금액(소멸일이 지나지 않은 적립금)입니다. 결제한 주문은 결제가 승인된 주문만 셉니다.
    <?= $masked ? '조회 전용 계정이라 이메일·이름을 가려서 보여 줍니다.' : '' ?>
</p>
<?php $this->endSection() ?>
