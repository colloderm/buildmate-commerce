<?php

namespace Tests\Repositories;

use App\Repositories\AdminRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 관리자 계정과 작업 로그 읽기 (13단계 Task 4). 구현보다 먼저 썼다. 사람 말로 바꾼 화면은 AdminAccountsPageTest.
 */
final class AdminRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private AdminRepository $admins;
    private int $ownerId;
    private int $viewerId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->admins   = new AdminRepository($this->database);

        foreach (['owner', 'viewer'] as $role) {
            $this->database->table('admins')->insert([
                'email' => "{$role}@test.local", 'name' => $role, 'password_hash' => 'secret-hash', 'role' => $role, 'is_active' => 1,
                'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
            ]);
            $this->{$role . 'Id'} = (int) $this->database->insertID();
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function log(string $createdAt, string $action = 'admin.create', ?int $adminId = null): int
    {
        $this->database->table('admin_action_logs')->insert([
            'admin_id' => $adminId ?? $this->ownerId, 'action' => $action, 'target_type' => 'admin', 'target_id' => $this->viewerId, 'created_at' => $createdAt,
        ]);

        return (int) $this->database->insertID();
    }

    /** @return list<int> */
    private function found(array $filters): array
    {
        $result = $this->admins->logs($filters + ['from' => '2026-12-05', 'to' => '2026-12-06', 'admin' => 0, 'action' => ''], 50, 0);
        $this->assertSame(count($result['rows']), $result['total']);

        return array_map('intval', array_column($result['rows'], 'id'));
    }

    /** 비밀번호 해시는 화면용 조회에 절대 섞이지 않는다 */
    public function test_accounts_come_without_the_password_hash(): void
    {
        $this->assertSame([$this->ownerId, $this->viewerId], array_map('intval', array_column($this->admins->all(), 'id')));
        $this->assertSame('viewer', $this->admins->find($this->viewerId)['role']);
        $this->assertNull($this->admins->find($this->viewerId + 99));
        $this->assertArrayNotHasKey('password_hash', $this->admins->all()[0]);
        $this->assertArrayNotHasKey('password_hash', $this->admins->find($this->viewerId));
    }

    /** 끝 날짜는 하루 전체를 포함한다: 그날 23:59:59는 나오고 다음 날 0시는 안 나온다 */
    public function test_the_last_day_is_included_to_its_end(): void
    {
        $this->log('2026-12-04 23:59:59');
        $first = $this->log('2026-12-05 00:00:00');
        $last  = $this->log('2026-12-06 23:59:59');
        $this->log('2026-12-07 00:00:00');

        $this->assertSame([$last, $first], $this->found([]));
        $this->assertSame([], $this->found(['from' => '2026-12-06', 'to' => '2026-12-05']));
    }

    public function test_logs_by_admin_action_and_page(): void
    {
        $owner  = $this->log('2026-12-05 01:00:00');
        $viewer = $this->log('2026-12-05 02:00:00', 'admin.password', $this->viewerId);

        $this->assertSame([$viewer], $this->found(['admin' => $this->viewerId]));
        $this->assertSame([$owner], $this->found(['action' => 'admin.create']));
        $page = $this->admins->logs(['from' => '2026-12-05', 'to' => '2026-12-05', 'admin' => 0, 'action' => ''], 1, 1);
        $this->assertSame([2, $owner], [$page['total'], (int) $page['rows'][0]['id']]);
    }

    /** 이름을 찾은 대상만 돌려준다. 지워진 대상(취소한 특가 등)은 빠지고, 어떻게 보여 줄지는 화면이 정한다 */
    public function test_labels_leave_out_targets_that_no_longer_exist(): void
    {
        $this->database->table('members')->insert(['email' => 'm@test.local', 'password_hash' => 'x', 'name' => '홍길동', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        $member = (int) $this->database->insertID();

        $labels = $this->admins->targetLabels([
            ['target_type' => 'member', 'target_id' => (string) $member],
            ['target_type' => 'deal', 'target_id' => '999'],
            ['target_type' => 'product', 'target_id' => null],   // 상품 엑셀 등록: 한 대상이 아니다
        ]);

        $this->assertSame(["member:{$member}" => "회원 #{$member} 홍길동"], $labels);
        $this->assertSame([], $this->admins->targetLabels([]));
    }
}
