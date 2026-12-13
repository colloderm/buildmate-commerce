<?php

namespace Tests\Support;

use CodeIgniter\Database\BaseConnection;

/**
 * 상품 Q&A 테스트 도우미 (8단계 Task 3: ProductQuestionsTest·상세 화면·관리자 화면 공용).
 *
 * 질문은 "그 상품을 산 회원"만 쓸 수 있어서, 회원 → 주문 → 주문 상품(원하는 상태)을 먼저 만든다.
 * 실제 결제 흐름은 CheckoutServiceTest가 보고, 여기서는 Q&A 규칙에 필요한 줄만 넣는다. 상품은 ReviewFixture::reviewProduct로 만든다.
 */
trait QuestionFixture
{
    /** 회원 하나 (이메일로 한 번만). 비밀번호는 상세 화면 로그인용 pass1234! */
    private function member(BaseConnection $db, string $email, string $name = '구매자'): int
    {
        $row = $db->table('members')->select('id')->where('email', $email)->get()->getRowArray();
        if ($row !== null) {
            return (int) $row['id'];
        }
        $now = date('Y-m-d H:i:s');
        $db->table('members')->insert([
            'email' => $email, 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT), 'name' => $name,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $db->insertID();
    }

    /** 회원이 상품을 주문한 줄 하나 (주문 상품 상태 = $status). 회원 번호를 돌려준다 */
    private function purchase(BaseConnection $db, int $productId, string $email, string $status = 'paid', string $name = '구매자'): int
    {
        $memberId = $this->member($db, $email, $name);
        $now      = date('Y-m-d H:i:s');
        $db->table('orders')->insert([
            'order_no' => 'BM-Q' . bin2hex(random_bytes(4)), 'member_id' => $memberId, 'order_key' => bin2hex(random_bytes(32)),
            'items_total' => 100000, 'points_used' => 0, 'paid_total' => 100000,
            'receiver_name' => '테스트', 'receiver_phone' => '010-0000-0000', 'address' => '시뮬레이션', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('order_items')->insert([
            'order_id' => $db->insertID(), 'product_id' => $productId, 'product_name' => 'Q&A 상품', 'unit_price' => 100000, 'quantity' => 1,
            'line_total' => 100000, 'points_used' => 0, 'paid_amount' => 100000, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $memberId;
    }

    /**
     * 질문 한 줄을 바로 넣는다 (목록·관리자 화면 준비용. 쓰기 규칙은 ProductQuestions::ask가 보고 테스트도 그쪽으로)
     *
     * @param array<string, mixed> $extra product_questions 칸 덮어쓰기 (answer, answered_at, created_at …)
     */
    private function question(BaseConnection $db, int $productId, int $memberId, string $content, bool $private = false, array $extra = []): int
    {
        $now = date('Y-m-d H:i:s');
        $db->table('product_questions')->insert($extra + [
            'product_id' => $productId, 'member_id' => $memberId, 'content' => $content, 'is_private' => (int) $private,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $db->insertID();
    }
}
