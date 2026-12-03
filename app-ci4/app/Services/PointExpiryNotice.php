<?php

namespace App\Services;

use App\Services\Mail\Mailer;
use CodeIgniter\Database\BaseConnection;

/**
 * 적립금 소멸 예정 안내 메일 (3단계 Task 7 추가, 2026-12-03 사용자 요청). 실행: `spark points:notify-expiring` (하루 한 번)
 *
 * 정책
 * - 적립금은 계속 쌓이지만, 건마다 받은 날부터 1년 동안만 쓸 수 있다 (PointLedger::earn)
 * - 소멸일까지 30일 이하로 남았고 아직 남은 금액이 있는 적립 건을 안내한다. 한 회원의 여러 건은 메일 한 통으로
 * - 같은 적립 건은 한 번만 안내한다 (point_entries.expiry_notified_at)
 *
 * 순서: 회원마다 한 트랜잭션에서 "안내 시각이 비어 있을 때만 채우기"(조건부 UPDATE) → 메일 보내기 → 커밋.
 * - 동시에 두 번 실행돼도 같은 건을 두 사람이 표시할 수 없어 두 번 안내하지 않는다
 * - 메일이 실패하면 롤백해서 표시가 남지 않는다 → 다음 실행에서 다시 보낸다
 * - 메일은 갔는데 커밋이 실패하면 다음에 한 번 더 갈 수 있다 (안내 메일이라 "빠짐"보다 "한 번 더"를 택함)
 * 한 회원의 실패가 다른 회원의 안내를 막지 않는다 (기록하고 다음 회원으로).
 */
final class PointExpiryNotice
{
    /** 소멸 며칠 전에 안내하나 */
    public const DAYS_BEFORE = 30;

    public function __construct(private readonly BaseConnection $db, private readonly Mailer $mailer)
    {
    }

    /** @return array{members: int, lots: int} 안내한 회원 수와 적립 건 수 */
    public function send(?string $now = null): array
    {
        $now ??= date('Y-m-d H:i:s');
        $until = date('Y-m-d H:i:s', strtotime('+' . self::DAYS_BEFORE . ' days', strtotime($now)));

        $lots = $this->db->table('point_entries e')
            ->select('e.id, e.member_id, e.remaining, e.expires_at, e.created_at, m.email, m.name')
            ->join('members m', 'm.id = e.member_id')
            ->where(['e.type' => 'earn', 'e.remaining >' => 0, 'e.expires_at >' => $now, 'e.expires_at <=' => $until])
            ->where('e.expiry_notified_at', null)
            ->orderBy('e.member_id')->orderBy('e.expires_at')
            ->get()->getResultArray();

        $byMember = [];
        foreach ($lots as $lot) {
            $byMember[$lot['member_id']][] = $lot;
        }

        $result = ['members' => 0, 'lots' => 0];
        foreach ($byMember as $memberLots) {
            $this->db->transBegin();
            try {
                $claimed = array_values(array_filter($memberLots, fn ($lot) => $this->claim((int) $lot['id'], $now)));
                if ($claimed !== []) {
                    [$subject, $body] = self::message($claimed);
                    $this->mailer->send($claimed[0]['email'], $subject, $body);
                    $result['members']++;
                    $result['lots'] += count($claimed);
                }
                $this->db->transCommit();
            } catch (\Throwable $e) {
                $this->db->transRollback();
                log_message('error', "적립금 소멸 예정 안내 실패 (회원 {$memberLots[0]['member_id']}): {$e->getMessage()}");
            }
        }

        return $result;
    }

    /** 아직 안내 안 한 적립 건이면 안내 시각을 채운다. 이번 호출이 채웠으면 true */
    private function claim(int $lotId, string $now): bool
    {
        $this->db->table('point_entries')->where('id', $lotId)->where('expiry_notified_at', null)
            ->update(['expiry_notified_at' => $now]);

        return $this->db->affectedRows() === 1;
    }

    /** @return array{0: string, 1: string} 제목, 본문 (텍스트 메일) */
    private static function message(array $lots): array
    {
        $total = array_sum(array_map(static fn ($lot) => (int) $lot['remaining'], $lots));
        $lines = array_map(static fn ($lot) => sprintf(
            '- %s원: %s 소멸 (%s 적립)',
            number_format((int) $lot['remaining']),
            date('Y.m.d', strtotime($lot['expires_at'])),
            date('Y.m.d', strtotime($lot['created_at'])),
        ), $lots);

        $subject = '[BuildMate] 소멸 예정 적립금 ' . number_format($total) . '원 안내';
        $body    = implode("\n", [
            "{$lots[0]['name']}님, BuildMate 적립금 중 아래 금액이 " . self::DAYS_BEFORE . '일 안에 소멸됩니다.',
            '',
            ...$lines,
            '',
            '합계 ' . number_format($total) . '원. 소멸일이 지나면 돌려드릴 수 없으니 그 전에 주문서에서 사용해 주세요.',
            '적립금 내역: ' . rtrim((string) getenv('APP_URL'), '/') . '/points.php',
            '',
            '적립금은 받은 날부터 1년 동안 쓸 수 있고, 소멸일이 가까운 것부터 쓰입니다.',
            '이 메일은 포트폴리오 시뮬레이션이며 실제로 발송되지 않습니다.',
        ]);

        return [$subject, $body];
    }
}
