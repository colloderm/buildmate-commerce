<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
// 메인(/)은 레거시가 처리한다 (nginx가 여기로 보내지 않음)

// 로그인 회원 확인 (레거시와 공유하는 bm_auth 쿠키 사용)
$routes->get('api/me', 'Api\Me::show');

// 상품 목록·검색(5단계 Task 4)과 상세(Task 5), 담기. 레거시에서 이관. 비로그인도 보는 화면이라 member 필터 없음,
// 담기 POST는 전역 CSRF 필터가 먼저 검사하고 비로그인은 컨트롤러가 로그인 화면으로 보낸다.
// 번호 형식(0012·너무 큰 수)은 컨트롤러가 레거시와 같이 404로 거른다
$routes->get('products', 'Products::index');
$routes->get('products/(:num)', 'Products::show/$1');
$routes->post('products/(:num)/cart', 'Products::addToCart/$1');
$routes->post('products/(:num)/wish', 'Products::wish/$1');   // 12단계 Task 2 찜하기·빼기
$routes->get('wishlist', 'Wishlist::index', ['filter' => 'member']);
$routes->post('products/(:num)/questions', 'Products::askQuestion/$1');   // 8단계 Task 3 상품 Q&A 질문
// 장바구니 (10단계 Task 2, 레거시 cart.php에서 이관): 주소는 예전 그대로. 회원 전용, POST는 전역 CSRF 필터가 먼저 검사한다
$routes->get('cart.php', 'Cart::index', ['filter' => 'member']);
$routes->post('cart.php', 'Cart::change', ['filter' => 'member']);
// 상품 비교 (5단계 Task 7): 비교함은 쿠키 bm_compare, 로그인 없이. POST는 전역 CSRF 필터
$routes->get('compare', 'Compare::index');
$routes->post('compare/add', 'Compare::add');
$routes->post('compare/remove', 'Compare::remove');
$routes->post('compare/clear', 'Compare::clear');
// PC 견적 (5단계 Task 9): 견적은 주소에만 있다(?cpu=1&mainboard=5…), 로그인 없이. 즉시 검사 API는 같은 결과를 JSON으로
$routes->get('builder', 'Builder::index');
$routes->post('builder/cart', 'Builder::cart');   // 견적 전체 장바구니 담기 (비로그인은 로그인 뒤 담김). CSRF는 전역 필터
// 견적 저장·공유 (5단계 Task 10). 공유 화면은 로그인 없이 읽기, 토큰은 22자 영문·숫자 (번호 주소 없음)
$routes->post('builder/save', 'Builder::save');   // 비로그인은 컨트롤러가 로그인 화면으로 (견적 주소로 돌아오게)
$routes->get('builder/s/(:segment)', 'Builder::shared/$1');
$routes->get('builder/saved', 'Builder::saved', ['filter' => 'member']);
$routes->post('builder/saved/(:segment)/delete', 'Builder::delete/$1', ['filter' => 'member']);
$routes->get('api/builder/check', 'Api\Builder::check');

