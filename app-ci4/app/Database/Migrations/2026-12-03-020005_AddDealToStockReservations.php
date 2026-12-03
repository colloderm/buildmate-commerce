<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 특가 1인 1개를 DB가 막게 한다 (3단계 Task 6).
 *
 * 선점에 특가 번호(deal_id)를 붙이고, "잡는 중(active)이거나 결제로 확정(consumed)된 특가 선점"이면
 * "특가-회원" 값을 갖는 계산 칸(deal_key)을 만들어 UNIQUE를 건다. 그래서 같은 회원이 같은 특가를
 * 두 탭에서 동시에 잡거나, 이미 산 뒤에 다시 잡으려 하면 DB가 거부한다. 풀린(released) 선점은 값이 비어 세지 않는다.
 * ("이미 있나?"를 코드가 먼저 확인하는 방식은 동시 요청이 그 사이에 끼어들 수 있다. Task 2 active_key와 같은 방식)
 */
class AddDealToStockReservations extends Migration
{
    public function up()
    {
        $this->forge->addColumn('stock_reservations', [
            'deal_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true, 'after' => 'quantity'],
        ]);
        $this->forge->addForeignKey('deal_id', 'special_deals', 'id', '', 'RESTRICT');
        $this->forge->processIndexes('stock_reservations');

        // CI4 forge는 생성 칼럼을 지원하지 않아 SQL로 추가한다 (값이 없는 고정 SQL이라 바인딩할 것이 없다)
        $table = $this->db->prefixTable('stock_reservations');
        $this->db->query(
            "ALTER TABLE {$table}
                ADD COLUMN deal_key VARCHAR(41)
                    GENERATED ALWAYS AS (IF(deal_id IS NOT NULL AND status IN ('active', 'consumed'), CONCAT(deal_id, '-', member_id), NULL)) STORED,
                ADD UNIQUE KEY deal_member (deal_key)"
        );
    }

    public function down()
    {
        $table = $this->db->prefixTable('stock_reservations');
        $this->db->query("ALTER TABLE {$table} DROP INDEX deal_member, DROP COLUMN deal_key");
        $this->forge->dropForeignKey('stock_reservations', 'stock_reservations_deal_id_foreign');
        $this->forge->dropColumn('stock_reservations', 'deal_id');
    }
}
