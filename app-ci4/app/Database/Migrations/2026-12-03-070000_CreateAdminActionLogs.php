<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 관리자 작업 로그 (4단계 Task 2). 쓰기: App\Services\AdminActivity, 보기: /admin/logs (owner만)
 *
 * 관리자가 무언가를 바꿀 때마다 "누가, 언제, 무엇을, 어떻게(바꾸기 전 → 뒤)" 한 줄. 변경과 같은 트랜잭션에서 쓰므로
 * 변경이 실패하면 로그도 남지 않고, 로그를 못 쓰면 변경도 취소된다.
 * 지우거나 고치는 화면·코드는 만들지 않는다 (기록은 쌓이기만 한다).
 */
class CreateAdminActionLogs extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            // 누가: null이면 서버 명령(spark admin:create 등, 화면에는 "서버 명령")
            'admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            // 무엇을: admin.create, admin.update, admin.password … (뒤 Task에서 order.*, product.* 등이 붙는다)
            'action'      => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => false],
            'target_type' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => false],
            'target_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            // 바뀐 칸만 담는다. 비밀번호·해시는 절대 넣지 않는다 (비밀번호 변경은 둘 다 null)
            'before_data' => ['type' => 'JSON', 'null' => true],
            'after_data'  => ['type' => 'JSON', 'null' => true],
            'ip'          => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],   // IPv6 최대 길이
            'created_at'  => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        // 화면의 기본 조회(최근 30일, 새것부터)와 필터(관리자별, 종류별)
        $this->forge->addKey('created_at');
        $this->forge->addKey(['admin_id', 'created_at']);
        $this->forge->addKey(['action', 'created_at']);
        // 관리자는 지우지 않고 끄므로(is_active) 로그가 가리키는 관리자가 사라지는 일을 DB가 막는다
        $this->forge->addForeignKey('admin_id', 'admins', 'id', '', 'RESTRICT');
        $this->forge->createTable('admin_action_logs');
    }

    public function down()
    {
        $this->forge->dropTable('admin_action_logs');
    }
}
