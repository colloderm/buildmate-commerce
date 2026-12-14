<?php

namespace Tests\Services;

use App\Commands\PerfGenerate;
use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Services\OrderCancellation;
use App\Services\PcBuilder;
use App\Services\Perf\DataGenerator;
use App\Services\PointLedger;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\ResetTables;

/**
 * 성능 측정용 대량 데이터 생성기 (6단계 Task 2, 리뷰 포인트 4). 구현보다 먼저 썼다.
 *
 * 실제 명령은 측정 DB(buildmate_perf)를 통째로 지우고 다시 만든다. 여기서는 같은 생성 클래스를
 * 테스트 DB에 아주 작은 건수로 돌려 규칙만 확인한다 (DB를 지우는 부분은 이름 검사로 막는다).
 * - 이름 검사: _perf로 끝나는 이름만, 개발·테스트 DB 이름은 거부
 * - 같은 시드 = 같은 데이터 (건수·매출 합계·마지막 주문번호·이벤트 수)
 * - 적립금은 원장 규칙대로 (구매확정만 1% 적립, 사용·소멸을 빼면 남은 금액, 음수 없음)
 * - 시각이 맞음 (기준 시각 뒤의 기록 없음, 최근 주문은 구매확정 아님, 취소·실패 기록이 짝을 이룸)
 * - 이벤트가 주문과 맞음 (결제 이벤트 = 기간 안 승인 주문, 그 회원의 방문자 번호)
 * - 오늘 데이터(perf:today, 6단계 Task 8): 생성 회원이 없는 DB는 거부, 두 번 돌려도 한 번 돌린 것과 같음, 지금 뒤의 기록 없음
 */
