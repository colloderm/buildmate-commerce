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
}
