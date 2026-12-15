<?php

namespace Tests\Support;

use PDO;

/**
 * 테스트 DB의 App 테이블을 비운다 (3단계 Task 1).
 *
 * 왜 한 곳에 모았나: 테이블마다 외래 키가 있어 자식 테이블부터 지워야 한다. 주문(orders)은 회원을
 * 삭제 금지(RESTRICT)로 가리키므로, 테스트마다 `DELETE FROM members`만 하면 다른 테스트가 남긴 주문 때문에
 * 실패한다. 새 테이블이 생기면 이 목록 한 곳에만 (자식이 부모보다 앞에 오도록) 추가한다.
 * TRUNCATE를 쓰지 않는 이유: 외래 키가 걸린 테이블은 TRUNCATE할 수 없다.
 */
final class ResetTables
{
    /** 지우는 순서 = 자식 → 부모 */
    private const TABLES = [
        'stats_daily',          // 외래 키 없음, 통계 일별 집계 (6단계 Task 3)
        'events',               // 외래 키 없음 (6단계 Task 1)
        'build_items',          // 견적·상품을 가리킴 (5단계 Task 10)
        'builds',               // 회원을 가리킴 (5단계 Task 10)
        'review_photos',        // 리뷰를 가리킴 (3단계 Task 8)
        'reviews',              // 주문 상품·회원·상품을 가리킴 (3단계 Task 8)
        'product_questions',    // 상품·회원·관리자를 가리킴 (8단계 Task 3)
        'payment_cancels',      // 결제를 가리킴 (3단계 Task 5)
        'payments',             // 주문을 가리킴 (3단계 Task 5)
        'point_usages',         // 주문·적립 건을 가리킴 (3단계 Task 3)
        'point_entries',        // 회원·주문·주문 상품을 가리킴 (3단계 Task 3)
        'order_item_status_logs',
        'order_items',          // 선점을 가리킴 (3단계 Task 5) → stock_reservations보다 먼저
        'stock_reservations',   // 회원·상품·주문·특가를 가리킴 (3단계 Task 2·6)
        'orders',
        'special_deals',        // 상품을 가리킴 (3단계 Task 6)
        'cart_items',
        'wishlist_items',       // 회원·상품을 가리킴 (12단계 Task 2)
        'login_attempts',
        'admin_action_logs',    // 관리자를 가리킴 (4단계 Task 2)
        'admins',               // 관리자 계정 (4단계 Task 1)
        'auth_tokens',
        'members',
        'compatibility_rules',  // 스펙 항목을 가리킴 (5단계 Task 8) → spec_attributes보다 먼저
        'product_spec_options', // 상품·항목·선택지를 가리킴 (5단계 Task 1)
        'product_spec_numbers', // 상품·항목을 가리킴 (5단계 Task 1)
        'spec_options',         // 항목을 가리킴 (5단계 Task 1)
        'spec_attributes',      // 카테고리를 가리킴 (5단계 Task 1) → categories보다 먼저
        'product_price_history', // 상품을 가리킴 (8단계 Task 1, CASCADE지만 순서를 맞춰 둔다)
        'best_sellers',         // 상품을 가리킴 (12단계 Task 1)
        'products',
        'categories',
    ];

    /** 자기 자신을 가리키는 테이블: 가리키는 줄(예: 소멸 줄 → 적립 줄)을 먼저 지워야 한다 */
    private const SELF_REFERENCES = [
        'point_entries' => 'earn_entry_id',
    ];

    public static function clear(PDO $pdo): void
    {
        // 테이블·칼럼 이름은 위 상수에서만 온다 (입력값 아님)
        foreach (self::TABLES as $table) {
            if (isset(self::SELF_REFERENCES[$table])) {
                $pdo->exec("DELETE FROM {$table} WHERE " . self::SELF_REFERENCES[$table] . ' IS NOT NULL');
            }
            $pdo->exec("DELETE FROM {$table}");
        }
    }
}
