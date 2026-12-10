<?php

namespace Tests\Services;

use App\Services\Stats;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use InvalidArgumentException;
use Tests\Support\ResetTables;

/**
 * 운영 통계의 정의 (6단계 Task 3). 구현보다 먼저 썼다. 작은 고정 데이터로 손으로 계산한 값과 비교한다.
 *
 * - 매출 = 결제 승인된 주문 상품 금액 − 취소·환불 상품 금액, 결제 승인 시각의 날짜(Asia/Seoul)로 묶음. 대기·실패 결제는 없음
 * - 퍼널 = 단계마다 날마다 그 행동을 한 방문자 수의 합(같은 날 같은 방문자는 1명, 이틀이면 2), 비율 = 다음 ÷ 앞.
 *   건너뛴 방문자도 그 단계에 셈 (사용자 결정 2026-12-09: 일별 집계 표를 쓰므로 "기간 중 순 방문자" 대신 날마다의 합)
 * - 견적 전환 = 날마다 견적을 저장한 방문자 중 저장 뒤 7일 안에 그날 견적 부품이 든 주문을 결제한 방문자, 그 합의 비율
 * - 집계 표(stats_daily): 지난 날은 rollup()이 미리 계산한 값을 읽고, 없는 날(오늘 등)만 바로 계산한다. 결과는 같아야 한다
 * - 기간: 날짜 형식·순서·최대 2년·단위가 틀리면 거부
 */
