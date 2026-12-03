<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 리뷰와 리뷰 사진 (3단계 Task 8). 쓰는 화면은 레거시(review_write.php), 보여 주는 화면은 레거시 상품 상세.
 *
 * reviews
 * - order_item_id UNIQUE: "구매 확정한 주문 상품 하나에 리뷰 하나". 화면의 "이미 썼는지" 검사가 1차, 이 제약이 2차 방어
 *   (같은 리뷰를 동시에 두 번 보내도 한 건만 남는다)
 * - member_id·product_id는 order_item에서 알 수 있지만 함께 저장한다: 상품 상세의 목록·평균 별점을 주문 테이블과
 *   이어 붙이지 않고 바로 읽으려고 (상품별 인덱스)
 * - is_hidden: 관리자 숨김 (4단계에서 관리자 화면이 바꾼다). 숨긴 리뷰는 목록·평균·사진에서 모두 빠진다
 *
 * review_photos
 * - 파일은 웹 루트 밖(legacy/storage/review-photos/)에 무작위 이름으로 저장하고, 여기에는 그 이름·형식·크기만 둔다
 * - mime은 업로드 때 파일 내용으로 판별한 값. 내려 줄 때 이 값으로 Content-Type을 고정한다
 * - 리뷰를 지우면 사진 줄도 함께 지운다(CASCADE). 파일 자체는 지우는 쪽이 따로 지운다
 */
class CreateReviews extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'            => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'order_item_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'member_id'     => ['type' => 'BIGINT', 'unsigned' => true],
            'product_id'    => ['type' => 'BIGINT', 'unsigned' => true],
            'rating'        => ['type' => 'TINYINT', 'unsigned' => true],   // 1~5 (화면에서 검사)
            'content'       => ['type' => 'TEXT'],
            'is_hidden'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'created_at'    => ['type' => 'DATETIME'],
            'updated_at'    => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_item_id');
        $this->forge->addKey(['product_id', 'is_hidden', 'created_at']);   // 상품 상세: 숨기지 않은 리뷰를 최근 순으로
        $this->forge->addForeignKey('order_item_id', 'order_items', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');
        $this->forge->createTable('reviews');

        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'review_id'  => ['type' => 'BIGINT', 'unsigned' => true],
            'file_name'  => ['type' => 'VARCHAR', 'constraint' => 64],   // 무작위 32자 + 확장자
            'mime'       => ['type' => 'VARCHAR', 'constraint' => 20],   // image/jpeg | image/png | image/webp
            'size'       => ['type' => 'INT', 'unsigned' => true],
            'sort_order' => ['type' => 'TINYINT', 'unsigned' => true],   // 올린 순서 (1~3)
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('file_name');
        $this->forge->addKey('review_id');
        $this->forge->addForeignKey('review_id', 'reviews', 'id', '', 'CASCADE');
        $this->forge->createTable('review_photos');
    }

    public function down()
    {
        $this->forge->dropTable('review_photos');
        $this->forge->dropTable('reviews');
    }
}
