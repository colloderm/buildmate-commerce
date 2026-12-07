<?php

namespace Tests\Services;

use App\Services\PointLedger;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\ResetTables;

/**
 * 적립금 원장 테스트 (3단계 Task 3, 설계 7).
 *
 * 규칙: 구매 확정 때 실결제액 1% 적립, 유효기간 1년, 만료가 가까운 것부터 사용,
 * 취소하면 원래 만료일로 복구(이미 만료된 몫은 복구 안 함). 돈과 같으므로 테스트를 먼저 썼다.
 * 시각을 인자로 넘겨 "1년 뒤"를 기다리지 않고 만료 상황을 만든다.
 */
final class PointLedgerTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const NOW = '2026-12-02 12:00:00';

    private BaseConnection $database;
    private PointLedger $ledger;
    private int $memberId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->ledger   = new PointLedger($this->database);
        $now            = date('Y-m-d H:i:s');

        $this->database->table('members')->insert([
            'email' => 'saver@test.local', 'password_hash' => 'x', 'name' => '적립회원', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->memberId = (int) $this->database->insertID();

        $this->database->table('categories')->insert([
            'slug' => 'cpu', 'name' => 'CPU', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->database->table('products')->insert([
            'category_id' => $this->database->insertID(), 'name' => '테스트 CPU', 'brand' => '테스트', 'price' => 100000,
            'stock' => 100, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        // 원장은 회원·주문을 삭제 금지로 가리키므로, 다른 테스트의 `DELETE FROM members`를 막지 않게 정리한다
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 주문 한 건과 주문 상품 한 줄을 만든다 (적립·사용 기록이 가리킬 대상). [주문 번호, 주문 상품 번호] */
    private function order(): array
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('orders')->insert([
            'order_no' => 'BM-T' . bin2hex(random_bytes(4)), 'member_id' => $this->memberId, 'order_key' => bin2hex(random_bytes(32)),
            'items_total' => 100000, 'points_used' => 0, 'paid_total' => 100000,
            'receiver_name' => '테스트', 'receiver_phone' => '010-0000-0000', 'address' => '시뮬레이션',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $orderId = (int) $this->database->insertID();
        $this->database->table('order_items')->insert([
            'order_id' => $orderId, 'product_id' => $this->productId, 'product_name' => '테스트 CPU', 'unit_price' => 100000,
            'quantity' => 1, 'line_total' => 100000, 'points_used' => 0, 'paid_amount' => 100000, 'status' => 'delivered',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return [$orderId, (int) $this->database->insertID()];
    }

    /** $at 시각에 $amount원을 적립한다. 적립 건 번호를 돌려준다 */
    private function earnAt(int $amount, string $at): int
    {
        return $this->ledger->earn($this->memberId, $amount, $this->order()[1], $at);
    }

    private function lot(int $id): array
    {
        return $this->database->table('point_entries')->where('id', $id)->get()->getRowArray();
    }

    /** 적립하면 1년 뒤 만료로 적립 건이 생기고 잔액이 는다. 0원은 아무것도 남기지 않는다 */
    public function test_earn_creates_lot_expiring_in_one_year(): void
    {
        $id = $this->earnAt(1500, self::NOW);

        $lot = $this->lot($id);
        $this->assertSame('earn', $lot['type']);
        $this->assertSame(1500, (int) $lot['remaining']);
        $this->assertSame('2027-12-02 12:00:00', $lot['expires_at']);
        $this->assertSame(1500, $this->ledger->balance($this->memberId, self::NOW));
        $this->assertNull($this->ledger->earn($this->memberId, 0, $this->order()[1], self::NOW));
    }

    /** 만료일이 가까운 적립 건부터 쓰고, 여러 건에 걸치면 건별로 사용 내역이 남는다 */
    public function test_use_spends_soonest_expiring_lots_first(): void
    {
        $later  = $this->earnAt(2000, '2026-06-01 00:00:00');   // 2027-06-01 만료
        $sooner = $this->earnAt(1000, '2026-01-01 00:00:00');   // 2027-01-01 만료 (먼저 씀)
        [$orderId] = $this->order();

        $this->ledger->use($this->memberId, 1500, $orderId, self::NOW);

        $this->assertSame(0, (int) $this->lot($sooner)['remaining']);
        $this->assertSame(1500, (int) $this->lot($later)['remaining']);
        $this->assertSame(1500, $this->ledger->balance($this->memberId, self::NOW));
        $usages = $this->database->table('point_usages')->where('order_id', $orderId)->orderBy('id')->get()->getResultArray();
        $this->assertSame([[$sooner, 1000], [$later, 500]], array_map(
            static fn (array $u): array => [(int) $u['earn_entry_id'], (int) $u['amount']], $usages,
        ));
    }

    /** 잔액보다 많이 쓰면 예외, 아무것도 바뀌지 않는다 */
    public function test_cannot_use_more_than_balance(): void
    {
        $id = $this->earnAt(1000, self::NOW);
        [$orderId] = $this->order();

        try {
            $this->ledger->use($this->memberId, 1001, $orderId, self::NOW);
            $this->fail('잔액보다 많이 썼는데 예외가 없음');
        } catch (RuntimeException) {
        }

        $this->assertSame(1000, (int) $this->lot($id)['remaining']);
        $this->assertSame(0, $this->database->table('point_usages')->countAllResults());
        $this->assertSame(0, $this->database->table('point_entries')->where('type', 'use')->countAllResults());
    }

    /** 만료된 적립금은 잔액에서 빠지고 쓸 수 없다 */
    public function test_expired_points_are_not_usable(): void
    {
        $this->earnAt(1000, '2025-01-01 00:00:00');   // 2026-01-01 만료 → NOW 기준 이미 만료
        [$orderId] = $this->order();

        $this->assertSame(0, $this->ledger->balance($this->memberId, self::NOW));
        $this->expectException(RuntimeException::class);
        $this->ledger->use($this->memberId, 1, $orderId, self::NOW);
    }

    /** 전액 복구: 적립 건이 원래 금액·원래 만료일로 돌아온다 */
    public function test_full_restore_returns_points_with_original_expiry(): void
    {
        $a = $this->earnAt(1000, '2026-01-01 00:00:00');
        $b = $this->earnAt(2000, '2026-06-01 00:00:00');
        [$orderId] = $this->order();
        $this->ledger->use($this->memberId, 3000, $orderId, self::NOW);

        $this->assertSame(['restored' => 3000, 'forfeited' => 0], $this->ledger->restore($orderId, 3000, self::NOW));

        $this->assertSame(1000, (int) $this->lot($a)['remaining']);
        $this->assertSame('2027-01-01 00:00:00', $this->lot($a)['expires_at']);
        $this->assertSame(2000, (int) $this->lot($b)['remaining']);
        $this->assertSame(3000, $this->ledger->balance($this->memberId, self::NOW));
    }

    /** 부분 복구는 만료일이 가장 늦은 적립 건부터 돌려준다 (고객이 더 오래 쓸 수 있게) */
    public function test_partial_restore_prefers_latest_expiring_lot(): void
    {
        $sooner = $this->earnAt(1000, '2026-01-01 00:00:00');
        $later  = $this->earnAt(2000, '2026-06-01 00:00:00');
        [$orderId] = $this->order();
        $this->ledger->use($this->memberId, 3000, $orderId, self::NOW);

        $this->assertSame(['restored' => 500, 'forfeited' => 0], $this->ledger->restore($orderId, 500, self::NOW));

        $this->assertSame(0, (int) $this->lot($sooner)['remaining']);
        $this->assertSame(500, (int) $this->lot($later)['remaining']);
    }

    /** 이미 만료된 적립 건 몫은 복구하지 않고 소실로 알려 준다 */
    public function test_restore_forfeits_portion_of_expired_lot(): void
    {
        $sooner = $this->earnAt(1000, '2026-01-01 00:00:00');   // 2027-01-01 만료
        $later  = $this->earnAt(2000, '2026-06-01 00:00:00');   // 2027-06-01 만료
        [$orderId] = $this->order();
        $this->ledger->use($this->memberId, 3000, $orderId, self::NOW);

        // 2027-03-01에 전액 취소: sooner는 이미 만료 → 1,000원 소실, later 2,000원만 복구
        $result = $this->ledger->restore($orderId, 3000, '2027-03-01 00:00:00');

        $this->assertSame(['restored' => 2000, 'forfeited' => 1000], $result);
        $this->assertSame(0, (int) $this->lot($sooner)['remaining']);
        $this->assertSame(2000, (int) $this->lot($later)['remaining']);
        $this->assertSame(2000, $this->ledger->balance($this->memberId, '2027-03-01 00:00:00'));
    }

    /** 두 번 복구해도 쓴 금액 이상은 돌아오지 않는다 (부분 취소가 여러 번 와도 안전) */
    public function test_restore_never_exceeds_used_amount(): void
    {
        $this->earnAt(1000, self::NOW);
        [$orderId] = $this->order();
        $this->ledger->use($this->memberId, 800, $orderId, self::NOW);

        $this->assertSame(['restored' => 500, 'forfeited' => 0], $this->ledger->restore($orderId, 500, self::NOW));
        $this->assertSame(['restored' => 300, 'forfeited' => 0], $this->ledger->restore($orderId, 500, self::NOW));
        $this->assertSame(['restored' => 0, 'forfeited' => 0], $this->ledger->restore($orderId, 500, self::NOW));
        $this->assertSame(1000, $this->ledger->balance($this->memberId, self::NOW));
    }

    /** 소멸 처리: 만료된 적립 건의 남은 금액을 0으로 하고 소멸 줄을 남긴다. 두 번째 실행은 0건 */
    public function test_expire_records_expired_points_once(): void
    {
        $old = $this->earnAt(700, '2025-01-01 00:00:00');   // 만료
        $this->earnAt(300, self::NOW);                        // 유효

        $this->assertSame(['count' => 1, 'amount' => 700], $this->ledger->expire(self::NOW));
        $this->assertSame(['count' => 0, 'amount' => 0], $this->ledger->expire(self::NOW));

        $this->assertSame(0, (int) $this->lot($old)['remaining']);
        $this->assertSame(300, $this->ledger->balance($this->memberId, self::NOW));
        $expireRow = $this->database->table('point_entries')->where('type', 'expire')->get()->getRowArray();
        $this->assertSame(700, (int) $expireRow['amount']);
    }

    /** 원장만으로 다시 계산한 잔액 = 적립 건들의 남은 금액 합 (적립 − 사용 + 복구 − 소멸) */
    public function test_ledger_recomputes_to_remaining_sum(): void
    {
        $this->earnAt(1000, '2025-03-01 00:00:00');   // 2026-03-01 만료
        $this->earnAt(2000, '2026-05-01 00:00:00');
        $this->earnAt(500, '2026-07-01 00:00:00');
        [$orderA] = $this->order();
        [$orderB] = $this->order();
        $this->ledger->use($this->memberId, 1200, $orderA, '2026-02-01 00:00:00');   // 1000(곧 만료) + 200
        $this->ledger->use($this->memberId, 900, $orderB, self::NOW);
        $this->ledger->restore($orderA, 1200, self::NOW);   // 1000은 이미 만료 → 소실, 200 복구
        $this->ledger->expire(self::NOW);

        $sum = fn (string $type): int => (int) ($this->database->table('point_entries')->selectSum('amount')
            ->where('type', $type)->get()->getRow()->amount ?? 0);
        $recomputed = $sum('earn') - $sum('use') + $sum('restore') - $sum('expire');
        $remaining  = (int) $this->database->table('point_entries')->selectSum('remaining')->where('type', 'earn')->get()->getRow()->remaining;

        $this->assertSame($remaining, $recomputed);
        $this->assertSame(1600, $this->ledger->balance($this->memberId, self::NOW));   // 3500 - 1200 - 900 + 200 (1000 소실)
    }

    /** 같은 주문 상품으로 두 번 적립하면 DB가 거부한다 (구매 확정 요청이 두 번 와도 적립은 한 번) */
    public function test_same_order_item_cannot_earn_twice(): void
    {
        [, $itemId] = $this->order();
        $this->ledger->earn($this->memberId, 100, $itemId, self::NOW);

        $this->expectException(DatabaseException::class);
        $this->ledger->earn($this->memberId, 100, $itemId, self::NOW);
    }

    // ----- 관리자 수동 지급·회수 (4단계 Task 9) -----

    /** 지급·회수 기록이 가리킬 관리자 (point_entries.admin_id는 admins를 가리킨다) */
    private function admin(): int
    {
        return \Config\Services::adminAccounts(false)->create(null, 'op' . uniqid() . '@test.local', '운영자', 'operator', 'admin-pass-1234');
    }

    /** 관리자 지급은 구매 확정 적립과 같은 적립 건(1년 유효)이라, 바로 결제에 쓸 수 있다. 누가·왜는 줄에 남는다 */
    public function test_grant_creates_lot_usable_like_earned_points(): void
    {
        $adminId = $this->admin();

        $id = $this->ledger->grant($this->memberId, 1000, $adminId, '배송 지연 보상', self::NOW);

        $lot = $this->lot($id);
        $this->assertSame('earn', $lot['type']);
        $this->assertSame(1000, (int) $lot['remaining']);
        $this->assertSame('2027-12-02 12:00:00', $lot['expires_at']);
        $this->assertSame($adminId, (int) $lot['admin_id']);
        $this->assertSame('배송 지연 보상', $lot['reason']);
        $this->assertNull($lot['order_item_id']);

        [$orderId] = $this->order();
        $this->ledger->use($this->memberId, 600, $orderId, self::NOW);
        $this->assertSame(400, $this->ledger->balance($this->memberId, self::NOW));
    }

    /** 지급분을 쓴 주문을 취소하면 고객 적립금처럼 원래 만료일 그대로 돌아온다 */
    public function test_granted_points_are_restored_on_cancel(): void
    {
        $id = $this->ledger->grant($this->memberId, 1000, $this->admin(), '보상', self::NOW);
        [$orderId] = $this->order();
        $this->ledger->use($this->memberId, 600, $orderId, self::NOW);

        $this->assertSame(['restored' => 600, 'forfeited' => 0], $this->ledger->restore($orderId, 600, '2026-12-03 00:00:00'));
        $this->assertSame(1000, (int) $this->lot($id)['remaining']);
        $this->assertSame('2027-12-02 12:00:00', $this->lot($id)['expires_at']);
    }

    /** 회수는 쓸 때와 같은 순서(만료일이 가까운 것부터)로 빼고, 회수 줄에 금액·누가·왜를 남긴다 */
    public function test_revoke_takes_soonest_expiring_lots_first(): void
    {
        $later   = $this->earnAt(2000, '2026-06-01 00:00:00');
        $sooner  = $this->earnAt(1000, '2026-01-01 00:00:00');
        $adminId = $this->admin();

        $this->ledger->revoke($this->memberId, 1500, $adminId, '잘못 지급', self::NOW);

        $this->assertSame(0, (int) $this->lot($sooner)['remaining']);
        $this->assertSame(1500, (int) $this->lot($later)['remaining']);
        $this->assertSame(1500, $this->ledger->balance($this->memberId, self::NOW));
        $row = $this->database->table('point_entries')->where('type', 'revoke')->get()->getRowArray();
        $this->assertSame([1500, $adminId, '잘못 지급'], [(int) $row['amount'], (int) $row['admin_id'], $row['reason']]);
    }

    /** 쓸 수 있는 잔액보다 많이 회수하면 예외, 아무것도 바뀌지 않는다. 만료된 적립 건은 잔액에 들지 않는다 */
    public function test_cannot_revoke_more_than_usable_balance(): void
    {
        $this->earnAt(500, '2025-01-01 00:00:00');   // 2026-01-01 만료: 회수 대상 아님
        $id = $this->earnAt(1000, self::NOW);

        try {
            $this->ledger->revoke($this->memberId, 1001, $this->admin(), '회수', self::NOW);
            $this->fail('잔액보다 많이 회수했는데 예외가 없음');
        } catch (RuntimeException) {
        }

        $this->assertSame(1000, (int) $this->lot($id)['remaining']);
        $this->assertSame(0, $this->database->table('point_entries')->where('type', 'revoke')->countAllResults());
    }

    /** 지급·회수가 섞여도 원장만으로 다시 계산한 잔액 = 적립 건들의 남은 금액 합 (적립 − 사용 + 복구 − 소멸 − 회수) */
    public function test_ledger_recomputes_with_grant_and_revoke(): void
    {
        $adminId = $this->admin();
        $this->earnAt(1000, '2025-03-01 00:00:00');   // 2026-03-01 만료
        $this->ledger->grant($this->memberId, 3000, $adminId, '보상', '2026-05-01 00:00:00');
        [$order] = $this->order();
        $this->ledger->use($this->memberId, 1200, $order, '2026-02-01 00:00:00');   // 1000(곧 만료) + 지급분 200 (시각만 넘겨 만든 상황이라 지급 건도 이미 있음)
        $this->ledger->revoke($this->memberId, 500, $adminId, '일부 회수', self::NOW);
        $this->ledger->restore($order, 1200, self::NOW);
        $this->ledger->expire(self::NOW);

        $sum = fn (string $type): int => (int) ($this->database->table('point_entries')->selectSum('amount')
            ->where('type', $type)->get()->getRow()->amount ?? 0);
        $recomputed = $sum('earn') - $sum('use') + $sum('restore') - $sum('expire') - $sum('revoke');
        $remaining  = (int) $this->database->table('point_entries')->selectSum('remaining')->where('type', 'earn')->get()->getRow()->remaining;

        $this->assertSame($remaining, $recomputed);
        $this->assertSame($remaining, $this->ledger->balance($this->memberId, self::NOW));
        $this->assertSame(2500, $remaining);   // 지급 3000 - 사용 200 - 회수 500 + 복구 200 (만료된 1000 몫은 소실)
    }

    /** 적립액 = 실결제액의 1%, 원 단위 아래 버림 */
    public function test_earn_amount_is_one_percent_floored(): void
    {
        $this->assertSame(123, PointLedger::earnAmountFor(12345));
        $this->assertSame(0, PointLedger::earnAmountFor(99));
        $this->assertSame(8990, PointLedger::earnAmountFor(899000));
    }
}
