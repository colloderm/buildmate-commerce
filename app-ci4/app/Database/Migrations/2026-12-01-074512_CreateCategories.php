<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 카테고리 테이블 (2단계 Task 1).
 *
 * CPU, 메인보드처럼 부품 종류를 나눈다. 카테고리별로 다른 스펙(소켓, 메모리 규격 등)은
 * 5단계에서 저장 방식을 따로 설계하므로 여기에는 이름과 순서만 둔다.
 */
class CreateCategories extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            // 주소에 쓰는 영문 이름 (예: /products?category=gpu). 사람이 읽기 쉽고 번호가 바뀌어도 주소가 유지된다
            'slug' => ['type' => 'VARCHAR', 'constraint' => 30],
            'name' => ['type' => 'VARCHAR', 'constraint' => 50],
            // 메뉴에 보이는 순서 (작은 값이 앞)
            'sort_order' => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0],
            // 시간 값은 PHP에서 계산해 넣는다 (프로젝트 규칙: NOW() 미사용)
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('slug');
        $this->forge->createTable('categories');
    }

    public function down()
    {
        $this->forge->dropTable('categories');
    }
}
