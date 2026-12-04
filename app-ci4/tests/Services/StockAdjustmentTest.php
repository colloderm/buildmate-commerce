<?php

namespace Tests\Services;

use App\Services\ProductRejected;
use App\Services\StockAdjustment;
use App\Services\StockReservation;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 재고 증감 규칙 (4단계 Task 6). 구현보다 먼저 썼다.
 * - 재고는 변화량(+5, -3)과 사유로만 바꾼다. DB가 "지금 값"에 더하므로 그사이 주문서가 잡은 선점을 덮어쓰지 않는다
 * - 빼기는 지금 재고까지만 (0 밑으로 안 내려감). 거부되면 재고·로그 그대로
 * - 변화량은 0이 아닌 정수, 최대 ±10,000 / 사유는 필수 200자까지
 * - 작업 로그 product.stock: 전후 재고와 사유 (같은 트랜잭션)
 */
final class StockAdjustmentTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private StockAdjustment $stock;
    private int $adminId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->categoryId = (int) $this->database->insertID();
        $this->adminId    = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->stock      = Services::stockAdjustment(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function product(int $stock, string $status = 'on_sale'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => "재고 {$stock}개 상품 " . uniqid(), 'brand' => '테스트', 'price' => 100000,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function stockOf(int $productId): int
    {
        return (int) $this->database->table('products')->select('stock')->where('id', $productId)->get()->getRow()->stock;
    }

    private function logs(): array
    {
        return array_map(static fn (array $row): array => [
            'admin_id'  => (int) $row['admin_id'],
            'target'    => $row['target_type'] . ':' . $row['target_id'],
            'before'    => json_decode((string) $row['before_data'], true),
            'after'     => json_decode((string) $row['after_data'], true),
        ], $this->database->table('admin_action_logs')->where('action', 'product.stock')->orderBy('id')->get()->getResultArray());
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

    public function test_increase_adds_to_current_stock_and_logs_before_after_and_reason(): void
    {
        $id = $this->product(3);

        $this->assertSame(8, $this->stock->adjust($this->adminId, $id, ' +5 ', ' 입고 '));

        $this->assertSame(8, $this->stockOf($id));
        $logs = $this->logs();
        $this->assertCount(1, $logs);
        $this->assertSame([$this->adminId, "product:{$id}"], [$logs[0]['admin_id'], $logs[0]['target']]);
        $this->assertSame(['stock' => 3], $logs[0]['before']);
        $after = $logs[0]['after'];
        ksort($after);   // MySQL JSON은 키 순서를 바꿔 저장한다
        $this->assertSame(['reason' => '입고', 'stock' => 8], $after);
    }

    public function test_decrease_down_to_exactly_zero_is_allowed(): void
    {
        $id = $this->product(3);

        $this->assertSame(0, $this->stock->adjust($this->adminId, $id, '-3', '파손'));
        $this->assertSame(0, $this->stockOf($id));
    }

    public function test_decrease_more_than_current_stock_is_rejected_and_changes_nothing(): void
    {
        $id = $this->product(3);

        $errors = $this->errorsOf(fn () => $this->stock->adjust($this->adminId, $id, '-4', '파손'));

        $this->assertSame(['delta'], array_keys($errors));
        $this->assertStringContainsString('지금 재고(3개)', $errors['delta']);
        $this->assertSame(3, $this->stockOf($id));
        $this->assertSame([], $this->logs());
    }

    public function test_delta_must_be_a_nonzero_whole_number_up_to_10000(): void
    {
        $id = $this->product(20000);

        foreach (['0', '-0', '+0', '1.5', '1,000', 'abc', '', '+', '10001', '-10001', '05'] as $bad) {
            $this->assertArrayHasKey('delta', $this->errorsOf(fn () => $this->stock->adjust($this->adminId, $id, $bad, '사유')), "변화량 '{$bad}'");
        }
        $this->assertSame(30000, $this->stock->adjust($this->adminId, $id, '10000', '입고'));
        $this->assertSame(20000, $this->stock->adjust($this->adminId, $id, '-10000', '반품'));
    }

    public function test_reason_is_required_and_at_most_200_characters(): void
    {
        $id = $this->product(3);

        $errors = $this->errorsOf(fn () => $this->stock->adjust($this->adminId, $id, 'x', '   '));
        $this->assertSame(['delta', 'reason'], array_keys($errors));   // 틀린 칸을 한 번에 모두 알려 준다
        $this->assertArrayHasKey('reason', $this->errorsOf(fn () => $this->stock->adjust($this->adminId, $id, '+1', str_repeat('가', 201))));

        $this->assertSame(4, $this->stock->adjust($this->adminId, $id, '+1', str_repeat('가', 200)));
    }

    /**
     * 절댓값 입력이었다면: 화면에서 10을 보고 "15"로 저장 → 그사이 잡힌 4개가 사라진다.
     * 변화량은 DB의 지금 값(6)에 더해진다 → 11. 선점 4개는 주문으로 이어지거나 풀릴 때 그대로 맞는다.
     */
    public function test_reservation_taken_in_between_is_not_overwritten(): void
    {
        $id  = $this->product(10);
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '구매자', 'created_at' => $now, 'updated_at' => $now]);
        $reservations  = new StockReservation($this->database);
        $reservationId = $reservations->reserve((int) $this->database->insertID(), $id, 4);   // 관리자가 화면을 연 뒤 고객이 주문서를 엶

        $this->assertSame(11, $this->stock->adjust($this->adminId, $id, '+5', '입고'));

        $reservations->release($reservationId);   // 선점이 풀리면 4개가 돌아온다: 10 + 5
        $this->assertSame(15, $this->stockOf($id));
    }

    public function test_hidden_product_stock_can_be_changed(): void
    {
        $id = $this->product(0, 'hidden');

        $this->assertSame(7, $this->stock->adjust($this->adminId, $id, '+7', '다시 팔기 전 입고'));
    }

    public function test_unknown_product_is_not_found(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->stock->adjust($this->adminId, 999999, '+1', '입고');
    }
}
