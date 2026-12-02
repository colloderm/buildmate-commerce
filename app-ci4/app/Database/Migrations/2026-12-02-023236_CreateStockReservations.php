<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 재고 선점 테이블 (3단계 Task 2).
 *
 * 주문서에 들어온 고객 몫으로 재고를 30분 잡아 둔 기록. 잡을 때 products.stock에서 바로 빼고(조건부 UPDATE),
 * 풀릴 때 되돌린다. 그래서 products.stock은 언제나 "지금 팔 수 있는 수량"이다 (App\Services\StockReservation).
 */
class CreateStockReservations extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'member_id'  => ['type' => 'BIGINT', 'unsigned' => true],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'quantity'   => ['type' => 'SMALLINT', 'unsigned' => true],
            // active(잡는 중) → consumed(결제로 확정) 또는 released(풀림, 재고를 되돌렸음)
            'status'     => ['type' => 'VARCHAR', 'constraint' => 10],
            'expires_at' => ['type' => 'DATETIME'],
            // 결제로 확정되면 그 주문 (같은 주문의 승인 재시도를 알아보는 데도 쓴다)
            'order_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 상품별 만료 선점 풀기 (reserve()가 매번 먼저 실행)
        $this->forge->addKey(['product_id', 'status', 'expires_at']);
        // 전체 만료 선점 풀기 (spark reservations:release)
        $this->forge->addKey(['status', 'expires_at']);
        // 삭제 금지: 회원·상품이 지워지면서 선점이 사라지면, 빼 둔 재고가 영영 돌아오지 않는다
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('order_id', 'orders', 'id', '', 'RESTRICT');
        $this->forge->createTable('stock_reservations');

        /*
         * 회원·상품당 "잡는 중(active)" 선점은 하나만: 두 탭에서 동시에 주문서를 열면 코드의 "이미 있나?" 검사를
         * 둘 다 통과할 수 있으므로 DB가 막게 한다. MySQL에는 "조건부 유일 인덱스"가 없어서, active일 때만
         * "회원-상품" 값을 갖고 나머지는 NULL인 계산 칸(생성 칼럼)을 만들고 거기에 UNIQUE를 건다.
         * UNIQUE는 NULL끼리는 겹쳐도 되므로, 풀리거나 확정된 줄은 몇 개든 남을 수 있다.
         * (CI4 forge는 생성 칼럼을 지원하지 않아 SQL로 추가한다. 값이 없는 고정 SQL이라 바인딩할 것이 없다)
         */
        $table = $this->db->prefixTable('stock_reservations');
        $this->db->query(
            "ALTER TABLE {$table}
                ADD COLUMN active_key VARCHAR(41)
                    GENERATED ALWAYS AS (IF(status = 'active', CONCAT(member_id, '-', product_id), NULL)) STORED,
                ADD UNIQUE KEY active_member_product (active_key)"
        );
    }

    public function down()
    {
        $this->forge->dropTable('stock_reservations');
    }
}
