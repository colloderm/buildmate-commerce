<?php
/**
 * 공통 404 화면 (2단계 Task 4). nginx가 없는 주소(error_page 404)에서 이 파일을 보여 준다.
 * 화면은 not_found()와 같다. nginx를 거쳐 왔으므로 상태 코드는 404로 유지된다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

not_found('찾는 페이지가 없습니다.');
