<?php

namespace Config;

use App\Libraries\AdminSession;
use App\Repositories\AdminRepository;
use App\Repositories\DealRepository;
use App\Repositories\MemberRepository;
use App\Repositories\OrderRepository;
use App\Repositories\ProductRepository;
use App\Repositories\QuestionRepository;
use App\Repositories\ReviewRepository;
use App\Repositories\RuleRepository;
use App\Services\AdminAccounts;
use App\Services\AdminActivity;
use App\Services\AdminAuth;
use App\Services\Checkout;
use App\Services\CompareList;
use App\Services\Compatibility\CompatibilityChecker;
use App\Services\Compatibility\RuleCatalog;
use App\Services\Builds;
use App\Services\PcBuilder;
use App\Services\DealCatalog;
use App\Services\EventLog;
use App\Services\Stats;
use App\Services\OrderCancellation;
use App\Services\Payment\MockPaymentGateway;
use App\Services\Payment\PaymentGateway;
use App\Services\PointAdjustment;
use App\Services\PointLedger;
use App\Services\PriceHistory;
use App\Services\ProductCatalog;
use App\Services\ProductImport;
use App\Services\ProductSearch;
use App\Services\Mail\FileMailer;
use App\Services\Mail\Mailer;
use App\Services\ProductQuestions;
use App\Services\ProductSpecs;
use App\Services\ReviewModeration;
use App\Services\StockAdjustment;
use App\Services\StockReservation;
use App\Services\Wishlist;
use BuildMate\Shared\Cart;
use BuildMate\Shared\Db;
use BuildMate\Shared\LoginThrottle;
use BuildMate\Shared\SharedAuth;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Config\BaseService;
use CodeIgniter\Session\Handlers\FileHandler;
use Config\Session as SessionConfig;
use PDO;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */

    /**
     * 레거시와 함께 쓰는 클래스(shared/src)들의 DB 연결 하나 (13단계). 사용: static::pdo()
     *
     * 왜 하나를 함께 쓰나: 클래스마다 열면 요청당 연결이 3개(CI4 것 포함)라, PHP 작업자 50개 × 3 = 150개로 MySQL 한도(151)에 닿는다.
     * 함께 쓰면 요청당 2개다. CI4 쿼리 빌더는 mysqli라 이 연결과 합칠 수 없다. 레거시도 요청당 PDO 하나를 함께 쓴다(inc/bootstrap.php).
     * 조건: 이 연결로 트랜잭션을 여는 클래스를 CI4에서 부르면 다른 클래스의 쿼리가 그 트랜잭션에 섞인다.
     *       지금은 SharedAuth::changePassword 하나뿐이고 레거시 화면만 부른다.
     * 테스트 중(ENVIRONMENT === 'testing')에는 테스트 DB에 연결해 개발 데이터를 건드리지 않는다.
     */
    public static function pdo(bool $getShared = true): PDO
    {
        if ($getShared) {
            return static::getSharedInstance('pdo');
        }

        return Db::connect((string) getenv(ENVIRONMENT === 'testing' ? 'DB_TEST_NAME' : 'DB_NAME'));
    }

    /**
     * 레거시와 함께 쓰는 공유 로그인 판단 객체 (1단계 Task 4). 사용: service('sharedAuth')
     *
     * 왜 서비스로 등록하나: CI4 어디서든 같은 방법으로 꺼내 쓰고, 요청 하나에서 여러 번 불러도 한 번만 만든다.
     */
    public static function sharedAuth(bool $getShared = true): SharedAuth
    {
        if ($getShared) {
            return static::getSharedInstance('sharedAuth');
        }

        return new SharedAuth(static::pdo(), ip: service('request')->getIPAddress());
    }

    /**
     * 주문 생성·결제 서비스 (3단계 Task 5). 사용: service('checkout')
     *
     * 주문서 컨트롤러와 모의 결제창 컨트롤러가 같은 방법으로 꺼내 쓴다.
     */
    public static function checkout(bool $getShared = true): Checkout
    {
        if ($getShared) {
            return static::getSharedInstance('checkout');
        }

        return new Checkout(
            db_connect(),
            static::paymentGateway(),
            static::specialDeals(),
            static::stockReservation(),
            static::pointLedger(),
            static::eventLog(),
        );
    }

    /**
     * 주문 상품 부분 취소·구매 확정 (3단계 Task 7). 사용: service('orders')
     * 취소 환불은 결제를 승인한 것과 같은 PG(paymentGateway)로 보낸다.
     */
    public static function orders(bool $getShared = true): OrderCancellation
    {
        if ($getShared) {
            return static::getSharedInstance('orders');
        }

        return new OrderCancellation(
            db_connect(),
            static::paymentGateway(),
            static::pointLedger(),
            static::stockReservation(),
            static::adminActivity(),
        );
    }

    /** 결제사(PG) 연결 (13단계 Task 3). 사용: service('paymentGateway'). 모의 PG만 있다(실제 연동은 범위 밖): PG를 바꾸면 여기 한 곳만 고친다 */
    public static function paymentGateway(bool $getShared = true): PaymentGateway
    {
        if ($getShared) {
            return static::getSharedInstance('paymentGateway');
        }

        return new MockPaymentGateway();
    }

    /** 재고 선점 (3단계 Task 2, 13단계 Task 3에서 서비스로). 사용: service('stockReservation') */
    public static function stockReservation(bool $getShared = true): StockReservation
    {
        if ($getShared) {
            return static::getSharedInstance('stockReservation');
        }

        return new StockReservation(db_connect());
    }

    /** 적립금 원장 (3단계 Task 3, 13단계 Task 3에서 서비스로). 사용: service('pointLedger') */
    public static function pointLedger(bool $getShared = true): PointLedger
    {
        if ($getShared) {
            return static::getSharedInstance('pointLedger');
        }

        return new PointLedger(db_connect());
    }

    /** 화면에 보여 줄 주문 읽기 (13단계 Task 1). 사용: service('orderRepository') */
    public static function orderRepository(bool $getShared = true): OrderRepository
    {
        if ($getShared) {
            return static::getSharedInstance('orderRepository');
        }

        return new OrderRepository(db_connect());
    }

    /** 화면에 보여 줄 상품·카테고리 읽기 (13단계 Task 2). 사용: service('productRepository') */
    public static function productRepository(bool $getShared = true): ProductRepository
    {
        if ($getShared) {
            return static::getSharedInstance('productRepository');
        }

        return new ProductRepository(db_connect());
    }

    /** 화면에 보여 줄 리뷰 읽기 (13단계 Task 2). 사용: service('reviewRepository') */
    public static function reviewRepository(bool $getShared = true): ReviewRepository
    {
        if ($getShared) {
            return static::getSharedInstance('reviewRepository');
        }

        return new ReviewRepository(db_connect());
    }

    /** 화면에 보여 줄 회원 정보 읽기 (13단계 Task 2). 사용: service('memberRepository') */
    public static function memberRepository(bool $getShared = true): MemberRepository
    {
        if ($getShared) {
            return static::getSharedInstance('memberRepository');
        }

        return new MemberRepository(db_connect());
    }

    /** 관리자 화면에 보여 줄 상품 Q&A 읽기 (13단계 Task 4). 사용: service('questionRepository') */
    public static function questionRepository(bool $getShared = true): QuestionRepository
    {
        if ($getShared) {
            return static::getSharedInstance('questionRepository');
        }

        return new QuestionRepository(db_connect());
    }

    /** 관리자 화면에 보여 줄 특가 읽기 (13단계 Task 4). 사용: service('dealRepository') */
    public static function dealRepository(bool $getShared = true): DealRepository
    {
        if ($getShared) {
            return static::getSharedInstance('dealRepository');
        }

        return new DealRepository(db_connect());
    }

    /** 화면에 보여 줄 관리자 계정·작업 로그 읽기 (13단계 Task 4). 사용: service('adminRepository') */
    public static function adminRepository(bool $getShared = true): AdminRepository
    {
        if ($getShared) {
            return static::getSharedInstance('adminRepository');
        }

        return new AdminRepository(db_connect());
    }

    /**
     * 특가 규칙 (3단계 Task 6). 사용: service('specialDeals')
     *
     * 레거시와 같은 클래스라 PDO를 쓴다 (sharedAuth와 같은 방식).
     */
    public static function specialDeals(bool $getShared = true): SpecialDeals
    {
        if ($getShared) {
            return static::getSharedInstance('specialDeals');
        }

        return new SpecialDeals(static::pdo());
    }

    /** 쇼핑몰 상품 목록·검색 (5단계 Task 4, 레거시에서 이관). 사용: service('productSearch') */
    public static function productSearch(bool $getShared = true): ProductSearch
    {
        if ($getShared) {
            return static::getSharedInstance('productSearch');
        }

        return new ProductSearch(db_connect());
    }

    /**
     * 장바구니 담기 규칙 (5단계 Task 3). 사용: service('cart')
     *
     * shared/src의 공용 클래스라 PDO를 쓴다 (specialDeals와 같은 방식). 특가 1인 1개 판단은 SpecialDeals에 묻는다.
     */
    public static function cart(bool $getShared = true): Cart
    {
        if ($getShared) {
            return static::getSharedInstance('cart');
        }

        return new Cart(static::pdo(), static::specialDeals());
    }

    /**
     * 관리자 로그인 (4단계 Task 1). 사용: service('adminAuth')
     *
     * 관리자 계정은 CI4 쿼리 빌더로, 실패 제한은 고객과 같은 LoginThrottle(PDO, scope 'admin')로 다룬다.
     */
    public static function adminAuth(bool $getShared = true): AdminAuth
    {
        if ($getShared) {
            return static::getSharedInstance('adminAuth');
        }

        return new AdminAuth(db_connect(), new LoginThrottle(
            static::pdo(),
            'admin',
            service('request')->getIPAddress(),
            AdminAccounts::TRIAL_EMAIL,
        ));
    }

    /** 관리자 작업 로그 쓰기 (4단계 Task 2). 사용: service('adminActivity'). 변경과 같은 트랜잭션 안에서만 쓴다 */
    public static function adminActivity(bool $getShared = true): AdminActivity
    {
        if ($getShared) {
            return static::getSharedInstance('adminActivity');
        }

        return new AdminActivity(db_connect());
    }

    /** 관리자 상품 등록·수정 (4단계 Task 5). Task 7 엑셀 일괄 등록도 같은 검사 규칙으로 쓴다 */
    public static function productCatalog(bool $getShared = true): ProductCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('productCatalog');
        }

        return new ProductCatalog(db_connect(), static::adminActivity(), static::productSpecs(), static::priceHistory());
    }

    /** 상품 정가 변동 이력 (8단계 Task 1): 정가를 쓰는 서비스가 같은 트랜잭션에서 한 줄씩 남긴다. 사용: service('priceHistory') */
    public static function priceHistory(bool $getShared = true): PriceHistory
    {
        if ($getShared) {
            return static::getSharedInstance('priceHistory');
        }

        return new PriceHistory(db_connect());
    }

    /** 관리자 재고 증감 (4단계 Task 6): 변화량만, 조건부 UPDATE + 작업 로그. 사용: service('stockAdjustment') */
    public static function stockAdjustment(bool $getShared = true): StockAdjustment
    {
        if ($getShared) {
            return static::getSharedInstance('stockAdjustment');
        }

        return new StockAdjustment(db_connect(), static::adminActivity());
    }

    /** 관리자 적립금 수동 지급·회수 (4단계 Task 9): 입력 검사 + 원장(PointLedger) + 작업 로그. 사용: service('pointAdjustment') */
    public static function pointAdjustment(bool $getShared = true): PointAdjustment
    {
        if ($getShared) {
            return static::getSharedInstance('pointAdjustment');
        }

        return new PointAdjustment(db_connect(), static::adminActivity(), static::pointLedger());
    }

    /** 관리자 리뷰 숨김·다시 보이기·답변 (4단계 Task 10): 리뷰 줄 잠금 + 작업 로그. 사용: service('reviewModeration') */
    public static function reviewModeration(bool $getShared = true): ReviewModeration
    {
        if ($getShared) {
            return static::getSharedInstance('reviewModeration');
        }

        return new ReviewModeration(db_connect(), static::adminActivity());
    }

    /** 상품 Q&A: 질문 자격·남기기·상세 목록·관리자 답변 (8단계 Task 3). 사용: service('productQuestions') */
    public static function productQuestions(bool $getShared = true): ProductQuestions
    {
        if ($getShared) {
            return static::getSharedInstance('productQuestions');
        }

        return new ProductQuestions(db_connect(), static::adminActivity(), static::mailer());
    }

    /**
     * 안내 메일 (9단계 Task 4에서 서비스로). 실제 메일 서버가 없어 파일 보관함(writable/mail, 시뮬레이션)에 남긴다.
     * 테스트는 Services::injectMock('mailer', 가짜)로 바꿔 끼운다. 사용: service('mailer')
     */
    public static function mailer(bool $getShared = true): Mailer
    {
        if ($getShared) {
            return static::getSharedInstance('mailer');
        }

        return new FileMailer(WRITEPATH . 'mail');
    }

    /** 상품 스펙 정의·값 읽기·검사·저장 (5단계 Task 1). 사용: service('productSpecs') */
    public static function productSpecs(bool $getShared = true): ProductSpecs
    {
        if ($getShared) {
            return static::getSharedInstance('productSpecs');
        }

        return new ProductSpecs(db_connect());
    }

    /** 찜하기 규칙 (12단계 Task 2). 사용: service('wishlist') */
    public static function wishlist(bool $getShared = true): Wishlist
    {
        if ($getShared) {
            return static::getSharedInstance('wishlist');
        }

        return new Wishlist(db_connect());
    }

    /** 상품 비교함 규칙: 쿠키 정리·담기·비교표 줄 (5단계 Task 7). 사용: service('compareList') */
    public static function compareList(bool $getShared = true): CompareList
    {
        if ($getShared) {
            return static::getSharedInstance('compareList');
        }

        return new CompareList(db_connect(), static::productSpecs());
    }

    /** 호환성 규칙 읽기 (5단계 Task 8). 사용: service('ruleRepository') */
    public static function ruleRepository(bool $getShared = true): RuleRepository
    {
        if ($getShared) {
            return static::getSharedInstance('ruleRepository');
        }

        return new RuleRepository(db_connect());
    }

    /** 호환성 규칙 추가·수정 + 작업 로그 (13단계 Task 3에서 읽기와 나눔). 사용: service('ruleCatalog') */
    public static function ruleCatalog(bool $getShared = true): RuleCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('ruleCatalog');
        }

        return new RuleCatalog(db_connect(), static::adminActivity(), static::ruleRepository());
    }

    /** 견적 부품의 호환성 검사 (5단계 Task 8, 견적 화면은 Task 9). 사용: service('compatibilityChecker') */
    public static function compatibilityChecker(bool $getShared = true): CompatibilityChecker
    {
        if ($getShared) {
            return static::getSharedInstance('compatibilityChecker');
        }

        return new CompatibilityChecker(db_connect(), static::productSpecs(), static::ruleRepository());
    }

    /** PC 견적 (5단계 Task 9): 주소의 부품 → 검사 결과·대체 추천·합계. 사용: service('pcBuilder'). 견적 화면과 즉시 검사 API가 같이 쓴다 */
    public static function pcBuilder(bool $getShared = true): PcBuilder
    {
        if ($getShared) {
            return static::getSharedInstance('pcBuilder');
        }

        return new PcBuilder(db_connect(), static::compatibilityChecker(), static::specialDeals());
    }

    /** 저장한 PC 견적 (5단계 Task 10): 저장·공유 토큰·내 견적·삭제. 사용: service('builds') */
    public static function builds(bool $getShared = true): Builds
    {
        if ($getShared) {
            return static::getSharedInstance('builds');
        }

        return new Builds(db_connect(), static::pcBuilder());
    }

    /** 운영 통계 (6단계 Task 3): 대시보드·통계 API가 같이 씀. 사용: service('stats') */
    public static function stats(bool $getShared = true): Stats
    {
        if ($getShared) {
            return static::getSharedInstance('stats');
        }

        return new Stats(db_connect());
    }

    /** 고객 행동 이벤트 기록 (6단계 Task 1, ADR 007). 사용: service('eventLog'). 방문자 쿠키는 BaseController::track이 다룬다 */
    public static function eventLog(bool $getShared = true): EventLog
    {
        if ($getShared) {
            return static::getSharedInstance('eventLog');
        }

        return new EventLog(db_connect());
    }

    /** 관리자 특가 관리 (4단계 Task 8): 만들기·수정·지금 끝내기·취소 + 작업 로그. 사용: service('dealCatalog') */
    public static function dealCatalog(bool $getShared = true): DealCatalog
    {
        if ($getShared) {
            return static::getSharedInstance('dealCatalog');
        }

        return new DealCatalog(db_connect(), static::adminActivity());
    }

    /** 상품 엑셀 일괄 등록 (4단계 Task 7): 전 줄 검사 → 한 트랜잭션 등록 + 로그 1줄. 사용: service('productImport') */
    public static function productImport(bool $getShared = true): ProductImport
    {
        if ($getShared) {
            return static::getSharedInstance('productImport');
        }

        return new ProductImport(db_connect(), static::productCatalog(false), static::adminActivity(), static::priceHistory());
    }

    /** 관리자 계정 만들기·역할·사용 여부·비밀번호 (4단계 Task 2). 사용: service('adminAccounts') */
    public static function adminAccounts(bool $getShared = true): AdminAccounts
    {
        if ($getShared) {
            return static::getSharedInstance('adminAccounts');
        }

        return new AdminAccounts(db_connect(), static::adminActivity());
    }

    /**
     * CI4 기본 세션 대신 관리자 세션(App\Libraries\AdminSession: 쿠키 Path=/admin, SameSite=Strict)을 만든다 (4단계 Task 1).
     *
     * 프레임워크의 Services::session()과 같은 순서이고, 세션을 쓰는 곳이 관리자 화면뿐이라 파일 저장(FileHandler)만 둔다.
     * shortcut: Config\Session의 driver 설정을 보지 않는다, DB·Redis 세션으로 바꿀 때(7단계 서버 여러 대) 이 함수도 고친다.
     * 테스트에서는 CIUnitTestCase가 이 서비스를 MockSession으로 바꿔 끼우므로 여기까지 오지 않는다.
     */
    public static function session(?SessionConfig $config = null, bool $getShared = true): AdminSession
    {
        if ($getShared) {
            return static::getSharedInstance('session', $config);
        }

        $config ??= config(SessionConfig::class);

        $driver = new FileHandler($config, service('request')->getIPAddress());
        $driver->setLogger(service('logger'));

        $session = new AdminSession($driver, $config);
        $session->setLogger(service('logger'));

        if (session_status() === PHP_SESSION_NONE) {
            // PHP 세션이 캐시 금지 머리글을 직접 보내므로 CI4 기본 Cache-Control은 뺀다 (프레임워크와 같은 처리)
            service('response')->removeHeader('Cache-Control');
            $session->start();
        }

        return $session;
    }
}
