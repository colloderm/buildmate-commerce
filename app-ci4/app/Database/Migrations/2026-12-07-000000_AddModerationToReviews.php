<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 리뷰에 관리자 답변과 숨김 사유를 더한다 (4단계 Task 10).
 *
 * - reply·replied_at·replied_by: 리뷰당 답변 하나(고치면 덮어씀). 상품 상세에 "BuildMate 답변"으로 보인다.
 *   replied_by는 고친 관리자. 관리자는 지우지 않고 끄므로(Task 2) RESTRICT. 예전 답변 글은 작업 로그(review.reply)에 남는다
 * - hidden_reason: 지금 숨겨 둔 이유 (관리자 화면에만). 다시 보이면 NULL로 지우고, 이력은 작업 로그(review.hide)에 남는다
 * 숨김 여부 자체는 3단계에서 만든 is_hidden을 그대로 쓴다 (쇼핑몰은 이미 이 칸으로 목록·평균·사진을 거른다).
 */
class AddModerationToReviews extends Migration
{
    public function up()
    {
        $this->forge->addColumn('reviews', [
            'hidden_reason' => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true, 'after' => 'is_hidden'],
            'reply'         => ['type' => 'TEXT', 'null' => true, 'after' => 'hidden_reason'],
            'replied_at'    => ['type' => 'DATETIME', 'null' => true, 'after' => 'reply'],
            'replied_by'    => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'replied_at'],   // admins.id와 같은 INT
        ]);
        $this->forge->addForeignKey('replied_by', 'admins', 'id', '', 'RESTRICT', 'reviews_replied_by_foreign');
        $this->forge->processIndexes('reviews');
    }

    public function down()
    {
        $this->forge->dropForeignKey('reviews', 'reviews_replied_by_foreign');
        $this->forge->dropColumn('reviews', ['hidden_reason', 'reply', 'replied_at', 'replied_by']);
    }
}
