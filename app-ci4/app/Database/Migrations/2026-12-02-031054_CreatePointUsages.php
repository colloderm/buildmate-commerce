<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 적립금 사용 내역 (3단계 Task 3): 주문 하나가 어느 적립 건에서 얼마를 썼나.
 *
 * 취소 때 "원래 만료일로 복구"하려면 쓴 적립 건을 알아야 한다(설계 7). returned는 그중 이미 돌려준(또는 적립 건이
 * 만료돼 소실 처리한) 금액이다. 부분 취소가 여러 번 와도 쓴 금액보다 많이 돌려주지 않게 이 값으로 막는다.
 */
class CreatePointUsages extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'order_id'      => ['type' => 'BIGINT', 'unsigned' => true],
            'earn_entry_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'amount'        => ['type' => 'INT', 'unsigned' => true],                 // 이 적립 건에서 쓴 금액
            'returned'      => ['type' => 'INT', 'unsigned' => true, 'default' => 0], // 그중 복구·소실 처리한 금액
            'created_at'    => ['type' => 'DATETIME'],
            'updated_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 외래 키가 주문별 조회(복구) 인덱스도 만든다. 기록이라 삭제 금지
        $this->forge->addForeignKey('order_id', 'orders', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('earn_entry_id', 'point_entries', 'id', '', 'RESTRICT');
        $this->forge->createTable('point_usages');
    }

    public function down()
    {
        $this->forge->dropTable('point_usages');
    }
}
