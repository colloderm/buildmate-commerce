<?php
/**
 * 쇼핑몰 디자인의 404 화면 (5단계 Task 4). 레거시 not_found()와 같은 마크업·문구라 이관 전후 화면이 같다.
 * 사용: BaseController::shopNotFound($message, $layout) — 상태 코드 404는 컨트롤러가 정한다.
 *
 * @var \CodeIgniter\View\View $this
 * @var string $message
 */
$this->extend('layouts/shop');
$this->section('content');
?>
<main class="wrap"><section class="empty"><h1><?= esc($message) ?></h1><p><a class="btn ghost" href="/products">전체 상품 보기</a></p></section></main>
<?php $this->endSection(); ?>
