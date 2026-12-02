<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 주문 테이블 (3단계 Task 1).
 *
 * 주문 한 건의 머리 정보(누가, 얼마, 어디로)만 둔다. 상태는 주문이 아니라 주문 상품(order_items)마다
 * 관리한다: 부분 취소를 지원하기 때문이다 (설계 6.3). 주문 전체 상태는 저장하지 않고 OrderStatus::summarize()로 계산한다.
 */
class CreateOrders extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            // 화면·문의에 쓰는 주문번호 (예: BM20261202-A3F09C). 일련번호가 아니라 무작위라 번호로 주문량이 드러나지 않는다
            'order_no'  => ['type' => 'VARCHAR', 'constraint' => 20],
            'member_id' => ['type' => 'BIGINT', 'unsigned' => true],
            // 중복 결제 방지 키: 주문서를 열 때 만들어 숨은 칸에 넣는다. 같은 키로 두 번 와도 주문은 1건 (Task 5)
            'order_key' => ['type' => 'CHAR', 'constraint' => 64],
            // 금액은 전부 원 단위 정수. UNSIGNED라 음수가 들어가면 엄격 모드에서 오류가 난다
            'items_total' => ['type' => 'INT', 'unsigned' => true],               // 상품 금액 합계
            'points_used' => ['type' => 'INT', 'unsigned' => true, 'default' => 0], // 적립금 사용액
            'paid_total'  => ['type' => 'INT', 'unsigned' => true],               // 실제 결제 금액 = 합계 - 적립금
            // 배송지 (시뮬레이션 데이터만 넣는다)
            'receiver_name'  => ['type' => 'VARCHAR', 'constraint' => 50],
            'receiver_phone' => ['type' => 'VARCHAR', 'constraint' => 20],
            'address'        => ['type' => 'VARCHAR', 'constraint' => 255],
            'created_at'     => ['type' => 'DATETIME'],
            'updated_at'     => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_no');
        $this->forge->addUniqueKey('order_key');
        // 회원을 지워도 주문(돈 기록)은 사라지면 안 되므로 삭제 금지
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'RESTRICT');
        $this->forge->createTable('orders');
    }

    public function down()
    {
        $this->forge->dropTable('orders');
    }
}
