<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use LogicException;
use RuntimeException;

/**
 * 주문 상품 상태 규칙 (3단계 Task 1). 주문 상태가 어떤 순서로만 바뀔 수 있는지 정하는 유일한 곳이다.
 *
 * 왜 한 곳에 모으나: 결제(Task 5), 고객 부분 취소·구매 확정(Task 7), 관리자(4단계)가 모두 상태를 바꾼다.
 * 각자 규칙을 가지면 "배송완료 → 결제완료" 같은 잘못된 변경을 어느 한 곳이 허용하게 된다 (설계 4.2 "같은 규칙을
 * 두 곳에 구현하지 않는다", 6.3). 레거시(리뷰)는 상태를 읽기만 한다.
 *
 * 상태는 주문이 아니라 주문 상품마다 바뀐다(부분 취소). 주문 전체 상태는 저장하지 않고 summarize()로 계산한다.
 */
final class OrderStatus
{
    public const PENDING_PAYMENT = 'pending_payment';
    public const PAID            = 'paid';
    public const PREPARING       = 'preparing';
    public const SHIPPING        = 'shipping';
    public const DELIVERED       = 'delivered';
    public const CONFIRMED       = 'confirmed';
    public const CANCELLED       = 'cancelled';
    public const REFUNDED        = 'refunded';

    /** 모든 상태. 앞의 6개는 진행 순서대로다 (summarize()가 "가장 덜 진행된 상태"를 고를 때 이 순서를 쓴다) */
    public const ALL = [
        self::PENDING_PAYMENT, self::PAID, self::PREPARING, self::SHIPPING, self::DELIVERED, self::CONFIRMED,
        self::CANCELLED, self::REFUNDED,
    ];

    /**
     * 허용되는 변경: 지금 상태 => 바꿀 수 있는 상태들. 여기 없는 변경은 전부 거부한다.
     * - 취소는 배송 전(결제대기·결제완료·상품준비중)까지만. 배송이 시작되면 환불(배송완료 뒤, 4단계 관리자)로 처리
     * - 구매확정·취소·환불은 끝 상태라 더 바뀌지 않는다
     */
    private const TRANSITIONS = [
        self::PENDING_PAYMENT => [self::PAID, self::CANCELLED],   // 결제 승인 / 결제 실패·포기
        self::PAID            => [self::PREPARING, self::CANCELLED],
        self::PREPARING       => [self::SHIPPING, self::CANCELLED],
        self::SHIPPING        => [self::DELIVERED],
        self::DELIVERED       => [self::CONFIRMED, self::REFUNDED],
    ];

    /** 화면에 보일 이름 */
    private const LABELS = [
        self::PENDING_PAYMENT => '결제대기',
        self::PAID            => '결제완료',
        self::PREPARING       => '상품준비중',
        self::SHIPPING        => '배송중',
        self::DELIVERED       => '배송완료',
        self::CONFIRMED       => '구매확정',
        self::CANCELLED       => '취소',
        self::REFUNDED        => '환불',
    ];

    /** 이력에 남길 수 있는 "누가" */
    private const ACTORS = ['member', 'system', 'admin'];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function label(string $status): string
    {
        return self::LABELS[$status] ?? throw new LogicException("알 수 없는 주문 상태: {$status}");
    }

