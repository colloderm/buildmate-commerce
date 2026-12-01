<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 로그인 토큰 테이블 (1단계 Task 3).
 *
 * 레거시와 CI4는 세션을 공유하지 않는다. 대신 로그인 시 발급한 토큰을 이 테이블에 두고,
 * 양쪽이 bm_auth 쿠키 값으로 여기서 회원을 찾는다 (BuildMate\Shared\SharedAuth).
 */
class CreateAuthTokens extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'        => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'member_id' => ['type' => 'BIGINT', 'unsigned' => true],
            // 원본 토큰이 아니라 sha256 해시(16진수 64자)만 저장한다.
            // DB가 유출돼도 해시로는 쿠키 값을 만들 수 없어 로그인 상태를 훔칠 수 없다.
            'token_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'expires_at' => ['type' => 'DATETIME'],
            'created_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        // 요청마다 이 값으로 조회하므로 유일 인덱스(조회 속도 + 중복 방지)
        $this->forge->addUniqueKey('token_hash');
        // 나중에 만료된 토큰을 한꺼번에 지울 때 쓰는 인덱스
        $this->forge->addKey('expires_at');
        // 회원이 삭제되면 그 회원의 토큰도 자동 삭제 (주인 없는 로그인 토큰이 남지 않게)
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'CASCADE');
        $this->forge->createTable('auth_tokens');
    }

    public function down()
    {
        $this->forge->dropTable('auth_tokens');
    }
}
