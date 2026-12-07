<?php

namespace Tests\Support;

use CodeIgniter\Database\BaseConnection;

/**
 * 리뷰 한 건을 테스트 DB에 만드는 도우미 (4단계 Task 10: ReviewModerationTest·AdminReviewsTest 공용).
 *
 * 리뷰는 주문 상품(order_item_id UNIQUE)에 매달리므로 카테고리 → 상품 → 회원 → 주문 → 주문 상품 → 리뷰를 차례로 넣는다.
 * 실제 구매 흐름(결제·구매 확정)은 OrdersTest·CheckoutServiceTest가 보고, 여기서는 관리자 화면에 필요한 줄만 만든다.
 */
trait ReviewFixture
{
    private ?int $fixtureCategoryId = null;

    /** 상품 하나 (브랜드 + 이름). 카테고리는 처음 한 번만 만든다 */
    private function reviewProduct(BaseConnection $db, string $brand, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        if ($this->fixtureCategoryId === null) {
            $db->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->fixtureCategoryId = (int) $db->insertID();
        }
        $db->table('products')->insert([
            'category_id' => $this->fixtureCategoryId, 'brand' => $brand, 'name' => $name, 'price' => 100000, 'stock' => 10,
            'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $db->insertID();
    }

    /**
     * 회원이 상품을 사서 쓴 리뷰 하나. 회원은 이메일로 한 번만 만든다.
     *
     * @param array<string, mixed> $extra reviews 칸 덮어쓰기 (is_hidden, reply …)
     */
    private function review(BaseConnection $db, int $productId, string $email, string $name, int $rating, string $content, array $extra = []): int
    {
        $now    = date('Y-m-d H:i:s');
        $member = $db->table('members')->select('id')->where('email', $email)->get()->getRowArray();
        if ($member === null) {
            $db->table('members')->insert(['email' => $email, 'password_hash' => 'x', 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
            $memberId = (int) $db->insertID();
        } else {
            $memberId = (int) $member['id'];
        }

        $db->table('orders')->insert([
            'order_no' => 'BM-R' . bin2hex(random_bytes(4)), 'member_id' => $memberId, 'order_key' => bin2hex(random_bytes(32)),
            'items_total' => 100000, 'points_used' => 0, 'paid_total' => 100000,
            'receiver_name' => '테스트', 'receiver_phone' => '010-0000-0000', 'address' => '시뮬레이션', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('order_items')->insert([
            'order_id' => $db->insertID(), 'product_id' => $productId, 'product_name' => '리뷰 상품', 'unit_price' => 100000, 'quantity' => 1,
            'line_total' => 100000, 'points_used' => 0, 'paid_amount' => 100000, 'status' => 'confirmed', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('reviews')->insert($extra + [
            'order_item_id' => $db->insertID(), 'member_id' => $memberId, 'product_id' => $productId,
            'rating' => $rating, 'content' => $content, 'is_hidden' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $db->insertID();
    }
}
