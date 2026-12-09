<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 호환성 규칙 (5단계 Task 8). 규칙 "종류"는 코드(CompatibilityChecker)에 고정하고, 이 표에는 종류별 "대상과 값"만 둔다 (설계 5.1·13-12).
 *
 * - kind: option_match(선택지 이름이 하나라도 겹침) | size_fit(앞 ≤ 뒤) | power_capacity(파워 ≥ (소비 합 + 기본 W) × 여유율)
 * - left_attribute_id / right_attribute_id: 비교할 스펙 항목. 파워 규칙은 left = 파워 정격 출력, right 없음(소비 항목은 params)
 * - params JSON: 파워 규칙만 {"consumers": [항목 번호…], "base_watt": 100, "margin_percent": 130}
 *   여유율을 1.3이 아니라 정수 130으로 두는 이유: 440 × 1.3은 소수 계산에서 572.0000000000001이 되어 "정확히 같으면 통과"가 깨진다
 * - suggest: 문제가 생기면 대체 부품을 추천할 쪽 (left | right). 파워 규칙은 늘 left(파워)
 * - message: 고객에게 보일 안내 문구 (관리자가 씀, 화면은 이스케이프)
 * - 규칙은 지우지 않고 끈다(is_enabled): 작업 로그가 가리키는 규칙이 사라지지 않게
 *
 * 항목 외래 키는 RESTRICT: 규칙이 쓰는 스펙 항목을 지우면 규칙이 깨지므로 막는다.
 * 규칙 이름은 칸으로 두지 않고 항목 이름에서 만든다("CPU 소켓 ↔ 메인보드 소켓"): 대상을 바꾸면 이름도 함께 바뀌어 어긋나지 않는다.
 */
class CreateCompatibilityRules extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'kind'               => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => false],
            'left_attribute_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => false],   // spec_attributes.id와 같은 INT
            'right_attribute_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'params'             => ['type' => 'JSON', 'null' => true],
            'suggest'            => ['type' => 'VARCHAR', 'constraint' => 5, 'null' => false, 'default' => 'right'],
            'is_enabled'         => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 1],
            'message'            => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => false],
            'created_at'         => ['type' => 'DATETIME', 'null' => false],
            'updated_at'         => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('left_attribute_id', 'spec_attributes', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('right_attribute_id', 'spec_attributes', 'id', '', 'RESTRICT');
        $this->forge->createTable('compatibility_rules');
    }

    public function down()
    {
        $this->forge->dropTable('compatibility_rules');
    }
}