final class PerfGeneratorTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    /** 생성 끝 시각 (이 시각 직전까지의 데이터를 만든다) */
    private const UNTIL = '2026-12-09 00:00:00';

    /** 아주 작은 규모: 몇 초 안에 끝나게 */
    private const COUNTS = ['members' => 60, 'products' => 80, 'orders' => 400, 'builds' => 30, 'days' => 120, 'event_days' => 30];

    private BaseConnection $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = db_connect();
        $this->database->resetTransStatus();
        $this->resetAndSeed();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function resetAndSeed(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);
    }

    private function generate(int $seed = 7): array
    {
        return (new DataGenerator($this->database))->run($seed, self::UNTIL, self::COUNTS);
    }

    private function one(string $sql, array $binds = []): mixed
    {
        $row = $this->database->query($sql, $binds)->getRowArray();

        return $row === null ? null : array_values($row)[0];
    }

    /** 같은 시드를 비교할 요약: 건수, 매출, 마지막 주문번호, 적립금 잔액, 이벤트 종류별 수 */
    private function summary(): array
    {
        $tables = ['members', 'products', 'orders', 'order_items', 'payments', 'payment_cancels', 'point_entries',
            'point_usages', 'builds', 'build_items', 'events', 'order_item_status_logs', 'product_spec_options', 'product_spec_numbers'];
        $summary = [];
        foreach ($tables as $table) {
            $summary[$table] = $this->database->table($table)->countAllResults();
        }
        $summary['revenue'] = (int) $this->one("SELECT SUM(paid_amount) FROM order_items WHERE status NOT IN ('pending_payment', 'cancelled', 'refunded')");
        $summary['last_order_no'] = $this->one('SELECT order_no FROM orders ORDER BY id DESC LIMIT 1');
        $summary['remaining'] = (int) $this->one("SELECT SUM(remaining) FROM point_entries WHERE type = 'earn'");
        $summary['events'] = $this->database->query('SELECT type, COUNT(*) AS n FROM events GROUP BY type ORDER BY type')->getResultArray();

        return $summary;
    }

    public function test_only_perf_database_names_are_allowed(): void
    {
        $this->assertNull(PerfGenerate::databaseError('buildmate_perf'));
        $this->assertNull(PerfGenerate::databaseError('shop_perf'));

        foreach (['buildmate', 'buildmate_test', getenv('DB_NAME'), getenv('DB_TEST_NAME'), '', 'perf', '_perf',
            'buildmate_perf2', 'Buildmate_perf', 'buildmate_perf; DROP DATABASE buildmate', 'buildmate-perf'] as $name) {
            $this->assertNotNull(PerfGenerate::databaseError((string) $name), "거부해야 함: {$name}");
        }
    }

    /** --orders=100처럼 붙여 쓰면 CI4가 옵션으로 읽지 못해 기본값 100만 건으로 돈다 → 거부 */
    public function test_options_written_with_equals_are_rejected(): void
    {
        $this->assertNull(PerfGenerate::optionError(['orders' => '10000', 'seed' => '7']));
        $this->assertNull(PerfGenerate::optionError([]));
        $this->assertNotNull(PerfGenerate::optionError(['orders=10000' => null]));
        $this->assertNotNull(PerfGenerate::optionError(['db' => 'x_perf', 'until=2026-12-10' => null]));
    }

    public function test_same_seed_makes_same_data(): void
    {
        $result = $this->generate(7);
        $first  = $this->summary();

        $this->assertSame(self::COUNTS['orders'], $first['orders']);
        $this->assertSame(self::COUNTS['members'], $first['members']);
        $this->assertSame(49 + self::COUNTS['products'], $first['products']);   // 시더 샘플 49개(9단계 주변장치 10개 포함) + 생성
        $this->assertSame(self::COUNTS['builds'], $first['builds']);
        $this->assertGreaterThan(0, $first['revenue']);
        $this->assertSame($first['orders'], $result['orders']);                  // 돌려준 건수가 DB와 같음

        $this->resetAndSeed();
        $this->generate(7);
        $this->assertSame($first, $this->summary());

        $this->resetAndSeed();
        $this->generate(8);
        $this->assertNotSame($first, $this->summary());
    }

    public function test_points_follow_ledger_rules(): void
    {
        $this->generate();

        // 적립은 구매확정 상품에만, 금액 = 실결제액의 1%
        $earns = $this->database->query("SELECT e.amount, i.paid_amount, i.status FROM point_entries e
            JOIN order_items i ON i.id = e.order_item_id WHERE e.type = 'earn'")->getResultArray();
        $this->assertNotEmpty($earns);
        foreach ($earns as $earn) {
            $this->assertSame('confirmed', $earn['status']);
            $this->assertSame(PointLedger::earnAmountFor((int) $earn['paid_amount']), (int) $earn['amount']);
        }
        $confirmed = (int) $this->one("SELECT COUNT(*) FROM order_items WHERE status = 'confirmed' AND paid_amount >= 100");
        $this->assertSame($confirmed, count($earns));

        // 적립 건마다: 적립액 - 사용 - 소멸 = 남은 금액, 음수 없음
        $broken = $this->one("SELECT COUNT(*) FROM point_entries e
            LEFT JOIN (SELECT earn_entry_id, SUM(amount) AS used FROM point_usages GROUP BY earn_entry_id) u ON u.earn_entry_id = e.id
            LEFT JOIN (SELECT earn_entry_id, SUM(amount) AS gone FROM point_entries WHERE type = 'expire' GROUP BY earn_entry_id) x ON x.earn_entry_id = e.id
            WHERE e.type = 'earn' AND e.amount - COALESCE(u.used, 0) - COALESCE(x.gone, 0) <> e.remaining");
        $this->assertSame(0, (int) $broken);

        // 사용: 승인된 주문의 points_used = 사용 줄 = 사용 내역 합. 사용은 그 주문 전에 적립된 것에서만
        $this->assertGreaterThan(0, (int) $this->one("SELECT COUNT(*) FROM point_entries WHERE type = 'use'"));
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM orders o
            LEFT JOIN point_entries e ON e.order_id = o.id AND e.type = 'use'
            WHERE o.points_used <> COALESCE(e.amount, 0)"));
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM point_usages u JOIN point_entries e ON e.id = u.earn_entry_id
            JOIN orders o ON o.id = u.order_id WHERE e.created_at > o.created_at OR e.expires_at <= o.created_at OR e.member_id <> o.member_id"));
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM orders o
            LEFT JOIN (SELECT order_id, SUM(amount) AS used FROM point_usages GROUP BY order_id) u ON u.order_id = o.id
            WHERE o.points_used <> COALESCE(u.used, 0)'));

        // 기준 시각에 이미 만료된 적립 건은 소멸 처리되어 남은 금액 0
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM point_entries WHERE type = 'earn' AND expires_at <= ? AND remaining > 0", [self::UNTIL]));

        // 원장 잔액 계산(PointLedger::balance)과 남은 금액 합이 같음
        $ledger = new PointLedger($this->database);
        foreach ($this->database->query('SELECT id FROM members ORDER BY id LIMIT 20')->getResultArray() as $member) {
            $expected = (int) $this->one("SELECT COALESCE(SUM(remaining), 0) FROM point_entries
                WHERE member_id = ? AND type = 'earn' AND expires_at > ?", [$member['id'], self::UNTIL]);
            $this->assertSame($expected, $ledger->balance((int) $member['id'], self::UNTIL));
        }
    }

    public function test_times_and_statuses_are_consistent(): void
    {
        $this->generate();

        // 기준 시각 뒤의 기록이 없음
        foreach (['orders', 'order_items', 'payments', 'payment_cancels', 'point_entries', 'point_usages',
            'order_item_status_logs', 'events', 'builds', 'members'] as $table) {
            $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM {$table} WHERE created_at >= ?", [self::UNTIL]), $table);
        }

        // 최근 2일 안 주문은 아직 구매확정이 아님, 오래된 주문은 대부분 구매확정
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM order_items WHERE status = 'confirmed' AND created_at >= ?",
            [date('Y-m-d H:i:s', strtotime(self::UNTIL . ' -2 days'))]));
        $old = $this->database->query("SELECT SUM(status = 'confirmed') AS done, COUNT(*) AS n FROM order_items
            WHERE created_at < ? AND status <> 'cancelled'", [date('Y-m-d H:i:s', strtotime(self::UNTIL . ' -30 days'))])->getRowArray();
        $this->assertGreaterThan(0.85, $old['done'] / $old['n']);

        // 주문 상품마다 지금 상태로 들어온 이력 한 줄
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM order_items i
            LEFT JOIN order_item_status_logs l ON l.order_item_id = i.id AND l.to_status = i.status WHERE l.id IS NULL'));

        // 결제: 승인 = 금액이 실결제 합계, 실패 = 주문 상품 전부 취소·적립금 사용 없음
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM payments p JOIN orders o ON o.id = p.order_id
            WHERE p.status = 'approved' AND (p.amount <> o.paid_total OR p.approved_at IS NULL)"));
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM payments p JOIN orders o ON o.id = p.order_id
            JOIN order_items i ON i.order_id = o.id WHERE p.status = 'failed' AND (i.status <> 'cancelled' OR o.points_used > 0)"));
        $this->assertSame(self::COUNTS['orders'], (int) $this->one("SELECT COUNT(*) FROM payments WHERE status IN ('approved', 'failed')"));

        // 승인 뒤 고객 취소 = 취소 기록 한 줄(실결제액 그대로), 적립금을 쓴 주문은 취소하지 않음(복구 계산 생략)
        $cancelled = $this->database->query("SELECT i.id, i.paid_amount, c.amount, c.reason, o.points_used FROM order_items i
            JOIN orders o ON o.id = i.order_id JOIN payments p ON p.order_id = o.id AND p.status = 'approved'
            LEFT JOIN payment_cancels c ON c.order_item_id = i.id WHERE i.status = 'cancelled'")->getResultArray();
        $this->assertNotEmpty($cancelled);
        foreach ($cancelled as $row) {
            $this->assertSame((int) $row['paid_amount'], (int) $row['amount']);
            $this->assertSame(OrderCancellation::CUSTOMER_REASON, $row['reason']);
            $this->assertSame(0, (int) $row['points_used']);
        }

        // 생성 회원은 로그인할 수 없음(공용 해시), 이메일은 시뮬레이션 도메인
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM members WHERE email NOT LIKE 'perf-%@perf.buildmate.test'"));
        $this->assertSame(1, (int) $this->one('SELECT COUNT(DISTINCT password_hash) FROM members'));
    }

    public function test_events_follow_orders_and_builds(): void
    {
        $this->generate();
        $windowStart = date('Y-m-d H:i:s', strtotime(self::UNTIL . ' -' . self::COUNTS['event_days'] . ' days'));

        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM events WHERE created_at < ?', [$windowStart]));

        // 결제 이벤트 = 기간 안에 승인된 주문 하나에 한 줄, 그 주문의 회원
        $approved = (int) $this->one("SELECT COUNT(*) FROM payments WHERE status = 'approved' AND approved_at >= ?", [$windowStart]);
        $this->assertGreaterThan(0, $approved);
        $this->assertSame($approved, (int) $this->one("SELECT COUNT(DISTINCT e.order_id) FROM events e
            JOIN orders o ON o.id = e.order_id AND o.member_id = e.member_id
            JOIN payments p ON p.order_id = o.id AND p.status = 'approved' WHERE e.type = 'payment_approved'"));
        $this->assertSame($approved, (int) $this->one("SELECT COUNT(*) FROM events WHERE type = 'payment_approved'"));

        // 한 회원은 방문자 번호 하나 (로그인 전후를 이어 셀 수 있게), 방문자 번호는 22자
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM (SELECT member_id FROM events WHERE member_id IS NOT NULL
            GROUP BY member_id HAVING COUNT(DISTINCT visitor_id) > 1) t'));
        $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM events WHERE visitor_id NOT REGEXP '^[A-Za-z0-9_-]{22}$'"));

        // 퍼널 순서대로 줄어듦: 조회 > 담기 > 주문서 > 결제
        $byType = array_column($this->database->query('SELECT type, COUNT(*) AS n FROM events GROUP BY type')->getResultArray(), 'n', 'type');
        $this->assertGreaterThan($byType['cart_add'], $byType['product_view']);
        $this->assertGreaterThan($byType['checkout_enter'], $byType['cart_add']);
        $this->assertGreaterThan($byType['payment_approved'], $byType['checkout_enter']);

        // 견적: 칸과 카테고리가 맞고, 기간 안 저장은 build_save 이벤트로 남음
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM build_items b JOIN products p ON p.id = b.product_id
            JOIN categories c ON c.id = p.category_id WHERE c.slug <> b.slot'));
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM build_items WHERE slot NOT IN ' . "('" . implode("','", array_keys(PcBuilder::SLOTS)) . "')"));
        $this->assertSame((int) $this->one('SELECT COUNT(*) FROM builds WHERE created_at >= ?', [$windowStart]),
            (int) $this->one("SELECT COUNT(*) FROM events WHERE type = 'build_save'"));
    }

    // ---------------------------------------------------------------- 오늘 데이터 (6단계 Task 8, spark perf:today)

    /** UNTIL(12-09 0시)까지 만든 DB에 12-09 0시 ~ $now의 데이터를 더한다 */
    private function today(string $now, int $seed = 7): array
    {
        return (new DataGenerator($this->database))->today($seed, strtotime($now));
    }

    /** 오늘 주문: 번호·회원·시각·금액 (상태는 넣은 때 기준이라 비교에서 뺀다) */
    private function todayOrders(): array
    {
        return $this->database->query('SELECT order_no, member_id, created_at, items_total FROM orders
            WHERE created_at >= ? ORDER BY id', [self::UNTIL])->getResultArray();
    }

    private function todayEvents(): array
    {
        return $this->database->query('SELECT type, COUNT(*) AS n FROM events WHERE created_at >= ?
            GROUP BY type ORDER BY type', [self::UNTIL])->getResultArray();
    }

    /** 개발 DB처럼 생성 회원(@perf.buildmate.test)이 없는 DB에는 아무것도 넣지 않는다 */
    public function test_today_refuses_database_without_generated_members(): void
    {
        $this->database->table('members')->insert(['email' => 'someone@buildmate.local', 'password_hash' => 'x',
            'name' => '실제회원', 'phone' => '010-0000-0000', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        try {
            $this->today('2026-12-09 18:00:00');
            $this->fail('생성 회원이 없는 DB는 거부해야 함');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('perf.buildmate.test', $e->getMessage());
        }
        foreach (['orders', 'payments', 'events'] as $table) {
            $this->assertSame(0, $this->database->table($table)->countAllResults(), $table);
        }
    }

    /** 18시에 돌리고(같은 시각에 또 돌리고) 자정 직전에 또 돌린 결과 = 자정 직전에 한 번 돌린 결과 */
    public function test_today_runs_twice_without_duplicates(): void
    {
        $this->generate();
        $expected = (int) round((int) $this->one('SELECT COUNT(*) FROM orders WHERE created_at >= ?', ['2026-12-02 00:00:00']) / 7);
        $this->assertGreaterThan(1, $expected);

        $this->today('2026-12-09 18:00:00');
        $evening = $this->todayOrders();
        $this->assertGreaterThan(0, count($evening));
        $this->assertLessThan($expected, count($evening));
        $this->today('2026-12-09 18:00:00');
        $this->assertSame($evening, $this->todayOrders());

        $this->today('2026-12-09 23:59:59');
        $twice = [$this->todayOrders(), $this->todayEvents()];
        $this->assertCount($expected, $twice[0]);                       // 하루 주문 수 = 최근 7일 평균
        $this->assertSame($evening, array_slice($twice[0], 0, count($evening)));

        $this->resetAndSeed();
        $this->generate();
        $this->today('2026-12-09 23:59:59');
        $this->assertSame($twice, [$this->todayOrders(), $this->todayEvents()]);
    }

    public function test_today_writes_only_until_now(): void
    {
        $this->generate();
        $now    = '2026-12-09 18:00:00';
        $result = $this->today($now);

        $orders = (int) $this->one('SELECT COUNT(*) FROM orders WHERE created_at >= ?', [self::UNTIL]);
        $this->assertGreaterThan(0, $orders);
        $this->assertSame($orders, $result['orders']);
        $this->assertSame($orders, (int) $this->one('SELECT COUNT(*) FROM orders WHERE order_no LIKE ?', ['BM20261209-P%']));

        // 지금 뒤의 기록 없음
        foreach (['orders' => ['created_at', 'updated_at'], 'order_items' => ['created_at', 'updated_at'],
            'payments' => ['created_at', 'updated_at', 'approved_at'], 'payment_cancels' => ['created_at'],
            'order_item_status_logs' => ['created_at'], 'events' => ['created_at']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame(0, (int) $this->one("SELECT COUNT(*) FROM {$table} WHERE {$column} >= ?", [$now]), "{$table}.{$column}");
            }
        }

        // 오늘 주문은 적립금을 쓰지 않고 적립도 없음 (구매확정까지 며칠 걸림)
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM orders WHERE created_at >= ? AND points_used > 0', [self::UNTIL]));
        $this->assertSame(0, (int) $this->one('SELECT COUNT(*) FROM point_entries WHERE created_at >= ?', [self::UNTIL]));

        // 결제 이벤트 = 오늘 승인된 주문, 그 회원. 퍼널 순서대로 줄어듦
        $approved = (int) $this->one("SELECT COUNT(*) FROM payments WHERE status = 'approved' AND created_at >= ?", [self::UNTIL]);
        $this->assertSame($approved, (int) $this->one("SELECT COUNT(*) FROM events e JOIN orders o ON o.id = e.order_id
            AND o.member_id = e.member_id WHERE e.type = 'payment_approved' AND e.created_at >= ?", [self::UNTIL]));
        $byType = array_column($this->todayEvents(), 'n', 'type');
        $this->assertGreaterThan($byType['cart_add'], $byType['product_view']);
        $this->assertGreaterThan($byType['checkout_enter'], $byType['cart_add']);
        $this->assertGreaterThanOrEqual($byType['payment_approved'], $byType['checkout_enter']);
    }
}