// 주문서 → 모의 결제창 → 결과 (3단계 Task 4·5). 전부 회원 전용. POST는 전역 CSRF 필터(Filters::$methods)가 먼저 검사한다
$routes->group('checkout', ['filter' => 'member'], static function (RouteCollection $routes): void {
    $routes->get('/', 'Checkout::index');                     // 원페이지 주문서 (장바구니의 "주문하기" 링크)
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

// 관리자 (4단계). 고객 로그인과 분리된 관리자 세션. 로그인·로그아웃 말고는 전부 'admin:권한' 필터를 붙인다:
// 빼먹으면 Tests\Feature\Admin\AdminAccessTest가 실패한다. 권한 이름은 Config\AdminPermissions 표에 있는 것만
$routes->group('admin', static function (RouteCollection $routes): void {
    $routes->get('login', 'Admin\Auth::form');                    // 관리자 로그인 화면
    $routes->post('login', 'Admin\Auth::login');
    $routes->post('logout', 'Admin\Auth::logout');
    $routes->get('/', 'Admin\Home::index', ['filter' => 'admin:dashboard.view']);         // 첫 화면 (대시보드)
    // 관리자 계정 목록·만들기·역할/사용 여부 수정 (Task 1 목록, Task 2 나머지). 변경은 작업 로그에 남는다
    $routes->get('admins', 'Admin\Admins::index', ['filter' => 'admin:admins.manage']);
    $routes->post('admins', 'Admin\Admins::create', ['filter' => 'admin:admins.manage']);
    $routes->get('admins/(:num)', 'Admin\Admins::edit/$1', ['filter' => 'admin:admins.manage']);
    $routes->post('admins/(:num)', 'Admin\Admins::update/$1', ['filter' => 'admin:admins.manage']);
    $routes->get('logs', 'Admin\Logs::index', ['filter' => 'admin:logs.view']);                  // 작업 로그 (Task 2, owner만)
    // 주문 목록·상세·엑셀 (Task 3). export는 (:segment)보다 먼저 적어야 주문 번호 "export"로 잡히지 않는다
    $routes->get('orders', 'Admin\Orders::index', ['filter' => 'admin:orders.view']);
    $routes->get('orders/export', 'Admin\Orders::export', ['filter' => 'admin:orders.export']);
    $routes->get('orders/(:segment)', 'Admin\Orders::show/$1', ['filter' => 'admin:orders.view']);
    // 주문 처리 (Task 4): 일괄 진행, 상품 한 줄 진행·취소·환불. 변경은 작업 로그에 남는다
    $routes->post('orders/advance', 'Admin\Orders::advance', ['filter' => 'admin:orders.manage']);
    $routes->post('orders/(:segment)/items/(:num)/advance', 'Admin\Orders::advanceItem/$1/$2', ['filter' => 'admin:orders.manage']);
    $routes->post('orders/(:segment)/items/(:num)/cancel', 'Admin\Orders::cancelItem/$1/$2', ['filter' => 'admin:orders.manage']);
    $routes->post('orders/(:segment)/items/(:num)/refund', 'Admin\Orders::refundItem/$1/$2', ['filter' => 'admin:orders.manage']);
    // 상품 목록·등록·수정 (Task 5). 보기는 모든 역할(viewer는 읽기 전용 화면), 등록 화면과 저장은 products.manage
    $routes->get('products', 'Admin\Products::index', ['filter' => 'admin:products.view']);
    $routes->get('products/new', 'Admin\Products::new', ['filter' => 'admin:products.manage']);
    $routes->post('products', 'Admin\Products::create', ['filter' => 'admin:products.manage']);
    $routes->get('products/(:num)', 'Admin\Products::edit/$1', ['filter' => 'admin:products.view']);
    $routes->post('products/(:num)', 'Admin\Products::update/$1', ['filter' => 'admin:products.manage']);
    $routes->post('products/(:num)/stock', 'Admin\Products::stock/$1', ['filter' => 'admin:products.manage']);   // Task 6 재고 증감
    $routes->post('products/(:num)/specs', 'Admin\Products::specs/$1', ['filter' => 'admin:products.manage']);   // 5단계 Task 2 스펙 입력
    // 상품 엑셀 일괄 등록 (Task 7): 업로드 화면 → 양식 → 업로드(검사·미리보기) → 확인(등록·취소). 전부 products.manage
    $routes->get('products/import', 'Admin\ProductImports::form', ['filter' => 'admin:products.manage']);
    $routes->get('products/import/template', 'Admin\ProductImports::template', ['filter' => 'admin:products.manage']);
    $routes->post('products/import', 'Admin\ProductImports::upload', ['filter' => 'admin:products.manage']);
    $routes->post('products/import/confirm', 'Admin\ProductImports::confirm', ['filter' => 'admin:products.manage']);
    // 특가 관리 (Task 8): 보기는 모든 역할, 만들기·수정·지금 끝내기·취소는 products.manage. new는 (:num)보다 먼저
    $routes->get('deals', 'Admin\Deals::index', ['filter' => 'admin:products.view']);
    $routes->get('deals/new', 'Admin\Deals::new', ['filter' => 'admin:products.manage']);
    $routes->post('deals', 'Admin\Deals::create', ['filter' => 'admin:products.manage']);
    $routes->get('deals/(:num)', 'Admin\Deals::show/$1', ['filter' => 'admin:products.view']);
    $routes->post('deals/(:num)', 'Admin\Deals::update/$1', ['filter' => 'admin:products.manage']);
    $routes->post('deals/(:num)/end', 'Admin\Deals::end/$1', ['filter' => 'admin:products.manage']);
    $routes->post('deals/(:num)/cancel', 'Admin\Deals::cancel/$1', ['filter' => 'admin:products.manage']);
    // 회원·적립금 (Task 9): 보기는 모든 역할(viewer는 개인정보를 가려서), 적립금 지급·회수는 points.manage
    $routes->get('members', 'Admin\Members::index', ['filter' => 'admin:members.view']);
    $routes->get('members/(:num)', 'Admin\Members::show/$1', ['filter' => 'admin:members.view']);
    $routes->post('members/(:num)/points/grant', 'Admin\Members::grant/$1', ['filter' => 'admin:points.manage']);
    $routes->post('members/(:num)/points/revoke', 'Admin\Members::revoke/$1', ['filter' => 'admin:points.manage']);
    // 리뷰 (Task 10): 보기·사진은 모든 역할(viewer는 작성자를 가려서), 숨김·다시 보이기·답변은 reviews.manage
    $routes->get('reviews', 'Admin\Reviews::index', ['filter' => 'admin:reviews.view']);
    $routes->get('reviews/photos/(:num)', 'Admin\Reviews::photo/$1', ['filter' => 'admin:reviews.view']);
    $routes->get('reviews/(:num)', 'Admin\Reviews::show/$1', ['filter' => 'admin:reviews.view']);
    $routes->post('reviews/(:num)/hide', 'Admin\Reviews::hide/$1', ['filter' => 'admin:reviews.manage']);
    $routes->post('reviews/(:num)/show', 'Admin\Reviews::unhide/$1', ['filter' => 'admin:reviews.manage']);
    $routes->post('reviews/(:num)/reply', 'Admin\Reviews::reply/$1', ['filter' => 'admin:reviews.manage']);
    // 상품 Q&A (8단계 Task 3): 목록은 모든 역할(viewer는 회원 이름을 가리고 답변 칸 없음), 목록에서 바로 답변은 questions.manage
    $routes->get('questions', 'Admin\Questions::index', ['filter' => 'admin:questions.view']);
    $routes->post('questions/(:num)/answer', 'Admin\Questions::answer/$1', ['filter' => 'admin:questions.manage']);
    // 호환성 규칙 (5단계 Task 8): 보기는 모든 역할(viewer는 읽기 전용), 추가·수정은 rules.manage. new는 (:num)보다 먼저
    $routes->get('rules', 'Admin\Rules::index', ['filter' => 'admin:rules.view']);
    $routes->get('rules/new', 'Admin\Rules::new', ['filter' => 'admin:rules.manage']);
    $routes->post('rules', 'Admin\Rules::create', ['filter' => 'admin:rules.manage']);
    $routes->get('rules/(:num)', 'Admin\Rules::show/$1', ['filter' => 'admin:rules.view']);
    $routes->post('rules/(:num)', 'Admin\Rules::update/$1', ['filter' => 'admin:rules.manage']);
    // 내 비밀번호 (Task 2). 모든 관리자가 자기 것만 바꾸므로 첫 화면과 같은 권한
    // 통계 JSON API (6단계 Task 3): 대시보드 차트가 읽음. 합계뿐이라 모든 역할(dashboard.view)
    $routes->get('api/stats/(:segment)', 'Admin\Api\Stats::show/$1', ['filter' => 'admin:dashboard.view']);

    $routes->get('password', 'Admin\Password::form', ['filter' => 'admin:dashboard.view']);
    $routes->post('password', 'Admin\Password::change', ['filter' => 'admin:dashboard.view']);
});
