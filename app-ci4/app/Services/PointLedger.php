<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use LogicException;
use RuntimeException;

/**
 * 적립금 원장 (3단계 Task 3, 설계 7). 적립금이 바뀌는 곳은 전부 이 클래스를 거친다.
 *
 * 규칙
 * - 적립: 구매 확정한 주문 상품의 실결제액 1%(원 미만 버림), 유효기간 1년 (Task 7이 부른다)
 * - 사용: 만료일이 가까운 적립 건부터 (Task 5 주문 생성)
 * - 복구: 취소한 만큼 원래 만료일 그대로 돌려준다. 만료일이 늦은 적립 건부터 돌려주고,
 *         이미 만료된 적립 건 몫은 돌려주지 않는다(소실) (Task 7 부분 취소)
 * - 잔액: 만료되지 않은 적립 건의 남은 금액 합. 소멸 처리(expire)를 하지 않아도 잔액은 맞다
 * - 관리자 지급(grant): 적립과 같은 1년짜리 적립 건(type earn) + 누가·왜. 관리자 회수(revoke): 사용과 같은 순서로 빼고 revoke 줄 (4단계 Task 9)
 *
 * 모든 메서드는 "지금 시각"($now, 'Y-m-d H:i:s')을 받을 수 있다. 비우면 현재 시각. 시간은 PHP에서 계산한다(프로젝트 규칙).
 */
