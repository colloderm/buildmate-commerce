<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 찜한 상품 (12단계 Task 2).
 *
 * 기본 키가 (회원, 상품)이라 같은 상품을 몇 번 눌러도, 동시에 눌러도 한 줄이다. 목록의 "이 상품을 찜했나"도 이 키로 바로 찾는다.
 * (member_id, created_at)은 찜 목록과 마이페이지의 "최근 찜한 순"에 쓴다.
 * 가격은 적지 않는다: 찜 목록은 늘 지금 가격을 보여 준다. 회원이나 상품이 지워지면 찜도 함께 지운다 (장바구니와 같음).
 */
class CreateWishlistItems extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'member_id'  => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'created_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['member_id', 'product_id']);
        $this->forge->addKey(['member_id', 'created_at']);
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');
        $this->forge->createTable('wishlist_items');
    }

    public function down()
    {
        $this->forge->dropTable('wishlist_items');
    }
}
