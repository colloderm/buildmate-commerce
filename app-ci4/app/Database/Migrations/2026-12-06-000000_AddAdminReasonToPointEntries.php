<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 적립금 원장에 "관리자가 손으로 바꾼 줄"의 누가·왜를 더한다 (4단계 Task 9).
 *
 * - admin_id: 지급(type earn)·회수(type revoke)를 한 관리자. 구매 확정 적립 같은 자동 줄은 NULL.
 *   원장은 돈과 같은 기록이라 관리자 계정을 지울 수 없게 RESTRICT (관리자는 지우지 않고 끈다: Task 2)
 * - reason: 사유. 고객 적립금 내역(/points.php)에도 그대로 보인다
 *
 * 관리자 지급을 새 종류(grant)로 두지 않고 earn에 admin_id를 붙이는 이유: 쓸 수 있는 적립 건을 type = 'earn'으로 거르는 곳이
 * 사용·잔액·소멸·소멸 안내·레거시 화면 등 여러 군데라, 새 종류를 만들면 하나만 빠뜨려도 "지급했는데 못 쓰는" 적립금이 생긴다.
 */
class AddAdminReasonToPointEntries extends Migration
{
    public function up()
    {
        $this->forge->addColumn('point_entries', [
            'admin_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'earn_entry_id'],   // admins.id와 같은 INT (외래 키는 형식이 같아야 함)
            'reason'   => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true, 'after' => 'admin_id'],
        ]);
        $this->forge->addForeignKey('admin_id', 'admins', 'id', '', 'RESTRICT', 'point_entries_admin_id_foreign');
        $this->forge->processIndexes('point_entries');
    }

    public function down()
    {
        $this->forge->dropForeignKey('point_entries', 'point_entries_admin_id_foreign');
        $this->forge->dropColumn('point_entries', ['admin_id', 'reason']);
    }
}
