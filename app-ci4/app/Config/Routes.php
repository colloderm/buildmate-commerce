<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

// 로그인 회원 확인 (레거시와 공유하는 bm_auth 쿠키 사용)
$routes->get('api/me', 'Api\Me::show');

// 주문서 → 모의 결제창 → 결과 (3단계 Task 4·5). 전부 회원 전용. POST는 전역 CSRF 필터(Filters::$methods)가 먼저 검사한다
$routes->group('checkout', ['filter' => 'member'], static function (RouteCollection $routes): void {
    $routes->get('/', 'Checkout::index');                     // 원페이지 주문서 (레거시 장바구니의 "주문하기" 링크)
    $routes->post('/', 'Checkout::place');                    // 주문 생성 → 결제창으로
    $routes->get('pay/(:segment)', 'MockPg::show/$1');        // 모의 결제창 (실제 PG의 결제 화면 흉내)
    $routes->post('pay/(:segment)', 'MockPg::submit/$1');     // 결제창에서 결제 / 실패
    $routes->get('complete/(:segment)', 'Checkout::complete/$1');   // 결제 결과
});

// 주문 내역·상세·부분 취소·구매 확정 (3단계 Task 7). 회원 전용, POST는 전역 CSRF 필터가 먼저 검사한다
$routes->group('orders', ['filter' => 'member'], static function (RouteCollection $routes): void {
    $routes->get('/', 'Orders::index');                                     // 주문 내역 (10건씩)
    $routes->get('(:segment)', 'Orders::show/$1');                          // 주문 상세
    $routes->post('(:segment)/items/(:num)/cancel', 'Orders::cancel/$1/$2');    // 주문 상품 한 줄 취소
    $routes->post('(:segment)/items/(:num)/confirm', 'Orders::confirm/$1/$2');  // 주문 상품 한 줄 구매 확정
});
