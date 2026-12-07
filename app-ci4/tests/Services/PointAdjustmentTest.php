<?php

namespace Tests\Services;

use App\Services\PointAdjustment;
use App\Services\PointLedger;
use App\Services\PointRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 적립금 수동 지급·회수 (4단계 Task 9). 구현보다 먼저 썼다.
 * - 지급: 1원 ~ 100,000원(0을 하나 더 친 실수 방지), 사유 필수 200자. 고객 적립금과 같은 1년짜리 적립 건
 * - 회수: 지금 쓸 수 있는 잔액까지. 넘으면 칸 옆에 지금 잔액을 알려 주고 아무것도 바뀌지 않는다
 * - 작업 로그 point.grant·point.revoke: 대상 = 회원, 전후 잔액과 사유 (같은 트랜잭션)
 * 원장 계산 규칙(순서·만료·복구)은 PointLedgerTest가 지킨다. 여기서는 관리자 입력과 로그만.
 */
final class PointAdjustmentTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private PointAdjustment $points;
    private PointLedger $ledger;
    private int $adminId;
    private int $memberId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('members')->insert([
            'email' => 'saver@test.local', 'password_hash' => 'x', 'name' => '적립회원', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->memberId = (int) $this->database->insertID();
        $this->adminId  = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->points   = Services::pointAdjustment(false);
        $this->ledger   = new PointLedger($this->database);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** @return list<array{action: string, target_type: string, target_id: int, before: mixed, after: mixed}> 적립금 작업 로그만 */
    private function logs(): array
    {
        return array_map(static fn (array $row): array => [
            'action'      => $row['action'],
            'target_type' => $row['target_type'],
            'target_id'   => (int) $row['target_id'],
            'before'      => json_decode((string) $row['before_data'], true),
            'after'       => json_decode((string) $row['after_data'], true),
        ], $this->database->table('admin_action_logs')->like('action', 'point.', 'after')->orderBy('id')->get()->getResultArray());   // 준비 단계의 admin.create는 빼고
    }

    private function entries(): int
    {
        return $this->database->table('point_entries')->countAllResults();
    }

    public function test_grant_adds_points_and_logs_balance_before_and_after(): void
    {
        $this->ledger->grant($this->memberId, 500, $this->adminId, '첫 지급');

        $balance = $this->points->grant($this->adminId, $this->memberId, '100000', '  배송 지연 보상  ');

        $this->assertSame(100500, $balance);
        $this->assertSame(100500, $this->ledger->balance($this->memberId));
        $log = $this->logs()[0];
        $this->assertSame(['point.grant', 'member', $this->memberId], [$log['action'], $log['target_type'], $log['target_id']]);
        $this->assertSame(['balance' => 500], $log['before']);
        $after = $log['after'];
        ksort($after);   // MySQL JSON은 키 순서를 바꿔 저장한다
        $this->assertSame(['amount' => 100000, 'balance' => 100500, 'reason' => '배송 지연 보상'], $after);
    }

    /** 틀린 칸을 한 번에 모두 알려 주고, 원장·로그는 그대로 */
    public function test_grant_rejects_bad_amount_and_reason(): void
    {
        foreach (['0', '100001', '1,000', '-5', 'abc', '', '05'] as $amount) {
            try {
                $this->points->grant($this->adminId, $this->memberId, $amount, '보상');
                $this->fail("지급 금액 {$amount}이 통과함");
            } catch (PointRejected $e) {
                $this->assertSame(['amount'], array_keys($e->errors), $amount);
            }
        }
        foreach (['', '   ', str_repeat('가', 201)] as $reason) {
            try {
                $this->points->grant($this->adminId, $this->memberId, '1000', $reason);
                $this->fail('사유가 틀렸는데 통과함');
            } catch (PointRejected $e) {
                $this->assertSame(['reason'], array_keys($e->errors));
            }
        }

        $this->assertSame(0, $this->entries());
        $this->assertSame([], $this->logs());
    }

    public function test_revoke_takes_points_and_logs(): void
    {
        $this->ledger->grant($this->memberId, 1000, $this->adminId, '보상');

        $balance = $this->points->revoke($this->adminId, $this->memberId, '300', '잘못 지급');

        $this->assertSame(700, $balance);
        $log = $this->logs()[0];
        $this->assertSame(['point.revoke', 'member', $this->memberId], [$log['action'], $log['target_type'], $log['target_id']]);
        $this->assertSame(['balance' => 1000], $log['before']);
        $after = $log['after'];
        ksort($after);
        $this->assertSame(['amount' => 300, 'balance' => 700, 'reason' => '잘못 지급'], $after);
    }

    /** 잔액보다 많이 회수하려 하면 금액 칸 옆에 지금 잔액을 알려 준다. 원장·로그는 그대로 */
    public function test_revoke_over_balance_is_rejected_with_current_balance(): void
    {
        $this->ledger->grant($this->memberId, 1000, $this->adminId, '보상');
        $before = $this->entries();

        try {
            $this->points->revoke($this->adminId, $this->memberId, '1001', '회수');
            $this->fail('잔액보다 많이 회수했는데 통과함');
        } catch (PointRejected $e) {
            $this->assertSame(['amount'], array_keys($e->errors));
            $this->assertStringContainsString('1,000원', $e->errors['amount']);
        }

        $this->assertSame($before, $this->entries());
        $this->assertSame([], $this->logs());
        $this->assertSame(1000, $this->ledger->balance($this->memberId));
    }

    /** 회수는 지급 한도(10만 원)와 관계없이 잔액까지 된다 (구매 확정으로 쌓인 큰 잔액도 되돌릴 수 있게) */
    public function test_revoke_is_limited_by_balance_not_grant_limit(): void
    {
        $this->ledger->grant($this->memberId, 150000, $this->adminId, '큰 보상');

        $this->assertSame(0, $this->points->revoke($this->adminId, $this->memberId, '150000', '전액 회수'));
    }

    public function test_unknown_member_is_not_found(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->points->grant($this->adminId, $this->memberId + 999, '1000', '보상');
    }
}
