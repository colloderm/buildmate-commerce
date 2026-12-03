<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 적립 건에 "소멸 예정 안내 메일을 보낸 시각"을 남긴다 (3단계 Task 7 추가, 2026-12-03 사용자 요청).
 *
 * 정책: 소멸 30일 전에 한 번 안내한다 (App\Services\PointExpiryNotice, `spark points:notify-expiring`).
 * NULL = 아직 안내 안 함. "NULL일 때만 시각을 채운다"는 조건부 UPDATE로 표시하므로, 매일 실행하거나
 * 두 번 동시에 실행해도 같은 적립 건은 한 번만 안내된다. 적립(earn) 줄만 쓴다.
 */
class AddExpiryNoticeToPointEntries extends Migration
{
    public function up()
    {
        $this->forge->addColumn('point_entries', [
            'expiry_notified_at' => ['type' => 'DATETIME', 'null' => true, 'after' => 'expires_at'],
        ]);
    }

    public function down()
    {
        $this->forge->dropColumn('point_entries', 'expiry_notified_at');
    }
}
