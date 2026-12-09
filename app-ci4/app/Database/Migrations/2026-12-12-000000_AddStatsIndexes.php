<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 운영 통계(Services\Stats)와 관리자 첫 화면이 큰 표를 다 읽지 않게 하는 인덱스 (6단계 Task 3, 사용자 지시 "성능 최우선").
 *
 * 모두 "덮는 인덱스": 쿼리가 쓰는 칸이 인덱스 안에 다 있어 표 본문을 읽지 않는다.
 * - payments (status, approved_at, order_id): 기간 매출·주문 상태 — 승인된 결제를 승인 시각 범위로 찾는다
 * - order_items (order_id, status, line_total): 위에서 찾은 주문의 상품 금액·상태. 주문 번호 외래 키도 이 인덱스가 받친다
 *   → 원래 외래 키 인덱스(order_id 하나)는 MySQL이 스스로 지운다(같은 앞부분이라 중복)
 * - order_items (status): 지금 처리할 상태별 수(첫 화면 "배송 대기", 통계 current). 없던 때 100만 주문에서 1.1~1.4초
 * - events (type, created_at, visitor_id): 퍼널 방문자 수. 원래 (type, created_at)를 대신한다(앞부분이 같아 기존 쿼리도 그대로 씀)
 * - events (visitor_id, type, created_at): 견적 전환(방문자마다 7일 안 결제 찾기)과 EventLog 중복 줄이기.
 *   원래 (visitor_id, created_at)는 type을 표 본문에서 읽어 측정 DB에서 4.5초 → 대신한다
 * - point_entries (type, expires_at, remaining): 미사용 적립금 합계. 원래 (type, expires_at)를 대신한다
 *
 * 값이 없는 고정 SQL이라 바인딩할 것이 없다. 큰 표(events 900만 줄)는 MySQL이 표를 잠그지 않고(in-place) 만든다
 */
class AddStatsIndexes extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('payments') . ' ADD INDEX status_approved_at (status, approved_at, order_id)');
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('order_items')
            . ' ADD INDEX order_id_status_total (order_id, status, line_total), ADD INDEX status (status)');
        // 외래 키가 저절로 만든 order_id 인덱스는 MySQL이 위 인덱스가 생기는 순간 스스로 지운다.
        // 단 down()으로 되돌린 뒤처럼 손으로 만든 같은 이름 인덱스면 남으므로, 있을 때만 지운다(없는데 DROP하면 오류)
        $exists = $this->db->query(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$this->db->prefixTable('order_items'), 'order_items_order_id_foreign'],
        )->getRow();
        if ($exists !== null) {
            $this->db->query('ALTER TABLE ' . $this->db->prefixTable('order_items') . ' DROP INDEX order_items_order_id_foreign');
        }
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('events')
            . ' ADD INDEX type_created_visitor (type, created_at, visitor_id), DROP INDEX type_created_at,'
            . ' ADD INDEX visitor_type_created (visitor_id, type, created_at), DROP INDEX visitor_id_created_at');
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('point_entries')
            . ' ADD INDEX type_expires_remaining (type, expires_at, remaining), DROP INDEX type_expires_at');
    }

    public function down()
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('point_entries')
            . ' ADD INDEX type_expires_at (type, expires_at), DROP INDEX type_expires_remaining');
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('events')
            . ' ADD INDEX type_created_at (type, created_at), DROP INDEX type_created_visitor,'
            . ' ADD INDEX visitor_id_created_at (visitor_id, created_at), DROP INDEX visitor_type_created');
        // 외래 키에는 order_id로 시작하는 인덱스가 늘 있어야 하므로 옛 인덱스를 먼저 만들고 새 것을 지운다
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('order_items') . ' ADD INDEX order_items_order_id_foreign (order_id)');
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('order_items') . ' DROP INDEX order_id_status_total, DROP INDEX status');
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('payments') . ' DROP INDEX status_approved_at');
    }
}
