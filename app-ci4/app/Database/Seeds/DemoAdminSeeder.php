<?php

namespace App\Database\Seeds;

use App\Services\AdminAccounts;
use App\Services\AdminActivity;
use CodeIgniter\Database\Seeder;

/**
 * 외부 시연용 체험 관리자를 넣는다 (5단계, 외부 시연 작업). 실행: php spark db:seed DemoAdminSeeder
 *
 * 관리자 로그인 화면에 공개하는 계정이라 조회 전용(viewer)이다: 화면을 다 볼 수 있지만 아무것도 바꿀 수 없고,
 * 개인정보는 가려서 보인다(4단계 Masking). 비밀번호도 바꿀 수 없다(AdminAccounts::changePassword).
 * 계정 규칙(이메일·이름·비밀번호 길이)과 작업 로그는 관리자 계정 만들기와 같은 AdminAccounts::create를 쓴다.
 */
class DemoAdminSeeder extends Seeder
{
    public function run()
    {
        // 두 번 실행해도 에러가 나지 않게, 이미 있으면 건너뛴다 (DemoMemberSeeder와 같은 방식)
        if ($this->db->table('admins')->where('email', AdminAccounts::TRIAL_EMAIL)->countAllResults() > 0) {
            return;
        }

        // service('adminAccounts')는 개발 DB에 붙어 있다. 시연 DB를 만들 때(demo:refresh)도 그 DB에 넣도록 시더의 연결로 만든다
        // (6단계 SpecSeeder와 같은 문제: 공유 서비스를 쓰면 다른 DB를 만들 때 개발 DB에 들어감)
        (new AdminAccounts($this->db, new AdminActivity($this->db)))
            ->create(null, AdminAccounts::TRIAL_EMAIL, '체험 관리자', 'viewer', AdminAccounts::TRIAL_PASSWORD);
    }
}
