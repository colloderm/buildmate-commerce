<?php
/**
 * 상품 엑셀 일괄 등록: 미리보기 (4단계 Task 7). 검사를 통과한 파일의 상품을 보여 주고 등록·취소를 받는다.
 * 받는 값: $rows(ProductImport::inspect 결과: row, category_id, name, brand, price, stock, status, description),
 *          $pending(token, name, rows), $categories(번호 → 이름), $statuses + 레이아웃 값
 *
 * 등록 단추 막대는 화면 위에 붙어 따라온다(sticky): 1,000줄을 내려 보다가도 바로 등록·취소할 수 있게.
 * 줄 칸은 업로드 화면의 오류 표와 같은 엑셀 줄 번호 모양 (같은 파일의 같은 줄).
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$count = number_format(count($rows));
?>
<form class="import-confirm" method="post" action="/admin/products/import/confirm">
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= esc($pending['token'], 'attr') ?>">
    <div>
        <h2><?= $count ?>개 상품을 등록합니다</h2>
        <p><?= esc($pending['name']) ?>의 모든 줄이 검사를 통과했습니다. 아직 등록하지 않았습니다.</p>
    </div>
    <button class="btn ghost" type="submit" name="cancel" value="1">취소</button>
    <button class="btn" type="submit"><?= $count ?>개 상품 등록</button>
</form>

<table class="admin-table sheet-table product-table">
    <thead>
        <tr>
            <th class="row-no" scope="col">줄</th><th scope="col">상품</th><th scope="col">카테고리</th>
            <th class="num" scope="col">가격</th><th class="num" scope="col">재고</th><th scope="col">판매 상태</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($rows as $row): ?>
            <tr<?= $row['status'] === 'hidden' ? ' class="is-hidden"' : '' ?>>
                <td class="row-no"><?= number_format($row['row']) ?></td>
                <td class="product-name"><span class="muted"><?= esc($row['brand']) ?></span><?= esc($row['name']) ?></td>
                <td><?= esc($categories[$row['category_id']] ?? '') ?></td>
                <td class="num"><?= number_format($row['price']) ?>원</td>
                <td class="num"><?= number_format($row['stock']) ?></td>
                <td<?= $row['status'] === 'hidden' ? ' class="muted"' : '' ?>><?= esc($statuses[$row['status']]) ?></td>
            </tr>
        <?php endforeach ?>
    </tbody>
</table>
<p class="admin-note">등록하면 한 번에 모두 들어가고 작업 로그에 한 줄 남습니다. 확인 직전에 한 번 더 검사해서,
    그사이 같은 상품이 등록됐다면 아무것도 넣지 않고 이유를 알려 줍니다.</p>
<?php $this->endSection() ?>
