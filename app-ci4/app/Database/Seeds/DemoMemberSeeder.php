<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * 체험용 데모 회원을 넣는다 (1단계 Task 3).
 *
 * 실행: php spark db:seed DemoMemberSeeder
 * 이 계정은 README·배포 사이트에 공개하는 체험용이라 비밀번호를 코드에 둔다 (실제 회원 정보 아님).
 */
class DemoMemberSeeder extends Seeder
{
    public function run()
    {
        $email = 'demo@buildmate.local';

        // 두 번 실행해도 에러가 나지 않게, 이미 있으면 건너뛴다 (email은 UNIQUE)
        if ($this->db->table('members')->where('email', $email)->countAllResults() > 0) {
            return;
        }

        // 시간은 PHP에서 계산한다 (프로젝트 규칙). 시간대는 Config\App::$appTimezone(Asia/Seoul)
        $now = date('Y-m-d H:i:s');

        $this->db->table('members')->insert([
            'email'         => $email,
            // 비밀번호는 원문이 아니라 password_hash() 결과만 저장한다
            'password_hash' => password_hash('demo1234!', PASSWORD_DEFAULT),
            'name'          => '데모회원',
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);
    }
}
