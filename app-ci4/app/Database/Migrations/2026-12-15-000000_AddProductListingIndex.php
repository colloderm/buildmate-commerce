<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 목록·검색 인덱스 (6단계 Task 6). 쿼리는 Services\ProductSearch, 측정은 docs/results/2026-12-performance.md
 *
 * (status, category_id, created_at) 인덱스 뒤에 정렬·검색에 쓰는 칸(가격·브랜드·이름)을 붙인다.
 * 그러면 상품 5만 개를 훑는 검색과 가격순·이름순 정렬이 설명 글까지 든 상품 본문을 읽지 않고 이 인덱스만 읽는다.
 * 앞 세 칸이 같아서 원래 인덱스가 하던 일(카테고리 신상품순)도 이것이 하므로 원래 것은 지운다.
 *
 * 이름(listing)은 ProductSearch가 인덱스를 지정할 때 쓴다. 바꾸면 그쪽도 바꾼다 (ProductSearchTest가 지킴)
 */
class AddProductListingIndex extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('products')
            . ' ADD INDEX listing (status, category_id, created_at, price, brand, name), DROP INDEX status_category_id_created_at');
    }

    public function down()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('products')
            . ' ADD INDEX status_category_id_created_at (status, category_id, created_at), DROP INDEX listing');
    }
}
