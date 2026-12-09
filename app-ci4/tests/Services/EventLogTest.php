<?php

namespace Tests\Services;

use App\Services\EventLog;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 이벤트 기록 규칙 (6단계 Task 1, ADR 007). 구현보다 먼저 썼다. 어디서 기록하는지는 Tests\Feature\EventTrackingTest.
 *
 * - 종류마다 정해진 칸만 저장 (IP·이메일 같은 칸은 없음)
 * - 상품 조회는 같은 방문자·같은 상품 30분에 1번, 견적 문제는 같은 방문자·같은 내용 하루에 1번
 * - 그 밖의 종류(담기·주문서·결제·견적 저장)는 그대로 쌓음 (상태가 바뀌는 행동)
 * - 기록이 실패해도 예외를 밖으로 던지지 않음, 그 뒤 트랜잭션도 정상
 */
final class EventLogTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const VISITOR = 'AAAAAAAAAAAAAAAAAAAAAA';   // 22자

    private BaseConnection $database;
    private EventLog $events;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->database->resetTransStatus();
        $this->events = new EventLog($this->database);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function rows(): array
    {
        return $this->database->table('events')->orderBy('id')->get()->getResultArray();
    }

    /** 오래된 이벤트를 직접 넣는다 (중복 줄이기 시간 창 시험용) */
    private function insertAt(string $type, string $at, array $fields = []): void
    {
        $this->database->table('events')->insert($fields + ['type' => $type, 'visitor_id' => self::VISITOR, 'created_at' => $at]);
    }

    /** 표의 칸: 개인정보 칸(IP·브라우저·이메일)이 없다 */
    public function test_table_has_no_personal_columns(): void
    {
        $columns = $this->database->getFieldNames('events');

        sort($columns);
        $this->assertSame(['created_at', 'data', 'id', 'member_id', 'order_id', 'product_id', 'type', 'visitor_id'], $columns);
    }

    /** 담기: 방문자·회원·상품·수량이 저장되고 시각은 지금 */
    public function test_record_stores_fields(): void
    {
        $this->events->record('cart_add', self::VISITOR, 7, ['product_id' => 11, 'data' => ['quantity' => 2]]);

        $row = $this->rows()[0];
        $this->assertSame('cart_add', $row['type']);
        $this->assertSame(self::VISITOR, $row['visitor_id']);
        $this->assertSame('7', (string) $row['member_id']);
        $this->assertSame('11', (string) $row['product_id']);
        $this->assertNull($row['order_id']);
        $this->assertSame(['quantity' => 2], json_decode($row['data'], true));
        $this->assertEqualsWithDelta(time(), strtotime($row['created_at']), 5);
    }

    /** 비회원 조회: 회원 번호는 NULL, 값이 없으면 data도 NULL */
    public function test_record_without_member_and_data(): void
    {
        $this->events->record('product_view', self::VISITOR, null, ['product_id' => 3]);

        $row = $this->rows()[0];
        $this->assertNull($row['member_id']);
        $this->assertNull($row['data']);
    }

    /** 같은 상품을 30분 안에 다시 보면 1줄, 다른 상품이나 다른 방문자는 따로 */
    public function test_product_view_is_deduplicated_for_30_minutes(): void
    {
        $this->events->record('product_view', self::VISITOR, null, ['product_id' => 3]);
        $this->events->record('product_view', self::VISITOR, null, ['product_id' => 3]);
        $this->events->record('product_view', self::VISITOR, null, ['product_id' => 4]);
        $this->events->record('product_view', 'BBBBBBBBBBBBBBBBBBBBBB', null, ['product_id' => 3]);

        $this->assertCount(3, $this->rows());
    }

    /** 30분이 지나면 다시 1줄 */
    public function test_product_view_counts_again_after_30_minutes(): void
    {
        $this->insertAt('product_view', date('Y-m-d H:i:s', time() - 31 * 60), ['product_id' => 3]);

        $this->events->record('product_view', self::VISITOR, null, ['product_id' => 3]);

        $this->assertCount(2, $this->rows());
    }

    /** 견적 문제: 같은 규칙·같은 부품은 하루 1번, 부품이 다르면 따로, 하루가 지나면 다시 */
    public function test_build_problem_is_deduplicated_per_day(): void
    {
        $problem = ['rule' => 1, 'products' => [3, 9]];
        $this->events->record('build_problem', self::VISITOR, null, ['data' => $problem]);
        $this->events->record('build_problem', self::VISITOR, null, ['data' => $problem]);
        $this->events->record('build_problem', self::VISITOR, null, ['data' => ['rule' => 1, 'products' => [3, 10]]]);
        $this->assertCount(2, $this->rows());

        $this->database->table('events')->update(['created_at' => date('Y-m-d H:i:s', time() - 25 * 3600)]);
        $this->events->record('build_problem', self::VISITOR, null, ['data' => $problem]);
        $this->assertCount(3, $this->rows());
    }

    /** 담기·주문서·결제·견적 저장은 같은 값이어도 그대로 쌓는다 */
    public function test_other_types_are_not_deduplicated(): void
    {
        foreach (['cart_add', 'checkout_enter', 'payment_approved', 'build_save'] as $type) {
            $this->events->record($type, self::VISITOR, 1, ['product_id' => 3]);
            $this->events->record($type, self::VISITOR, 1, ['product_id' => 3]);
        }

        $this->assertCount(8, $this->rows());
    }

    /** 모르는 종류·형식이 틀린 방문자 번호는 기록하지 않는다 (예외도 없음) */
    public function test_unknown_type_or_bad_visitor_is_ignored(): void
    {
        $this->events->record('page_view', self::VISITOR, null);
        $this->events->record('product_view', 'short', null, ['product_id' => 3]);

        $this->assertSame([], $this->rows());
    }

    /** 방문자 번호: 22자, 쓸 수 있는 글자만, 매번 다름 / 형식 검사 */
    public function test_new_visitor_id_format(): void
    {
        $a = EventLog::newVisitorId();
        $b = EventLog::newVisitorId();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $a);
        $this->assertNotSame($a, $b);
        $this->assertTrue(EventLog::isVisitorId($a));
        $this->assertFalse(EventLog::isVisitorId('AAAA'));
        $this->assertFalse(EventLog::isVisitorId(null));
        $this->assertFalse(EventLog::isVisitorId(str_repeat('가', 22)));
    }

    /** 표를 쓸 수 없어도 예외를 던지지 않고, 그 뒤 트랜잭션도 정상으로 커밋된다 */
    public function test_failure_is_swallowed_and_next_transaction_works(): void
    {
        $this->database->query('RENAME TABLE events TO events_off');
        try {
            $this->events->record('cart_add', self::VISITOR, 1, ['product_id' => 3]);
        } finally {
            $this->database->query('RENAME TABLE events_off TO events');
        }

        $now = date('Y-m-d H:i:s');
        $this->database->transStart();
        $this->database->table('categories')->insert(['slug' => 'after', 'name' => '뒤', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->database->transComplete();

        $this->assertTrue($this->database->transStatus());
        $this->assertSame(1, $this->database->table('categories')->where('slug', 'after')->countAllResults());
    }
}
