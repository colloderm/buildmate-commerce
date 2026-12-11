<?php

namespace Tests\Feature\Admin;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\AdminPermissions;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 화면의 웹 경계 (4단계 Task 1). 로그인 규칙 자체는 Tests\Services\AdminAuthTest가 확인하고, 여기서는
 * - 비로그인·고객 쿠키만 있는 요청: GET은 관리자 로그인으로, POST는 401 (아무것도 실행되지 않음)
 * - 권한 없는 역할: 403 (viewer가 owner 전용 화면·POST에 접근)
 * - 로그인 화면: 성공 303, 실패·잠김 422 + 이유, 돌아갈 주소는 /admin 안쪽만
 * - 모든 /admin 경로에 권한 필터가 붙어 있는지 (빼먹으면 이 테스트가 실패)
 * 를 확인한다.
 */
final class AdminAccessTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const PASSWORD = 'admin-pass-1234';

    /** 로그인 없이 열리는 /admin 경로. 여기 말고는 전부 admin:권한 필터가 있어야 한다 */
    private const PUBLIC_ADMIN_ROUTES = ['admin/login', 'admin/logout'];

    private BaseConnection $database;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function createAdmin(string $role): int
    {
        return Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, self::PASSWORD);
    }

    /** 그 역할의 관리자로 로그인한 세션을 만든다 (로그인 화면 자체는 따로 테스트) */
    private function loginAs(string $role): void
    {
        $id = $this->createAdmin($role);
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()]);
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조로 바뀌어 있어 풀어서 비교한다
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 바뀌면 안 되는 일을 하는 POST 경로를 하나 만든다 (Task 1에는 권한이 필요한 POST 화면이 아직 없다) */
    private function withProbeRoute(): void
    {
        $this->withRoutes([
            ['POST', 'admin/probe', static fn () => 'changed', ['filter' => 'admin:admins.manage']],
        ]);
    }

    // ----- 로그인 안 한 요청 -----

    public function test_guest_is_sent_to_the_admin_login_with_a_return_path(): void
    {
        $result = $this->get('/admin');

        $result->assertRedirect();
        $location = $result->getRedirectUrl();
        $this->assertSame('/admin/login', parse_url($location, PHP_URL_PATH));
        $this->assertSame('return=%2Fadmin', parse_url($location, PHP_URL_QUERY));
    }

    public function test_customer_cookie_alone_does_not_open_the_admin(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => 'buyer@test.local', 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
            'name' => '고객', 'created_at' => $now, 'updated_at' => $now,
        ]);
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt('buyer@test.local', 'pass1234!'));

        $result = $this->get('/admin');

        $result->assertRedirect();
        $this->assertSame('/admin/login', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
    }

    public function test_guest_post_is_refused_with_401_and_nothing_runs(): void
    {
        $this->withProbeRoute();

        $result = $this->postWithCsrf('/admin/probe');

        $result->assertStatus(401);
        $this->assertStringNotContainsString('changed', (string) $result->getBody());
    }

    // ----- 역할별 권한 -----

    public function test_viewer_post_to_an_owner_action_is_refused_with_403(): void
    {
        $this->loginAs('viewer');
        $this->withProbeRoute();

        $result = $this->postWithCsrf('/admin/probe');

        $result->assertStatus(403);
        $this->assertStringNotContainsString('changed', (string) $result->getBody());
    }

    public function test_owner_post_passes_the_filter(): void
    {
        $this->loginAs('owner');
        $this->withProbeRoute();

        $result = $this->postWithCsrf('/admin/probe');

        $result->assertOK();
        $this->assertStringContainsString('changed', (string) $result->getBody());
    }

    /** 쪽이 있는 관리자 목록은 page가 아주 커도 오류 대신 빈 목록 (6단계 Task 7: 건너뛸 줄 수가 정수를 넘어 모두 500이었다) */
    public function test_lists_survive_a_huge_page_number(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '고객', 'created_at' => $now, 'updated_at' => $now]);
        $member = (int) $this->database->insertID();
        $this->loginAs('owner');

        foreach (['orders', 'products', 'deals', 'members', "members/{$member}", 'reviews', 'logs'] as $path) {
            foreach (['9223372036854775807', '99999999999999999999'] as $page) {
                $this->assertSame(200, $this->get("/admin/{$path}?page={$page}")->response()->getStatusCode(), "/admin/{$path}?page={$page}");
            }
        }
    }

    public function test_viewer_cannot_open_the_admin_accounts_page(): void
    {
        $this->loginAs('viewer');

        $this->get('/admin/admins')->assertStatus(403);
    }

    public function test_owner_sees_the_admin_accounts_page(): void
    {
        $this->loginAs('owner');
        $this->createAdmin('viewer');

        $result = $this->get('/admin/admins');

        $result->assertOK();
        $this->assertStringContainsString('viewer@test.local', $this->body($result));
    }

    public function test_menu_shows_only_what_the_role_may_open(): void
    {
        $this->loginAs('viewer');
        $viewerHome = $this->body($this->get('/admin'));
        $this->assertStringContainsString('viewer 관리자', $viewerHome);
        $this->assertStringNotContainsString('href="/admin/admins"', $viewerHome);

        $this->loginAs('owner');
        $this->assertStringContainsString('href="/admin/admins"', $this->body($this->get('/admin')));
    }

    // ----- 첫 화면 -----

    public function test_home_counts_items_waiting_for_shipment_and_low_stock_products(): void
    {
        $this->loginAs('viewer');
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '고객', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $memberId = (int) $this->database->insertID();
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $categoryId = (int) $this->database->insertID();

        $productIds = [];
        foreach ([[3, 'on_sale'], [5, 'on_sale'], [6, 'on_sale'], [0, 'stopped']] as [$stock, $status]) {
            $this->database->table('products')->insert([
                'category_id' => $categoryId, 'name' => "재고 {$stock}", 'brand' => '테스트', 'price' => 1000,
                'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $productIds[] = (int) $this->database->insertID();
        }

        $this->database->table('orders')->insert([
            'order_no' => 'BM-TEST-1', 'member_id' => $memberId, 'order_key' => str_repeat('a', 64),
            'items_total' => 3000, 'paid_total' => 3000, 'receiver_name' => '고객', 'receiver_phone' => '010-0000-0000',
            'address' => '서울', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $orderId = (int) $this->database->insertID();
        foreach (['paid', 'preparing', 'shipping'] as $status) {
            $this->database->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $productIds[0], 'product_name' => '재고 3', 'unit_price' => 1000,
                'quantity' => 1, 'line_total' => 1000, 'paid_amount' => 1000, 'status' => $status,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $body = $this->body($this->get('/admin'));

        // 배송 대기 = 결제완료 + 상품준비중 (배송중은 아님) → 2
        $this->assertMatchesRegularExpression('/data-count="awaiting-shipment"[^>]*>\s*2\s*</', $body);
        // 재고 5개 이하 = 판매 중인 상품 중 3개·5개 → 2 (6개, 판매 중지 상품은 아님)
        $this->assertMatchesRegularExpression('/data-count="low-stock"[^>]*>\s*2\s*</', $body);
    }

    // ----- 로그인 화면 -----

    public function test_login_form_is_public(): void
    {
        $result = $this->get('/admin/login');

        $result->assertOK();
        $this->assertStringContainsString('name="password"', (string) $result->getBody());
    }

    public function test_login_success_redirects_to_the_return_path_inside_admin(): void
    {
        $this->createAdmin('owner');

        $result = $this->postWithCsrf('/admin/login', [
            'email' => 'owner@test.local', 'password' => self::PASSWORD, 'return' => '/admin/admins',
        ]);

        $result->assertStatus(303);
        $this->assertSame('/admin/admins', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
        $this->assertNotNull(session('admin_id'));
    }

    public function test_login_ignores_a_return_path_outside_admin(): void
    {
        $this->createAdmin('owner');

        foreach (['//evil.example/admin', 'https://evil.example/', '/orders', '/admin\\@evil', '/administrator'] as $return) {
            $result = $this->postWithCsrf('/admin/login', [
                'email' => 'owner@test.local', 'password' => self::PASSWORD, 'return' => $return,
            ]);

            $location = $result->getRedirectUrl();
            $this->assertSame('/admin', parse_url($location, PHP_URL_PATH), $return);
            $this->assertSame(parse_url(site_url('/'), PHP_URL_HOST), parse_url($location, PHP_URL_HOST), $return);
        }
    }

    public function test_login_failure_shows_one_message_for_every_reason(): void
    {
        $this->createAdmin('owner');

        $result = $this->postWithCsrf('/admin/login', ['email' => 'owner@test.local', 'password' => 'wrong-password-1']);

        $result->assertStatus(422);
        $this->assertStringContainsString('이메일 또는 비밀번호가 맞지 않습니다', $this->body($result));
        $this->assertNull(session('admin_id'));
    }

    public function test_locked_admin_sees_the_lock_message(): void
    {
        $this->createAdmin('owner');
        for ($i = 0; $i < 5; $i++) {
            $this->postWithCsrf('/admin/login', ['email' => 'owner@test.local', 'password' => 'wrong-password-1']);
        }

        $result = $this->postWithCsrf('/admin/login', ['email' => 'owner@test.local', 'password' => self::PASSWORD]);

        $result->assertStatus(422);
        $this->assertStringContainsString('10분', $this->body($result));
        $this->assertNull(session('admin_id'));
    }

    public function test_logout_ends_the_session(): void
    {
        $this->loginAs('owner');

        $result = $this->postWithCsrf('/admin/logout');

        $result->assertStatus(303);
        $this->assertSame('/admin/login', parse_url($result->getRedirectUrl(), PHP_URL_PATH));
        $this->assertNull(session('admin_id'));
    }

    // ----- 권한을 빼먹은 경로 찾기 -----

    /**
     * 7단계 Task 3: 주소·폼 값 자리에 배열(?return[]=x)이 와도 500이 아니라 보통 화면이나 입력 거부로 끝난다.
     * 관리자 컨트롤러가 읽는 값 이름을 모두 배열로 보낸다 (공개 점검 스크립트가 /admin/login?return[]=x 500을 찾음)
     */
    private const ARRAY_KEYS = [
        'return', 'q', 'status', 'state', 'from', 'to', 'action', 'admin', 'kind', 'order_no', 'email', 'product', 'category',
        'stock', 'page', 'rating', 'reply', 'changed', 'unit', 'name', 'role', 'password', 'password_confirm', 'current',
        'is_active', 'amount', 'reason', 'delta', 'token', 'cancel', 'order_ids', 'product_id', 'restock', 'spec', 'consumers',
        'category_id', 'brand', 'price', 'description', 'deal_price', 'starts_at', 'ends_at',
        'left', 'right', 'base_watt', 'margin', 'suggest', 'enabled', 'message',
    ];

    public function test_array_values_never_cause_server_errors(): void
    {
        $arrays = array_fill_keys(self::ARRAY_KEYS, ['x']);

        $this->get('admin/login', $arrays)->assertStatus(200);
        $this->postWithCsrf('admin/login', $arrays)->assertStatus(422);

        $this->loginAs('owner');
        foreach (['admin', 'admin/orders', 'admin/orders/export', 'admin/products', 'admin/products/new', 'admin/products/import',
            'admin/deals', 'admin/deals/new', 'admin/members', 'admin/reviews', 'admin/rules', 'admin/rules/new', 'admin/logs',
            'admin/admins', 'admin/password', 'admin/api/stats/sales'] as $path) {
            $this->assertLessThan(500, $this->statusOf(fn () => $this->get($path, $arrays)), "GET /{$path}");
        }
        foreach (['admin/admins', 'admin/orders/advance', 'admin/products', 'admin/products/import/confirm', 'admin/deals',
            'admin/rules', 'admin/password'] as $path) {
            $this->assertLessThan(500, $this->statusOf(fn () => $this->postWithCsrf($path, $arrays)), "POST /{$path}");
        }
    }

    /** 응답 코드. 테스트 환경에서는 404가 예외로 올라오므로 404로 바꿔 센다 (개발·운영에서는 404 화면) */
    private function statusOf(callable $request): int
    {
        try {
            return $request()->response()->getStatusCode();
        } catch (PageNotFoundException) {
            return 404;
        }
    }

    public function test_every_admin_route_has_a_known_permission_filter(): void
    {
        $routes = service('routes');
        $routes->loadRoutes();
        $checked = 0;

        foreach (['GET', 'POST'] as $verb) {
            foreach (array_keys($routes->getRoutes($verb)) as $from) {
                if ($from !== 'admin' && ! str_starts_with($from, 'admin/')) {
                    continue;
                }
                $checked++;

                if (in_array($from, self::PUBLIC_ADMIN_ROUTES, true)) {
                    continue;
                }

                $permissions = array_values(array_filter(array_map(
                    static fn (string $filter) => str_starts_with($filter, 'admin:') ? substr($filter, 6) : null,
                    $routes->getFiltersForRoute($from, $verb),
                )));
                $this->assertCount(1, $permissions, "{$verb} /{$from}에 admin:권한 필터가 없다");
                $this->assertContains($permissions[0], AdminPermissions::names(), "{$verb} /{$from}의 권한 이름이 표에 없다");
            }
        }

        // 경로를 하나도 못 읽었으면 이 테스트는 아무것도 확인하지 않은 것이다 (login GET·POST, logout, 첫 화면, 계정 목록)
        $this->assertGreaterThanOrEqual(5, $checked);
    }
}
