<?php

namespace Tests\Feature\Admin;

use App\Services\Stats;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 운영 대시보드 (6단계 Task 4): GET /admin?from=&to=&unit=
 *
 * - 모든 역할이 열고, 화면 숫자는 Services\Stats 값과 같다 (숫자의 정의는 Tests\Services\StatsTest)
 * - 표는 서버가 그린다: JS가 없어도 모든 숫자를 읽을 수 있다 (이 테스트에는 JS가 없다)
 * - 기간이 틀리면 500·422가 아니라 안내와 함께 최근 30일
 * - "오늘 할 일" 숫자 3개는 AdminAccessTest·AdminReviewsTest
 *
 * data-stat="이름" 은 이 테스트가 숫자를 찾는 표시다.
 */
final class AdminDashboardTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $member;
    /** @var list<int> */
    private array $products = [];
    private int $orderSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->database->resetTransStatus();

        $now = date('Y-m-d H:i:s');
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $category = (int) $this->database->insertID();
        foreach (['그래픽 <b>하나</b>', '메인보드 둘'] as $name) {
            $this->database->table('products')->insert([
                'category_id' => $category, 'name' => $name, 'brand' => '테스트전자', 'price' => 100000,
                'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->products[] = (int) $this->database->insertID();
        }
        $this->database->table('members')->insert(['email' => 'dash@test.local', 'password_hash' => 'x', 'name' => '대시', 'created_at' => $now, 'updated_at' => $now]);
        $this->member = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role): void
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()]);
    }

    private function body(TestResponse $result): string
    {
        // getBody()는 DOM을 거치며 HTML을 다시 쓰므로(이스케이프가 바뀔 수 있음) 실제로 보낸 글자를 본다
        return (string) $result->response()->getBody();
    }

    /** data-stat="이름" 칸의 글자 (태그를 빼고 앞뒤 공백 정리) */
    private function stat(string $body, string $name): string
    {
        $this->assertSame(1, preg_match('/<(\w+)[^>]*data-stat="' . preg_quote($name, '/') . '"[^>]*>(.*?)<\/\1>/s', $body, $m), "data-stat={$name}");

        return trim(strip_tags($m[2]));
    }

    private function order(string $at, int $amount, string $status = 'paid'): void
    {
        $this->orderSeq++;
        $this->database->table('orders')->insert([
            'order_no' => sprintf('BMDASH-%04d', $this->orderSeq), 'member_id' => $this->member, 'order_key' => hash('sha256', 'dash' . $this->orderSeq),
            'items_total' => $amount, 'points_used' => 0, 'paid_total' => $amount, 'receiver_name' => '대시', 'receiver_phone' => '010-0000-0000',
            'address' => '시뮬레이션 주소', 'created_at' => $at, 'updated_at' => $at,
        ]);
        $orderId = (int) $this->database->insertID();
        $this->database->table('order_items')->insert([
            'order_id' => $orderId, 'product_id' => $this->products[0], 'product_name' => '대시 상품', 'unit_price' => $amount, 'quantity' => 1,
            'line_total' => $amount, 'points_used' => 0, 'paid_amount' => $amount, 'status' => $status, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $this->database->table('payments')->insert([
            'order_id' => $orderId, 'provider' => 'mock', 'tid' => 'DASH-' . $this->orderSeq, 'amount' => $amount, 'status' => 'approved',
            'approved_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function event(string $type, string $visitor, string $at, ?array $data = null): void
    {
        $this->database->table('events')->insert([
            'type' => $type, 'visitor_id' => str_pad($visitor, 22, 'x'), 'data' => $data === null ? null : json_encode($data), 'created_at' => $at,
        ]);
    }

    // ----- 화면 -----

    public function test_every_role_sees_the_dashboard_with_the_simulation_notice(): void
    {
        foreach (['owner', 'operator', 'viewer'] as $role) {
            $this->loginAs($role);
            $result = $this->get('/admin');
            $result->assertStatus(200);
            $body = $this->body($result);
            $this->assertStringContainsString('시뮬레이션 데이터', $body, $role);
            $this->assertStringContainsString('data-count="awaiting-shipment"', $body, $role);   // 오늘 할 일은 그대로
            $this->assertSame('0원', $this->stat($body, 'today-revenue'), $role);                 // 주문이 하나도 없어도 열린다
        }
    }

    public function test_today_numbers_and_change_from_yesterday(): void
    {
        $this->order(date('Y-m-d 00:00:00'), 70000);
        $this->order(date('Y-m-d 10:00:00', strtotime('-1 day')), 30000);
        $this->order(date('Y-m-d 11:00:00', strtotime('-1 day')), 20000);
        $this->loginAs('viewer');

        $body = $this->body($this->get('/admin'));

        $this->assertSame('70,000원', $this->stat($body, 'today-revenue'));
        $this->assertSame('+40%', $this->stat($body, 'today-revenue-change'));   // 50,000 → 70,000
        $this->assertSame('1건', $this->stat($body, 'today-orders'));
        $this->assertSame('-50%', $this->stat($body, 'today-orders-change'));     // 2 → 1
    }

    public function test_change_is_a_dash_when_yesterday_was_zero(): void
    {
        $this->order(date('Y-m-d 00:00:00'), 70000);
        $this->loginAs('viewer');

        $this->assertSame('—', $this->stat($this->body($this->get('/admin')), 'today-revenue-change'));
    }

    public function test_tables_show_the_service_numbers_for_the_chosen_period(): void
    {
        $this->order('2026-11-02 10:00:00', 120000, 'confirmed');
        $this->order('2026-11-03 10:00:00', 80000, 'shipping');
        $this->order('2026-11-03 11:00:00', 40000, 'cancelled');
        $this->order('2026-10-31 10:00:00', 999000);   // 기간 밖
        foreach (['a', 'b', 'c', 'd'] as $visitor) {
            $this->event('product_view', $visitor, '2026-11-02 09:00:00');
        }
        $this->event('cart_add', 'a', '2026-11-02 09:10:00');
        $this->event('build_save', 'a', '2026-11-02 09:20:00', ['products' => $this->products]);
        $this->event('build_problem', 'a', '2026-11-02 09:15:00', ['rule' => 999, 'products' => $this->products]);
        $this->database->table('special_deals')->insert([
            'product_id' => $this->products[1], 'deal_price' => 90000, 'starts_at' => '2026-11-01 00:00:00', 'ends_at' => '2026-11-05 00:00:00',
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
        $this->loginAs('viewer');

        $body  = $this->body($this->get('/admin?from=2026-11-01&to=2026-11-04&unit=day'));
        $stats = new Stats(db_connect());
        $sales = $stats->sales('2026-11-01', '2026-11-04', 'day');

        // 매출: 합계와 날마다의 줄이 서비스 값과 같음 (취소 40,000 제외, 주문 수는 3)
        $this->assertSame(200000, $sales['total']['revenue']);
        $this->assertSame('200,000원', $this->stat($body, 'period-revenue'));
        $this->assertSame('3건', $this->stat($body, 'period-orders'));
        foreach ($sales['series'] as $row) {
            $this->assertSame(number_format($row['revenue']) . '원', $this->stat($body, 'sales-' . $row['date']));
        }
        // 주문 상태: 지금 배송중 1, 기간 안 배송중 1·취소 1
        $this->assertSame('1', $this->stat($body, 'now-shipping'));
        $this->assertSame('1', $this->stat($body, 'period-shipping'));
        $this->assertSame('1', $this->stat($body, 'period-cancelled'));
        // 퍼널: 4명 중 1명 담기 = 25%, 이탈 75%. 앞 단계가 0이면 "—"
        $this->assertSame('4명', $this->stat($body, 'funnel-product_view'));
        $this->assertSame('1명', $this->stat($body, 'funnel-cart_add'));
        $this->assertSame('25%', $this->stat($body, 'funnel-cart_add-rate'));
        $this->assertSame('75%', $this->stat($body, 'funnel-cart_add-drop'));
        $this->assertSame('—', $this->stat($body, 'funnel-payment_approved-rate'));
        // 견적·문제 조합·특가
        $this->assertSame('0%', $this->stat($body, 'build-rate'));
        $this->assertStringContainsString('1명 중 0명', $body);
        $this->assertStringContainsString('그래픽 &lt;b&gt;하나&lt;/b&gt;', $body);   // 상품 이름은 글자로만
        $this->assertStringNotContainsString('<b>하나</b>', $body);
        $this->assertSame('0개', $this->stat($body, 'deal-sold'));
    }

    public function test_funnel_step_larger_than_the_previous_has_no_drop(): void
    {
        // 주문서를 바로 연 방문자도 그 단계에 세므로 앞 단계보다 많을 수 있다 → 이탈률이 음수로 나오면 안 된다
        $this->event('cart_add', 'a', '2026-11-02 09:00:00');
        $this->event('checkout_enter', 'a', '2026-11-02 09:00:00');
        $this->event('checkout_enter', 'b', '2026-11-02 09:00:00');
        $this->loginAs('viewer');

        $body = $this->body($this->get('/admin?from=2026-11-01&to=2026-11-04'));

        $this->assertSame('200%', $this->stat($body, 'funnel-checkout_enter-rate'));
        $this->assertSame('—', $this->stat($body, 'funnel-checkout_enter-drop'));
    }

    public function test_period_links_mark_the_current_one_and_long_periods_use_wider_units(): void
    {
        $this->loginAs('viewer');
        $today = date('Y-m-d');

        $body = $this->body($this->get('/admin'));
        $this->assertMatchesRegularExpression('/aria-current="true"[^>]*>\s*30일\s*</', $body);   // 기본
        // 1년·2년은 월별. 첫 달이 잘리지 않게 1일부터: 이번 달까지 12개월·24개월 (사용자 요청 2026-12-10)
        $oneYear  = 'from=' . date('Y-m-d', strtotime('first day of -11 months')) . '&to=' . $today . '&unit=month';
        $twoYears = 'from=' . date('Y-m-d', strtotime('first day of -23 months')) . '&to=' . $today . '&unit=month';
        $this->assertStringContainsString(str_replace('&', '&amp;', $oneYear), $body);
        $this->assertStringContainsString(str_replace('&', '&amp;', $twoYears), $body);

        $body = $this->body($this->get('/admin?' . $twoYears));
        $this->assertStringNotContainsString('admin-error', $body);   // 가장 긴 바로 가기도 한도(731일) 안
        $this->assertMatchesRegularExpression('/aria-current="true"[^>]*>\s*2년\s*</', $body);
        $this->assertSame(24, preg_match_all('/data-stat="sales-\d{4}-\d{2}-01"/', $body));
        $this->assertSame(12, preg_match_all('/data-stat="sales-\d{4}-\d{2}-01"/', $this->body($this->get('/admin?' . $oneYear))));
    }

    /** 월별은 그 달을 말일까지 합친 값이라 말일 날짜로 적는다. 덜 끝난 마지막 달은 기간의 끝 날짜 */
    public function test_months_are_labelled_with_their_last_day(): void
    {
        $this->loginAs('viewer');

        $body = $this->body($this->get('/admin?from=2026-01-01&to=2026-04-10&unit=month'));

        preg_match_all('#<td><a [^>]*>(\d{4}-\d{2}-\d{2})</a></td><td[^>]*data-stat="sales-#', $body, $m);
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-10'], $m[1]);
        $this->assertStringContainsString('말일까지 합친 값', $body);
        $this->assertStringNotContainsString('말일까지 합친 값', $this->body($this->get('/admin')));
    }

    /** 월별에서 한 달을 고르면 그 달을 하루씩 본다 (사용자 요청 2026-12-10). 차트 막대도 같은 주소로 간다(admin-charts.js) */
    public function test_each_month_links_to_its_daily_view(): void
    {
        $this->loginAs('viewer');

        $body = $this->body($this->get('/admin?from=2026-01-15&to=2026-03-10&unit=month'));

        preg_match_all('#<td><a href="([^"]+)">#', $body, $m);
        $links = array_map(html_entity_decode(...), $m[1]);   // 테스트 응답은 &를 한 번 더 감싸서 준다
        $this->assertSame([
            '/admin?from=2026-01-15&to=2026-01-31&unit=day',   // 잘린 첫 달과 덜 끝난 달은 그 막대가 합친 날만
            '/admin?from=2026-02-01&to=2026-02-28&unit=day',
            '/admin?from=2026-03-01&to=2026-03-10&unit=day',
        ], $links);

        $february = $this->body($this->get($links[1]));
        $this->assertSame(28, preg_match_all('/data-stat="sales-2026-02-\d{2}"/', $february));
        $this->assertStringContainsString('name="from" value="2026-02-01"', $february);
        $this->assertStringContainsString('name="to" value="2026-02-28"', $february);
        $this->assertDoesNotMatchRegularExpression('#<td><a href="/admin\?from=#', $february);   // 하루는 더 나눌 것이 없다
    }

    public function test_bad_period_shows_the_reason_and_falls_back_to_30_days(): void
    {
        $this->loginAs('viewer');

        foreach (['from=2026-12-05&to=2026-12-01', 'from=abc', 'from[]=x', 'unit=year'] as $query) {
            $result = $this->get('/admin?' . $query);
            $result->assertStatus(200);
            $body = $this->body($result);
            $this->assertStringContainsString('최근 30일로 보여 드립니다', $body, $query);
            $this->assertSame('0원', $this->stat($body, 'sales-' . date('Y-m-d', strtotime('-29 days'))), $query);
        }
        // 날짜 칸을 비우고 "보기"를 누른 것은 잘못이 아니라 기본 기간
        $this->assertStringNotContainsString('최근 30일로 보여 드립니다', $this->body($this->get('/admin?from=&to=&unit=day')));
    }
}
