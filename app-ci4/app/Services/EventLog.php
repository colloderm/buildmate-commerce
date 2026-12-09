<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * 고객 행동 이벤트 기록 (6단계 Task 1, 설계 5.4, ADR 007). 사용: service('eventLog')
 *
 * 왜 이렇게 만들었나:
 * - 통계용 기록이라 실패해도 고객 요청을 실패시키면 안 된다 → record()는 예외를 밖으로 던지지 않고 오류 로그만 남긴다
 * - 방문자 번호(쿠키 bm_vid)를 읽고 쓰는 일은 요청·응답이 있는 컨트롤러가 한다 (BaseController::track).
 *   이 클래스는 DB만 알아서 결제 승인처럼 서비스 안에서도 그대로 부를 수 있다
 * - 새로고침 연타로 숫자가 부풀지 않게 상품 조회·견적 문제만 시간 창 안에서 한 번만 남긴다.
 *   담기·주문서·결제·견적 저장은 상태가 바뀌는 행동이라 그대로 쌓는다
 */
class EventLog
{
    /** 방문자 쿠키: 22자 무작위, 1년, HttpOnly·Lax (설정은 BaseController::track) */
    public const COOKIE   = 'bm_vid';
    public const LIFETIME = 365 * 86400;

    /** 기록하는 종류 (그 밖의 종류는 무시: 오타로 통계에 없는 종류가 쌓이지 않게) */
    public const TYPES = ['product_view', 'cart_add', 'checkout_enter', 'payment_approved', 'build_save', 'build_problem'];

    /** 같은 방문자의 같은 행동을 한 번만 세는 시간 창 (초): 상품 조회 30분, 견적 문제 하루 */
    private const WINDOWS = ['product_view' => 1800, 'build_problem' => 86400];

    private const ID_CHARS  = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    private const ID_LENGTH = 22;   // 64^22 = 132비트: 남의 방문자 번호를 맞힐 수 없다

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public static function newVisitorId(): string
    {
        $id = '';
        for ($i = 0; $i < self::ID_LENGTH; $i++) {
            $id .= self::ID_CHARS[random_int(0, strlen(self::ID_CHARS) - 1)];
        }

        return $id;
    }

    /** 쿠키 값이 방문자 번호 형식인지 (누구나 쿠키를 고칠 수 있으므로 형식이 틀리면 새로 만든다) */
    public static function isVisitorId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{22}$/', $value) === 1;
    }

    /**
     * 이벤트 한 줄. 실패해도 예외를 던지지 않는다.
     *
     * @param array{product_id?: int, order_id?: int, data?: array<string, mixed>} $fields
     */
    public function record(string $type, string $visitorId, ?int $memberId, array $fields = []): void
    {
        if (! in_array($type, self::TYPES, true) || ! self::isVisitorId($visitorId)) {
            return;
        }

        $data = isset($fields['data']) ? json_encode($fields['data'], JSON_UNESCAPED_UNICODE) : null;
        $now  = time();

        try {
            if (isset(self::WINDOWS[$type]) && $this->seenRecently($type, $visitorId, $fields['product_id'] ?? null, $data, $now - self::WINDOWS[$type])) {
                return;
            }
            $this->db->table('events')->insert([
                'type'       => $type,
                'visitor_id' => $visitorId,
                'member_id'  => $memberId,
                'product_id' => $fields['product_id'] ?? null,
                'order_id'   => $fields['order_id'] ?? null,
                'data'       => $data,
                'created_at' => date('Y-m-d H:i:s', $now),
            ]);
        } catch (Throwable $e) {
            log_message('error', "이벤트 기록 실패 ({$type}): {$e->getMessage()}");
        }
    }

    /**
     * 시간 창 안에 같은 행동이 이미 있는가. 상품 조회는 상품 번호로, 견적 문제는 값(JSON: 규칙 + 부품)으로 같음을 본다.
     * shortcut: 확인과 넣기 사이에 같은 요청이 동시에 오면 2줄이 될 수 있다. 통계용이라 감수 (정확히 1줄이 필요하면 UNIQUE 키 표로)
     */
    private function seenRecently(string $type, string $visitorId, ?int $productId, ?string $data, int $since): bool
    {
        $sql      = 'SELECT 1 FROM events WHERE visitor_id = ? AND created_at >= ? AND type = ?';
        $bindings = [$visitorId, date('Y-m-d H:i:s', $since), $type];
        if ($productId !== null) {
            $sql .= ' AND product_id = ?';
            $bindings[] = $productId;
        }
        if ($data !== null) {
            $sql .= ' AND data = CAST(? AS JSON)';   // JSON끼리 비교: 공백·표기 차이와 상관없이 같은 값이면 같다
            $bindings[] = $data;
        }

        return $this->db->query($sql . ' LIMIT 1', $bindings)->getRow() !== null;
    }
}
