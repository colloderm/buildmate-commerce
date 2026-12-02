<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 주문 상품 테이블 (3단계 Task 1). 상태는 이 테이블의 한 줄(주문 상품)마다 따로 바뀐다 (부분 취소, 설계 6.3).
 *
 * 상품명·단가는 주문 시점 값을 복사해 둔다. 상품 가격이나 이름이 나중에 바뀌어도 주문 금액·내역은 그대로여야 한다.
 */
class CreateOrderItems extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'order_id'   => ['type' => 'BIGINT', 'unsigned' => true],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'product_name' => ['type' => 'VARCHAR', 'constraint' => 200],   // 주문 시점 상품명
            'unit_price'   => ['type' => 'INT', 'unsigned' => true],         // 주문 시점 단가 (특가면 특가 가격)
            'quantity'     => ['type' => 'SMALLINT', 'unsigned' => true],
            'line_total'   => ['type' => 'INT', 'unsigned' => true],         // 단가 × 수량
            // 주문의 적립금 사용액을 줄 금액 비율로 나눠 저장한 몫. 부분 취소 때 다시 계산하지 않고 이 값을 되돌린다
            'points_used'  => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'paid_amount'  => ['type' => 'INT', 'unsigned' => true],         // 실결제액 = 줄 금액 - 적립금 몫 (적립 1%의 기준)
            // 상태 값과 허용되는 변경은 App\Services\OrderStatus 한 곳에서만 정한다
            'status'     => ['type' => 'VARCHAR', 'constraint' => 20],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 주문·상품을 지워도 주문 상품(돈 기록)이 함께 사라지면 안 되므로 둘 다 삭제 금지
        $this->forge->addForeignKey('order_id', 'orders', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');
        $this->forge->createTable('order_items');
    }

    public function down()
    {
        $this->forge->dropTable('order_items');
    }
}
