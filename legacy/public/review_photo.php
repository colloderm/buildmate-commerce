<?php
/**
 * 리뷰 사진 내려 주기 (3단계 Task 8). 주소: /review_photo.php?id={사진 번호}. 상품 상세의 리뷰 사진이 이 주소를 쓴다.
 *
 * 사진 파일은 웹 루트 밖(REVIEW_PHOTO_DIR)에 있어 주소로 직접 열 수 없고, 이 파일만 읽어서 보내 준다.
 * - Content-Type은 업로드 때 파일 내용으로 판별해 저장한 값으로 고정 (허용한 세 형식만)
 * - X-Content-Type-Options: nosniff: 브라우저가 내용을 보고 HTML·스크립트로 추측해 실행하지 못하게
 * - Content-Security-Policy: 혹시 문서로 열려도 아무것도 불러오거나 실행하지 못하게
 * 숨긴 리뷰(4단계 관리자 숨김)의 사진, 없는 번호는 404. 로그인은 필요 없다 (상품 상세와 같이 누구나 본다).
 */
require_once __DIR__ . '/../inc/bootstrap.php';

$stmt = db()->prepare(
    'SELECT p.file_name, p.mime FROM review_photos p JOIN reviews r ON r.id = p.review_id WHERE p.id = ? AND r.is_hidden = 0'
);
$stmt->execute([get_int('id', 0)]);
$photo = $stmt->fetch();
$path  = $photo === false ? null : REVIEW_PHOTO_DIR . '/' . basename($photo['file_name']);

if ($path === null || ! isset(REVIEW_PHOTO_TYPES[$photo['mime']]) || ! is_file($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '사진을 찾을 수 없습니다.';
    exit;
}

header('Content-Type: ' . $photo['mime']);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: public, max-age=3600');   // 숨기면 길어도 1시간 안에 브라우저 캐시에서도 사라진다
readfile($path);
