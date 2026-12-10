<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * products (status, stock) 인덱스 (6단계 Task 4).
 *
 * 관리자 첫 화면의 "재고 5개 이하 상품"과 상품 목록의 "재고 적음"이 판매 중 상품을 전부 읽던 것(측정 DB 48,520줄, 75ms)을
 * 재고 범위만 읽게 한다. 측정은 docs/results/2026-12-performance.md
 */
class AddStockIndexToProducts extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('products') . ' ADD INDEX status_stock (status, stock)');
    }

    public function down()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('products') . ' DROP INDEX status_stock');
    }
}
