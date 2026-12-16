<?php

namespace Tests\Repositories;

use App\Repositories\ReviewRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 리뷰 읽기 (13단계 Task 2). 구현보다 먼저 썼다.
 * 관리자 검색 조건과 사진 응답은 AdminReviewsTest가 본다. 여기서는 숨긴 리뷰가 새지 않는지, 쪽을 넘겨도 빠지거나 겹치지 않는지를 지킨다.
 */
final class ReviewRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ReviewRepository $reviews;
    private int $memberId;
    private int $productId;
    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->reviews  = new ReviewRepository($this->database);

        $at = ['created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];
        $this->database->table('members')->insert(['email' => 'buyer@test.local', 'password_hash' => 'x', 'name' => '홍길동'] + $at);
        $this->memberId = (int) $this->database->insertID();
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1] + $at);
        $this->database->table('products')->insert([
            'category_id' => (int) $this->database->insertID(), 'name' => 'RTX 4060', 'brand' => '테스트', 'price' => 1000, 'stock' => 10, 'status' => 'on_sale',
        ] + $at);
        $this->productId = (int) $this->database->insertID();
        $this->database->table('orders')->insert([
            'order_no' => 'BM-1', 'member_id' => $this->memberId, 'order_key' => str_repeat('a', 64), 'items_total' => 1000, 'paid_total' => 1000,
            'receiver_name' => '받는이', 'receiver_phone' => '010-0000-0000', 'address' => '가상시',
        ] + $at);
        $this->orderId = (int) $this->database->insertID();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 리뷰는 주문 상품 한 줄에 하나라 주문 상품도 함께 만든다 */
    private function review(int $rating, bool $hidden = false): int
    {
        $at = ['created_at' => '2026-12-02 00:00:00', 'updated_at' => '2026-12-02 00:00:00'];   // 모두 같은 시각: 순서는 번호로 정해져야 한다
        $this->database->table('order_items')->insert([
            'order_id' => $this->orderId, 'product_id' => $this->productId, 'product_name' => 'RTX 4060', 'unit_price' => 1000,
            'quantity' => 1, 'line_total' => 1000, 'paid_amount' => 1000, 'status' => 'confirmed',
        ] + $at);
        $this->database->table('reviews')->insert([
            'order_item_id' => (int) $this->database->insertID(), 'product_id' => $this->productId, 'member_id' => $this->memberId,
            'rating' => $rating, 'content' => '좋아요', 'is_hidden' => $hidden ? 1 : 0,
        ] + $at);

        return (int) $this->database->insertID();
    }

    private function photo(int $reviewId, int $order): int
    {
        $this->database->table('review_photos')->insert([
            'review_id' => $reviewId, 'file_name' => "p{$reviewId}-{$order}.png", 'mime' => 'image/png', 'size' => 1, 'sort_order' => $order, 'created_at' => '2026-12-02 00:00:00',
        ]);

        return (int) $this->database->insertID();
    }

    public function test_no_reviews_is_zero_not_null(): void
    {
        $this->assertSame(['total' => 0, 'average' => 0.0], $this->reviews->stats($this->productId));
        $this->assertSame([], $this->reviews->shown($this->productId, 20, 0));
    }

    public function test_hidden_reviews_are_left_out_of_the_list_and_average(): void
    {
        $five = $this->review(5);
        $four = $this->review(4);
        $this->review(1, hidden: true);

        $this->assertSame(['total' => 2, 'average' => 4.5], $this->reviews->stats($this->productId));
        $this->assertSame([$four, $five], array_map('intval', array_column($this->reviews->shown($this->productId, 20, 0), 'id')));
    }

    /** 같은 시각에 쓴 리뷰도 쪽을 넘길 때 빠지거나 두 번 나오지 않는다 (번호가 큰 것부터) */
    public function test_pages_do_not_skip_or_repeat_reviews(): void
    {
        $ids = [$this->review(5), $this->review(4), $this->review(3)];

        $pages = [...$this->reviews->shown($this->productId, 2, 0), ...$this->reviews->shown($this->productId, 2, 2)];

        $this->assertSame(array_reverse($ids), array_map('intval', array_column($pages, 'id')));
    }

    public function test_photos_are_grouped_by_review_in_upload_order(): void
    {
        $first  = $this->review(5);
        $second = $this->review(4);
        $later  = $this->photo($first, 2);
        $early  = $this->photo($first, 1);

        $this->assertSame([$first => [$early, $later]], $this->reviews->photos([$first, $second]));
        $this->assertSame([], $this->reviews->photos([]));
        $this->assertSame('image/png', $this->reviews->photoFile($early)['mime']);
        $this->assertNull($this->reviews->photoFile($later + 99));
    }

    /** 관리자 검색·상세는 숨긴 리뷰도 나온다 */
    public function test_admin_sees_hidden_reviews(): void
    {
        $hidden = $this->review(1, hidden: true);
        $this->review(5);
        $all = ['state' => '', 'reply' => '', 'rating' => 0, 'q' => ''];

        $this->assertSame(2, $this->reviews->search($all, 1, 0)['total']);
        $this->assertCount(1, $this->reviews->search($all, 1, 0)['rows']);
        $this->assertSame([$hidden], array_map('intval', array_column($this->reviews->search(['state' => 'hidden'] + $all, 50, 0)['rows'], 'id')));
        $this->assertSame(['total' => 0, 'rows' => []], $this->reviews->search(['q' => '없는 상품'] + $all, 50, 0));
        $this->assertSame(['BM-1', '홍길동'], [$this->reviews->find($hidden)['order_no'], $this->reviews->find($hidden)['author']]);
        $this->assertNull($this->reviews->find($hidden + 99));
    }

    /** 첫 화면 "답변 없는 리뷰": 숨긴 리뷰는 할 일이 아니다 */
    public function test_unanswered_count_skips_answered_and_hidden_reviews(): void
    {
        $this->review(5);
        $this->review(1, hidden: true);
        $this->database->table('reviews')->where('id', $this->review(4))->update(['reply' => '감사합니다']);

        $this->assertSame(1, $this->reviews->unansweredCount());
    }
}
