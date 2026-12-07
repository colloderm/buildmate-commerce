<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use RuntimeException;
use Throwable;

/**
 * 관리자 적립금 수동 지급·회수 (4단계 Task 9). 사용: service('pointAdjustment')
 *
 * 원장 계산(어느 적립 건에서 빼나, 만료, 잠금)은 PointLedger가 하고, 여기서는 관리자 입력 검사와 작업 로그만 한다
 * (재고의 StockAdjustment와 같은 나눔). 원장 변경과 로그는 한 트랜잭션: 거부되면 둘 다 그대로.
 *
 * - 지급: 1원 ~ 100,000원. 고객 적립금과 같은 1년짜리 적립 건이 되어 바로 결제에 쓸 수 있다
 * - 회수: 지금 쓸 수 있는 잔액까지 (지급 한도와 무관: 구매 확정으로 쌓인 큰 잔액도 되돌릴 수 있게)
 * - 사유: 필수 200자. 작업 로그와 고객 적립금 내역에 그대로 보인다
 * - 로그 point.grant | point.revoke: 대상 회원, before {balance}, after {balance, amount, reason}
 */
final class PointAdjustment
{
    public const MAX_GRANT  = 100_000;   // "10000"을 "100000"으로 치는 실수 정도는 막는다. 더 큰 보상은 나눠서 (작업 로그에 각각 남음)
    public const MAX_REASON = 200;       // 재고 변경·주문 취소 사유와 같다

    private readonly PointLedger $ledger;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
    ) {
        $this->ledger = new PointLedger($db);
    }

    /**
     * @param string $amount 화면에서 온 글자 그대로 ("1000")
     * @return int 지급 뒤 잔액
     *
     * @throws PointRejected         금액·사유가 틀림 (칸 → 이유)
     * @throws PageNotFoundException 없는 회원
     */
    public function grant(int $adminId, int $memberId, string $amount, string $reason): int
    {
        [$amount, $reason] = $this->check($amount, $reason, self::MAX_GRANT);
        $this->findMember($memberId);

        $this->db->transBegin();
        try {
            $this->ledger->grant($memberId, $amount, $adminId, $reason);
            $after = $this->ledger->balance($memberId);
            $this->activity->record($adminId, 'point.grant', 'member', $memberId, ['balance' => $after - $amount], ['balance' => $after, 'amount' => $amount, 'reason' => $reason]);
            $this->db->transCommit();

            return $after;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * @return int 회수 뒤 잔액
     *
     * @throws PointRejected         금액·사유가 틀림, 또는 쓸 수 있는 잔액보다 많음 (그때 지금 잔액을 알려 준다)
     * @throws PageNotFoundException 없는 회원
     */
    public function revoke(int $adminId, int $memberId, string $amount, string $reason): int
    {
        // 상한은 잔액이 정한다. 9자리는 INT 칸을 넘지 않게 하는 글자 수 한도일 뿐
        [$amount, $reason] = $this->check($amount, $reason, 999_999_999);
        $this->findMember($memberId);

        $this->db->transBegin();
        try {
            $this->ledger->revoke($memberId, $amount, $adminId, $reason);
            // 회수가 이 회원의 쓸 수 있는 적립 건을 잠갔으므로 커밋 전까지 다른 사용·회수가 끼어들지 못한다 → 읽은 잔액이 정확히 "회수 뒤"
            $after = $this->ledger->balance($memberId);
            $this->activity->record($adminId, 'point.revoke', 'member', $memberId, ['balance' => $after + $amount], ['balance' => $after, 'amount' => $amount, 'reason' => $reason]);
            $this->db->transCommit();

            return $after;
        } catch (DatabaseException $e) {
            // DatabaseException도 RuntimeException이라 아래 "잔액 부족"보다 먼저 걸러 낸다 (DB 오류는 500으로)
            $this->db->transRollback();
            throw $e;
        } catch (RuntimeException $e) {
            $this->db->transRollback();
            throw new PointRejected(['amount' => sprintf(
                '지금 쓸 수 있는 잔액(%s원)보다 많이 회수할 수 없습니다. 그사이 고객이 결제에 쓴 금액은 이미 빠져 있습니다.',
                number_format($this->ledger->balance($memberId)),
            )]);
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 금액·사유 검사. 틀린 칸을 한 번에 모두 알려 준다.
     *
     * @return array{0: int, 1: string} [금액, 앞뒤 공백을 뗀 사유]
     */
    private function check(string $amount, string $reason, int $max): array
    {
        $amount = trim($amount);
        $reason = trim($reason);
        $errors = [];

        // 0으로 시작하는 수("05")·0·음수·소수·쉼표는 안 된다
        if (preg_match('/^[1-9][0-9]{0,8}$/', $amount) !== 1 || (int) $amount > $max) {
            $errors['amount'] = $max === self::MAX_GRANT
                ? '지급 금액은 쉼표 없이 1 ~ ' . number_format(self::MAX_GRANT) . '원 사이 숫자로 적어 주세요. 더 큰 보상은 나눠서 지급하세요.'
                : '회수 금액은 쉼표 없이 1 이상의 숫자로 적어 주세요.';
        }
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            $errors['reason'] = '사유를 ' . self::MAX_REASON . '자 안에서 적어 주세요. 고객 적립금 내역과 작업 로그에 보입니다.';
        }
        if ($errors !== []) {
            throw new PointRejected($errors);
        }

        return [(int) $amount, $reason];
    }

    private function findMember(int $memberId): void
    {
        if ($this->db->table('members')->where('id', $memberId)->countAllResults() === 0) {
            throw PageNotFoundException::forPageNotFound('없는 회원입니다.');
        }
    }
}
