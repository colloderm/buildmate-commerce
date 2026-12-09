<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 운영 통계 일별 집계 표 (6단계 Task 3, 사용자 결정 2026-12-09 "일별 집계 표").
 *
 * 원본(결제 100만·이벤트 900만 줄)에서 매번 세면 퍼널 30일 9초·매출 2년 4초가 걸려서, 지난 날의 숫자를
 * spark stats:rollup이 하루 한 번 미리 계산해 여기 둔다. 화면은 이 표 + 오늘(원본에서 바로)을 더해 보여 준다.
 * 한 줄 = (날짜, 지표 이름, 값). 지표 이름은 Services\Stats가 정한다(revenue, orders, item:상태, funnel:종류, build_saved, build_converted).
 * computed_at = 그 줄을 계산한 집계가 시작한 시각: 다음 집계가 "그 뒤에 상태가 바뀐 주문"을 찾는 기준
 */
class CreateStatsDaily extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'day'         => ['type' => 'DATE', 'null' => false],
            'metric'      => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => false],
            'value'       => ['type' => 'BIGINT', 'null' => false],
            'computed_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['day', 'metric']);
        $this->forge->createTable('stats_daily');
    }

    public function down()
    {
        $this->forge->dropTable('stats_daily');
    }
}
