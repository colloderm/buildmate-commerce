<?php

namespace Tests\Services;

use App\Services\DealCatalog;
use App\Services\ProductRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 특가 관리 규칙 (4단계 Task 8). 구현보다 먼저 썼다.
 * - 특가 가격은 1원 이상, 정가보다 낮게. 시작은 지금(분 단위) 이후, 끝은 시작보다 뒤
 * - 같은 상품에 기간이 겹치는 특가는 거부 (끝 = 다음 시작처럼 맞닿는 것은 괜찮음: 끝나는 순간부터 정가라서)
 * - 상태는 저장하는 순간의 시각으로 판단: 예정이면 다 고칠 수 있고 취소(삭제)도 됨,
 *   진행 중이면 끝 시각만(가격·시작 변경 거부) + 지금 끝내기, 끝났으면 아무것도 못 함
 * - 지금 끝내기 뒤 쇼핑몰 가격 규칙(SpecialDeals::active)은 바로 정가
 * - 작업 로그 deal.create|update|end|cancel (같은 트랜잭션, 거부되면 로그 없음)
 * - 상품 정가를 진행 중·예정 특가 가격 이하로 내리는 수정은 거부 (특가가 정가보다 비싸지는 구멍)
 */
final class DealCatalogTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    /** 테스트의 "지금": 초까지 있어 "분 단위로 내림" 규칙을 볼 수 있다 */
    private const NOW = '2026-12-10 12:00:30';

    private BaseConnection $database;
    private DealCatalog $deals;
    private int $adminId;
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
        $this->adminId    = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->productId  = $this->product('RTX 5070');
        $this->deals      = Services::dealCatalog(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function product(string $name, int $price = 100000): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => $name, 'brand' => '테스트전자', 'price' => $price,
            'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 표에 직접 넣는 특가 (서비스 검사를 거치지 않는 준비용) */
    private function deal(string $startsAt, string $endsAt, int $price = 79000, ?int $productId = null): int
    {
        $this->database->table('special_deals')->insert([
            'product_id' => $productId ?? $this->productId, 'deal_price' => $price, 'starts_at' => $startsAt, 'ends_at' => $endsAt,
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return (int) $this->database->insertID();
    }

    /** 폼에서 오는 모양 (datetime-local은 "2026-12-10T12:00") */
    private function input(array $override = []): array
    {
        return $override + ['deal_price' => '79000', 'starts_at' => '2026-12-10T12:00', 'ends_at' => '2026-12-11T12:00'];
    }

    private function row(int $id): ?array
    {
        return $this->database->table('special_deals')->select('product_id, deal_price, starts_at, ends_at')->where('id', $id)->get()->getRowArray();
    }

    private function logs(string $action): array
    {
        return array_map(static function (array $row): array {
            $before = json_decode((string) $row['before_data'], true);
            $after  = json_decode((string) $row['after_data'], true);
            is_array($before) && ksort($before);   // MySQL JSON은 키 순서를 바꿔 저장한다
            is_array($after) && ksort($after);

            return ['target' => $row['target_type'] . ':' . $row['target_id'], 'before' => $before, 'after' => $after];
        }, $this->database->table('admin_action_logs')->where('action', $action)->orderBy('id')->get()->getResultArray());
    }

    private function dealLogCount(): int
    {
        return $this->database->table('admin_action_logs')->like('action', 'deal.', 'after')->countAllResults();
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

    // ----- 만들기 -----

    public function test_create_saves_the_deal_and_logs_it(): void
    {
        $id = $this->deals->create($this->adminId, $this->productId, $this->input(), self::NOW);

        $this->assertSame(
            ['product_id' => (string) $this->productId, 'deal_price' => '79000', 'starts_at' => '2026-12-10 12:00:00', 'ends_at' => '2026-12-11 12:00:00'],
            $this->row($id),
        );
        $this->assertSame([[
            'target' => "deal:{$id}",
            'before' => null,
            'after'  => ['deal_price' => 79000, 'ends_at' => '2026-12-11 12:00:00', 'product' => '테스트전자 RTX 5070', 'starts_at' => '2026-12-10 12:00:00'],
        ]], $this->logs('deal.create'));

        // 쇼핑몰 가격 규칙이 바로 이 특가를 본다 (시작 12:00:00 ≤ 지금 12:00:30)
        $this->assertSame(79000, service('specialDeals')->active([$this->productId], self::NOW)[$this->productId]['price']);
    }

    public function test_create_rejects_each_bad_value_and_saves_nothing(): void
    {
        $cases = [
            'deal_price' => [['deal_price' => '0'], ['deal_price' => '7,9000'], ['deal_price' => ''], ['deal_price' => '100000'], ['deal_price' => '120000']],
            'starts_at'  => [['starts_at' => '2026-12-10T11:59'], ['starts_at' => '어제'], ['starts_at' => '2026-02-30T12:00']],   // 빈칸은 "지금 시작"이라 틀린 값이 아니다
            'ends_at'    => [['ends_at' => '2026-12-10T12:00'], ['ends_at' => '2026-12-10T11:00'], ['ends_at' => '']],
        ];
        foreach ($cases as $field => $overrides) {
            foreach ($overrides as $override) {
                $errors = $this->errorsOf(fn () => $this->deals->create($this->adminId, $this->productId, $this->input($override), self::NOW));
                $this->assertArrayHasKey($field, $errors, json_encode($override, JSON_UNESCAPED_UNICODE));
            }
        }

        $this->assertSame(0, $this->database->table('special_deals')->countAllResults());
        $this->assertSame(0, $this->dealLogCount());
    }

    public function test_start_in_the_current_minute_is_allowed(): void
    {
        // 지금 12:00:30이어도 "12:00 시작"은 지금 시작하라는 뜻 (화면은 분까지만 고른다)
        $id = $this->deals->create($this->adminId, $this->productId, $this->input(['starts_at' => '2026-12-10T12:00']), self::NOW);

        $this->assertSame('2026-12-10 12:00:00', $this->row($id)['starts_at']);
    }

    public function test_empty_start_means_start_now(): void
    {
        // 폼을 열어 둔 사이 시간이 지나도 "지금 시작"이 거부되지 않게: 시작 칸을 비우면 저장하는 순간(분 단위)
        $id = $this->deals->create($this->adminId, $this->productId, $this->input(['starts_at' => '']), self::NOW);

        $this->assertSame('2026-12-10 12:00:00', $this->row($id)['starts_at']);
    }

    public function test_overlapping_deal_of_the_same_product_is_rejected(): void
    {
        $this->deal('2026-12-10 13:00:00', '2026-12-11 13:00:00');

        $errors = $this->errorsOf(fn () => $this->deals->create($this->adminId, $this->productId, $this->input(['ends_at' => '2026-12-10T13:01']), self::NOW));
        $this->assertStringContainsString('2026-12-10 13:00', $errors['starts_at']);   // 겹치는 특가의 기간을 알려 준다

        // 맞닿기만 하는 것(앞 특가의 끝 = 뒤 특가의 시작)은 괜찮다
        $this->deals->create($this->adminId, $this->productId, $this->input(['ends_at' => '2026-12-10T13:00']), self::NOW);
        // 다른 상품은 같은 기간이어도 괜찮다
        $this->deals->create($this->adminId, $this->product('RTX 5080'), $this->input(['ends_at' => '2026-12-11T13:00']), self::NOW);

        $this->assertSame(3, $this->database->table('special_deals')->countAllResults());
    }

    public function test_create_for_a_missing_product_is_not_found(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->deals->create($this->adminId, 999999, $this->input(), self::NOW);
    }

    // ----- 고치기 -----

    public function test_upcoming_deal_can_change_everything_and_logs_only_changed_fields(): void
    {
        $id = $this->deal('2026-12-12 10:00:00', '2026-12-13 10:00:00');

        $changed = $this->deals->update($this->adminId, $id, ['deal_price' => '75000', 'starts_at' => '2026-12-12T10:00', 'ends_at' => '2026-12-14T10:00'], self::NOW);

        $this->assertTrue($changed);
        $this->assertSame(['product_id' => (string) $this->productId, 'deal_price' => '75000', 'starts_at' => '2026-12-12 10:00:00', 'ends_at' => '2026-12-14 10:00:00'], $this->row($id));
        $this->assertSame([[
            'target' => "deal:{$id}",
            'before' => ['deal_price' => 79000, 'ends_at' => '2026-12-13 10:00:00'],
            'after'  => ['deal_price' => 75000, 'ends_at' => '2026-12-14 10:00:00'],
        ]], $this->logs('deal.update'));

        // 같은 값으로 다시 저장하면 바뀐 것 없음, 로그 없음
        $this->assertFalse($this->deals->update($this->adminId, $id, ['deal_price' => '75000', 'starts_at' => '2026-12-12T10:00', 'ends_at' => '2026-12-14T10:00'], self::NOW));
        $this->assertCount(1, $this->logs('deal.update'));
    }

    public function test_update_cannot_move_into_another_deal(): void
    {
        $this->deal('2026-12-20 00:00:00', '2026-12-21 00:00:00');
        $id = $this->deal('2026-12-12 10:00:00', '2026-12-13 10:00:00');

        $errors = $this->errorsOf(fn () => $this->deals->update($this->adminId, $id, ['deal_price' => '79000', 'starts_at' => '2026-12-12T10:00', 'ends_at' => '2026-12-20T00:01'], self::NOW));

        $this->assertArrayHasKey('starts_at', $errors);
        $this->assertSame('2026-12-13 10:00:00', $this->row($id)['ends_at']);
    }

    public function test_started_deal_keeps_its_price_and_start_but_can_change_its_end(): void
    {
        $id = $this->deal('2026-12-10 09:00:00', '2026-12-11 09:00:00');

        $price = $this->errorsOf(fn () => $this->deals->update($this->adminId, $id, ['deal_price' => '75000', 'starts_at' => '2026-12-10T09:00', 'ends_at' => '2026-12-11T09:00'], self::NOW));
        $this->assertStringContainsString('시작된 특가', $price['deal_price']);
        $start = $this->errorsOf(fn () => $this->deals->update($this->adminId, $id, ['deal_price' => '79000', 'starts_at' => '2026-12-10T13:00', 'ends_at' => '2026-12-11T09:00'], self::NOW));
        $this->assertArrayHasKey('starts_at', $start);
        $past = $this->errorsOf(fn () => $this->deals->update($this->adminId, $id, ['ends_at' => '2026-12-10T12:00'], self::NOW));
        $this->assertArrayHasKey('ends_at', $past);   // 지금(12:00:30)보다 앞: 바로 끝내려면 "지금 끝내기"
        $this->assertSame(0, $this->dealLogCount());

        // 진행 중 화면은 끝 칸만 보낸다 (가격·시작 칸은 잠겨 있다)
        $this->assertTrue($this->deals->update($this->adminId, $id, ['ends_at' => '2026-12-12T09:00'], self::NOW));
        $this->assertSame(['product_id' => (string) $this->productId, 'deal_price' => '79000', 'starts_at' => '2026-12-10 09:00:00', 'ends_at' => '2026-12-12 09:00:00'], $this->row($id));
        $this->assertSame([['target' => "deal:{$id}", 'before' => ['ends_at' => '2026-12-11 09:00:00'], 'after' => ['ends_at' => '2026-12-12 09:00:00']]], $this->logs('deal.update'));
    }

    public function test_started_or_not_is_decided_at_save_time(): void
    {
        // 화면을 연 11:59에는 예정이었어도, 저장하는 순간 시작했으면 가격을 못 바꾼다
        $id    = $this->deal('2026-12-10 12:00:00', '2026-12-11 12:00:00');
        $input = ['deal_price' => '75000', 'starts_at' => '2026-12-10T12:00', 'ends_at' => '2026-12-11T12:00'];

        $this->assertArrayHasKey('deal_price', $this->errorsOf(fn () => $this->deals->update($this->adminId, $id, $input, '2026-12-10 12:00:00')));
        $this->assertTrue($this->deals->update($this->adminId, $id, $input, '2026-12-10 11:59:59'));
    }

    public function test_ended_deal_cannot_be_changed_ended_or_cancelled(): void
    {
        $id = $this->deal('2026-12-01 00:00:00', '2026-12-02 00:00:00');

        $this->assertArrayHasKey('deal', $this->errorsOf(fn () => $this->deals->update($this->adminId, $id, $this->input(['starts_at' => '2026-12-12T00:00', 'ends_at' => '2026-12-13T00:00']), self::NOW)));
        $this->assertArrayHasKey('deal', $this->errorsOf(fn () => $this->deals->end($this->adminId, $id, self::NOW)));
        $this->assertArrayHasKey('deal', $this->errorsOf(fn () => $this->deals->cancel($this->adminId, $id, self::NOW)));

        $this->assertSame('2026-12-02 00:00:00', $this->row($id)['ends_at']);
        $this->assertSame(0, $this->dealLogCount());
    }

    public function test_missing_deal_is_not_found(): void
    {
        $this->expectException(PageNotFoundException::class);

        $this->deals->end($this->adminId, 999999, self::NOW);
    }

    // ----- 지금 끝내기, 취소 -----

    public function test_end_now_returns_the_shop_to_the_normal_price(): void
    {
        $id = $this->deal('2026-12-10 09:00:00', '2026-12-11 09:00:00');
        $this->assertArrayHasKey($this->productId, service('specialDeals')->active([$this->productId], self::NOW));

        $this->deals->end($this->adminId, $id, self::NOW);

        $this->assertSame(self::NOW, $this->row($id)['ends_at']);   // 끝나는 순간부터 정가 (ends_at > 지금 이 아니므로)
        $this->assertSame([], service('specialDeals')->active([$this->productId], self::NOW));
        $this->assertSame([['target' => "deal:{$id}", 'before' => ['ends_at' => '2026-12-11 09:00:00'], 'after' => ['ends_at' => self::NOW]]], $this->logs('deal.end'));
    }

    public function test_upcoming_deal_is_cancelled_not_ended(): void
    {
        $id = $this->deal('2026-12-12 10:00:00', '2026-12-13 10:00:00');

        $this->assertStringContainsString('취소', $this->errorsOf(fn () => $this->deals->end($this->adminId, $id, self::NOW))['deal']);

        $this->deals->cancel($this->adminId, $id, self::NOW);

        $this->assertNull($this->row($id));
        $this->assertSame([[
            'target' => "deal:{$id}",
            'before' => ['deal_price' => 79000, 'ends_at' => '2026-12-13 10:00:00', 'product' => '테스트전자 RTX 5070', 'starts_at' => '2026-12-12 10:00:00'],
            'after'  => null,
        ]], $this->logs('deal.cancel'));
    }

    public function test_started_deal_cannot_be_cancelled(): void
    {
        // 진행 중 특가는 그 가격으로 산 고객이 있을 수 있어 지우지 않는다 (기록이 남게 "지금 끝내기")
        $id = $this->deal('2026-12-10 09:00:00', '2026-12-11 09:00:00');

        $this->assertStringContainsString('지금 끝내기', $this->errorsOf(fn () => $this->deals->cancel($this->adminId, $id, self::NOW))['deal']);
        $this->assertNotNull($this->row($id));
    }

    // ----- 상품 정가와 특가 -----

    public function test_product_price_cannot_drop_to_a_current_or_upcoming_deal_price(): void
    {
        $this->deal(date('Y-m-d H:i:s', strtotime('-1 hour')), date('Y-m-d H:i:s', strtotime('+1 day')), 79000);
        $this->deal(date('Y-m-d H:i:s', strtotime('+2 days')), date('Y-m-d H:i:s', strtotime('+3 days')), 85000);
        $catalog = Services::productCatalog(false);
        $form    = ['category_id' => (string) $this->categoryId, 'name' => 'RTX 5070', 'brand' => '테스트전자', 'status' => 'on_sale', 'description' => ''];

        $errors = $this->errorsOf(fn () => $catalog->update($this->adminId, $this->productId, $form + ['price' => '85000']));
        $this->assertStringContainsString('85,000원', $errors['price']);   // 가장 비싼 특가 가격을 알려 준다
        $this->assertSame('100000', $this->database->table('products')->select('price')->where('id', $this->productId)->get()->getRow()->price);

        $this->assertTrue($catalog->update($this->adminId, $this->productId, $form + ['price' => '85001']));
    }

    public function test_ended_deal_does_not_limit_the_product_price(): void
    {
        $this->deal(date('Y-m-d H:i:s', strtotime('-2 days')), date('Y-m-d H:i:s', strtotime('-1 day')), 90000);
        $form = ['category_id' => (string) $this->categoryId, 'name' => 'RTX 5070', 'brand' => '테스트전자', 'status' => 'on_sale', 'description' => '', 'price' => '50000'];

        $this->assertTrue(Services::productCatalog(false)->update($this->adminId, $this->productId, $form));
    }
}
