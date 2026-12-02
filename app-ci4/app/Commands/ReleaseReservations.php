<?php

namespace App\Commands;

use App\Services\StockReservation;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * 만료된 재고 선점을 한 번에 풀어 재고를 되돌린다 (3단계 Task 2).
 *
 * 실행: php spark reservations:release
 *
 * 정기 작업(크론)이 없어도 결과는 맞다: 새 선점이 들어올 때 그 상품의 만료 선점을 먼저 풀기 때문이다
 * (StockReservation::reserve). 이 명령은 아무도 주문하지 않는 상품의 재고가 화면에 적게 보이는 것을
 * 정리하는 용도다. 배포(7단계)에서 정기 실행할지 정한다.
 */
class ReleaseReservations extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'reservations:release';
    protected $description = '만료된 재고 선점을 풀어 재고를 되돌립니다.';

    public function run(array $params)
    {
        $released = (new StockReservation(db_connect()))->releaseExpired();

        CLI::write("풀린 선점: {$released}건");
    }
}
