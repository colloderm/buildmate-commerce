<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 특가 테이블 (3단계 Task 6, 설계 5.3 "그래픽카드 특가 100개, 오전 10시 오픈").
 *
 * 특가는 "언제부터 언제까지 이 상품을 이 가격에"만 정한다. 특가 수량은 따로 두지 않고 상품 재고를 그대로 쓴다
 * (확정된 값): 재고를 두 곳에 두면 어긋날 수 있다. 진행 중인지 판단은 BuildMate\Shared\SpecialDeals 한 곳에서.
 * 특가 등록 화면은 4단계(관리자). 지금은 개발용 DealSeeder와 동시성 증명 스크립트가 넣는다.
 */
class CreateSpecialDeals extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true],
            'deal_price' => ['type' => 'INT', 'unsigned' => true],
            'starts_at'  => ['type' => 'DATETIME'],   // 이 시각부터 (포함)
            'ends_at'    => ['type' => 'DATETIME'],   // 이 시각 전까지 (끝나는 순간부터 정가)
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // "이 상품들의 지금 진행 중인 특가" 조회용
        $this->forge->addKey(['product_id', 'starts_at']);
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');
        $this->forge->createTable('special_deals');
    }

    public function down()
    {
        $this->forge->dropTable('special_deals');
    }
}
