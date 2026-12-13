<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 Q&A (8단계 Task 3, 사용자 요청 2026-12-13).
 *
 * 한 줄 = 질문 하나 + 판매자 답변 하나(고치면 덮어씀, 예전 답변은 작업 로그 question.answer에 남는다).
 * - 질문은 그 상품을 결제 완료 이상으로 산 회원만 쓴다(ProductQuestions가 검사). 어느 주문인지는 묶지 않는다:
 *   리뷰와 달리 "주문 상품 하나에 하나"가 아니라 산 사람이 여러 번 물을 수 있다
 * - is_private: 쓴 사람과 관리자만 내용·답변을 본다. 다른 사람에게는 "비공개 질문입니다"와 날짜만
 * - answered_by: 마지막으로 답변을 고친 관리자. 관리자는 지우지 않고 끄므로 RESTRICT (리뷰 답변과 같다)
 *
 * 인덱스: (product_id, id) = 상품 상세 "최근 20건 + 수", (answered_at, created_at) = 관리자 "답변 대기·기간" 목록과 첫 화면 숫자.
 * 상품이 지워지면 질문도 지운다(CASCADE): 산 사람만 쓰므로 주문(order_items RESTRICT)이 어차피 상품 삭제를 막는다.
 * 회원은 RESTRICT: 질문을 남긴 회원을 지우려면 질문부터 정리해야 한다(검증 스크립트의 임시 회원 정리가 그렇게 한다).
 */
class CreateProductQuestions extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'          => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'product_id'  => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'member_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'content'     => ['type' => 'TEXT', 'null' => false],                       // 5 ~ 1,000자 (서비스에서 검사)
            'is_private'  => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0],
            'answer'      => ['type' => 'TEXT', 'null' => true],                        // 1 ~ 1,000자, 없으면 답변 대기
            'answered_at' => ['type' => 'DATETIME', 'null' => true],
            'answered_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],     // admins.id와 같은 INT
            'created_at'  => ['type' => 'DATETIME', 'null' => false],
            'updated_at'  => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['product_id', 'id']);
        $this->forge->addKey(['answered_at', 'created_at']);
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('answered_by', 'admins', 'id', '', 'RESTRICT');
        $this->forge->createTable('product_questions');
    }

    public function down()
    {
        $this->forge->dropTable('product_questions');
    }
}
