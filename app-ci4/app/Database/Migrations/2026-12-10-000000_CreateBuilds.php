<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 저장한 PC 견적 (5단계 Task 10, 설계 5.1 "견적은 저장할 수 있고, 링크로 공유").
 *
 * builds: 회원의 견적 하나. 이름(회원이 씀, 화면은 이스케이프), 공유 토큰(22자 무작위, UNIQUE)
 *   - 공유 주소는 /builder/s/{토큰}. 번호(1, 2, 3)로 열 수 있으면 남의 견적을 차례로 볼 수 있으므로 번호 주소는 만들지 않는다
 *   - (member_id, id) 인덱스: "내 견적" 목록(최근 순)과 회원당 50개 세기
 *   - 회원이 지워지면 견적도 지운다 (CASCADE, 장바구니 cart_items와 같음)
 * build_items: 견적의 칸(cpu, mainboard …)마다 상품 하나. (견적, 칸)이 기본 키 = 칸마다 1개
 *   - 부품 번호만 기억한다. 가격·호환성은 열 때마다 지금 기준으로 다시 계산한다
 *   - 상품 외래 키는 RESTRICT: 저장 견적이 가리키는 상품을 지우면 견적이 말없이 바뀌므로 막는다 (상품은 지우지 않고 숨긴다)
 */
class CreateBuilds extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'          => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'member_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => false],
            'share_token' => ['type' => 'CHAR', 'constraint' => 22, 'null' => false],
            'created_at'  => ['type' => 'DATETIME', 'null' => false],
            'updated_at'  => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('share_token');
        $this->forge->addKey(['member_id', 'id']);
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'CASCADE');
        $this->forge->createTable('builds');

        $this->forge->addField([
            'build_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'slot'       => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['build_id', 'slot']);
        $this->forge->addKey('product_id');
        $this->forge->addForeignKey('build_id', 'builds', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');
        $this->forge->createTable('build_items');
    }

    public function down()
    {
        $this->forge->dropTable('build_items');
        $this->forge->dropTable('builds');
    }
}
