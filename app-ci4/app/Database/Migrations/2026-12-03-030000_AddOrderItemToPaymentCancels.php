<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 결제 취소 기록에 "어느 주문 상품을 취소했는가"와 적립금 복구 결과를 붙인다 (3단계 Task 7, 부분 취소).
 *
 * - order_item_id: 고객 부분 취소는 줄 단위다. UNIQUE라서 같은 줄을 두 번 환불하는 기록은 DB가 막는다
 *   (상태 조건부 UPDATE가 1차 방어, 이것이 2차 방어). 망취소(Task 5, 결제 전체 취소)는 줄이 없어 NULL
 *   (MySQL UNIQUE는 NULL을 여러 개 허용)
 * - points_restored / points_forfeited: 그 줄에 쓴 적립금 중 돌려준 금액과 이미 만료되어 소멸한 금액.
 *   주문 상세 화면이 "얼마 환불, 적립금 얼마 복구"를 이 기록에서 그대로 읽는다 (다시 계산하지 않음)
 */
class AddOrderItemToPaymentCancels extends Migration
{
    public function up()
    {
        $this->forge->addColumn('payment_cancels', [
            'order_item_id'    => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'payment_id'],
            'points_restored'  => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0, 'after' => 'amount'],
            'points_forfeited' => ['type' => 'INT', 'unsigned' => true, 'null' => false, 'default' => 0, 'after' => 'points_restored'],
        ]);
        $this->forge->addUniqueKey('order_item_id', 'payment_cancels_order_item');
        $this->forge->addForeignKey('order_item_id', 'order_items', 'id', '', 'RESTRICT');
        $this->forge->processIndexes('payment_cancels');
    }

    public function down()
    {
        $this->forge->dropForeignKey('payment_cancels', 'payment_cancels_order_item_id_foreign');
        $this->forge->dropKey('payment_cancels', 'payment_cancels_order_item');
        $this->forge->dropColumn('payment_cancels', ['order_item_id', 'points_restored', 'points_forfeited']);
    }
}
