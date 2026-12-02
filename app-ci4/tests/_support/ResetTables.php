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
        'stock_reservations',   // 회원·상품·주문을 가리킴 (3단계 Task 2)
        'order_item_status_logs',
        'order_items',
        'orders',
        'cart_items',
        'login_attempts',
        'auth_tokens',
        'members',
        'products',
        'categories',
    ];

    public static function clear(PDO $pdo): void
    {
        foreach (self::TABLES as $table) {
            $pdo->exec("DELETE FROM {$table}");   // 테이블 이름은 위 상수에서만 온다 (입력값 아님)
        }
    }
}
