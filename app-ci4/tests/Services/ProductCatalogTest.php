<?php

namespace Tests\Services;

use App\Services\ProductCatalog;
use App\Services\ProductRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 상품 등록·수정 규칙 (4단계 Task 5). 구현보다 먼저 썼다.
 * - 입력 검사: 칸마다 이유(빈 이름, 가격 0 이하·1억 초과·숫자 아님, 없는 카테고리, 모르는 판매 상태, 긴 설명)
 * - (브랜드, 이름) 중복: 대소문자만 달라도, 숨긴 상품과 겹쳐도 거부 (DB UNIQUE가 막고 안내로 바꿈)
 * - 작업 로그: 등록은 전체 값, 수정은 바뀐 칸만, 바뀐 것이 없으면 로그도 없음, 거부되면 아무것도 안 바뀜
 * - 새 상품 재고는 0, 수정은 재고를 건드리지 않음 (재고는 Task 6 증감으로만)
 */
final class ProductCatalogTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductCatalog $catalog;
    private int $adminId;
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
        $this->adminId = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->catalog = Services::productCatalog(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 화면 폼에서 오는 모양 그대로 (모두 글자) */
    private function input(array $override = []): array
    {
        return $override + [
            'category_id' => (string) $this->categories['gpu'],
            'name'        => '  테스트 RTX 5070  ',
            'brand'       => ' 테스트전자 ',
            'price'       => '799000',
            'status'      => 'on_sale',
            'description' => '시뮬레이션 상품 설명',
        ];
    }

    /** @return array<string, string> 거부된 칸 => 이유 */
    private function errorsOf(callable $work): array
    {
        try {
            $work();
        } catch (ProductRejected $e) {
            return $e->errors;
        }
        $this->fail('ProductRejected가 나야 함');
    }

    private function logs(string $action): array
    {
        return array_map(static fn (array $row): array => [
            'admin_id'  => (int) $row['admin_id'],
            'target_id' => (int) $row['target_id'],
            'before'    => $row['before_data'] === null ? null : json_decode($row['before_data'], true),
            'after'     => $row['after_data'] === null ? null : json_decode($row['after_data'], true),
        ], $this->database->table('admin_action_logs')->where('action', $action)->orderBy('id')->get()->getResultArray());
    }

    // ----- 등록 -----

    public function test_create_trims_input_starts_with_zero_stock_and_logs_all_values(): void
    {
        $id = $this->catalog->create($this->adminId, $this->input());

        $row = $this->database->table('products')->where('id', $id)->get()->getRowArray();
        $this->assertSame(['테스트 RTX 5070', '테스트전자', 799000, 0, 'on_sale', $this->categories['gpu']],
            [$row['name'], $row['brand'], (int) $row['price'], (int) $row['stock'], $row['status'], (int) $row['category_id']]);

        $logs = $this->logs('product.create');
        $this->assertCount(1, $logs);
        $this->assertSame([$this->adminId, $id, null], [$logs[0]['admin_id'], $logs[0]['target_id'], $logs[0]['before']]);
        // 카테고리는 그때의 이름으로 남긴다 (번호보다 읽기 쉽고, 나중에 카테고리 이름이 바뀌어도 당시 기록 그대로)
        $this->assertSame([
            'brand' => '테스트전자', 'category' => '그래픽카드', 'description' => '시뮬레이션 상품 설명',
            'name' => '테스트 RTX 5070', 'price' => 799000, 'status' => 'on_sale',
        ], self::sorted($logs[0]['after']));
    }

    public function test_create_rejects_each_bad_field_with_a_reason_and_changes_nothing(): void
    {
        $errors = $this->errorsOf(fn () => $this->catalog->create($this->adminId, $this->input([
            'category_id' => '999999', 'name' => '   ', 'brand' => str_repeat('가', 51), 'price' => '0',
            'status' => 'sold_out', 'description' => str_repeat('a', 5001),
        ])));

        $this->assertSame(['brand', 'category_id', 'description', 'name', 'price', 'status'], array_keys(self::sorted($errors)));
        $this->assertSame(0, $this->database->table('products')->countAllResults());
        $this->assertSame([], $this->logs('product.create'));
    }

    public function test_price_must_be_a_whole_number_between_1_and_100_million(): void
    {
        foreach (['-1', '1.5', '1,000', 'abc', '', '100000001'] as $bad) {
            $this->assertArrayHasKey('price', $this->errorsOf(fn () => $this->catalog->create($this->adminId, $this->input(['price' => $bad]))), "가격 {$bad}");
        }
        $this->assertGreaterThan(0, $this->catalog->create($this->adminId, $this->input(['price' => '100000000'])));
    }

    public function test_same_brand_and_name_is_rejected_even_with_other_case_or_hidden(): void
    {
        $this->catalog->create($this->adminId, $this->input(['status' => 'hidden']));

        $errors = $this->errorsOf(fn () => $this->catalog->create($this->adminId, $this->input(['name' => '테스트 rtx 5070'])));

        $this->assertSame(['name'], array_keys($errors));
        $this->assertStringContainsString('이미 있습니다', $errors['name']);
        $this->assertSame(1, $this->database->table('products')->countAllResults());
        $this->assertCount(1, $this->logs('product.create'));   // 거부된 등록은 로그도 없다
    }

    public function test_same_name_with_another_brand_is_fine(): void
    {
        $this->catalog->create($this->adminId, $this->input());
        $this->catalog->create($this->adminId, $this->input(['brand' => '다른전자']));

        $this->assertSame(2, $this->database->table('products')->countAllResults());
    }

    // ----- 수정 -----

    public function test_update_logs_only_changed_fields(): void
    {
        $id = $this->catalog->create($this->adminId, $this->input());

        $this->catalog->update($this->adminId, $id, $this->input([
            'category_id' => (string) $this->categories['memory'], 'price' => '749000', 'status' => 'hidden',
        ]));

        $row = $this->database->table('products')->where('id', $id)->get()->getRowArray();
        $this->assertSame([749000, 'hidden', $this->categories['memory']], [(int) $row['price'], $row['status'], (int) $row['category_id']]);
        $logs = $this->logs('product.update');
        $this->assertCount(1, $logs);
        $this->assertSame(['category' => '그래픽카드', 'price' => 799000, 'status' => 'on_sale'], self::sorted($logs[0]['before']));
        $this->assertSame(['category' => '메모리', 'price' => 749000, 'status' => 'hidden'], self::sorted($logs[0]['after']));
    }

    public function test_update_without_changes_writes_no_log(): void
    {
        $id     = $this->catalog->create($this->adminId, $this->input());
        $before = $this->database->table('products')->select('updated_at')->where('id', $id)->get()->getRow()->updated_at;

        $this->catalog->update($this->adminId, $id, $this->input());   // 앞뒤 공백까지 같은 입력 = 같은 값

        $this->assertSame([], $this->logs('product.update'));
        $this->assertSame($before, $this->database->table('products')->select('updated_at')->where('id', $id)->get()->getRow()->updated_at);
    }

    public function test_update_does_not_touch_stock(): void
    {
        $id = $this->catalog->create($this->adminId, $this->input());
        $this->database->table('products')->where('id', $id)->update(['stock' => 7]);   // Task 6 재고 증감 흉내

        $this->catalog->update($this->adminId, $id, $this->input(['price' => '700000', 'stock' => '999']));

        $this->assertSame(7, (int) $this->database->table('products')->select('stock')->where('id', $id)->get()->getRow()->stock);
    }

    public function test_update_to_an_existing_brand_and_name_is_rejected(): void
    {
        $this->catalog->create($this->adminId, $this->input());
        $other = $this->catalog->create($this->adminId, $this->input(['name' => '테스트 RTX 5080']));

        $errors = $this->errorsOf(fn () => $this->catalog->update($this->adminId, $other, $this->input(['price' => '1'])));

        $this->assertSame(['name'], array_keys($errors));
        $row = $this->database->table('products')->where('id', $other)->get()->getRowArray();
        $this->assertSame(['테스트 RTX 5080', 799000], [$row['name'], (int) $row['price']]);   // 가격도 안 바뀜
        $this->assertSame([], $this->logs('product.update'));
    }

    public function test_price_change_keeps_existing_order_amounts(): void
    {
        $id  = $this->catalog->create($this->adminId, $this->input());
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert(['email' => 'b@test.local', 'password_hash' => 'x', 'name' => '구매자', 'created_at' => $now, 'updated_at' => $now]);
        $memberId = (int) $this->database->insertID();
        $this->database->table('orders')->insert([
            'order_no' => 'BM20261204-AAAAAA', 'member_id' => $memberId, 'order_key' => str_repeat('a', 64), 'items_total' => 799000,
            'points_used' => 0, 'paid_total' => 799000, 'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000',
            'address' => '가상시 (시뮬레이션)', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->database->table('order_items')->insert([
            'order_id' => (int) $this->database->insertID(), 'product_id' => $id, 'product_name' => '테스트 RTX 5070', 'unit_price' => 799000,
            'quantity' => 1, 'line_total' => 799000, 'points_used' => 0, 'paid_amount' => 799000, 'status' => 'paid',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->catalog->update($this->adminId, $id, $this->input(['price' => '500000', 'name' => '테스트 RTX 5070 리뉴얼']));

        $item = $this->database->table('order_items')->where('product_id', $id)->get()->getRowArray();
        $this->assertSame(['테스트 RTX 5070', 799000, 799000], [$item['product_name'], (int) $item['unit_price'], (int) $item['paid_amount']]);
    }

    private static function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
