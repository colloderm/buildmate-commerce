<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 관리자 계정 테이블 (4단계 Task 1).
 *
 * 고객(members)과 섞지 않는다(계획서 "고객 ↔ 관리자 경계 원칙" 1): 관리자 로그인으로 쇼핑몰 회원이 되지 않고,
 * 고객 쿠키로 관리자 화면에 들어올 수 없다. 첫 계정은 `spark admin:create`로 만든다(비밀번호를 시더·저장소에 두지 않음).
 */
class CreateAdmins extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'    => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'email' => ['type' => 'VARCHAR', 'constraint' => 190],   // members.email과 같은 길이 (utf8mb4 인덱스 한도 안)
            'name'  => ['type' => 'VARCHAR', 'constraint' => 50],
            'password_hash' => ['type' => 'VARCHAR', 'constraint' => 255],
            // owner / operator / viewer. 할 수 있는 일은 Config\AdminPermissions 표가 정한다
            'role' => ['type' => 'VARCHAR', 'constraint' => 20],
            // 0이면 로그인 불가, 이미 로그인한 세션도 다음 요청에서 끊긴다 (AdminAuth::current). 지우지 않고 끄는 이유:
            // 작업 로그(Task 2)가 이 관리자를 가리키므로 계정이 사라지면 "누가 했는지"를 잃는다
            'is_active'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'last_login_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at'    => ['type' => 'DATETIME'],
            'updated_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 정렬 규칙이 대소문자를 구분하지 않아 A@x와 a@x를 같은 이메일로 막는다
        $this->forge->addUniqueKey('email');
        $this->forge->createTable('admins');
    }

    public function down()
    {
        $this->forge->dropTable('admins');
    }
}
