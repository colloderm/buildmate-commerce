<?php

namespace Config;

use App\Services\Checkout;
use App\Services\OrderCancellation;
use App\Services\Payment\MockPaymentGateway;
use BuildMate\Shared\Db;
use BuildMate\Shared\SharedAuth;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Config\BaseService;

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
     * 레거시와 함께 쓰는 공유 로그인 판단 객체 (1단계 Task 4). 사용: service('sharedAuth')
     *
     * 왜 서비스로 등록하나: CI4 어디서든 같은 방법으로 꺼내 쓰고, 요청 하나에서 여러 번 불러도
     * 공유 인스턴스라 DB(PDO) 연결을 한 번만 만든다.
     * 테스트 중(ENVIRONMENT === 'testing')에는 테스트 DB에 연결해 개발 데이터를 건드리지 않는다.
     */
    public static function sharedAuth(bool $getShared = true): SharedAuth
    {
        if ($getShared) {
            return static::getSharedInstance('sharedAuth');
        }

        $database = ENVIRONMENT === 'testing' ? getenv('DB_TEST_NAME') : getenv('DB_NAME');

        return new SharedAuth(Db::connect($database));
    }

    /**
     * 주문 생성·결제 서비스 (3단계 Task 5). 사용: service('checkout')
     *
     * 주문서 컨트롤러와 모의 결제창 컨트롤러가 같은 방법으로 꺼내 쓴다. PG는 모의 PG만 있다 (실제 PG 연동은 범위 밖).
     */
    public static function checkout(bool $getShared = true): Checkout
    {
        if ($getShared) {
            return static::getSharedInstance('checkout');
        }

        return new Checkout(db_connect(), new MockPaymentGateway(), static::specialDeals());
    }

    /**
     * 주문 상품 부분 취소·구매 확정 (3단계 Task 7). 사용: service('orders')
     * 취소 환불은 결제를 승인한 것과 같은 모의 PG로 보낸다.
     */
    public static function orders(bool $getShared = true): OrderCancellation
    {
        if ($getShared) {
            return static::getSharedInstance('orders');
        }

        return new OrderCancellation(db_connect(), new MockPaymentGateway());
    }

    /**
     * 특가 규칙 (3단계 Task 6). 사용: service('specialDeals')
     *
     * 레거시와 같은 클래스라 PDO로 연결한다 (sharedAuth와 같은 방식, 테스트 중에는 테스트 DB).
     */
    public static function specialDeals(bool $getShared = true): SpecialDeals
    {
        if ($getShared) {
            return static::getSharedInstance('specialDeals');
        }

        $database = ENVIRONMENT === 'testing' ? getenv('DB_TEST_NAME') : getenv('DB_NAME');

        return new SpecialDeals(Db::connect($database));
    }
}