final class StatsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private Stats $stats;
    private int $member;
    /** @var list<int> 상품 번호 6개 */
    private array $products = [];
    private int $orderSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->database->resetTransStatus();
        $this->stats = new Stats($this->database);

        $now = '2026-11-01 00:00:00';
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $category = (int) $this->database->insertID();
        for ($i = 1; $i <= 6; $i++) {
            $this->database->table('products')->insert([
                'category_id' => $category, 'name' => "통계 상품 {$i}", 'brand' => '테스트전자', 'price' => 100000,
                'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->products[] = (int) $this->database->insertID();
        }
        $this->database->table('members')->insert(['email' => 'stats@test.local', 'password_hash' => 'x', 'name' => '통계', 'created_at' => $now, 'updated_at' => $now]);
        $this->member = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    /**
     * 주문 + 주문 상품 + 결제를 표에 직접 넣는다.
     *
     * @param list<array{0: int, 1: int, 2: string}> $items [상품 번호, 금액, 상태]
     */
    private function order(string $createdAt, array $items, string $paymentStatus = 'approved', ?string $approvedAt = null): int
    {
        $this->orderSeq++;
        $total = array_sum(array_column($items, 1));
        $this->database->table('orders')->insert([
            'order_no' => sprintf('BMTEST-%04d', $this->orderSeq), 'member_id' => $this->member, 'order_key' => hash('sha256', (string) $this->orderSeq),
            'items_total' => $total, 'points_used' => 0, 'paid_total' => $total, 'receiver_name' => '통계', 'receiver_phone' => '010-0000-0000',
            'address' => '시뮬레이션 주소', 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $orderId = (int) $this->database->insertID();
        foreach ($items as [$productId, $amount, $status]) {
            $this->database->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $productId, 'product_name' => '통계 상품', 'unit_price' => $amount, 'quantity' => 1,
                'line_total' => $amount, 'points_used' => 0, 'paid_amount' => $amount, 'status' => $status, 'created_at' => $createdAt, 'updated_at' => $createdAt,
            ]);
        }
        $this->database->table('payments')->insert([
            'order_id' => $orderId, 'provider' => 'mock', 'tid' => 'TEST-' . $this->orderSeq, 'amount' => $total, 'status' => $paymentStatus,
            'approved_at' => $paymentStatus === 'approved' ? ($approvedAt ?? $createdAt) : null, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return $orderId;
    }

    private function event(string $type, string $visitor, string $at, ?int $orderId = null, ?array $data = null): void
    {
        $this->database->table('events')->insert([
            'type' => $type, 'visitor_id' => str_pad($visitor, 22, 'x'), 'order_id' => $orderId,
            'data' => $data === null ? null : json_encode($data), 'created_at' => $at,
        ]);
    }

    /** 매출 시험용 주문: 12-01 밤 11:59:59와 12-02 0시의 경계, 취소·환불·실패·대기 */
    private function salesFixture(): void
    {
        [$p1, $p2] = $this->products;
        $this->order('2026-12-01 23:50:00', [[$p1, 100000, 'paid'], [$p2, 50000, 'cancelled']], 'approved', '2026-12-01 23:59:59');
        $this->order('2026-12-01 23:59:30', [[$p1, 30000, 'refunded'], [$p2, 20000, 'confirmed']], 'approved', '2026-12-02 00:00:00');
        $this->order('2026-12-01 10:00:00', [[$p1, 999000, 'cancelled']], 'failed');
        $this->order('2026-12-02 10:00:00', [[$p1, 888000, 'pending_payment']], 'ready');
        $this->order('2026-11-30 23:59:59', [[$p2, 7000, 'shipping']]);
    }

    // ----- 매출 -----

    public function test_sales_by_day_counts_only_approved_and_not_cancelled_items(): void
    {
        $this->salesFixture();

        $sales = $this->stats->sales('2026-12-01', '2026-12-03', 'day');

        $this->assertSame([
            ['date' => '2026-12-01', 'revenue' => 100000, 'orders' => 1],
            ['date' => '2026-12-02', 'revenue' => 20000, 'orders' => 1],
            ['date' => '2026-12-03', 'revenue' => 0, 'orders' => 0],
        ], $sales['series']);
        $this->assertSame(['revenue' => 120000, 'orders' => 2], $sales['total']);
    }

    public function test_sales_by_week_and_month(): void
    {
        $this->salesFixture();

        // 2026-11-30은 월요일: 주 묶음 이름은 그 주의 월요일
        $this->assertSame([
            ['date' => '2026-11-30', 'revenue' => 127000, 'orders' => 3],
            ['date' => '2026-12-07', 'revenue' => 0, 'orders' => 0],
        ], $this->stats->sales('2026-11-30', '2026-12-13', 'week')['series']);

        $this->assertSame([
            ['date' => '2026-11-01', 'revenue' => 7000, 'orders' => 1],
            ['date' => '2026-12-01', 'revenue' => 120000, 'orders' => 2],
        ], $this->stats->sales('2026-11-01', '2026-12-31', 'month')['series']);
    }

    public function test_today_and_yesterday(): void
    {
        $this->salesFixture();

        $this->assertSame(
            ['today' => ['revenue' => 20000, 'orders' => 1], 'yesterday' => ['revenue' => 100000, 'orders' => 1]],
            $this->stats->today(new DateTimeImmutable('2026-12-02 15:00:00')),
        );
    }

    // ----- 주문 상태 -----

    public function test_order_status_current_work_and_period_breakdown(): void
    {
        $this->salesFixture();

        $result = $this->stats->orderStatus('2026-12-01', '2026-12-03');

        // 지금 처리할 일: 결제완료·상품준비중·배송중·배송완료 (전체 기간). 11-30 주문의 배송중 1개도 들어감
        $this->assertSame(['paid' => 1, 'preparing' => 0, 'shipping' => 1, 'delivered' => 0], $result['current']);
        // 기간 안에 결제 승인된 주문 상품의 지금 상태
        $this->assertSame(['cancelled' => 1, 'confirmed' => 1, 'paid' => 1, 'refunded' => 1], $result['period']);
    }

    // ----- 퍼널 -----

    public function test_funnel_counts_each_visitor_once_per_day_and_step(): void
    {
        $in = '2026-12-02 12:00:00';
        // A: 모든 단계 / B: 조회 2번 + 담기 / C: 주문서부터(건너뜀) / D: 결제 2번 / E: 조회만 / F: 기간 밖
        foreach (['product_view', 'cart_add', 'checkout_enter', 'payment_approved'] as $type) {
            $this->event($type, 'A', $in);
        }
        $this->event('product_view', 'B', $in);
        $this->event('product_view', 'B', '2026-12-03 09:00:00');
        $this->event('cart_add', 'B', $in);
        $this->event('checkout_enter', 'C', $in);
        $this->event('payment_approved', 'D', $in);
        $this->event('payment_approved', 'D', '2026-12-03 23:59:59');
        $this->event('product_view', 'E', $in);
        $this->event('product_view', 'F', '2026-12-04 00:00:00');

        // 조회: A·B·E(12-02) + B(12-03) = 4 / 담기 A·B = 2 / 주문서 A·C = 2 / 결제 A·D(12-02) + D(12-03) = 3 (앞 단계보다 많을 수 있음)
        $this->assertSame([
            ['type' => 'product_view', 'visitors' => 4, 'rate' => null],
            ['type' => 'cart_add', 'visitors' => 2, 'rate' => 0.5],
            ['type' => 'checkout_enter', 'visitors' => 2, 'rate' => 1.0],
            ['type' => 'payment_approved', 'visitors' => 3, 'rate' => 1.5],
        ], $this->stats->funnel('2026-12-01', '2026-12-03')['steps']);
    }

    public function test_funnel_rate_is_null_when_previous_step_is_empty(): void
    {
        $this->event('payment_approved', 'A', '2026-12-02 12:00:00');

        $steps = $this->stats->funnel('2026-12-01', '2026-12-03')['steps'];

        $this->assertSame(0, $steps[0]['visitors']);
        $this->assertNull($steps[1]['rate']);
        $this->assertSame(1, $steps[3]['visitors']);
        $this->assertNull($steps[3]['rate'], '앞 단계(주문서)가 0명이면 비율 없음');
    }

    // ----- 견적 -----

    public function test_build_conversion_needs_a_build_part_within_seven_days(): void
    {
        [$p1, $p2, $p3, $p4, $p5] = $this->products;
        // A: 저장 뒤 2일에 견적 부품(p1)이 든 주문 결제 → 전환
        $this->event('build_save', 'A', '2026-12-01 10:00:00', null, ['build_id' => 1, 'products' => [$p1, $p2]]);
        $this->event('payment_approved', 'A', '2026-12-03 10:00:00', $this->order('2026-12-03 09:00:00', [[$p1, 10000, 'paid']]));
        // B: 견적에 없는 부품만 삼 → 아님
        $this->event('build_save', 'B', '2026-12-01 10:00:00', null, ['build_id' => 2, 'products' => [$p3]]);
        $this->event('payment_approved', 'B', '2026-12-02 10:00:00', $this->order('2026-12-02 09:00:00', [[$p4, 10000, 'paid']]));
        // C: 견적 부품을 샀지만 7일하고 1초 뒤 → 아님
        $this->event('build_save', 'C', '2026-12-01 10:00:00', null, ['build_id' => 3, 'products' => [$p5]]);
        $this->event('payment_approved', 'C', '2026-12-08 10:00:01', $this->order('2026-12-08 09:00:00', [[$p5, 10000, 'paid']]));
        // D: 이틀에 걸쳐 저장(방문자·날 2개), 둘째 날 견적 부품을 6일 뒤 삼 → 둘째 날만 전환
        $this->event('build_save', 'D', '2026-12-01 10:00:00', null, ['build_id' => 4, 'products' => [$p1]]);
        $this->event('build_save', 'D', '2026-12-02 10:00:00', null, ['build_id' => 5, 'products' => [$p3]]);
        $this->event('payment_approved', 'D', '2026-12-08 10:00:00', $this->order('2026-12-08 09:00:00', [[$p3, 10000, 'paid']]));
        // E: 기간 밖 저장
        $this->event('build_save', 'E', '2026-12-05 00:00:00', null, ['build_id' => 6, 'products' => [$p1]]);

        $this->assertSame(
            ['saved' => 5, 'converted' => 2, 'rate' => 0.4, 'window_days' => 7],
            $this->stats->buildConversion('2026-12-01', '2026-12-04'),
        );
    }

    public function test_problem_combos_top_list(): void
    {
        // 규칙 하나를 직접 넣는다 (규칙 이름·안내는 규칙 표에서 읽어 오는지 보려고)
        $category = (int) $this->database->table('categories')->select('id')->get()->getRow()->id;
        $this->database->table('spec_attributes')->insert(['category_id' => $category, 'code' => 'gpu.length', 'name' => '길이', 'type' => 'number']);
        $attribute = (int) $this->database->insertID();
        $this->database->table('compatibility_rules')->insert([
            'kind' => 'max_size', 'left_attribute_id' => $attribute, 'message' => '그래픽카드가 케이스에 들어가지 않습니다.',
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
        $rule = ['id' => (int) $this->database->insertID(), 'message' => '그래픽카드가 케이스에 들어가지 않습니다.'];
        [$p1, $p2, $p3, $p4] = $this->products;

        for ($i = 0; $i < 3; $i++) {
            $this->event('build_problem', "A{$i}", '2026-12-02 10:00:00', null, ['rule' => (int) $rule['id'], 'products' => [$p1, $p2]]);
        }
        $this->event('build_problem', 'B', '2026-12-02 10:00:00', null, ['rule' => (int) $rule['id'], 'products' => [$p3, $p4]]);
        $this->event('build_problem', 'C', '2026-11-20 10:00:00', null, ['rule' => (int) $rule['id'], 'products' => [$p3, $p4]]);   // 기간 밖

        $top = $this->stats->problemCombos('2026-12-01', '2026-12-03');

        $this->assertCount(2, $top);
        $this->assertSame(['rule_id' => (int) $rule['id'], 'message' => $rule['message'], 'products' => [[$p1, '테스트전자 통계 상품 1'], [$p2, '테스트전자 통계 상품 2']], 'count' => 3], $top[0]);
        $this->assertSame(1, $top[1]['count']);
    }

    // ----- 집계 표 -----

    /** 매출·퍼널·견적 이벤트를 12-01~12-03에 깔아 둔다 */
    private function mixedFixture(): void
    {
        $this->salesFixture();
        [$p1] = $this->products;
        $this->event('product_view', 'A', '2026-12-01 09:00:00');
        $this->event('product_view', 'B', '2026-12-02 09:00:00');
        $this->event('cart_add', 'A', '2026-12-02 09:10:00');
        $this->event('build_save', 'A', '2026-12-01 10:00:00', null, ['build_id' => 1, 'products' => [$p1]]);
        $this->event('payment_approved', 'A', '2026-12-02 10:00:00', $this->order('2026-12-02 09:00:00', [[$p1, 10000, 'paid']]));
    }

    /** @return array<string, mixed> 기간 숫자 전부 (집계 전후 비교용) */
    private function snapshot(): array
    {
        return [
            $this->stats->sales('2026-11-30', '2026-12-03', 'day'),
            $this->stats->sales('2026-11-30', '2026-12-13', 'week'),
            $this->stats->orderStatus('2026-11-30', '2026-12-03')['period'],
            $this->stats->funnel('2026-11-30', '2026-12-03'),
            $this->stats->buildConversion('2026-11-30', '2026-12-03'),
        ];
    }

    public function test_rollup_gives_the_same_numbers_as_live(): void
    {
        $this->mixedFixture();
        $live = $this->snapshot();

        $days = $this->stats->rollup(new DateTimeImmutable('2026-12-04 03:00:00'), '2026-11-30', '2026-12-03');

        $this->assertSame(4, $days);
        $this->assertSame(0, $this->database->table('stats_daily')->where('day >', '2026-12-03')->countAllResults(), '범위 밖 날은 만들지 않음');
        $this->assertSame($live, $this->snapshot());
    }

    public function test_rolled_days_are_read_from_the_table_and_changed_days_are_recomputed(): void
    {
        $this->mixedFixture();
        $this->stats->rollup(new DateTimeImmutable('2026-12-04 03:00:00'));

        // updated_at을 그대로 두고 상태만 바꾸면 집계된 값이 그대로 보인다 = 표에서 읽음
        $this->database->table('order_items')->where('line_total', 100000)->update(['status' => 'cancelled']);
        $this->assertSame(100000, $this->stats->sales('2026-12-01', '2026-12-01', 'day')['total']['revenue']);

        // 상태가 바뀐 주문 상품(updated_at이 지난 집계 뒤)은 다음 집계가 그 결제일을 다시 계산한다.
        // 12-20에 돌리면 12-01은 "최근 8일"에도 "빠진 날"에도 들지 않으므로, 바뀐 날 찾기만이 다시 계산하게 만든다
        $this->database->table('order_items')->where('line_total', 100000)->update(['updated_at' => '2026-12-04 05:00:00']);
        $this->stats->rollup(new DateTimeImmutable('2026-12-20 03:00:00'));
        $this->assertSame(0, $this->stats->sales('2026-12-01', '2026-12-01', 'day')['total']['revenue']);
    }

    public function test_default_rollup_fills_missing_days_up_to_yesterday_only(): void
    {
        $this->mixedFixture();

        $first = $this->stats->rollup(new DateTimeImmutable('2026-12-04 03:00:00'));

        $this->assertSame(Stats::MAX_DAYS, $first, '처음에는 어제까지 2년 치를 모두 채움');
        $this->assertSame('2026-12-03', $this->database->table('stats_daily')->selectMax('day')->get()->getRow()->day, '오늘은 집계하지 않음');
        // 다음 날: 빠진 어제 1일 + 견적 전환 창(7일)이 아직 열린 날들만 다시 계산
        $this->assertSame(Stats::BUILD_WINDOW_DAYS + 1, $this->stats->rollup(new DateTimeImmutable('2026-12-05 03:00:00')));
    }

    public function test_partial_rollup_does_not_hide_changes_on_other_days(): void
    {
        $this->mixedFixture();
        $this->stats->rollup(new DateTimeImmutable('2026-12-04 03:00:00'));
        // 12-01 주문이 12-04 05시에 취소됨 → 12-10에 다른 날(12-02)만 다시 집계 → 12-20 정기 집계.
        // "마지막 집계 시각" 하나로 비교하면 12-10 뒤에 바뀐 것만 찾아 이 취소를 영영 놓친다
        $this->database->table('order_items')->where('line_total', 100000)->update(['status' => 'cancelled', 'updated_at' => '2026-12-04 05:00:00']);
        $this->stats->rollup(new DateTimeImmutable('2026-12-10 03:00:00'), '2026-12-02', '2026-12-02');

        $this->stats->rollup(new DateTimeImmutable('2026-12-20 03:00:00'));

        $this->assertSame(0, $this->stats->sales('2026-12-01', '2026-12-01', 'day')['total']['revenue']);
    }

    public function test_ranged_rollup_never_stores_today(): void
    {
        // 오늘을 집계해 두면 그 뒤의 오늘 주문이 화면에서 빠진다 (집계된 날은 원본을 다시 보지 않으므로)
        $days = $this->stats->rollup(new DateTimeImmutable('2026-12-04 15:00:00'), '2026-12-03', '2026-12-05');

        $this->assertSame(1, $days);
        $this->assertSame('2026-12-03', $this->database->table('stats_daily')->selectMax('day')->get()->getRow()->day);
    }

    public function test_today_is_computed_live_next_to_rolled_days(): void
    {
        $this->mixedFixture();
        $this->stats->rollup(new DateTimeImmutable('2026-12-03 03:00:00'));   // 12-02까지 집계
        [$p1] = $this->products;
        $this->order('2026-12-03 11:00:00', [[$p1, 5000, 'paid']]);

        $this->assertSame(
            ['today' => ['revenue' => 5000, 'orders' => 1], 'yesterday' => ['revenue' => 30000, 'orders' => 2]],
            $this->stats->today(new DateTimeImmutable('2026-12-03 15:00:00')),
        );
    }

    // ----- 특가 -----

    public function test_deal_sellout_time(): void
    {
        [$p1, $p2] = $this->products;
        $this->database->table('products')->where('id', $p1)->update(['stock' => 0]);
        $now = '2026-12-01 00:00:00';
        $this->database->table('members')->insert(['email' => 's2@test.local', 'password_hash' => 'x', 'name' => '둘', 'created_at' => $now, 'updated_at' => $now]);
        $second = (int) $this->database->insertID();
        $this->database->table('special_deals')->insertBatch([
            ['product_id' => $p1, 'deal_price' => 50000, 'starts_at' => '2026-12-01 10:00:00', 'ends_at' => '2026-12-02 10:00:00', 'created_at' => $now, 'updated_at' => $now],
            ['product_id' => $p2, 'deal_price' => 60000, 'starts_at' => '2026-12-01 10:00:00', 'ends_at' => '2026-12-02 10:00:00', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $deals   = array_map('intval', array_column($this->database->table('special_deals')->select('id')->orderBy('id')->get()->getResultArray(), 'id'));
        $reserve = function (int $memberId, int $dealId, int $productId, string $soldAt, string $status = 'consumed'): void {
            $this->database->table('stock_reservations')->insert([
                'member_id' => $memberId, 'product_id' => $productId, 'quantity' => 1, 'deal_id' => $dealId, 'status' => $status,
                'expires_at' => $soldAt, 'created_at' => $soldAt, 'updated_at' => $soldAt,
            ]);
        };
        // 특가 1: 2개 팔리고 지금 재고 0 → 시작(10:00)부터 마지막 판매(11:35)까지 95분
        $reserve($this->member, $deals[0], $p1, '2026-12-01 10:05:00');
        $reserve($second, $deals[0], $p1, '2026-12-01 11:35:00');
        // 특가 2: 1개 팔림, 재고 남음 / 잡는 중(active)은 판매가 아님
        $reserve($this->member, $deals[1], $p2, '2026-12-01 12:00:00');
        $reserve($second, $deals[1], $p2, '2026-12-01 12:30:00', 'active');

        $result = $this->stats->deals('2026-12-01', '2026-12-03');

        $this->assertCount(2, $result);
        $this->assertSame([$deals[0], 2, true, 95], [$result[0]['deal_id'], $result[0]['sold'], $result[0]['sold_out'], $result[0]['sellout_minutes']]);
        $this->assertSame([$deals[1], 1, false, null], [$result[1]['deal_id'], $result[1]['sold'], $result[1]['sold_out'], $result[1]['sellout_minutes']]);
        $this->assertSame([], $this->stats->deals('2026-12-05', '2026-12-06'), '기간이 겹치지 않는 특가는 없음');
    }

    // ----- 적립금 -----

    public function test_unused_points_and_soon_expiring(): void
    {
        $rows = [
            ['earn', 1000, 1000, '2026-12-11 00:00:00'],   // 30일 안 소멸 예정
            ['earn', 800, 500, '2027-01-31 00:00:00'],     // 일부 사용
            ['earn', 300, 300, '2026-12-01 00:00:00'],     // 이미 지남 → 미사용 아님
            ['earn', 400, 0, '2027-02-01 00:00:00'],       // 다 씀
            ['use', 300, null, null],
        ];
        foreach ($rows as [$type, $amount, $remaining, $expires]) {
            $this->database->table('point_entries')->insert([
                'member_id' => $this->member, 'type' => $type, 'amount' => $amount, 'remaining' => $remaining,
                'expires_at' => $expires, 'created_at' => '2026-11-01 00:00:00',
            ]);
        }

        $this->assertSame(['unused' => 1500, 'expiring_30d' => 1000], $this->stats->points(new DateTimeImmutable('2026-12-02 15:00:00')));
    }

    // ----- 기간 -----

    public function test_period_defaults_to_last_30_days_by_day(): void
    {
        $this->assertSame(
            ['from' => '2026-11-03', 'to' => '2026-12-02', 'unit' => 'day'],
            Stats::period([], new DateTimeImmutable('2026-12-02 15:00:00')),
        );
        $this->assertSame(
            ['from' => '2025-12-03', 'to' => '2027-12-03', 'unit' => 'month'],
            Stats::period(['from' => '2025-12-03', 'to' => '2027-12-03', 'unit' => 'month'], new DateTimeImmutable('2026-12-02')),
            '정확히 2년(731일)까지 허용',
        );
    }

    /** @return iterable<string, array{0: array}> */
    public static function badPeriods(): iterable
    {
        yield '거꾸로' => [['from' => '2026-12-05', 'to' => '2026-12-01']];
        yield '2년 초과' => [['from' => '2024-12-01', 'to' => '2026-12-02']];
        yield '단위' => [['unit' => 'hour']];
        yield '날짜 형식' => [['from' => '2026-13-01', 'to' => '2026-12-01']];
        yield '글자' => [['from' => "2026-12-01' OR 1=1", 'to' => '2026-12-02']];
        yield '배열' => [['from' => ['2026-12-01']]];
    }

    /** @dataProvider badPeriods */
    public function test_period_rejects_bad_input(array $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        Stats::period($query, new DateTimeImmutable('2026-12-02'));
    }
}
