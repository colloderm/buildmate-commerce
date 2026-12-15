<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 메인 "베스트" 순위 표 (12단계 Task 1).
 *
 * 메인을 열 때마다 최근 30일 주문을 세면 주문이 늘수록 느려진다. 그래서 하루 한 번(spark stats:rollup) 많이 팔린 40개만
 * 여기 적어 두고, 메인(legacy/public/index.php)은 이 표만 읽는다. 순위 번호는 두지 않는다: 숨긴 상품을 빼면 순위가 당겨지므로 읽을 때 매긴다.
 * 40줄뿐이라 정렬용 인덱스는 없다. 상품이 지워지면 순위에서도 지운다(CASCADE).
 */
class CreateBestSellers extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'product_id'  => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'quantity'    => ['type' => 'INT', 'unsigned' => true, 'null' => false],   // 기간 안에 팔린 수량
            'computed_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey('product_id');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');
        $this->forge->createTable('best_sellers');
    }

    public function down()
    {
        $this->forge->dropTable('best_sellers');
    }
}
