<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 고객 행동 이벤트 (6단계 Task 1, 설계 5.4, ADR 007). 퍼널·견적 전환율·호환성 오류 통계의 원본.
 *
 * - 한 줄 = 행동 하나: product_view · cart_add · checkout_enter · payment_approved · build_save · build_problem
 * - visitor_id: 방문자 쿠키 bm_vid (22자 무작위). 로그인 전후 행동을 한 방문자로 잇는다
 * - IP·브라우저 정보·이메일 칸은 없다: 통계에 필요 없는 개인정보를 모으지 않는다
 * - 외래 키를 걸지 않는다: 기록용 표가 회원·상품 정리를 막으면 안 되고, 대량 생성(Task 2)에서 수백만 줄을 빨리 넣어야 한다
 * - 인덱스 (type, created_at): 기간·종류별 집계 / (visitor_id, created_at): 방문자 단위 퍼널, 중복 줄이기 확인.
 *   통계 쿼리를 측정해 보고(Task 3·7) 바꿀 수 있다
 */
class CreateEvents extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'type'       => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false],
            'visitor_id' => ['type' => 'CHAR', 'constraint' => 22, 'null' => false],
            'member_id'  => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'order_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'data'       => ['type' => 'JSON', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['type', 'created_at']);
        $this->forge->addKey(['visitor_id', 'created_at']);
        $this->forge->createTable('events');
    }

    public function down()
    {
        $this->forge->dropTable('events');
    }
}
