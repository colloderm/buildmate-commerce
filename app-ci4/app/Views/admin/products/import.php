<?php
/**
 * 상품 엑셀 일괄 등록: 업로드 화면 (4단계 Task 7). products.manage만 들어온다.
 * 받는 값: $errors(고칠 곳 목록: row|null, column|null, reason), $fileName(거부된 파일 이름|null), $result(세션 안내|null),
 *          $slugs(카테고리 코드 → 이름), $maxRows, $maxStock, $maxPrice + 레이아웃 값
 *
 * 왼쪽: 하는 순서(양식 받기 → 채우기 → 검사). 진짜 순서라 번호를 붙인다. 오른쪽: 칸마다 적는 법과 카테고리 코드.
 * 거부되면 맨 위에 "고칠 곳" 표. 줄 번호 칸은 엑셀 왼쪽 줄 번호 칸처럼 회색 바탕·오른쪽 정렬로 그려,
 * 관리자가 자기 엑셀에서 같은 줄을 바로 찾게 한다(미리보기 표도 같은 모양). 이 화면에서 눈에 띄는 것은 이 한 가지다.
 *
 * @var \CodeIgniter\View\View $this
 */

$this->extend('admin/layout');
$this->section('content');

$shown = array_slice($errors, 0, 200);   // 1,000줄이 전부 틀려도 화면이 끝없이 길어지지 않게
?>
<p class="admin-back"><a href="/admin/products">상품 목록으로</a></p>
<?= view('admin/_result', ['result' => $result, 'error' => null]) ?>

<?php if ($errors !== []): ?>
    <section class="import-errors" role="alert" aria-labelledby="import-errors-title">
        <h2 id="import-errors-title">고칠 곳이 <?= number_format(count($errors)) ?>곳 있습니다. 아무것도 등록하지 않았습니다.</h2>
        <?php if ($fileName !== null && $fileName !== ''): ?>
            <p class="admin-note">올린 파일: <?= esc($fileName) ?></p>
        <?php endif ?>
        <table class="admin-table sheet-table">
            <thead><tr><th class="row-no" scope="col">줄</th><th scope="col">칸</th><th scope="col">이유</th></tr></thead>
            <tbody>
                <?php foreach ($shown as $error): ?>
                    <tr>
                        <td class="row-no"><?= $error['row'] === null ? '파일' : number_format($error['row']) ?></td>
                        <td class="nowrap"><?= esc($error['column'] ?? '') ?></td>
                        <td><?= esc($error['reason']) ?></td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
        <?php if (count($errors) > count($shown)): ?>
            <p class="admin-note">앞의 <?= count($shown) ?>곳만 보여 줍니다. 고친 뒤 다시 올리면 남은 곳이 나옵니다.</p>
        <?php endif ?>
    </section>
<?php endif ?>

<div class="import-page">
    <form class="admin-form import-form" method="post" action="/admin/products/import" enctype="multipart/form-data">
        <h2>엑셀로 새 상품 등록</h2>
        <?= csrf_field() ?>
        <ol class="import-steps">
            <li>
                <strong>양식을 받습니다</strong>
                <span>첫 줄에 칸 이름만 있는 빈 엑셀입니다. 첫 줄은 그대로 두세요.</span>
                <a class="btn ghost small" href="/admin/products/import/template">양식 받기 (xlsx)</a>
            </li>
            <li>
                <strong>둘째 줄부터 상품을 한 줄에 하나씩 적습니다</strong>
                <span>칸마다 적는 법은 옆 표에 있습니다. 한 번에 <?= number_format($maxRows) ?>줄, 2MB까지 올릴 수 있습니다.</span>
            </li>
            <li>
                <label for="import-file"><strong>파일을 골라 검사합니다</strong></label>
                <span>모든 줄을 먼저 검사합니다. 한 줄이라도 틀리면 고칠 곳만 알려 주고 아무것도 등록하지 않습니다.
                    통과하면 등록할 상품을 보여 주고, 한 번 더 확인을 받습니다.</span>
                <span class="import-pick">
                    <input id="import-file" type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    <button class="btn" type="submit">검사하기</button>
                </span>
            </li>
        </ol>
    </form>

    <aside class="import-rules" aria-labelledby="import-rules-title">
        <h2 id="import-rules-title">칸마다 적는 법</h2>
        <table class="admin-table">
            <tbody>
                <tr>
                    <th scope="row">카테고리 코드</th>
                    <td>
                        <ul class="code-list">
                            <?php foreach ($slugs as $slug => $name): ?>
                                <li><code><?= esc($slug) ?></code> <?= esc($name) ?></li>
                            <?php endforeach ?>
                        </ul>
                    </td>
                </tr>
                <tr><th scope="row">상품명</th><td>1~200자. 같은 브랜드에 같은 상품명은 한 번만</td></tr>
                <tr><th scope="row">브랜드</th><td>1~50자</td></tr>
                <tr><th scope="row">가격</th><td>1~<?= number_format($maxPrice) ?>원, 쉼표 없이 숫자만</td></tr>
                <tr><th scope="row">재고</th><td>0~<?= number_format($maxStock) ?>개, 처음 들여온 수량</td></tr>
                <tr><th scope="row">판매 상태</th><td><code>판매중</code> 또는 <code>숨김</code></td></tr>
                <tr><th scope="row">설명</th><td>비워도 됩니다. 5,000자까지</td></tr>
            </tbody>
        </table>
        <p class="admin-note">수식은 계산하지 않고 적힌 글자 그대로 읽습니다. 가격·재고 칸에는 숫자를 직접 적어 주세요.
            이미 있는 상품을 고칠 때는 상품 화면을 쓰세요.</p>
    </aside>
</div>
<?php $this->endSection() ?>
