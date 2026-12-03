<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 주문 상품에 "이 줄의 재고를 잡고 있는 선점" 번호를 붙인다 (3단계 Task 5).
 *
 * 결제 승인 때 이 선점을 확정(consume)하고, 결제 실패 때 푼다(release).
 * NULL 허용: Task 1~4에서 만든 주문 상품(테스트 데이터)에는 값이 없다.
 */
class AddReservationIdToOrderItems extends Migration
{
    public function up()
    {
        $this->forge->addColumn('order_items', [
            'reservation_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'quantity'],
        ]);
        $this->forge->addForeignKey('reservation_id', 'stock_reservations', 'id', '', 'RESTRICT');
        $this->forge->processIndexes('order_items');
    }

    public function down()
    {
        $this->forge->dropForeignKey('order_items', 'order_items_reservation_id_foreign');
        $this->forge->dropColumn('order_items', 'reservation_id');
    }
}
