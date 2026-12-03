<?php

namespace Tests\Services;

use App\Services\OrderStatus;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use LogicException;
use RuntimeException;
use Tests\Support\ResetTables;

/**
 * 주문 상품 상태 규칙 테스트 (3단계 Task 1).
 *
 * 주문 상태는 정해진 순서로만 바뀌어야 하고, 바뀔 때마다 기록이 남아야 한다 (설계 6.3).
 * 결제·취소·관리자가 모두 이 규칙을 쓰므로 구현보다 테스트를 먼저 썼다.
 */
final class OrderStatusTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $memberId;
    private int $itemId;

    /** 허용되는 변경 전부 (이 목록 밖은 모두 거부되어야 한다) */
    private const ALLOWED = [
        ['pending_payment', 'paid'],
        ['pending_payment', 'cancelled'],
        ['paid', 'preparing'],
        ['paid', 'cancelled'],
        ['preparing', 'shipping'],
        ['preparing', 'cancelled'],
        ['shipping', 'delivered'],
        ['delivered', 'confirmed'],
        ['delivered', 'refunded'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');

        // 주문 상품 하나를 만들기 위한 최소 데이터: 회원 → 카테고리 → 상품 → 주문 → 주문 상품
        $this->database->table('members')->insert([
            'email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '구매자', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->memberId = (int) $this->database->insertID();

        $this->database->table('categories')->insert([
            'slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->database->table('products')->insert([
            'category_id' => $this->database->insertID(), 'name' => '테스트 그래픽카드', 'brand' => '테스트', 'price' => 500000,
            'stock' => 10, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $productId = (int) $this->database->insertID();

        $this->database->table('orders')->insert([
            'order_no' => 'BM20261202-TEST01', 'member_id' => $this->memberId, 'order_key' => str_repeat('a', 64),
            'items_total' => 500000, 'points_used' => 0, 'paid_total' => 500000,
            'receiver_name' => '구매자', 'receiver_phone' => '010-0000-0000', 'address' => '서울시 (시뮬레이션)',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->database->table('order_items')->insert([
            'order_id' => $this->database->insertID(), 'product_id' => $productId, 'product_name' => '테스트 그래픽카드',
            'unit_price' => 500000, 'quantity' => 1, 'line_total' => 500000, 'points_used' => 0, 'paid_amount' => 500000,
            'status' => 'pending_payment', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->itemId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        // 다른 테스트가 `DELETE FROM members`로 시작해도 이 테스트의 주문이 막지 않게 정리한다
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function itemStatus(): string
    {
        return $this->database->table('order_items')->select('status')->where('id', $this->itemId)->get()->getRow()->status;
    }

    private function logCount(): int
    {
        return $this->database->table('order_item_status_logs')->where('order_item_id', $this->itemId)->countAllResults();
    }

    /** 상태 8개 × 8개 모든 조합: 허용 목록에 있는 9개만 참 */
    public function test_only_allowed_transitions_are_permitted(): void
    {
        foreach (OrderStatus::ALL as $from) {
            foreach (OrderStatus::ALL as $to) {
                $expected = in_array([$from, $to], self::ALLOWED, true);
                $this->assertSame($expected, OrderStatus::canTransition($from, $to), "{$from} → {$to}");
            }
        }
    }

    /** 변경하면 상태가 바뀌고, 누가 무엇을 무엇으로 바꿨는지 한 줄 남는다 */
    public function test_transition_changes_status_and_writes_log(): void
    {
        OrderStatus::transition($this->database, $this->itemId, 'pending_payment', 'paid', 'member', $this->memberId);

        $this->assertSame('paid', $this->itemStatus());
        $log = $this->database->table('order_item_status_logs')->where('order_item_id', $this->itemId)->get()->getRowArray();
        $this->assertSame('pending_payment', $log['from_status']);
        $this->assertSame('paid', $log['to_status']);
        $this->assertSame('member', $log['actor_type']);
        $this->assertSame($this->memberId, (int) $log['actor_id']);
    }

    /**
     * 개발용 배송 진행(spark orders:advance, Task 7): 결제완료 → 상품준비중 → 배송중 → 배송완료를 한 칸씩, 시스템이 바꾼 것으로 기록.
     * 결제 전·배송완료 뒤(구매 확정은 고객이 한다)·취소는 움직이지 않는다
     */
    public function test_advance_delivery_moves_one_step_at_a_time(): void
    {
        $this->assertNull(OrderStatus::advanceDelivery($this->database, $this->itemId));   // 결제대기
        OrderStatus::transition($this->database, $this->itemId, 'pending_payment', 'paid', 'member', $this->memberId);

        $steps = [];
        for ($i = 0; $i < 4; $i++) {
            $steps[] = OrderStatus::advanceDelivery($this->database, $this->itemId);
        }

        $this->assertSame(['preparing', 'shipping', 'delivered', null], $steps);
        $this->assertSame('delivered', $this->itemStatus());
        $last = $this->database->table('order_item_status_logs')->where('order_item_id', $this->itemId)->orderBy('id', 'DESC')->get()->getRowArray();
        $this->assertSame(['shipping', 'delivered', 'system'], [$last['from_status'], $last['to_status'], $last['actor_type']]);
    }

    /** 규칙에 없는 변경(결제대기 → 배송완료)은 예외, DB와 기록은 그대로 */
    public function test_disallowed_transition_throws_and_changes_nothing(): void
    {
        try {
            OrderStatus::transition($this->database, $this->itemId, 'pending_payment', 'delivered', 'system', null);
            $this->fail('규칙에 없는 변경인데 예외가 나지 않음');
        } catch (LogicException) {
        }

        $this->assertSame('pending_payment', $this->itemStatus());
        $this->assertSame(0, $this->logCount());
    }

    /** 같은 변경을 두 번(동시 요청 흉내) → 두 번째는 지금 상태가 달라 실패, 기록은 1줄 */
    public function test_same_transition_twice_succeeds_only_once(): void
    {
        OrderStatus::transition($this->database, $this->itemId, 'pending_payment', 'paid', 'system', null);

        $this->expectException(RuntimeException::class);
        try {
            OrderStatus::transition($this->database, $this->itemId, 'pending_payment', 'paid', 'system', null);
        } finally {
            $this->assertSame('paid', $this->itemStatus());
            $this->assertSame(1, $this->logCount());
        }
    }

    /** 없는 주문 상품 번호도 "지금 상태가 아님"과 같이 실패 */
    public function test_transition_of_missing_item_fails(): void
    {
        $this->expectException(RuntimeException::class);
        OrderStatus::transition($this->database, $this->itemId + 999, 'pending_payment', 'paid', 'system', null);
    }

    /** 주문 전체 상태: 저장하지 않고 주문 상품들의 상태로 계산한다 */
    public function test_summarize(): void
    {
        // 모두 같은 상태
        $this->assertSame(['status' => 'shipping', 'partial_cancel' => false], OrderStatus::summarize(['shipping', 'shipping']));
        // 섞이면 가장 덜 진행된 상태 (아직 준비 중인 상품이 있으면 주문은 준비 중)
        $this->assertSame(['status' => 'preparing', 'partial_cancel' => false], OrderStatus::summarize(['shipping', 'preparing']));
        // 일부 취소: 남은 상품 기준 + 부분 취소 표시
        $this->assertSame(['status' => 'shipping', 'partial_cancel' => true], OrderStatus::summarize(['cancelled', 'shipping']));
        // 일부 환불도 남은 상품 기준 + 부분 취소 표시
        $this->assertSame(['status' => 'confirmed', 'partial_cancel' => true], OrderStatus::summarize(['refunded', 'confirmed']));
        // 전부 취소
        $this->assertSame(['status' => 'cancelled', 'partial_cancel' => false], OrderStatus::summarize(['cancelled', 'cancelled']));
        // 전부 환불
        $this->assertSame(['status' => 'refunded', 'partial_cancel' => false], OrderStatus::summarize(['refunded']));
        // 취소와 환불만 섞임 → 취소로 본다 (남은 상품 없음)
        $this->assertSame(['status' => 'cancelled', 'partial_cancel' => false], OrderStatus::summarize(['cancelled', 'refunded']));
    }

    /** 화면에 쓸 한글 이름이 모든 상태에 있다 */
    public function test_every_status_has_label(): void
    {
        foreach (OrderStatus::ALL as $status) {
            $this->assertNotSame('', OrderStatus::label($status));
        }
    }
}
