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
use Tests\Support\ResetTables;

/**
 * 관리자 상품 화면 (4단계 Task 5): 목록·검색, 등록, 수정. 구현보다 먼저 썼다.
 * 검사 규칙·로그 값은 서비스 테스트(ProductCatalogTest)가 보고, 여기서는 화면 경계를 본다:
 * - viewer: 목록·수정 화면은 읽기만(등록 링크·저장 버튼 없음), POST·등록 화면은 403, 아무것도 안 바뀜
 * - 등록·수정 성공은 303 + 결과 안내, 틀린 입력은 422 + 칸별 이유 + 입력값 유지
 * - 목록 검색(카테고리·판매 상태·이름/브랜드), 재고 적음(판매 중 + 5개 이하), 첫 화면 숫자 → 재고 적음 목록
 * - 작업 로그 화면에 "상품 수정", 사람 말로 바꾼 값(가격 원, 판매중 → 숨김), 대상 "브랜드 이름"
 */
final class AdminProductsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    /** @var array<string, int> slug => 카테고리 번호 */
    private array $categories = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        foreach (['gpu' => '그래픽카드', 'memory' => '메모리'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->categories[$slug] = (int) $this->database->insertID();
        }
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
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()] + $extraSession);

        return $id;
    }

    /** 표에 직접 넣는 상품 (화면을 거치지 않는 준비용) */
    private function product(string $name, int $stock = 10, string $status = 'on_sale', string $category = 'gpu', string $brand = '테스트전자'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categories[$category], 'name' => $name, 'brand' => $brand, 'price' => 100000,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function form(array $override = []): array
    {
        return $override + [
            'category_id' => (string) $this->categories['gpu'], 'name' => '테스트 RTX 5070', 'brand' => '테스트전자',
            'price' => '799000', 'status' => 'on_sale', 'description' => '시뮬레이션 상품',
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

    private function row(int $id): array
    {
        return $this->database->table('products')->where('id', $id)->get()->getRowArray();
    }

    /** 목록 화면에 나온 상품 이름들 (줄마다 data-product="이름"), 정렬해서 */
    private function listed(string $query): array
    {
        preg_match_all('/data-product="([^"]+)"/', $this->body($this->get('/admin/products' . $query)), $m);
        sort($m[1]);

        return $m[1];
    }

    // ----- 권한 -----

    public function test_viewer_reads_but_cannot_create_or_save(): void
    {
        $this->loginAs('viewer');
        $id = $this->product('테스트 RTX 4060');

        $list = $this->body($this->get('/admin/products'));
        $this->assertStringContainsString('테스트 RTX 4060', $list);
        $this->assertStringNotContainsString('href="/admin/products/new"', $list);

        $edit = $this->body($this->get("/admin/products/{$id}"));
        $this->assertStringContainsString('테스트 RTX 4060', $edit);
        $this->assertStringNotContainsString('>저장</button>', $edit);
        $this->assertStringContainsString('조회 전용', $edit);

        $this->get('/admin/products/new')->assertStatus(403);
        $this->postWithCsrf('/admin/products', $this->form())->assertStatus(403);
        $this->postWithCsrf("/admin/products/{$id}", $this->form(['name' => '몰래 바꾼 이름']))->assertStatus(403);

        $this->assertSame('테스트 RTX 4060', $this->row($id)['name']);
        $this->assertSame(1, $this->database->table('products')->countAllResults());
        $this->assertSame(0, $this->database->table('admin_action_logs')->like('action', 'product.', 'after')->countAllResults());
    }

    // ----- 등록 -----

    public function test_create_redirects_to_the_new_product_with_a_result(): void
    {
        $this->loginAs('operator');
        $this->assertStringContainsString('name="name"', $this->body($this->get('/admin/products/new')));

        $result = $this->postWithCsrf('/admin/products', $this->form());

        $id = (int) $this->database->table('products')->select('id')->where('name', '테스트 RTX 5070')->get()->getRow()->id;
        $result->assertStatus(303);
        $this->assertStringEndsWith("/admin/products/{$id}", $result->response()->getHeaderLine('Location'));
        $result->assertSessionHas('admin_result', [
            'message' => '상품을 등록했습니다: 테스트전자 테스트 RTX 5070. 재고 0개로 시작합니다. 스펙은 아래 스펙 칸에서 입력하세요.', 'details' => [],
        ]);
        $this->assertSame(1, $this->database->table('admin_action_logs')->where('action', 'product.create')->countAllResults());
    }

    public function test_result_is_shown_on_the_edit_page(): void
    {
        $this->loginAs('operator', ['admin_result' => ['message' => '저장했습니다.', 'details' => []]]);
        $id = $this->product('테스트 RTX 5070');

        $this->assertStringContainsString('저장했습니다.', $this->body($this->get("/admin/products/{$id}")));
    }

    public function test_bad_input_is_shown_again_with_reasons_and_kept_values(): void
    {
        $this->loginAs('operator');

        $result = $this->postWithCsrf('/admin/products', $this->form(['price' => '1,000', 'brand' => '']));

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('쉼표 없이 숫자로만', $body);
        $this->assertStringContainsString('브랜드는 1~50자', $body);
        $this->assertStringContainsString('value="테스트 RTX 5070"', $body);   // 맞게 쓴 칸은 남겨 둔다
        $this->assertStringContainsString('value="1,000"', $body);           // 틀린 칸도 고칠 수 있게 그대로
        $this->assertSame(0, $this->database->table('products')->countAllResults());
    }

    public function test_duplicate_brand_and_name_is_shown_as_a_reason(): void
    {
        $this->loginAs('operator');
        $this->product('테스트 RTX 5070', 0, 'hidden');

        $result = $this->postWithCsrf('/admin/products', $this->form());

        $result->assertStatus(422);
        $this->assertStringContainsString('같은 이름의 상품이 이미 있습니다', $this->body($result));
    }

    // ----- 수정 -----

    public function test_update_saves_and_reports_with_stock_shown_read_only(): void
    {
        $this->loginAs('operator');
        $id = $this->product('테스트 RTX 5070', 4);

        $edit = $this->body($this->get("/admin/products/{$id}"));
        $this->assertStringContainsString('4개', $edit);
        $this->assertStringNotContainsString('name="stock"', $edit);   // 재고는 이 폼으로 바꾸지 않는다

        $result = $this->postWithCsrf("/admin/products/{$id}", $this->form(['price' => '749000', 'status' => 'hidden']));

        $result->assertStatus(303);
        $this->assertStringEndsWith("/admin/products/{$id}", $result->response()->getHeaderLine('Location'));
        $result->assertSessionHas('admin_result', ['message' => '저장했습니다.', 'details' => []]);
        $row = $this->row($id);
        $this->assertSame([749000, 'hidden', 4], [(int) $row['price'], $row['status'], (int) $row['stock']]);
    }

    public function test_saving_without_changes_says_so(): void
    {
        $this->loginAs('operator');
        $id = $this->product('테스트 RTX 5070');
        $this->database->table('products')->where('id', $id)->update(['price' => 799000, 'description' => '시뮬레이션 상품']);

        $result = $this->postWithCsrf("/admin/products/{$id}", $this->form());

        $result->assertSessionHas('admin_result', ['message' => '바뀐 내용이 없습니다.', 'details' => []]);
        $this->assertSame(0, $this->database->table('admin_action_logs')->where('action', 'product.update')->countAllResults());
    }

    public function test_bad_update_is_422_and_nothing_changes(): void
    {
        $this->loginAs('operator');
        $id = $this->product('테스트 RTX 5070');

        $result = $this->postWithCsrf("/admin/products/{$id}", $this->form(['name' => '', 'price' => '5']));

        $result->assertStatus(422);
        $this->assertStringContainsString('상품명은 1~200자', $this->body($result));
        $this->assertSame([100000, '테스트 RTX 5070'], [(int) $this->row($id)['price'], $this->row($id)['name']]);
    }

    public function test_unknown_product_is_404(): void
    {
        $this->loginAs('operator');

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/products/999999');
    }

    // ----- 목록 -----

    public function test_list_filters_by_category_status_and_name_or_brand(): void
    {
        $this->loginAs('viewer');
        $this->product('RTX 4060 Ti', 10, 'on_sale', 'gpu', '기가바이트');
        $this->product('RX 7600', 10, 'hidden', 'gpu', '사파이어');
        $this->product('DDR5 16GB', 10, 'on_sale', 'memory', '삼성전자');

        $this->assertSame(['DDR5 16GB', 'RTX 4060 Ti', 'RX 7600'], $this->listed(''));
        $this->assertSame(['RTX 4060 Ti', 'RX 7600'], $this->listed('?category=' . $this->categories['gpu']));
        $this->assertSame(['RX 7600'], $this->listed('?status=hidden'));
        $this->assertSame(['RTX 4060 Ti'], $this->listed('?q=4060'));
        $this->assertSame(['DDR5 16GB'], $this->listed('?q=' . rawurlencode('삼성')));   // 브랜드로도 찾는다
        $this->assertSame([], $this->listed('?q=' . rawurlencode('%')));               // % 는 글자 그대로 (전체 일치가 아님)
    }

    public function test_low_stock_list_matches_the_home_count(): void
    {
        $this->loginAs('viewer');
        $this->product('재고 3', 3);
        $this->product('재고 0', 0);
        $this->product('재고 6', 6);
        $this->product('숨긴 재고 1', 1, 'hidden');

        $this->assertStringContainsString('href="/admin/products?stock=low"', $this->body($this->get('/admin')));

        $list = $this->body($this->get('/admin/products?stock=low'));
        preg_match_all('/data-product="([^"]+)"/', $list, $m);
        sort($m[1]);
        $this->assertSame(['재고 0', '재고 3'], $m[1]);   // 판매 중 + 5개 이하 (첫 화면 숫자와 같은 조건)
        $this->assertStringContainsString('품절', $list);
        $this->assertStringContainsString('재고 적음', $list);
    }

    // ----- 작업 로그 화면 -----

    public function test_log_page_shows_product_changes_in_plain_words(): void
    {
        $this->loginAs('owner');
        $id = $this->product('테스트 RTX 5070');
        $this->database->table('products')->where('id', $id)->update(['price' => 799000, 'description' => '시뮬레이션 상품']);
        $this->postWithCsrf("/admin/products/{$id}", $this->form(['price' => '749000', 'status' => 'hidden']))->assertStatus(303);

        $body = $this->body($this->get('/admin/logs'));

        $this->assertStringContainsString('상품 수정', $body);
        $this->assertStringContainsString('테스트전자 테스트 RTX 5070', $body);
        $this->assertStringContainsString('가격: 799,000원 → 749,000원', $body);
        $this->assertStringContainsString('상태: 판매중 → 숨김', $body);
    }

    // ----- 재고 증감 (Task 6). 규칙·동시성은 StockAdjustmentTest, 여기서는 화면 경계 -----

    public function test_stock_form_is_only_for_managers_and_viewer_post_is_403(): void
    {
        $id = $this->product('테스트 RTX 5070', 4);

        $this->loginAs('viewer');
        $this->assertStringNotContainsString("action=\"/admin/products/{$id}/stock\"", $this->body($this->get("/admin/products/{$id}")));
        $this->postWithCsrf("/admin/products/{$id}/stock", ['delta' => '+5', 'reason' => '몰래'])->assertStatus(403);
        $this->assertSame(4, (int) $this->row($id)['stock']);
        $this->assertSame(0, $this->database->table('admin_action_logs')->where('action', 'product.stock')->countAllResults());

        $this->loginAs('operator');
        $edit = $this->body($this->get("/admin/products/{$id}"));
        $this->assertStringContainsString("action=\"/admin/products/{$id}/stock\"", $edit);
        $this->assertStringContainsString('name="delta"', $edit);
        $this->assertStringContainsString('name="reason"', $edit);
    }

    public function test_stock_change_redirects_with_before_and_after(): void
    {
        $this->loginAs('operator');
        $id = $this->product('테스트 RTX 5070', 4);

        $result = $this->postWithCsrf("/admin/products/{$id}/stock", ['delta' => '+5', 'reason' => '입고']);

        $result->assertStatus(303);
        $this->assertStringEndsWith("/admin/products/{$id}", $result->response()->getHeaderLine('Location'));
        $result->assertSessionHas('admin_result', ['message' => '재고를 바꿨습니다: 4개 → 9개 (+5)', 'details' => []]);
        $this->assertSame(9, (int) $this->row($id)['stock']);
    }

    public function test_rejected_stock_change_is_422_with_the_reason_and_typed_values(): void
    {
        $this->loginAs('operator');
        $id = $this->product('테스트 RTX 5070', 4);

        $result = $this->postWithCsrf("/admin/products/{$id}/stock", ['delta' => '-10', 'reason' => '파손']);

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('지금 재고(4개)보다 많이 뺄 수 없습니다', $body);
        $this->assertStringContainsString('value="-10"', $body);           // 입력한 값을 그대로 두어 고치기 쉽게
        $this->assertStringContainsString('value="파손"', $body);
        $this->assertStringContainsString('value="테스트 RTX 5070"', $body);   // 상품 폼은 저장된 값 그대로
        $this->assertSame(4, (int) $this->row($id)['stock']);
    }

    public function test_stock_change_for_unknown_product_is_404(): void
    {
        $this->loginAs('operator');

        $this->expectException(PageNotFoundException::class);
        $this->postWithCsrf('/admin/products/999999/stock', ['delta' => '+1', 'reason' => '입고']);
    }

    public function test_log_page_shows_stock_changes_in_plain_words(): void
    {
        $this->loginAs('owner');
        $id = $this->product('테스트 RTX 5070', 4);
        $this->postWithCsrf("/admin/products/{$id}/stock", ['delta' => '+5', 'reason' => '입고'])->assertStatus(303);

        $body = $this->body($this->get('/admin/logs'));

        $this->assertStringContainsString('재고 변경', $body);
        $this->assertStringContainsString('테스트전자 테스트 RTX 5070', $body);
        $this->assertStringContainsString('재고: 4개 → 9개', $body);
        $this->assertStringContainsString('사유: 입고', $body);
    }
}
