<?php

namespace Tests\Feature\Admin;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\AdminLogin;
use Tests\Support\ResetTables;

/**
 * 관리자 특가 화면 (4단계 Task 8). 구현보다 먼저 썼다.
 * 검사 규칙·로그 값은 서비스 테스트(DealCatalogTest)가 보고, 여기서는 화면 경계를 본다:
 * - viewer: 목록·특가 화면은 읽기만, 만들기 화면과 모든 POST는 403, 아무것도 안 바뀜
 * - 만들기 성공은 303 + 결과 안내, 틀린 입력은 422 + 칸별 이유 + 입력값 유지
 * - 목록: 상태 필터(진행 중·예정·끝남), 상품 필터, 팔린 수(결제로 확정된 특가 선점)
 * - 진행 중 특가는 가격·시작 칸이 잠기고 "지금 끝내기", 예정 특가는 "취소"
 * - 상품 수정 화면 → 이 상품 특가, 작업 로그 화면에 "특가 만들기"와 대상 상품
 */
final class AdminDealsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $categoryId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->categoryId = (int) $this->database->insertID();
        $this->productId  = $this->product('테스트 RTX 5070');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role, array $extraSession = []): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(AdminLogin::session($id) + $extraSession);

        return $id;
    }

    private function product(string $name, int $price = 100000): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => $name, 'brand' => '테스트전자', 'price' => $price,
            'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 지금부터 몇 시간 뒤(음수면 전)를 "Y-m-d H:i:s"로 */
    private static function at(int $hours): string
    {
        return date('Y-m-d H:i:s', strtotime("{$hours} hours"));
    }

    /** 표에 직접 넣는 특가 (화면을 거치지 않는 준비용) */
    private function deal(int $startHours, int $endHours, int $price = 79000, ?int $productId = null): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $productId ?? $this->productId, 'deal_price' => $price,
            'starts_at'  => self::at($startHours), 'ends_at' => self::at($endHours), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 폼 칸 (datetime-local 모양): 지금 시작, 하루 뒤 끝 */
    private function form(array $override = []): array
    {
        return $override + [
            'product_id' => (string) $this->productId, 'deal_price' => '79000',
            'starts_at'  => date('Y-m-d\TH:i'), 'ends_at' => date('Y-m-d\TH:i', strtotime('+1 day')),
        ];
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function row(int $id): ?array
    {
        return $this->database->table('special_deals')->where('id', $id)->get()->getRowArray();
    }

    /** 목록에 나온 특가 번호들 (줄마다 data-deal="번호"), 정렬해서 */
    private function listed(string $query = ''): array
    {
        preg_match_all('/data-deal="(\d+)"/', $this->body($this->get('/admin/deals' . $query)), $m);
        $ids = array_map('intval', $m[1]);
        sort($ids);

        return $ids;
    }

    // ----- 권한 -----

    public function test_viewer_reads_but_cannot_create_change_end_or_cancel(): void
    {
        $this->loginAs('viewer');
        $active   = $this->deal(-1, 24);
        $upcoming = $this->deal(48, 72, 79000, $this->product('테스트 RTX 5080'));

        $list = $this->body($this->get('/admin/deals'));
        $this->assertStringContainsString('테스트 RTX 5070', $list);
        $this->assertStringNotContainsString('/admin/deals/new', $list);

        $show = $this->body($this->get("/admin/deals/{$active}"));
        $this->assertStringContainsString('조회 전용', $show);
        $this->assertStringNotContainsString('지금 끝내기', $show);

        $this->get("/admin/deals/new?product={$this->productId}")->assertStatus(403);
        $this->postWithCsrf('/admin/deals', $this->form(['product_id' => (string) $this->product('테스트 RTX 5090')]))->assertStatus(403);
        $this->postWithCsrf("/admin/deals/{$upcoming}", ['deal_price' => '1000', 'starts_at' => '', 'ends_at' => ''])->assertStatus(403);
        $this->postWithCsrf("/admin/deals/{$active}/end")->assertStatus(403);
        $this->postWithCsrf("/admin/deals/{$upcoming}/cancel")->assertStatus(403);

        $this->assertSame(2, $this->database->table('special_deals')->countAllResults());
        $this->assertSame('79000', $this->row($upcoming)['deal_price']);
        $this->assertGreaterThan(date('Y-m-d H:i:s'), $this->row($active)['ends_at']);
        $this->assertSame(0, $this->database->table('admin_action_logs')->like('action', 'deal.', 'after')->countAllResults());
    }

    // ----- 만들기 -----

    public function test_create_form_shows_the_product_and_saves_with_a_result(): void
    {
        $this->loginAs('operator');

        $page = $this->body($this->get("/admin/deals/new?product={$this->productId}"));
        $this->assertStringContainsString('테스트전자 테스트 RTX 5070', $page);
        $this->assertStringContainsString('100,000원', $page);   // 정가를 보며 특가를 정한다

        $form   = $this->form();
        $result = $this->postWithCsrf('/admin/deals', $form);

        $id = (int) $this->database->table('special_deals')->select('id')->get()->getRow()->id;
        $result->assertStatus(303);
        $this->assertStringEndsWith("/admin/deals/{$id}", $result->response()->getHeaderLine('Location'));
        $result->assertSessionHas('admin_result', [
            'message' => sprintf('특가를 만들었습니다: 테스트전자 테스트 RTX 5070 79,000원 (%s ~ %s).', str_replace('T', ' ', $form['starts_at']), str_replace('T', ' ', $form['ends_at'])),
            'details' => [],
        ]);
        $this->assertSame(1, $this->database->table('admin_action_logs')->where('action', 'deal.create')->countAllResults());
    }

    public function test_bad_input_is_shown_again_with_reasons_and_kept_values(): void
    {
        $this->loginAs('operator');

        $result = $this->postWithCsrf('/admin/deals', $this->form(['deal_price' => '120,000']));

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('정가(100,000원)보다 낮게', $body);
        $this->assertStringContainsString('value="120,000"', $body);
        $this->assertStringContainsString('테스트전자 테스트 RTX 5070', $body);
        $this->assertSame(0, $this->database->table('special_deals')->countAllResults());
    }

    /** 칸 이름을 deal_price[]처럼 바꿔 보내도 서버 오류가 아니라 칸별 안내 (14단계) */
    public function test_array_input_is_rejected_like_an_empty_value(): void
    {
        $this->loginAs('operator');

        $this->postWithCsrf('/admin/deals', $this->form(['deal_price' => ['79000']]))->assertStatus(422);
        $this->postWithCsrf('/admin/deals', $this->form(['ends_at' => ['x' => '2026-12-31T00:00']]))->assertStatus(422);
        $this->assertSame(0, $this->database->table('special_deals')->countAllResults());
    }

    public function test_create_form_for_a_missing_product_is_not_found(): void
    {
        $this->loginAs('operator');
        $this->expectException(PageNotFoundException::class);

        $this->get('/admin/deals/new?product=999999');
    }

    // ----- 목록 -----

    public function test_list_filters_by_state_and_product_and_counts_sold(): void
    {
        $this->loginAs('viewer');
        $active   = $this->deal(-1, 24);
        $ended    = $this->deal(-72, -48);
        $other    = $this->product('테스트 RTX 5080');
        $upcoming = $this->deal(48, 72, 79000, $other);

        $this->assertSame([$active, $ended, $upcoming], $this->listed());
        $this->assertSame([$active], $this->listed('?state=active'));
        $this->assertSame([$upcoming], $this->listed('?state=upcoming'));
        $this->assertSame([$ended], $this->listed('?state=ended'));
        $this->assertSame([$upcoming], $this->listed("?product={$other}"));

        // 팔린 수 = 이 특가로 결제까지 끝난 선점 (주문서에서 잡는 중인 것은 세지 않는다)
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '구매자', 'created_at' => $now, 'updated_at' => $now]);
        $memberId = (int) $this->database->insertID();
        $this->database->table('stock_reservations')->insert([
            'member_id' => $memberId, 'product_id' => $this->productId, 'quantity' => 1, 'deal_id' => $active,
            'status'    => 'consumed', 'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->assertMatchesRegularExpression('/data-deal="' . $active . '"[^>]*data-sold="1"/', $this->body($this->get('/admin/deals')));
    }

    // ----- 진행 중·예정 -----

    public function test_active_deal_locks_price_and_start_and_can_end_now(): void
    {
        $this->loginAs('operator');
        $id = $this->deal(-1, 24);

        $show = $this->body($this->get("/admin/deals/{$id}"));
        $this->assertMatchesRegularExpression('/name="deal_price"[^>]*disabled/', $show);
        $this->assertMatchesRegularExpression('/name="starts_at"[^>]*disabled/', $show);
        $this->assertStringContainsString('지금 끝내기', $show);
        $this->assertStringNotContainsString("/admin/deals/{$id}/cancel", $show);

        $result = $this->postWithCsrf("/admin/deals/{$id}/end");

        $result->assertStatus(303);
        $this->assertStringEndsWith("/admin/deals/{$id}", $result->response()->getHeaderLine('Location'));
        $this->assertLessThanOrEqual(date('Y-m-d H:i:s'), $this->row($id)['ends_at']);
        $this->assertSame([], service('specialDeals')->active([$this->productId]));
    }

    public function test_upcoming_deal_can_be_cancelled_but_not_ended(): void
    {
        $this->loginAs('operator');
        $id = $this->deal(48, 72);

        $refused = $this->postWithCsrf("/admin/deals/{$id}/end");
        $refused->assertStatus(422);
        $this->assertStringContainsString('취소하세요', $this->body($refused));

        $result = $this->postWithCsrf("/admin/deals/{$id}/cancel");

        $result->assertStatus(303);
        $this->assertStringEndsWith('/admin/deals', $result->response()->getHeaderLine('Location'));
        $this->assertNull($this->row($id));
    }

    public function test_upcoming_deal_update_saves_changes(): void
    {
        $this->loginAs('operator');
        $id   = $this->deal(48, 72);
        $deal = $this->row($id);

        $result = $this->postWithCsrf("/admin/deals/{$id}", [
            'deal_price' => '75000',
            'starts_at'  => str_replace(' ', 'T', substr($deal['starts_at'], 0, 16)),
            'ends_at'    => str_replace(' ', 'T', substr($deal['ends_at'], 0, 16)),
        ]);

        $result->assertStatus(303);
        $this->assertSame('75000', $this->row($id)['deal_price']);
    }

    // ----- 다른 화면과 이어지는 곳 -----

    public function test_product_page_links_to_its_deals(): void
    {
        $this->loginAs('operator');

        $body = $this->body($this->get("/admin/products/{$this->productId}"));

        $this->assertStringContainsString("/admin/deals?product={$this->productId}", $body);
        $this->assertStringContainsString("/admin/deals/new?product={$this->productId}", $body);
    }

    public function test_logs_page_names_deal_actions_and_the_product(): void
    {
        $adminId = $this->loginAs('owner');
        Services::dealCatalog(false)->create($adminId, $this->productId, $this->form());

        $body = $this->body($this->get('/admin/logs?action=deal.create'));

        $this->assertStringContainsString('특가 만들기', $body);
        $this->assertStringContainsString('테스트전자 테스트 RTX 5070', $body);
        $this->assertStringContainsString('특가 가격: 79,000원', $body);
    }
}
