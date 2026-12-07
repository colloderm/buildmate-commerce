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
 * 관리자 스펙 입력 화면 (5단계 Task 2). 구현보다 먼저 썼다.
 * 값 검사·로그 값은 서비스 테스트(ProductSpecsTest, ProductCatalogSpecsTest)가 보고, 여기서는 화면 경계를 본다:
 * - 수정 화면에 상품 카테고리의 스펙 칸(목록 상자·체크 상자·숫자 + 단위), 등록 화면에는 없음
 * - POST /admin/products/{id}/specs: 성공 303 + 결과 안내, 틀린 값 422 + 칸 아래 이유 + 입력값 유지, 아무것도 안 바뀜
 * - 체크를 모두 끄면 그 항목 값이 지워진다 (브라우저는 끈 체크 상자를 보내지 않으므로 화면이 "빈 값"으로 채움)
 * - viewer: 잠긴 칸으로 읽기만, POST 403
 * - 작업 로그 화면에 "스펙 수정"과 "항목: 전 → 후"
 */
final class AdminProductSpecsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $gpu;
    private int $productId;
    /** @var array<string, int> 선택지 이름 => 번호 */
    private array $option = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->gpu = (int) $this->database->insertID();
        $this->attribute('gpu.chipset', '칩셋', 'option', 1, ['RTX 4060', 'RTX 4070']);
        $this->attribute('gpu.ports', '출력 단자', 'option', 2, ['HDMI', 'DP'], multiple: true);
        $this->attribute('gpu.length', '길이', 'number', 3, unit: 'mm');

        $this->database->table('products')->insert([
            'category_id' => $this->gpu, 'name' => '테스트 RTX 4070', 'brand' => '테스트전자', 'price' => 100000,
            'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->productId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    /** @param list<string> $options */
    private function attribute(string $code, string $name, string $type, int $order, array $options = [], bool $multiple = false, ?string $unit = null): void
    {
        $this->database->table('spec_attributes')->insert([
            'category_id' => $this->gpu, 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
            'is_multiple' => (int) $multiple, 'is_filterable' => 1, 'sort_order' => $order,
        ]);
        $attributeId = (int) $this->database->insertID();
        foreach ($options as $i => $option) {
            $this->database->table('spec_options')->insert(['attribute_id' => $attributeId, 'name' => $option, 'sort_order' => $i + 1]);
            $this->option[$option] = (int) $this->database->insertID();
        }
    }

    private function loginAs(string $role): void
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()]);
    }

    private function postSpecs(array $spec): TestResponse
    {
        return $this->post("/admin/products/{$this->productId}/specs", ['spec' => $spec, 'csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function values(): array
    {
        return Services::productSpecs(false)->of([$this->productId])[$this->productId] ?? [];
    }

    private function full(array $override = []): array
    {
        return $override + [
            'gpu.chipset' => (string) $this->option['RTX 4070'],
            'gpu.ports'   => [(string) $this->option['HDMI'], (string) $this->option['DP']],
            'gpu.length'  => '305',
        ];
    }

    // ----- 화면 -----

    public function test_edit_page_shows_spec_fields_of_the_product_category(): void
    {
        $this->loginAs('operator');

        $body = $this->body($this->get("/admin/products/{$this->productId}"));

        $this->assertStringContainsString("action=\"/admin/products/{$this->productId}/specs\"", $body);
        $this->assertStringContainsString('name="spec[gpu.chipset]"', $body);
        $this->assertStringContainsString('name="spec[gpu.ports][]"', $body);
        $this->assertStringContainsString('name="spec[gpu.length]"', $body);
        $this->assertStringContainsString('RTX 4070', $body);
        $this->assertStringContainsString('mm', $body);

        $this->assertStringNotContainsString('name="spec[', $this->body($this->get('/admin/products/new')));
    }

    public function test_saving_specs_redirects_with_a_result_and_shows_saved_values(): void
    {
        $this->loginAs('operator');

        $result = $this->postSpecs($this->full());

        $result->assertStatus(303);
        $result->assertRedirectTo("/admin/products/{$this->productId}");
        // 결과 안내는 세션 flash (테스트 세션은 다음 요청으로 이어지지 않아 세션 값으로 본다, AdminProductsTest와 같게)
        $result->assertSessionHas('admin_result', ['message' => '스펙을 저장했습니다.', 'details' => []]);
        $this->assertSame([
            'gpu.chipset' => $this->option['RTX 4070'],
            'gpu.ports'   => [$this->option['HDMI'], $this->option['DP']],
            'gpu.length'  => 305,
        ], $this->values());

        $edit = $this->body($this->get("/admin/products/{$this->productId}"));
        $this->assertMatchesRegularExpression('/value="' . $this->option['RTX 4070'] . '"\s+selected/', $edit);
        $this->assertMatchesRegularExpression('/name="spec\[gpu\.length\]"[^>]*value="305"/', $edit);
    }

    public function test_saving_the_same_specs_says_nothing_changed(): void
    {
        $this->loginAs('operator');
        $this->postSpecs($this->full())->assertStatus(303);

        $result = $this->postSpecs($this->full());

        $result->assertStatus(303);
        $result->assertSessionHas('admin_result', ['message' => '바뀐 스펙이 없습니다.', 'details' => []]);
        $this->assertSame(1, $this->database->table('admin_action_logs')->where('action', 'product.specs')->countAllResults());
    }

    public function test_unchecking_every_box_clears_that_attribute(): void
    {
        $this->loginAs('operator');
        $this->postSpecs($this->full())->assertStatus(303);

        $fields = $this->full();
        unset($fields['gpu.ports']);   // 브라우저는 꺼진 체크 상자를 아예 보내지 않는다
        $this->postSpecs($fields)->assertStatus(303);

        $this->assertArrayNotHasKey('gpu.ports', $this->values());
    }

    public function test_bad_value_is_422_with_the_reason_and_typed_values_and_nothing_changes(): void
    {
        $this->loginAs('operator');

        $result = $this->postSpecs($this->full(['gpu.length' => '305mm']));

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('0 이상 1,000,000 이하 정수로 적어 주세요', $body);
        $this->assertMatchesRegularExpression('/name="spec\[gpu\.length\]"[^>]*value="305mm"/', $body);   // 고칠 수 있게 입력 그대로
        $this->assertMatchesRegularExpression('/value="' . $this->option['RTX 4070'] . '"\s+selected/', $body);
        $this->assertSame([], $this->values());
        $this->assertSame(0, $this->database->table('admin_action_logs')->where('action', 'product.specs')->countAllResults());
    }

    public function test_viewer_sees_locked_fields_and_post_is_403(): void
    {
        $this->loginAs('viewer');

        $edit = $this->body($this->get("/admin/products/{$this->productId}"));
        $this->assertStringContainsString('name="spec[gpu.length]"', $edit);
        $this->assertMatchesRegularExpression('/<fieldset class="spec-fields" disabled>/', $edit);
        $this->assertStringNotContainsString('스펙 저장</button>', $edit);

        $this->postSpecs($this->full())->assertStatus(403);
        $this->assertSame([], $this->values());
    }

    public function test_specs_for_unknown_product_is_404(): void
    {
        $this->loginAs('operator');
        $this->expectException(PageNotFoundException::class);

        $this->post('/admin/products/999999/specs', ['spec' => [], 'csrf_test_name' => service('security')->getHash()]);
    }

    public function test_log_page_shows_spec_changes_in_plain_words(): void
    {
        $this->loginAs('owner');
        $this->postSpecs($this->full())->assertStatus(303);
        $this->postSpecs($this->full(['gpu.length' => '300']))->assertStatus(303);

        $body = $this->body($this->get('/admin/logs'));

        $this->assertStringContainsString('스펙 수정', $body);
        $this->assertStringContainsString('테스트전자 테스트 RTX 4070', $body);
        $this->assertStringContainsString('출력 단자: (없음) → HDMI, DP', $body);
        $this->assertStringContainsString('길이: 305mm → 300mm', $body);
    }
}
