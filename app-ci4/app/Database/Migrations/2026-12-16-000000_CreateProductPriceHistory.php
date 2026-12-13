<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 정가 변동 이력 (8단계 Task 1, 설계 5.5 "가격 변동 이력").
 *
 * 한 줄 = "이 시각(starts_at)부터 이 정가(price)". 다음 줄의 시각까지 그 가격이었다.
 * 정가가 실제로 바뀐 때만 쓴다(PriceHistory). 특가는 special_deals에 시작·끝·가격이 이미 있어 여기 복사하지 않는다.
 *
 * 기존 상품의 줄은 여기서 채우지 않는다: 마이그레이션 뒤에 시더·생성기가 상품을 직접 넣는 DB(테스트, CI, 매일 다시 만드는 시연 DB)가
 * 많아 결국 줄 없는 상품이 생긴다. 그래서 "줄이 없으면 등록 시각부터 지금 정가"로 읽고, 처음 바뀔 때 옛 가격 줄을 먼저 남긴다.
 *
 * 상품이 지워지면 이력도 지운다(CASCADE): 주문이 있는 상품은 order_items의 RESTRICT가 어차피 삭제를 막고,
 * 검증 스크립트가 끝날 때 지우는 임시 상품의 이력이 남아 삭제를 막지 않게 하려는 것.
 */
class CreateProductPriceHistory extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],   // products.id와 같은 BIGINT
            'price'      => ['type' => 'INT', 'unsigned' => true, 'null' => false],      // 그때의 정가 (원)
            'starts_at'  => ['type' => 'DATETIME', 'null' => false],                     // 이 시각부터 이 정가
        ]);
        $this->forge->addPrimaryKey('id');
        // "이 상품의 이력을 시각 순으로" 조회용 (FK 인덱스도 겸한다)
        $this->forge->addKey(['product_id', 'starts_at']);
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');
        $this->forge->createTable('product_price_history');
    }

    public function down()
    {
        $this->forge->dropTable('product_price_history');
    }
}
