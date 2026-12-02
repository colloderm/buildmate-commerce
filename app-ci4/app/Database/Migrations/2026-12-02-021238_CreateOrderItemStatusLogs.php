<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 주문 상품 상태 변경 이력 (3단계 Task 1).
 *
 * "모든 상태 변경은 기록한다"(설계 6.3). 누가(회원·시스템·관리자) 언제 무엇을 무엇으로 바꿨는지 한 줄씩 쌓고,
 * 고치거나 지우지 않는다. 4단계 관리자 작업 로그와 고객 문의 대응의 근거가 된다.
 * OrderStatus::transition()이 상태 변경과 같은 트랜잭션 안에서 쓴다.
 */
class CreateOrderItemStatusLogs extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'order_item_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'from_status'   => ['type' => 'VARCHAR', 'constraint' => 20],
            'to_status'     => ['type' => 'VARCHAR', 'constraint' => 20],
            // member(고객), system(결제 결과·자동 처리), admin(4단계 관리자)
            'actor_type' => ['type' => 'VARCHAR', 'constraint' => 10],
            // 회원·관리자 번호. 시스템이 바꾼 경우는 없음(NULL)
            'actor_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 기록은 지워지면 안 되므로 삭제 금지 (외래 키가 주문 상품별 조회 인덱스도 만든다)
        $this->forge->addForeignKey('order_item_id', 'order_items', 'id', '', 'RESTRICT');
        $this->forge->createTable('order_item_status_logs');
    }

    public function down()
    {
        $this->forge->dropTable('order_item_status_logs');
    }
}
