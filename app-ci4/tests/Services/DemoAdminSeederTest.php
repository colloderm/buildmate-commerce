<?php

namespace Tests\Services;

use App\Database\Seeds\DemoAdminSeeder;
use App\Services\AdminAccounts;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ResetTables;

/**
 * 외부 시연용 체험 관리자 계정 (5단계, 외부 시연 작업). 구현보다 먼저 썼다.
 * - 시더는 조회 전용(viewer) 계정을 만들고, 두 번 실행해도 한 줄
 * - 관리자 로그인 화면에 계정 안내가 보인다 (쇼핑몰 로그인 화면의 데모 회원 안내와 같은 방식)
 */
final class DemoAdminSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    public function test_seeder_creates_one_read_only_trial_admin_even_when_run_twice(): void
    {
        $this->seed(DemoAdminSeeder::class);
        $this->seed(DemoAdminSeeder::class);

        $rows = db_connect()->table('admins')->where('email', AdminAccounts::TRIAL_EMAIL)->get()->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertSame('viewer', $rows[0]['role']);
        $this->assertSame(1, (int) $rows[0]['is_active']);
        $this->assertTrue(password_verify(AdminAccounts::TRIAL_PASSWORD, $rows[0]['password_hash']));
    }

    public function test_login_page_shows_the_trial_account(): void
    {
        $body = html_entity_decode((string) $this->get('/admin/login')->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->assertStringContainsString('체험용 관리자(조회 전용): ' . AdminAccounts::TRIAL_EMAIL . ' / ' . AdminAccounts::TRIAL_PASSWORD, $body);
    }
}