    /**
     * 주문 상품 하나의 상태를 $from → $to로 바꾸고 이력을 한 줄 남긴다 (둘을 한 트랜잭션으로).
     *
     * "지금 상태가 $from일 때만 바꾼다"를 UPDATE 조건에 넣었다. 같은 요청이 동시에 두 번 와도(결제 승인 연타 등)
     * DB가 한 번만 바꾸고, 늦은 쪽은 바뀐 줄이 0개라 실패한다. 읽고 → 확인하고 → 쓰는 방식은 그 사이에 끼어들 수 있다.
     * 호출한 쪽이 이미 트랜잭션 안이면(주문 생성 등) CI4가 안쪽 트랜잭션을 바깥에 합쳐 준다.
     *
     * @param string   $actorType member | system | admin
     * @param int|null $actorId   회원·관리자 번호, 시스템이면 null
     *
     * @throws LogicException   규칙에 없는 변경 (호출한 코드의 실수 → DB를 건드리지 않는다)
     * @throws RuntimeException 지금 상태가 $from이 아님 (이미 다른 요청이 바꿨거나 없는 주문 상품)
     */
    public static function transition(
        BaseConnection $db,
        int $itemId,
        string $from,
        string $to,
        string $actorType,
        ?int $actorId,
    ): void {
        if (! self::canTransition($from, $to)) {
            throw new LogicException("허용되지 않은 주문 상태 변경: {$from} → {$to}");
        }
        if (! in_array($actorType, self::ACTORS, true)) {
            throw new LogicException("알 수 없는 변경 주체: {$actorType}");
        }

        $now = date('Y-m-d H:i:s');   // 시간은 PHP에서 계산 (프로젝트 규칙)

        $db->transBegin();
        try {
            $db->table('order_items')
                ->where('id', $itemId)
                ->where('status', $from)
                ->update(['status' => $to, 'updated_at' => $now]);

            if ($db->affectedRows() !== 1) {
                throw new RuntimeException("주문 상품 {$itemId}의 지금 상태가 {$from}이 아닙니다.");
            }

            $db->table('order_item_status_logs')->insert([
                'order_item_id' => $itemId,
                'from_status'   => $from,
                'to_status'     => $to,
                'actor_type'    => $actorType,
                'actor_id'      => $actorId,
                'created_at'    => $now,
            ]);

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
    }

    /** 배송 흐름의 다음 칸 (개발용 배송 진행). 구매 확정은 고객이 하므로 배송완료에서 멈춘다 */
    private const NEXT_DELIVERY_STEP = [
        self::PAID      => self::PREPARING,
        self::PREPARING => self::SHIPPING,
        self::SHIPPING  => self::DELIVERED,
    ];

    /**
     * 주문 상품을 배송 흐름에서 한 칸 진행한다 (시스템이 바꾼 것으로 기록). 3단계 Task 7의 `spark orders:advance`가 쓴다:
     * 관리자 배송 처리(4단계)가 생기기 전에 화면에서 "배송완료 → 구매 확정"을 확인하기 위한 개발용 도구.
     *
     * @return string|null 바뀐 상태. 움직일 칸이 없으면(결제 전·배송완료 뒤·취소) null
     */
    public static function advanceDelivery(BaseConnection $db, int $itemId): ?string
    {
        $status = $db->table('order_items')->select('status')->where('id', $itemId)->get()->getRow()?->status;
        $next   = self::NEXT_DELIVERY_STEP[$status] ?? null;
        if ($next !== null) {
            self::transition($db, $itemId, $status, $next, 'system', null);
        }

        return $next;
    }

    /** 관리자 일괄 진행 한 번에 움직일 수 있는 주문 상품 수 (4단계 계획서 확정 값) */
    public const ADVANCE_LIMIT = 100;

    /**
     * 여러 주문 상품을 $from 단계에서 다음 칸으로 한 칸씩 진행한다 (4단계 Task 4, 관리자 배송 처리).
     *
     * 줄마다 따로 트랜잭션: "조건부 상태 변경 + 이력 + $record(작업 로그)"가 그 줄 안에서 함께 커밋·취소된다.
     * 그사이 다른 관리자가 먼저 바꾼 줄은 전체를 실패시키지 않고 건너뛴 목록에 이유와 함께 넣는다
     * (예전 화면에서 같은 진행을 두 번 눌러도 줄마다 한 번만 바뀐다). $record가 던지면 그 줄을 되돌리고 그대로 올린다.
     *
     * @param list<int>     $itemIds
     * @param callable|null $record  function(int $itemId, string $from, string $to): void — 줄마다 같은 트랜잭션 안에서 부름
     * @return array{changed: list<int>, skipped: list<array{id: int, reason: string}>}
     *
     * @throws \InvalidArgumentException ADVANCE_LIMIT 초과
     * @throws LogicException            배송 흐름에 다음 칸이 없는 단계 (구매 확정은 고객이 한다)
     */
    public static function advanceMany(BaseConnection $db, array $itemIds, string $from, string $actorType, ?int $actorId, ?callable $record = null): array
    {
        if (count($itemIds) > self::ADVANCE_LIMIT) {
            throw new \InvalidArgumentException('한 번에 ' . self::ADVANCE_LIMIT . '건까지 진행할 수 있습니다.');
        }
        $to = self::NEXT_DELIVERY_STEP[$from] ?? throw new LogicException("다음 배송 단계가 없는 상태: {$from}");

        $result = ['changed' => [], 'skipped' => []];
        foreach ($itemIds as $itemId) {
            $db->transBegin();
            try {
                self::transition($db, $itemId, $from, $to, $actorType, $actorId);
                if ($record !== null) {
                    $record($itemId, $from, $to);
                }
                $db->transCommit();
                $result['changed'][] = $itemId;
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
                $db->transRollback();
                throw $e;   // DB 오류는 건너뜀이 아니다 (DatabaseException도 RuntimeException이라 먼저 걸러 낸다)
            } catch (RuntimeException) {
                $db->transRollback();
                $result['skipped'][] = ['id' => $itemId, 'reason' => '그사이 상태가 바뀌었습니다.'];
            } catch (\Throwable $e) {
                $db->transRollback();
                throw $e;
            }
        }

        return $result;
    }

    /**
     * 주문 전체 상태를 주문 상품들의 상태로 계산한다 (저장하지 않음: 두 곳에 두면 어긋날 수 있다).
     *
     * - 취소·환불된 상품은 빼고, 남은 상품 중 **가장 덜 진행된 상태**가 주문 상태다
     *   (하나라도 아직 준비 중이면 주문은 "상품준비중")
     * - 일부만 취소·환불됐으면 partial_cancel = true (화면: "배송중 (일부 취소)")
     * - 남은 상품이 없으면 전부 환불일 때만 "환불", 그 밖(취소 섞임)은 "취소"
     *
     * @param list<string> $itemStatuses
     * @return array{status: string, partial_cancel: bool}
     */
    public static function summarize(array $itemStatuses): array
    {
        if ($itemStatuses === []) {
            throw new LogicException('주문 상품이 없는 주문입니다.');
        }

        $ended  = [self::CANCELLED, self::REFUNDED];
        $active = array_values(array_filter($itemStatuses, static fn (string $s): bool => ! in_array($s, $ended, true)));

        if ($active === []) {
            $allRefunded = array_unique($itemStatuses) === [self::REFUNDED];

            return ['status' => $allRefunded ? self::REFUNDED : self::CANCELLED, 'partial_cancel' => false];
        }

        // ALL의 앞 6개가 진행 순서이므로, 위치(인덱스)가 가장 작은 상태가 가장 덜 진행된 상태다
        $leastProgressed = $active[0];
        foreach ($active as $status) {
            if (array_search($status, self::ALL, true) < array_search($leastProgressed, self::ALL, true)) {
                $leastProgressed = $status;
            }
        }

        return ['status' => $leastProgressed, 'partial_cancel' => count($active) < count($itemStatuses)];
    }
}
