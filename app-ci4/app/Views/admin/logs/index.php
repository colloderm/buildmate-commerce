<?php
/**
 * 관리자 작업 로그 (4단계 Task 2). owner만 들어온다(admin:logs.view).
 * 받는 값: $logs(id, at, actor|null, action, target, changes[], ip), $admins(id → name, email), $actions(종류 → 이름),
 *          $filters(from, to, admin, action), $total, $page, $pages + 레이아웃 값
 *
 * 필터는 GET 폼이라 주소에 남는다(그 주소를 다른 대표에게 보내면 같은 목록이 보인다). 페이지 링크도 필터를 이어 받는다.
 *
 * @var \CodeIgniter\View\View $this
 */
$this->extend('admin/layout');
$this->section('content');

$pageUrl = static fn (int $n): string => '/admin/logs?' . http_build_query(array_filter($filters + ['page' => $n], static fn ($v) => $v !== '' && $v !== 1));
?>
<form class="filter-bar" method="get" action="/admin/logs">
    <label>시작일 <input type="date" name="from" value="<?= esc($filters['from'], 'attr') ?>"></label>
    <label>종료일 <input type="date" name="to" value="<?= esc($filters['to'], 'attr') ?>"></label>
    <label>누가
        <select name="admin">
            <option value="">모든 관리자</option>
            <?php foreach ($admins as $id => $row): ?>
                <option value="<?= (int) $id ?>"<?= (int) $filters['admin'] === (int) $id ? ' selected' : '' ?>><?= esc($row['name']) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <label>종류
        <select name="action">
            <option value="">모든 종류</option>
            <?php foreach ($actions as $key => $label): ?>
                <option value="<?= esc($key, 'attr') ?>"<?= $filters['action'] === $key ? ' selected' : '' ?>><?= esc($label) ?></option>
            <?php endforeach ?>
        </select>
    </label>
    <button class="btn small" type="submit">보기</button>
    <span class="filter-count"><?= number_format($total) ?>건</span>
</form>

<?php if ($logs === []): ?>
    <p class="admin-empty">이 조건에 맞는 작업이 없습니다. 기간을 넓혀 보세요.</p>
<?php else: ?>
    <table class="admin-table log-table">
        <thead>
            <tr><th>언제</th><th>누가</th><th>무엇을</th><th>대상</th><th>바뀐 내용</th><th>접속 주소</th></tr>
        </thead>
        <tbody>
            <?php foreach ($logs as $log): ?>
                <tr data-log="<?= $log['id'] ?>">
                    <td class="muted nowrap"><?= esc($log['at']) ?></td>
                    <td class="nowrap"><?= $log['actor'] === null ? '<span class="muted">서버 명령</span>' : esc($log['actor']) ?></td>
                    <td class="nowrap"><?= esc($log['action']) ?></td>
                    <td class="target"><?= esc($log['target']) ?></td>
                    <td class="changes">
                        <?php if ($log['changes'] === []): ?>
                            <span class="muted">값은 기록하지 않음</span>
                        <?php else: ?>
                            <?php foreach ($log['changes'] as $line): ?>
                                <span><?= esc($line) ?></span>
                            <?php endforeach ?>
                        <?php endif ?>
                    </td>
                    <td class="muted nowrap"><?= $log['ip'] === null ? '' : esc($log['ip']) ?></td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>

    <?php if ($pages > 1): ?>
        <nav class="pager" aria-label="작업 로그 페이지">
            <?php for ($i = 1; $i <= $pages; $i++): ?>
                <a href="<?= esc($pageUrl($i)) ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor ?>
        </nav>
    <?php endif ?>
<?php endif ?>
<p class="admin-note">작업 로그는 지우거나 고칠 수 없습니다. 비밀번호 값은 어디에도 남기지 않습니다.</p>
<?php $this->endSection() ?>
