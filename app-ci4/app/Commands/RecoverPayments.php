<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * "승인 중"에 멈춘 결제를 망취소하고 실패로 끝낸다 (14단계).
 *
 * 실행: php spark payments:recover (정기 작업으로 5분마다, docker/scheduler/crontab)
 *
 * 왜 따로 있나: 승인을 처리하던 서버가 꺼지면 그 요청은 뒷정리를 할 수 없다. 밖에서 찾아 마무리해야
 * 고객이 다시 주문할 수 있고, 나갔을지 모르는 돈도 돌려준다. 판단과 처리는 모두 Checkout::recoverStuckPayments.
 */
class RecoverPayments extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'payments:recover';
    protected $description = '10분 넘게 "승인 중"에 멈춘 결제를 취소하고 실패로 끝냅니다.';

    public function run(array $params)
    {
        $recovered = service('checkout')->recoverStuckPayments();

        CLI::write("마무리한 결제: {$recovered}건");
    }
}
