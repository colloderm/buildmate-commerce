<?php

namespace Tests\Services;

use App\Services\AdminAccounts;
use App\Services\AdminActionRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use LogicException;
use Tests\Support\ResetTables;

/**
 * 관리자 계정 관리 + 작업 로그 (4단계 Task 2). 구현보다 먼저 썼다.
 *
 * 확인하는 규칙:
 * - 만들기·역할 변경·활성 변경·비밀번호 변경마다 작업 로그 1줄(바꾸기 전·뒤 값). 비밀번호·해시는 로그에 없다
 * - 변경이 거부·실패하면 로그도 0줄 (변경과 로그가 같은 트랜잭션)
 * - 자기 자신 비활성화, 마지막 활성 대표의 역할 낮추기·비활성화 → 거부
 * - 작업 로그는 트랜잭션 안에서만 쓸 수 있다 (밖에서 부르면 예외)
 */
final class AdminAccountsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const PASSWORD = 'admin-pass-1234';

    private BaseConnection $database;
    private AdminAccounts $accounts;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->accounts = Services::adminAccounts(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function row(int $id): array
    {
        return $this->database->table('admins')->where('id', $id)->get()->getRowArray();
    }

    /** @return list<array> 작업 로그 전체 (JSON은 풀어서) */
    private function logs(): array
    {
        $rows = $this->database->table('admin_action_logs')->orderBy('id')->get()->getResultArray();

        return array_map(static function (array $log): array {
            $log['before_data'] = $log['before_data'] === null ? null : json_decode($log['before_data'], true);
            $log['after_data']  = $log['after_data'] === null ? null : json_decode($log['after_data'], true);

            return $log;
        }, $rows);
    }

    private function lastLog(): array
    {
        $logs = $this->logs();

        return end($logs);
    }

    private function owner(string $email = 'boss@test.local'): int
    {
        return $this->accounts->create(null, $email, '대표', 'owner', self::PASSWORD);
    }

    /** 실패해야 하는 동작을 실행하고, 거부 이유와 "로그가 늘지 않았음"을 함께 확인한다 */
    private function assertRejectedWithoutLog(callable $action, string $reasonPart): void
    {
        $before = count($this->logs());
        try {
            $action();
            $this->fail('거부되어야 함');
        } catch (AdminActionRejected $e) {
            $this->assertStringContainsString($reasonPart, $e->getMessage());
        }
        $this->assertCount($before, $this->logs(), '거부된 변경인데 로그가 남음');
    }

    // ----- 만들기 -----

    public function test_create_stores_the_account_and_one_log_without_the_password(): void
    {
        $actor = $this->owner();
        $id    = $this->accounts->create($actor, 'staff@test.local', '운영자', 'operator', self::PASSWORD);

        $this->assertSame('operator', $this->row($id)['role']);
        $this->assertTrue(password_verify(self::PASSWORD, $this->row($id)['password_hash']));

        $log = $this->logs()[1];   // [0]은 첫 대표(서버 명령으로 만든 것)
        $this->assertSame($actor, (int) $log['admin_id']);
        $this->assertSame('admin.create', $log['action']);
        $this->assertSame('admin', $log['target_type']);
        $this->assertSame($id, (int) $log['target_id']);
        $this->assertNull($log['before_data']);
        // MySQL JSON 칸은 키 순서를 자기 기준으로 바꿔 저장한다 → 순서 말고 내용만 비교
        $expected = ['email' => 'staff@test.local', 'is_active' => 1, 'name' => '운영자', 'role' => 'operator'];
        $actual   = $log['after_data'];
        ksort($actual);
        $this->assertSame($expected, $actual);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($this->logs(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('$2y$', json_encode($this->logs()));
    }

    public function test_create_by_server_command_is_logged_without_an_admin(): void
    {
        $this->owner();

        $log = $this->logs()[0];
        $this->assertNull($log['admin_id']);   // 화면에는 "서버 명령"
        $this->assertSame('admin.create', $log['action']);
    }

    public function test_create_rejects_bad_input_and_writes_no_log(): void
    {
        $actor = $this->owner();

        $this->assertRejectedWithoutLog(fn () => $this->accounts->create($actor, 'x@test.local', '짧음', 'viewer', '12345678901'), '12자');
        $this->assertRejectedWithoutLog(fn () => $this->accounts->create($actor, 'x@test.local', '역할', 'superuser', self::PASSWORD), '역할');
        $this->assertRejectedWithoutLog(fn () => $this->accounts->create($actor, 'not-an-email', '이메일', 'viewer', self::PASSWORD), '이메일');
        $this->assertRejectedWithoutLog(fn () => $this->accounts->create($actor, 'x@test.local', '', 'viewer', self::PASSWORD), '이름');
        $this->assertRejectedWithoutLog(fn () => $this->accounts->create($actor, 'BOSS@test.local', '중복', 'viewer', self::PASSWORD), '이미 등록');
        $this->assertSame(1, $this->database->table('admins')->countAllResults());
    }

    // ----- 역할·활성 변경 -----

    public function test_update_logs_only_the_changed_fields(): void
    {
        $actor = $this->owner();
        $id    = $this->accounts->create($actor, 'staff@test.local', '운영자', 'operator', self::PASSWORD);

        $this->accounts->update($actor, $id, 'viewer', false);

        $this->assertSame('viewer', $this->row($id)['role']);
        $this->assertSame('0', (string) $this->row($id)['is_active']);
        $log = $this->logs()[2];
        $this->assertSame('admin.update', $log['action']);
        $this->assertSame($id, (int) $log['target_id']);
        $this->assertSame(['role' => 'operator', 'is_active' => 1], $log['before_data']);
        $this->assertSame(['role' => 'viewer', 'is_active' => 0], $log['after_data']);
    }

    public function test_update_without_changes_writes_no_log(): void
    {
        $actor = $this->owner();
        $id    = $this->accounts->create($actor, 'staff@test.local', '운영자', 'operator', self::PASSWORD);

        $this->accounts->update($actor, $id, 'operator', true);

        $this->assertCount(2, $this->logs());
    }

    public function test_reactivating_is_logged_with_only_that_field(): void
    {
        $actor = $this->owner();
        $id    = $this->accounts->create($actor, 'staff@test.local', '운영자', 'operator', self::PASSWORD);
        $this->accounts->update($actor, $id, 'operator', false);

        $this->accounts->update($actor, $id, 'operator', true);

        $this->assertSame('1', (string) $this->row($id)['is_active']);
        $this->assertSame(['is_active' => 0], $this->lastLog()['before_data']);
        $this->assertSame(['is_active' => 1], $this->lastLog()['after_data']);
    }

    public function test_cannot_deactivate_yourself(): void
    {
        $actor = $this->owner();
        $this->owner('second@test.local');   // 대표가 둘이어도 자기 자신은 끌 수 없다

        $this->assertRejectedWithoutLog(fn () => $this->accounts->update($actor, $actor, 'owner', false), '자기 계정');
        $this->assertSame('1', (string) $this->row($actor)['is_active']);
    }

    public function test_cannot_demote_the_last_active_owner(): void
    {
        $actor = $this->owner();

        $this->assertRejectedWithoutLog(fn () => $this->accounts->update($actor, $actor, 'operator', true), '대표');
        $this->assertSame('owner', $this->row($actor)['role']);
    }

    public function test_inactive_owners_do_not_count_as_the_remaining_owner(): void
    {
        $actor  = $this->owner();
        $second = $this->owner('second@test.local');
        $this->accounts->update($actor, $second, 'owner', false);   // 꺼진 대표는 대표 수에 안 든다

        $this->assertRejectedWithoutLog(fn () => $this->accounts->update($actor, $actor, 'viewer', true), '대표');
    }

    public function test_an_owner_can_be_demoted_while_another_active_owner_remains(): void
    {
        $actor  = $this->owner();
        $second = $this->owner('second@test.local');

        $this->accounts->update($actor, $second, 'operator', true);

        $this->assertSame('operator', $this->row($second)['role']);
    }

    public function test_update_of_a_missing_account_is_rejected(): void
    {
        $actor = $this->owner();

        $this->assertRejectedWithoutLog(fn () => $this->accounts->update($actor, 999999, 'viewer', true), '없는');
    }

    public function test_update_rejects_an_unknown_role(): void
    {
        $actor = $this->owner();
        $id    = $this->accounts->create($actor, 'staff@test.local', '운영자', 'operator', self::PASSWORD);

        $this->assertRejectedWithoutLog(fn () => $this->accounts->update($actor, $id, 'superuser', true), '역할');
    }

    // ----- 비밀번호 -----

    public function test_change_password_checks_the_current_one_and_logs_without_values(): void
    {
        $id = $this->owner();

        $this->assertRejectedWithoutLog(fn () => $this->accounts->changePassword($id, 'wrong-current-1', 'new-password-5678'), '현재 비밀번호');
        $this->assertRejectedWithoutLog(fn () => $this->accounts->changePassword($id, self::PASSWORD, 'short-pw'), '12자');

        $this->accounts->changePassword($id, self::PASSWORD, 'new-password-5678');

        $this->assertTrue(password_verify('new-password-5678', $this->row($id)['password_hash']));
        $log = $this->lastLog();
        $this->assertSame('admin.password', $log['action']);
        $this->assertSame($id, (int) $log['admin_id']);
        $this->assertSame($id, (int) $log['target_id']);
        $this->assertNull($log['before_data']);
        $this->assertNull($log['after_data']);
        $this->assertStringNotContainsString('new-password-5678', json_encode($this->logs()));
    }

    public function test_trial_account_password_cannot_be_changed(): void
    {
        // 외부 시연에서 누구나 쓰는 공개 계정: 방문자가 비밀번호를 바꾸면 다음 사람이 못 들어온다
        $id = $this->accounts->create(null, AdminAccounts::TRIAL_EMAIL, '체험 관리자', 'viewer', AdminAccounts::TRIAL_PASSWORD);

        $this->assertRejectedWithoutLog(
            fn () => $this->accounts->changePassword($id, AdminAccounts::TRIAL_PASSWORD, 'new-password-5678'),
            '체험용 계정',
        );
        $this->assertTrue(password_verify(AdminAccounts::TRIAL_PASSWORD, $this->row($id)['password_hash']));
    }

    // ----- 작업 로그 자체 -----

    public function test_activity_log_refuses_to_write_outside_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        Services::adminActivity(false)->record(null, 'admin.update', 'admin', 1, null, ['role' => 'viewer']);
    }

    public function test_activity_log_rolls_back_with_the_change(): void
    {
        $activity = Services::adminActivity(false);

        $this->database->transBegin();
        $activity->record(null, 'admin.update', 'admin', 1, null, ['role' => 'viewer']);
        $this->database->transRollback();

        $this->assertCount(0, $this->logs());
    }
}
