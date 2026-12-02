<?php

namespace App\Commands;

use App\Services\PointLedger;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * 만료된 적립금을 소멸 처리한다 (3단계 Task 3).
 *
 * 실행: php spark points:expire
 *
 * 정기 작업이 없어도 잔액은 맞다: 잔액 계산(PointLedger::balance)이 만료된 적립 건을 이미 빼기 때문이다.
 * 이 명령은 원장에 "소멸" 줄을 남겨, 원장만으로 다시 계산한 잔액이 맞게 하는 용도다. 배포(7단계)에서 정기 실행할지 정한다.
 */
class ExpirePoints extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'points:expire';
    protected $description = '만료된 적립금을 소멸 처리하고 원장에 기록합니다.';

    public function run(array $params)
    {
        $result = (new PointLedger(db_connect()))->expire();

        CLI::write("소멸: {$result['count']}건, " . number_format($result['amount']) . '원');
    }
}
