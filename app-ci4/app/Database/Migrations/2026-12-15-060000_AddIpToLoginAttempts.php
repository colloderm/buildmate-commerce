<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 로그인 실패 기록에 접속 주소(IP) 칸을 더한다 (11단계 Task 1).
 *
 * 이메일을 바꿔 가며 시도하는 공격은 이메일별 횟수로는 안 보인다. 같은 IP의 최근 10분 실패를 세려고 둔다 (BuildMate\Shared\LoginThrottle).
 * IP는 개인정보라 판단에 필요한 동안만 둔다: 새 실패를 적을 때마다 10분 지난 줄을 지운다.
 */
class AddIpToLoginAttempts extends Migration
{
    public function up()
    {
        $this->forge->addColumn('login_attempts', [
            // IPv4는 그대로, IPv6는 앞 64비트만(2001:db8:1:2::). IP를 모르면 NULL = IP 기준으로는 세지 않음
            'ip' => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true, 'after' => 'email_hash'],
        ]);
        // "이 scope·IP의 최근 10분 실패 수"를 인덱스만으로 센다
        $this->forge->addKey(['scope', 'ip', 'attempted_at'], false, false, 'scope_ip_attempted_at');
        $this->forge->processIndexes('login_attempts');
    }

    public function down()
    {
        $this->forge->dropKey('login_attempts', 'scope_ip_attempted_at', false);
        $this->forge->dropColumn('login_attempts', 'ip');
    }
}
