<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

// 로그인 회원 확인 (레거시와 공유하는 bm_auth 쿠키 사용)
$routes->get('api/me', 'Api\Me::show');
