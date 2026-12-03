<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

// 로그인 회원 확인 (레거시와 공유하는 bm_auth 쿠키 사용)
$routes->get('api/me', 'Api\Me::show');

// 원페이지 주문서 (3단계 Task 4). 레거시 장바구니의 "주문하기" 링크(GET)로 들어온다. 회원 전용
$routes->get('checkout', 'Checkout::index', ['filter' => 'member']);