final class PointLedger
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** 실결제액에 대한 적립액: 1%, 원 단위 아래 버림 */
    public static function earnAmountFor(int $paidAmount): int
    {
        return intdiv($paidAmount, 100);
    }

    /**
     * 적립 건을 만든다 (만료 = 지금 + 1년). 같은 주문 상품으로 두 번 적립하면 DB 유일 제약이 막는다(예외).
     *
     * @return int|null 적립 건 번호, 금액이 0이면 아무것도 남기지 않고 null
     */
    public function earn(int $memberId, int $amount, int $orderItemId, ?string $now = null): ?int
    {
        if ($amount < 0) {
            throw new LogicException("적립 금액은 0 이상이어야 합니다: {$amount}");
        }
        if ($amount === 0) {
            return null;
        }

        $now ??= date('Y-m-d H:i:s');
        $this->db->table('point_entries')->insert([
            'member_id'     => $memberId,
            'type'          => 'earn',
            'amount'        => $amount,
            'remaining'     => $amount,
            'expires_at'    => date('Y-m-d H:i:s', strtotime('+1 year', strtotime($now))),
            'order_item_id' => $orderItemId,
            'created_at'    => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * 주문에 적립금을 쓴다. 만료일이 가까운 적립 건부터 빼고, 건별로 사용 내역을 남긴다.
     *
     * 동시 사용 방지: 같은 회원이 두 탭에서 동시에 결제하면 둘 다 같은 잔액을 보고 쓸 수 있다.
     * 여러 적립 건에 걸쳐 빼야 해서 재고처럼 줄 하나의 조건부 UPDATE로는 안 되므로, 그 회원의 쓸 수 있는 적립 건을
     * SELECT … FOR UPDATE로 잠근다. 두 번째 요청은 첫 요청이 끝날 때까지 기다렸다가 줄어든 잔액을 본다.
     * 호출한 쪽이 이미 트랜잭션 안이면(주문 생성) CI4가 안쪽 트랜잭션을 바깥에 합쳐 잠금이 주문 생성 끝까지 유지된다.
     *
     * @throws RuntimeException 잔액 부족 (아무것도 바뀌지 않는다)
     */
    public function use(int $memberId, int $amount, int $orderId, ?string $now = null): void
    {
        if ($amount < 1) {
            throw new LogicException("사용 금액은 1 이상이어야 합니다: {$amount}");
        }
        $now ??= date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            foreach ($this->takeLots($memberId, $amount, $now) as $lotId => $take) {
                $this->db->table('point_usages')->insert([
                    'order_id' => $orderId, 'earn_entry_id' => $lotId, 'amount' => $take, 'returned' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $this->db->table('point_entries')->insert([
                'member_id' => $memberId, 'type' => 'use', 'amount' => $amount, 'order_id' => $orderId, 'created_at' => $now,
            ]);

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 관리자 수동 지급 (4단계 Task 9): 구매 확정 적립과 똑같은 1년짜리 적립 건에 누가·왜를 남긴다.
     * 같은 적립 건이라 결제 사용·소멸·소멸 안내·취소 복구가 그대로 적용된다. 입력 검사·작업 로그는 PointAdjustment가 한다.
     *
     * @return int 적립 건 번호
     */
    public function grant(int $memberId, int $amount, int $adminId, string $reason, ?string $now = null): int
    {
        if ($amount < 1) {
            throw new LogicException("지급 금액은 1 이상이어야 합니다: {$amount}");
        }
        $now ??= date('Y-m-d H:i:s');
        $this->db->table('point_entries')->insert([
            'member_id'  => $memberId,
            'type'       => 'earn',
            'amount'     => $amount,
            'remaining'  => $amount,
            'expires_at' => date('Y-m-d H:i:s', strtotime('+1 year', strtotime($now))),
            'admin_id'   => $adminId,
            'reason'     => $reason,
            'created_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * 관리자 수동 회수 (4단계 Task 9): 쓸 수 있는 잔액에서 사용과 같은 순서(만료일 가까운 것부터)로 빼고 revoke 줄을 남긴다.
     * 사용(use)과 같은 잠금을 거치므로, 고객 결제와 동시에 와도 둘 중 하나는 기다렸다가 줄어든 잔액을 본다 → 음수가 되지 않는다.
     * 회수는 주문과 상관없어 되돌릴(복구할) 일이 없으므로 건별 사용 내역(point_usages)은 남기지 않는다.
     *
     * @throws RuntimeException 잔액 부족 (아무것도 바뀌지 않는다)
     */
    public function revoke(int $memberId, int $amount, int $adminId, string $reason, ?string $now = null): void
    {
        if ($amount < 1) {
            throw new LogicException("회수 금액은 1 이상이어야 합니다: {$amount}");
        }
        $now ??= date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            $this->takeLots($memberId, $amount, $now);
            $this->db->table('point_entries')->insert([
                'member_id' => $memberId, 'type' => 'revoke', 'amount' => $amount, 'admin_id' => $adminId, 'reason' => $reason, 'created_at' => $now,
            ]);
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 쓸 수 있는 적립 건에서 $amount를 만료일이 가까운 것부터 뺀다 (사용·회수 공용). 트랜잭션 안에서만 부른다.
     *
     * 동시 방지: 그 회원의 쓸 수 있는 적립 건을 SELECT … FOR UPDATE로 잠근다. 같은 회원에 대한 두 번째 사용·회수는
     * 첫 요청이 끝날 때까지 기다렸다가 줄어든 잔액을 본다.
     *
     * @return array<int, int> 적립 건 번호 => 뺀 금액
     * @throws RuntimeException 잔액 부족 (부르는 쪽이 롤백한다)
     */
    private function takeLots(int $memberId, int $amount, string $now): array
    {
        $entries = $this->db->prefixTable('point_entries');
        $lots    = $this->db->query(
            "SELECT id, remaining FROM {$entries}
              WHERE member_id = ? AND type = 'earn' AND remaining > 0 AND expires_at > ?
              ORDER BY expires_at, id
              FOR UPDATE",
            [$memberId, $now],
        )->getResultArray();

        if (array_sum(array_column($lots, 'remaining')) < $amount) {
            throw new RuntimeException('적립금 잔액이 부족합니다.');
        }

        $taken = [];
        $left  = $amount;
        foreach ($lots as $lot) {
            $take = min($left, (int) $lot['remaining']);
            $this->db->query("UPDATE {$entries} SET remaining = remaining - ? WHERE id = ?", [$take, (int) $lot['id']]);
            $taken[(int) $lot['id']] = $take;
            $left -= $take;
            if ($left === 0) {
                break;
            }
        }

        return $taken;
    }

    /**
     * 주문이 쓴 적립금 중 $amount를 되돌린다 (부분 취소).
     *
     * - 만료일이 가장 늦은 적립 건부터 돌려준다 (원래 만료일 유지, 고객이 오래 쓸 수 있는 것부터)
     * - 이미 만료된 적립 건 몫은 돌려주지 않고 소실로 센다 (설계 7)
     * - 사용 내역의 returned로 이미 처리한 몫을 기억하므로, 여러 번 불러도 쓴 금액보다 많이 돌려주지 않는다
     *
     * @return array{restored: int, forfeited: int} 돌려준 금액, 만료로 돌려주지 못한 금액
     */
    public function restore(int $orderId, int $amount, ?string $now = null): array
    {
        if ($amount < 0) {
            throw new LogicException("복구 금액은 0 이상이어야 합니다: {$amount}");
        }
        $now ??= date('Y-m-d H:i:s');
        $usagesTable  = $this->db->prefixTable('point_usages');
        $entriesTable = $this->db->prefixTable('point_entries');
        $restored     = 0;
        $forfeited    = 0;
        $memberId     = null;

        $this->db->transBegin();
        try {
            $usages = $this->db->query(
                "SELECT u.id, u.earn_entry_id, u.amount, u.returned, e.expires_at, e.member_id
                   FROM {$usagesTable} u
                   JOIN {$entriesTable} e ON e.id = u.earn_entry_id
                  WHERE u.order_id = ? AND u.returned < u.amount
                  ORDER BY e.expires_at DESC, u.id DESC
                  FOR UPDATE",
                [$orderId],
            )->getResultArray();

            $left = $amount;
            foreach ($usages as $usage) {
                if ($left === 0) {
                    break;
                }
                $take     = min($left, (int) $usage['amount'] - (int) $usage['returned']);
                $memberId = (int) $usage['member_id'];

                $this->db->query(
                    "UPDATE {$usagesTable} SET returned = returned + ?, updated_at = ? WHERE id = ?",
                    [$take, $now, (int) $usage['id']],
                );
                if ($usage['expires_at'] > $now) {
                    // 원래 적립 건에 되돌리므로 만료일도 원래 그대로다
                    $this->db->query("UPDATE {$entriesTable} SET remaining = remaining + ? WHERE id = ?", [$take, (int) $usage['earn_entry_id']]);
                    $restored += $take;
                } else {
                    $forfeited += $take;
                }
                $left -= $take;
            }

            if ($restored > 0) {
                $this->db->table('point_entries')->insert([
                    'member_id' => $memberId, 'type' => 'restore', 'amount' => $restored, 'order_id' => $orderId, 'created_at' => $now,
                ]);
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['restored' => $restored, 'forfeited' => $forfeited];
    }

    /** 쓸 수 있는 잔액: 만료되지 않은 적립 건의 남은 금액 합 */
    public function balance(int $memberId, ?string $now = null): int
    {
        $row = $this->db->table('point_entries')->selectSum('remaining')
            ->where('member_id', $memberId)
            ->where('type', 'earn')
            ->where('expires_at >', $now ?? date('Y-m-d H:i:s'))
            ->get()->getRow();

        return (int) ($row->remaining ?? 0);
    }

    /**
     * 만료일이 지났는데 남은 금액이 있는 적립 건을 0으로 하고 소멸 줄을 남긴다 (spark points:expire).
     * 잔액 계산은 이미 만료 건을 빼므로, 이 처리는 원장에 "소멸"을 기록해 다시 계산했을 때 맞게 하는 용도다.
     *
     * @return array{count: int, amount: int} 소멸한 적립 건 수와 금액
     */
    public function expire(?string $now = null): array
    {
        $now ??= date('Y-m-d H:i:s');
        $lots = $this->db->table('point_entries')->select('id, member_id, remaining')
            ->where('type', 'earn')
            ->where('remaining >', 0)
            ->where('expires_at <=', $now)
            ->get()->getResultArray();

        $count  = 0;
        $amount = 0;
        foreach ($lots as $lot) {
            $this->db->transBegin();
            try {
                // 읽은 금액 그대로일 때만 0으로: 그사이 다른 실행이 먼저 소멸시켰으면 건너뛴다 (두 번 기록하지 않게)
                $this->db->table('point_entries')
                    ->where('id', (int) $lot['id'])
                    ->where('remaining', (int) $lot['remaining'])
                    ->update(['remaining' => 0]);
                if ($this->db->affectedRows() === 1) {
                    $this->db->table('point_entries')->insert([
                        'member_id' => (int) $lot['member_id'], 'type' => 'expire', 'amount' => (int) $lot['remaining'],
                        'earn_entry_id' => (int) $lot['id'], 'created_at' => $now,
                    ]);
                    $count++;
                    $amount += (int) $lot['remaining'];
                }
                $this->db->transCommit();
            } catch (\Throwable $e) {
                $this->db->transRollback();
                throw $e;
            }
        }

        return ['count' => $count, 'amount' => $amount];
    }
}
