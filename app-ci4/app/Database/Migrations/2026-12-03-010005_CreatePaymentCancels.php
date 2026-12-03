<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 결제 취소 기록 (3단계 Task 5). 지금은 "망취소"만 남긴다.
 *
 * 망취소: PG 승인은 성공했는데 우리 쪽 처리(재고 확정·적립금 사용)가 실패했을 때, 고객 돈이 빠져나간 채로
 * 남지 않도록 승인을 바로 취소하는 것. 언제 얼마를 왜 취소했는지 남겨야 정산·문의에 답할 수 있다.
 * Task 7(부분 취소)도 이 테이블에 금액별로 한 줄씩 남긴다.
 */
class CreatePaymentCancels extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'payment_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'amount'     => ['type' => 'INT', 'unsigned' => true],
            'reason'     => ['type' => 'VARCHAR', 'constraint' => 200],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('payment_id', 'payments', 'id', '', 'RESTRICT');
        $this->forge->createTable('payment_cancels');
    }

    public function down()
    {
        $this->forge->dropTable('payment_cancels');
    }
}
