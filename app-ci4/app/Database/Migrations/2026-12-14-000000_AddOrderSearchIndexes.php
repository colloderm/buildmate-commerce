<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 관리자 주문 목록 인덱스 (6단계 Task 5). 쿼리는 Admin\Orders::search, 측정은 docs/results/2026-12-performance.md
 *
 * - orders (created_at): 기간으로 찾고 새 주문부터 세우기. 없던 때는 30일만 봐도 100만 건을 다 읽었다
 * - orders (member_id, created_at): 기간 + 이메일. 회원의 주문을 본문 없이 기간으로 거른다(없으면 회원 10만 명이 걸리는 검색에서 2~194초).
 *   회원 외래 키도 이 인덱스가 받친다
 * - order_items (status, created_at, order_id): 기간 + 상태. (status) 인덱스가 하던 일(첫 화면 "배송 대기" 등)도 앞 칸으로 하므로 그것은 지운다
 * - order_items (created_at, order_id, product_name): 기간 + 상품명. 중간 글자 검색이라 이름을 다 견주지만 그 기간의 인덱스만 읽는다.
 *   이름이 들어 있어 크다(주문 상품 165만 줄에 124MB). 대신 새 주문은 늘 맨 끝에 붙어 저장 부담은 작다
 */
class AddOrderSearchIndexes extends Migration
{
    public function up()
    {
        $orders = $this->db->prefixTable('orders');
        $this->db->query("ALTER TABLE {$orders} ADD INDEX created_at (created_at), ADD INDEX member_created (member_id, created_at)");
        // 외래 키가 저절로 만든 member_id 인덱스는 MySQL이 스스로 지운다. down() 뒤처럼 손으로 만든 것이면 남으므로 있을 때만 지운다 (AddStatsIndexes와 같음)
        $exists = $this->db->query(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$orders, 'orders_member_id_foreign'],
        )->getRow();
        if ($exists !== null) {
            $this->db->query("ALTER TABLE {$orders} DROP INDEX orders_member_id_foreign");
        }
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('order_items')
            . ' ADD INDEX status_created_order (status, created_at, order_id), DROP INDEX status,'
            . ' ADD INDEX created_order_name (created_at, order_id, product_name)');
    }

    public function down()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('order_items')
            . ' ADD INDEX status (status), DROP INDEX status_created_order, DROP INDEX created_order_name');
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('orders')
            . ' ADD INDEX orders_member_id_foreign (member_id), DROP INDEX member_created, DROP INDEX created_at');
    }
}
