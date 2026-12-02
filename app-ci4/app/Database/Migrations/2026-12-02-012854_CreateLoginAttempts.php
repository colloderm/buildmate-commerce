<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 로그인 실패 기록 테이블 (2단계 Task 8).
 *
 * 같은 이메일로 10분 안에 5번 틀리면 잠그기 위해 실패할 때마다 한 줄씩 남긴다 (SharedAuth::attempt).
 * 성공하면 그 이메일의 기록을 지우고, 10분이 지난 기록은 SharedAuth::purgeExpired()가 지운다.
 */
class CreateLoginAttempts extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            // 이메일 원문 대신 sha256(소문자 이메일)만 저장한다. 없는 이메일도 기록되므로
            // 남이 잘못 입력한 이메일 주소를 그대로 쌓아 두지 않기 위해서다.
            // members와 외래 키로 잇지 않는다: 가입하지 않은 이메일도 똑같이 세야 가입 여부가 드러나지 않는다.
            'email_hash'   => ['type' => 'CHAR', 'constraint' => 64],
            'attempted_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // "이 이메일의 최근 10분 실패 수" 조회를 인덱스만으로 끝내기 위한 복합 인덱스
        $this->forge->addKey(['email_hash', 'attempted_at']);
        // 오래된 기록을 한꺼번에 지울 때 쓰는 인덱스
        $this->forge->addKey('attempted_at');
        $this->forge->createTable('login_attempts');
    }

    public function down()
    {
        $this->forge->dropTable('login_attempts');
    }
}
