<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 결제 테이블 (3단계 Task 5). 주문 1건에 결제 1건 (모의 결제, 실제 PG 흐름 준비 → 승인 / 실패를 흉내).
 *
 * 상태: ready(결제창 열기 전) → processing(승인 처리 중) → approved | failed.
 * processing을 따로 둔 이유: "ready일 때만 processing으로" 조건부 UPDATE로 승인 요청을 한 건만 통과시킨다.
 * 연타·새로고침으로 승인이 동시에 두 번 와도 PG 승인·재고 확정·적립금 사용은 한 번만 일어난다 (App\Services\Checkout).
 */
class CreatePayments extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'       => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'order_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'provider' => ['type' => 'VARCHAR', 'constraint' => 20],   // 결제 수단 제공자. 지금은 mock뿐
            // PG가 결제 준비 때 돌려주는 거래 번호. 승인·취소를 이 번호로 요청한다
            'tid'    => ['type' => 'VARCHAR', 'constraint' => 64],
            'amount' => ['type' => 'INT', 'unsigned' => true],          // 결제 금액 = 주문의 paid_total
            'status' => ['type' => 'VARCHAR', 'constraint' => 12],
            'fail_reason' => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'approved_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at'  => ['type' => 'DATETIME'],
            'updated_at'  => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_id');   // 주문 1건에 결제 1건
        $this->forge->addUniqueKey('tid');
        // 돈 기록이라 주문이 지워지며 함께 사라지면 안 된다
        $this->forge->addForeignKey('order_id', 'orders', 'id', '', 'RESTRICT');
        $this->forge->createTable('payments');
    }

    public function down()
    {
        $this->forge->dropTable('payments');
    }
}
