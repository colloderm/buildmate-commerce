<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 로그인 실패 기록에 "누구의 로그인인가"(scope) 칸을 더한다 (4단계 Task 1).
 *
 * 고객과 관리자는 같은 규칙(10분 안에 5번 실패 → 잠금, BuildMate\Shared\LoginThrottle)을 쓰지만 기록은 섞이면 안 된다:
 * 관리자 로그인 화면에서 틀린 횟수가 같은 이메일의 고객 계정을 잠그거나 그 반대가 되지 않게 한다.
 * 기본값 'member': 이미 있던 기록은 모두 고객 로그인 것이다.
 */
class AddScopeToLoginAttempts extends Migration
{
    public function up()
    {
        $this->forge->addColumn('login_attempts', [
            // addColumn은 'null'을 적지 않으면 NULL 허용으로 만든다. NULL 줄은 어느 scope로도 세지 않아 제한을 빠져나가므로 막는다
            'scope' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => false, 'default' => 'member', 'after' => 'id'],
        ]);
        // "이 scope·이메일의 최근 10분 실패 수"를 인덱스만으로 세도록 앞에 scope를 붙인 인덱스로 바꾼다
        $this->forge->dropKey('login_attempts', 'email_hash_attempted_at', false);
        $this->forge->addKey(['scope', 'email_hash', 'attempted_at'], false, false, 'scope_email_hash_attempted_at');
        $this->forge->processIndexes('login_attempts');
    }

    public function down()
    {
        $this->forge->dropKey('login_attempts', 'scope_email_hash_attempted_at', false);
        $this->forge->addKey(['email_hash', 'attempted_at'], false, false, 'email_hash_attempted_at');
        $this->forge->processIndexes('login_attempts');
        $this->forge->dropColumn('login_attempts', 'scope');
    }
}
