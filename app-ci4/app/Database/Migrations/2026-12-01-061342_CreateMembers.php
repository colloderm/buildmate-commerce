<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 회원 테이블 (1단계 Task 3).
 *
 * DB 스키마는 CI4 마이그레이션에서만 만든다. 레거시는 이 테이블을 읽고 쓰기만 한다.
 * 그래야 스키마 변경 이력이 한 곳(이 폴더)에 순서대로 남는다.
 */
class CreateMembers extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            // 로그인 아이디. 190자: utf8mb4(글자당 최대 4바이트)로도 인덱스 길이 제한 안에 들어가는 관례적 길이
            'email' => ['type' => 'VARCHAR', 'constraint' => 190],
            // password_hash() 결과. 알고리즘이 바뀌면 길이가 늘 수 있어 PHP 문서 권장대로 255
            'password_hash' => ['type' => 'VARCHAR', 'constraint' => 255],
            'name'          => ['type' => 'VARCHAR', 'constraint' => 50],
            'phone'         => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            // 시간 값은 PHP에서 계산해 넣는다 (프로젝트 규칙: NOW() 미사용)
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 같은 이메일로 두 번 가입하지 못하게 DB가 막는다. 정렬 규칙이 대소문자를 구분하지 않아
        // A@x.com과 a@x.com도 같은 값으로 취급된다.
        $this->forge->addUniqueKey('email');
        $this->forge->createTable('members');
    }

    public function down()
    {
        $this->forge->dropTable('members');
    }
}
