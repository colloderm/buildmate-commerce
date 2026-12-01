<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 테이블 (2단계 Task 1). 모든 부품에 공통인 기본 정보만 둔다.
 *
 * 돈(price)과 수량(stock)은 정수로 저장한다. 소수(FLOAT)는 계산 오차가 생기고,
 * UNSIGNED + 엄격 모드(strictOn)라 음수나 범위를 넘는 값은 조용히 잘리지 않고 에러가 난다.
 */
class CreateProducts extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'          => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'category_id' => ['type' => 'INT', 'unsigned' => true],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 200],
            'brand'       => ['type' => 'VARCHAR', 'constraint' => 50],
            // 판매 가격 (원 단위 정수)
            'price' => ['type' => 'INT', 'unsigned' => true],
            // 재고 수량. 품절은 따로 상태를 두지 않고 stock = 0으로 판단한다 (상태와 재고가 어긋날 일이 없게)
            'stock' => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            // on_sale(판매중) / hidden(숨김: 목록·검색·상세·장바구니 어디에도 안 보임).
            // ENUM 대신 VARCHAR: 상태를 추가할 때 테이블 구조를 바꾸지 않아도 되고, 허용 값은 코드에서 검사한다
            'status'      => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'on_sale'],
            'description' => ['type' => 'TEXT', 'null' => true],
            // 상품 사진 경로. 없으면 NULL이고, 화면에서 카테고리별 아이콘(플레이스홀더)을 보여 준다
            'image_path' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            // 신상품순 정렬 기준. 시간 값은 PHP에서 계산해 넣는다
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');

        // "판매 중인 그래픽카드를 신상품순으로" (상품 목록) 조회용
        $this->forge->addKey(['status', 'category_id', 'created_at']);
        // "판매 중인 상품 전체를 신상품순으로" (메인 신상품) 조회용
        $this->forge->addKey(['status', 'created_at']);

        // 상품이 남아 있는 카테고리는 지울 수 없다 (RESTRICT).
        // 카테고리를 지울 때 상품이 함께 사라지는 사고를 DB가 막는다
        $this->forge->addForeignKey('category_id', 'categories', 'id', '', 'RESTRICT');

        $this->forge->createTable('products');
    }

    public function down()
    {
        $this->forge->dropTable('products');
    }
}
