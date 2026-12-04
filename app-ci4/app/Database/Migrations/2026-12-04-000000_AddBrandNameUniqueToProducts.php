<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품의 (브랜드, 이름)을 겹치지 않게 한다 (4단계 Task 5: 관리자 상품 등록·수정).
 *
 * 화면에서 "이미 있나" 먼저 세는 방식은 두 관리자가 동시에 같은 상품을 등록하면 둘 다 통과한다.
 * UNIQUE 인덱스면 DB가 둘째를 1062 오류로 막고, ProductCatalog가 그 오류를 "이미 있는 상품" 안내로 바꾼다.
 * 정렬 규칙(utf8mb4_0900_ai_ci)이 대소문자를 무시하므로 "rtx"와 "RTX"도 같은 상품으로 본다.
 * 숨김(판매 중지) 상품도 포함한다: 숨긴 상품과 같은 이름으로 새로 만들지 말고 다시 판매중으로 바꾸면 된다.
 */
class AddBrandNameUniqueToProducts extends Migration
{
    public function up()
    {
        $this->forge->addKey(['brand', 'name'], false, true, 'brand_name');
        $this->forge->processIndexes('products');
    }

    public function down()
    {
        $this->forge->dropKey('products', 'brand_name', false);
    }
}
