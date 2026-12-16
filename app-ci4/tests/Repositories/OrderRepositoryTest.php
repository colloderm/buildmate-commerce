<?php

namespace Tests\Repositories;

use App\Repositories\OrderRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 주문 읽기 (13단계 Task 1). 구현보다 먼저 썼다.
 *
 * 화면에 무엇이 나오는지는 AdminOrdersTest·OrdersTest가 본다. 여기서는 화면으로 보이지 않는 것을 지킨다:
 * - 검색이 어느 표에서 시작하나 (6단계에서 주문 100만 건으로 재서 정한 갈래. 측정 DB는 지워서 다시 재기 어렵다)
 * - 빈 번호 목록(IN ()은 SQL 오류), 다른 주문의 상품 번호, 주문이 겹쳐 나오지 않는 것
 */
final class OrderRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private OrderRepository $orders;
    private int $memberId;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->orders   = new OrderRepository($this->database);

        $at = ['created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00'];
        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '홍길동'] + $at);
        $this->memberId = (int) $this->database->insertID();
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1] + $at);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => '테스트 상품', 'brand' => '테스트', 'price' => 1000, 'stock' => 10, 'status' => 'on_sale',
        ] + $at);
        $this->productId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    /**
     * @param list<array{0: string, 1: string}> $items [상품명, 상태]
     * @return array{id: int, items: list<int>}
     */
    private function order(string $no, array $items, string $payment = 'approved', string $createdAt = '2026-11-10 12:00:00'): array
    {
        $at = ['created_at' => $createdAt, 'updated_at' => $createdAt];
        $this->database->table('orders')->insert([
            'order_no' => $no, 'member_id' => $this->memberId, 'order_key' => hash('sha256', $no), 'items_total' => 1000, 'paid_total' => 1000,
            'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000', 'address' => '가상시',
        ] + $at);
        $orderId = (int) $this->database->insertID();
        $itemIds = [];
        foreach ($items as [$name, $status]) {
            $this->database->table('order_items')->insert([
                'order_id' => $orderId, 'product_id' => $this->productId, 'product_name' => $name, 'unit_price' => 1000,
                'quantity' => 1, 'line_total' => 1000, 'paid_amount' => 1000, 'status' => $status,
            ] + $at);
            $itemIds[] = (int) $this->database->insertID();
        }
        $this->database->table('payments')->insert(['order_id' => $orderId, 'provider' => 'mock', 'tid' => "TID-{$no}", 'amount' => 1000, 'status' => $payment] + $at);

        return ['id' => $orderId, 'items' => $itemIds];
    }

    /** 2026년 11월 한 달 + $filters */
    private function filters(array $filters = []): array
    {
        return $filters + ['from' => '2026-11-01', 'to' => '2026-11-30', 'status' => '', 'order_no' => '', 'email' => '', 'product' => ''];
    }

    /** 이 조건으로 찾을 때 실행된 SQL (공백 정리) */
    private function sqlOf(array $filters): string
    {
        $this->orders->ids($this->filters($filters), 50);

        return (string) preg_replace('/\s+/', ' ', str_replace('`', '', (string) $this->database->getLastQuery()));
    }

    // ----- 검색이 시작하는 표 -----

    public function test_status_or_product_search_starts_from_order_items(): void
    {
        foreach ([['status' => 'shipping'], ['status' => OrderRepository::AWAITING], ['product' => 'SSD'], ['status' => 'shipping', 'product' => 'SSD']] as $filters) {
            $this->assertStringContainsString('FROM order_items t', $this->sqlOf($filters), json_encode($filters));
        }
    }

    public function test_no_condition_email_or_order_number_search_starts_from_orders(): void
    {
        $this->assertStringContainsString('FROM orders t', $this->sqlOf([]));
        $this->assertStringNotContainsString('members', $this->sqlOf([]));   // 회원 표는 이메일로 찾을 때만
        $this->assertStringContainsString('FROM orders t JOIN members m', $this->sqlOf(['email' => 'buyer', 'status' => 'shipping', 'product' => 'SSD']));
        $this->assertStringContainsString('FROM orders t', $this->sqlOf(['order_no' => 'BM', 'product' => 'SSD']));
    }

    /** 상태 + 상품명: 상태 쪽에도 기간을 건다. 구매확정만 예외 (주문 상품의 약 90%라 걸면 더 느렸다) */
    public function test_confirmed_is_the_only_status_searched_without_its_own_period(): void
    {
        $periods = fn (string $status): int => substr_count($this->sqlOf(['status' => $status, 'product' => 'SSD']), 'created_at >=');

        $this->assertSame(2, $periods('shipping'));
        $this->assertSame(1, $periods('confirmed'));
    }

    public function test_an_order_with_two_matching_items_is_found_once(): void
    {
        $order = $this->order('BM-1', [['SSD 1TB', 'paid'], ['SSD 2TB', 'paid']]);

        $this->assertSame([$order['id']], $this->orders->ids($this->filters(['status' => 'paid', 'product' => 'SSD']), 50));
        $this->assertSame(1, $this->orders->count($this->filters(['status' => 'paid', 'product' => 'SSD'])));
    }

    // ----- 요약·상세 -----

    public function test_summaries_keep_the_order_of_ids_and_describe_items(): void
    {
        $old = $this->order('BM-1', [['RTX 4060 Ti', 'paid'], ['DDR5 32GB', 'cancelled']], createdAt: '2026-11-10 12:00:00');
        $new = $this->order('BM-2', [['SSD 1TB', 'shipping']], createdAt: '2026-11-11 12:00:00');

        $rows = $this->orders->summaries($this->orders->ids($this->filters(), 50));

        $this->assertSame([$new['id'], $old['id']], array_map('intval', array_column($rows, 'id')));
        $this->assertSame(['SSD 1TB', 'RTX 4060 Ti 외 1건'], array_column($rows, 'title'));
        $this->assertSame(['배송중', '결제완료 (일부 취소)'], array_column($rows, 'status_text'));
        $this->assertSame([1, 2], array_column($rows, 'item_count'));
        $this->assertSame('buyer@test.local', $rows[0]['email']);
    }

    public function test_item_of_another_order_is_null(): void
    {
        $mine  = $this->order('BM-1', [['SSD 1TB', 'paid']]);
        $other = $this->order('BM-2', [['케이스', 'paid']]);

        $this->assertSame('SSD 1TB', $this->orders->item('BM-1', $mine['items'][0])['product_name']);
        $this->assertNull($this->orders->item('BM-1', $other['items'][0]));
        $this->assertNull($this->orders->find('BM-NOPE'));
        $this->assertNull($this->orders->payment(999999));
    }

    /** 고객 주문 내역에는 결제가 승인된 주문만, 새 주문부터 한 쪽씩 */
    public function test_approved_orders_of_a_member_by_page(): void
    {
        $this->order('BM-1', [['SSD 1TB', 'paid']]);
        $this->order('BM-2', [['케이스', 'cancelled']], 'failed');
        $this->order('BM-3', [['쿨러', 'paid']]);

        $this->assertSame(2, $this->orders->approved($this->memberId, 1, 0)['total']);
        $this->assertSame(['BM-3'], array_column($this->orders->approved($this->memberId, 1, 0)['rows'], 'order_no'));
        $this->assertSame(['BM-1'], array_column($this->orders->approved($this->memberId, 1, 1)['rows'], 'order_no'));
        $this->assertSame(['total' => 0, 'rows' => []], $this->orders->approved($this->memberId + 1, 10, 0));
    }

    public function test_empty_id_lists_give_empty_results_instead_of_a_broken_query(): void
    {
        $this->assertSame([], $this->orders->summaries([]));
        $this->assertSame([], $this->orders->numbers([]));
        $this->assertSame([], $this->orders->itemsIn([], 'paid'));
        $this->assertSame([], $this->orders->history([]));
        $this->assertSame([], $this->orders->reviewedItemIds([]));
    }

    /** 첫 화면 "배송을 시작할 주문 상품": 결제완료 + 상품준비중, 주문이 아니라 상품 줄로 센다 */
    public function test_awaiting_count_is_paid_and_preparing_items(): void
    {
        $this->order('BM-1', [['A', 'paid'], ['B', 'preparing'], ['C', 'shipping'], ['D', 'pending_payment'], ['E', 'cancelled']]);

        $this->assertSame(2, $this->orders->awaitingCount());
    }
}
