<?php

namespace App\Commands;

use App\Services\Mail\FileMailer;
use App\Services\PointExpiryNotice;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * 적립금 소멸 예정 안내 메일 (3단계 Task 7 추가, 2026-12-03 사용자 요청).
 *
 * 실행: php spark points:notify-expiring   (하루 한 번 돌리는 것을 전제로 한다. 정기 실행 방법은 배포(7단계)에서 정한다)
 *
 * 소멸일까지 30일 이하로 남은 적립금을 가진 회원에게 메일을 한 통씩 보낸다. 같은 적립 건은 한 번만 안내하므로
 * 여러 번 실행해도 안전하다. 실제 메일 서버가 없어 writable/mail/ 보관함에 파일로 남긴다 (시뮬레이션).
 */
class NotifyExpiringPoints extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'points:notify-expiring';
    protected $description = '소멸 30일 전인 적립금을 회원에게 메일로 안내합니다 (보관함 파일, 시뮬레이션).';

    public function run(array $params)
    {
        $result = (new PointExpiryNotice(db_connect(), new FileMailer(WRITEPATH . 'mail')))->send();

        CLI::write("안내 메일: 회원 {$result['members']}명, 적립 {$result['lots']}건 (보관함: writable/mail/)");
    }
}
