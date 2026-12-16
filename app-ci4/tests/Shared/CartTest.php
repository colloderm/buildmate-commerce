<?php

namespace Tests\Shared;

use BuildMate\Shared\Cart;
use BuildMate\Shared\Db;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 장바구니 담기 규칙 공용 클래스 테스트 (5단계 Task 3). 구현보다 먼저 썼다.
 *
 * 레거시 cart_add.php에 있던 규칙을 옮긴 것이라 문구까지 예전과 같아야 한다 (check-legacy-shop.sh 34~39·55단계도 같은 문구를 본다).
 * - 수량 1~99, 판매 중 상품만(숨김·없는 번호는 같은 문구), 재고 0이면 품절
 * - 한 상품의 한도 = min(99, 재고), 특가 중이면 1개. 이미 담긴 수량과 합쳐서 판단하고, 넘으면 수량을 바꾸지 않는다
 * - 같은 상품은 줄이 늘지 않고 수량이 합쳐진다. 회원마다 따로 센다
 * 동시에 담는 경우(조건부 UPDATE, 1062 다시 시도)는 phpunit으로 동시 요청을 만들 수 없어 check-legacy-shop.sh 57단계가 본다.
 */
final class CartTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private Cart $cart;
    private int $memberId;
    private int $otherMemberId;
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        $pdo = Db::connect(getenv('DB_TEST_NAME'));
        ResetTables::clear($pdo);
        $this->cart = new Cart($pdo, new SpecialDeals($pdo));
        $database   = db_connect();
        $now        = date('Y-m-d H:i:s');

        foreach (['memberId' => 'buyer@test.local', 'otherMemberId' => 'other@test.local'] as $prop => $email) {
            $database->table('members')->insert(['email' => $email, 'password_hash' => 'x', 'name' => $prop, 'created_at' => $now, 'updated_at' => $now]);
            $this->{$prop} = (int) $database->insertID();
        }
        $database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->categoryId = (int) $database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function product(int $stock, string $status = 'on_sale'): int
    {
        static $n = 0;
        $now = date('Y-m-d H:i:s');
        db_connect()->table('products')->insert([
            'category_id' => $this->categoryId, 'name' => 'p' . ++$n, 'brand' => '테스트', 'price' => 100000,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) db_connect()->insertID();
    }

    private function deal(int $productId): void
    {
        $now = date('Y-m-d H:i:s');
        db_connect()->table('special_deals')->insert([
            'product_id' => $productId, 'deal_price' => 90000, 'starts_at' => date('Y-m-d H:i:s', time() - 60),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @return array<int, int> 상품 번호 => 담긴 수량 */
    private function lines(int $memberId): array
    {
        $rows = db_connect()->table('cart_items')->where('member_id', $memberId)->orderBy('product_id')->get()->getResultArray();

        return array_map('intval', array_column($rows, 'quantity', 'product_id'));
    }

    public function testAddingANewProductCreatesALine(): void
    {
        $id = $this->product(10);

        $result = $this->cart->add($this->memberId, $id, 2);

        $this->assertTrue($result->added);
        $this->assertNull($result->reason);
        $this->assertSame('장바구니에 담았습니다.', $result->message);
        $this->assertSame([$id => 2], $this->lines($this->memberId));
    }

    public function testAddingTheSameProductAgainMergesQuantity(): void
    {
        $id = $this->product(10);

        $this->cart->add($this->memberId, $id, 2);
        $this->assertTrue($this->cart->add($this->memberId, $id, 3)->added);

        $this->assertSame([$id => 5], $this->lines($this->memberId));
    }

    public function testQuantityMustBeOneToNinetyNine(): void
    {
        $id = $this->product(200);

        foreach ([0, -1, 100] as $quantity) {
            $result = $this->cart->add($this->memberId, $id, $quantity);
            $this->assertFalse($result->added);
            $this->assertSame('quantity', $result->reason);
            $this->assertSame('수량은 1~99개로 입력해 주세요.', $result->message);
        }
        $this->assertTrue($this->cart->add($this->memberId, $id, 99)->added);
        $this->assertSame([$id => 99], $this->lines($this->memberId));
    }

    public function testHiddenAndMissingProductsGetTheSameAnswer(): void
    {
        foreach ([$this->product(10, 'hidden'), 999999] as $id) {
            $result = $this->cart->add($this->memberId, $id, 1);
            $this->assertSame(['unavailable', '담을 수 없는 상품입니다.'], [$result->reason, $result->message]);
        }
        $this->assertSame([], $this->lines($this->memberId));
    }

    public function testSoldOutProductIsRejected(): void
    {
        $result = $this->cart->add($this->memberId, $this->product(0), 1);

        $this->assertSame(['sold_out', '품절된 상품입니다.'], [$result->reason, $result->message]);
        $this->assertSame([], $this->lines($this->memberId));
    }

    public function testStockIsTheLimitIncludingWhatIsAlreadyInTheCart(): void
    {
        $id = $this->product(3);

        // 처음부터 재고보다 많이: 줄이 생기지 않는다
        $first = $this->cart->add($this->memberId, $id, 4);
        $this->assertSame(['limit', '더 담을 수 없습니다. 이 상품은 장바구니에 최대 3개까지 담을 수 있습니다.'], [$first->reason, $first->message]);
        $this->assertSame([], $this->lines($this->memberId));

        // 담긴 2개 + 2개 = 4 > 3: 수량 그대로
        $this->cart->add($this->memberId, $id, 2);
        $this->assertSame('limit', $this->cart->add($this->memberId, $id, 2)->reason);
        $this->assertSame([$id => 2], $this->lines($this->memberId));

        // 2 + 1 = 3: 딱 한도까지는 담긴다
        $this->assertTrue($this->cart->add($this->memberId, $id, 1)->added);
        $this->assertSame([$id => 3], $this->lines($this->memberId));
    }

    public function testDealProductIsOnePerMember(): void
    {
        $id = $this->product(10);
        $this->deal($id);
        $message = '특가 상품은 1인 1개만 살 수 있습니다. 이미 장바구니에 담겨 있습니다.';

        $two = $this->cart->add($this->memberId, $id, 2);
        $this->assertSame(['deal_limit', $message], [$two->reason, $two->message]);
        $this->assertTrue($this->cart->add($this->memberId, $id, 1)->added);
        $again = $this->cart->add($this->memberId, $id, 1);
        $this->assertSame(['deal_limit', $message], [$again->reason, $again->message]);
        $this->assertSame([$id => 1], $this->lines($this->memberId));
    }

    public function testEachMemberHasTheirOwnLimit(): void
    {
        $id = $this->product(3);

        $this->cart->add($this->memberId, $id, 3);

        $this->assertTrue($this->cart->add($this->otherMemberId, $id, 3)->added);
        $this->assertSame([$id => 3], $this->lines($this->otherMemberId));
    }

    /** 13단계 Task 2: 수량 변경과 빼기도 이 클래스가 한다. 본인 줄만: 다른 회원의 줄 번호를 넣어도 아무것도 안 바뀐다 */
    public function testChangeQuantityAndRemoveTouchOnlyTheMembersOwnLine(): void
    {
        $product = $this->product(10);
        $this->cart->add($this->memberId, $product, 2);
        $this->cart->add($this->otherMemberId, $product, 3);
        $mine = (int) db_connect()->table('cart_items')->where('member_id', $this->memberId)->get()->getRow()->id;

        $this->cart->changeQuantity($this->otherMemberId, $mine, 9);
        $this->cart->remove($this->otherMemberId, $mine);
        $this->assertSame([[$product => 2], [$product => 3]], [$this->lines($this->memberId), $this->lines($this->otherMemberId)]);

        $this->cart->changeQuantity($this->memberId, $mine, 5);
        $this->assertSame([[$product => 5], [$product => 3]], [$this->lines($this->memberId), $this->lines($this->otherMemberId)]);

        $this->cart->remove($this->memberId, $mine);
        $this->assertSame([[], [$product => 3]], [$this->lines($this->memberId), $this->lines($this->otherMemberId)]);
    }

    public function testLimitIsTheSmallerOfNinetyNineAndStockAndOneForDeals(): void
    {
        $this->assertSame(5, Cart::limit(5, false));
        $this->assertSame(99, Cart::limit(500, false));
        $this->assertSame(1, Cart::limit(5, true));
        $this->assertSame(0, Cart::limit(0, true));
    }

    public function testCi4ServiceGivesACart(): void
    {
        $this->assertInstanceOf(Cart::class, Services::cart(false));
    }
}
