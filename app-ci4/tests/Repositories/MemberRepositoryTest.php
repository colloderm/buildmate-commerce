<?php

namespace Tests\Repositories;

use App\Repositories\MemberRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/** 회원 정보 읽기 (13단계 Task 2). 머리글 장바구니 배지는 본인 것만, 수량이 아니라 상품 종류 수를 센다 */
final class MemberRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    public function test_cart_count_is_the_number_of_lines_of_that_member(): void
    {
        $db = db_connect();
        $at = ['created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];
        $db->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1] + $at);
        $category = (int) $db->insertID();
        $members  = $products = [];
        foreach (['a', 'b'] as $name) {
            $db->table('members')->insert(['email' => "{$name}@test.local", 'password_hash' => 'x', 'name' => $name] + $at);
            $members[] = (int) $db->insertID();
            $db->table('products')->insert(['category_id' => $category, 'name' => $name, 'brand' => '테스트', 'price' => 1000, 'stock' => 10, 'status' => 'on_sale'] + $at);
            $products[] = (int) $db->insertID();
        }
        $db->table('cart_items')->insert(['member_id' => $members[0], 'product_id' => $products[0], 'quantity' => 5] + $at);
        $db->table('cart_items')->insert(['member_id' => $members[0], 'product_id' => $products[1], 'quantity' => 1] + $at);

        $repository = new MemberRepository($db);

        $this->assertSame([2, 0], [$repository->cartCount($members[0]), $repository->cartCount($members[1])]);
    }

    // ----- 관리자 회원 화면 (Task 4) -----

    private function member(string $email, string $name): int
    {
        db_connect()->table('members')->insert(['email' => $email, 'password_hash' => 'x', 'name' => $name, 'phone' => '010-0000-0000', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        return (int) db_connect()->insertID();
    }

    private function points(int $memberId, int $amount, string $expires, string $type = 'earn'): int
    {
        db_connect()->table('point_entries')->insert([
            'member_id' => $memberId, 'type' => $type, 'amount' => $amount, 'remaining' => $type === 'earn' ? $amount : null,
            'expires_at' => $type === 'earn' ? date('Y-m-d H:i:s', strtotime($expires)) : null, 'created_at' => '2026-12-02 00:00:00',   // 모두 같은 시각: 순서는 번호로
        ]);

        return (int) db_connect()->insertID();
    }

    private function order(int $memberId, string $no, int $total, string $payment): void
    {
        $at = ['created_at' => '2026-12-02 00:00:00', 'updated_at' => '2026-12-02 00:00:00'];
        db_connect()->table('orders')->insert([
            'order_no' => $no, 'member_id' => $memberId, 'order_key' => hash('sha256', $no), 'items_total' => $total, 'paid_total' => $total,
            'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000', 'address' => '가상시',
        ] + $at);
        db_connect()->table('payments')->insert(['order_id' => (int) db_connect()->insertID(), 'provider' => 'mock', 'tid' => "TID-{$no}", 'amount' => $total, 'status' => $payment] + $at);
    }

    /** 목록의 잔액은 아직 쓸 수 있는 적립금만, 주문 수는 결제가 승인된 주문만 */
    public function test_list_balance_skips_expired_points_and_orders_skip_unpaid_ones(): void
    {
        $kim = $this->member('kim@test.local', '김하나');
        $lee = $this->member('lee@test.local', '이둘');
        $this->points($kim, 500, '+1 day');
        $this->points($kim, 300, '-1 day');
        $this->points($kim, 200, '', 'use');
        $this->order($kim, 'BM-1', 1000, 'approved');
        $this->order($kim, 'BM-2', 9000, 'failed');

        $members = (new MemberRepository(db_connect()))->search('', 50, 0);

        $this->assertSame(2, $members['total']);
        $this->assertSame([[$lee, 0, 0], [$kim, 500, 1]], array_map(static fn (array $m): array => [(int) $m['id'], $m['balance'], $m['orders']], $members['rows']));
    }

    /** 검색은 이메일·이름의 앞부분, %·_는 글자 그대로 */
    public function test_search_matches_the_start_of_the_email_or_name(): void
    {
        $kim        = $this->member('kim@test.local', '김하나');
        $this->member('lee_a@test.local', '이둘');
        $repository = new MemberRepository(db_connect());
        $ids        = static fn (string $q): array => array_map('intval', array_column($repository->search($q, 50, 0)['rows'], 'id'));

        $this->assertSame([[$kim], [$kim], [], [], []], [$ids('kim'), $ids('김'), $ids('test.local'), $ids('%'), $ids('_im')]);
        $this->assertSame(['total' => 0, 'rows' => []], $repository->search('없는 사람', 50, 0));
        $this->assertSame([2, 1], [$repository->search('', 1, 1)['total'], count($repository->search('', 1, 1)['rows'])]);
    }

    public function test_member_page_reads_only_that_member(): void
    {
        $kim = $this->member('kim@test.local', '김하나');
        $lee = $this->member('lee@test.local', '이둘');
        foreach ([1000, 2000, 3000] as $i => $total) {
            $this->order($kim, "BM-{$i}", $total, 'approved');
        }
        $this->order($kim, 'BM-F', 9000, 'failed');
        $first  = $this->points($kim, 100, '+1 day');
        $second = $this->points($kim, 200, '+1 day');
        $this->points($lee, 900, '+1 day');
        $repository = new MemberRepository(db_connect());

        $this->assertSame(['김하나', '010-0000-0000'], [$repository->find($kim)['name'], $repository->phone($kim)]);
        $this->assertSame([null, null], [$repository->find($lee + 99), $repository->phone($lee + 99)]);
        $this->assertSame([['count' => 3, 'total' => 6000], ['count' => 0, 'total' => 0]], [$repository->paidSummary($kim), $repository->paidSummary($lee)]);
        $this->assertSame(['BM-2', 'BM-1'], array_column($repository->recentOrders($kim, 2), 'order_no'));

        $ledger = $repository->ledger($kim, 1, 1);
        $this->assertSame([2, [$first]], [$ledger['total'], array_map('intval', array_column($ledger['rows'], 'id'))]);
        $this->assertSame($second, (int) $repository->ledger($kim, 50, 0)['rows'][0]['id']);   // 새 줄부터
    }
}
