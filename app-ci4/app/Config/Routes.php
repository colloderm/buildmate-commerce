<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

// 임시: nginx → CI4 경로 분기 확인용 (Task 4에서 /api/me로 대체하며 삭제)
$routes->get('api/ping', 'Api\Ping::index');
