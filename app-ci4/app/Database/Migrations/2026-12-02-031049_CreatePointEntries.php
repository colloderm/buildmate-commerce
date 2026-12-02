<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 적립금 원장 (3단계 Task 3, 설계 7).
 *
 * 잔액 숫자 하나만 두지 않고 적립(earn)·사용(use)·복구(restore)·소멸(expire)을 한 줄씩 쌓는다.
 * 줄을 고치거나 지우지 않으므로 언제든 "적립 − 사용 + 복구 − 소멸"로 잔액을 다시 계산해 맞는지 확인할 수 있다.
 *
 * 적립 줄(earn)은 "적립 건"이기도 하다: 남은 금액(remaining)과 만료일(expires_at)을 갖고, 사용·복구·소멸 때
 * 이 남은 금액만 바뀐다. 취소 때 원래 만료일로 돌려주려면 적립 건별로 남은 금액을 추적해야 하기 때문이다.
 */
class CreatePointEntries extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'        => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'member_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'type'      => ['type' => 'VARCHAR', 'constraint' => 10],   // earn | use | restore | expire
            'amount'    => ['type' => 'INT', 'unsigned' => true],        // 항상 양수, 더하기·빼기는 type으로 판단
            // 적립 줄만: 아직 쓰지 않은 금액과 만료일 (그 밖의 줄은 NULL)
            'remaining'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'expires_at' => ['type' => 'DATETIME', 'null' => true],
            // 사용·복구 줄: 어느 주문 / 적립 줄: 어느 주문 상품의 구매 확정 / 소멸 줄: 어느 적립 건이 소멸했나
            'order_id'      => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'order_item_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'earn_entry_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'created_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 주문 상품 하나로는 한 번만 적립 (구매 확정 요청이 두 번 와도). NULL끼리는 겹쳐도 된다
        $this->forge->addUniqueKey('order_item_id');
        // 회원의 쓸 수 있는 적립 건 찾기 (사용·잔액): 만료일 순서로 읽는다
        $this->forge->addKey(['member_id', 'type', 'expires_at']);
        // 전체 소멸 처리 (spark points:expire)
        $this->forge->addKey(['type', 'expires_at']);
        // 돈과 같은 기록이라 전부 삭제 금지
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('order_id', 'orders', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('order_item_id', 'order_items', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('earn_entry_id', 'point_entries', 'id', '', 'RESTRICT');
        $this->forge->createTable('point_entries');
    }

    public function down()
    {
        $this->forge->dropTable('point_entries');
    }
}
