<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * 관리자 리뷰 숨김·다시 보이기·답변 (4단계 Task 10). 사용: service('reviewModeration')
 *
 * 쇼핑몰은 3단계부터 is_hidden = 0인 리뷰만 목록·평균·사진에 쓴다. 여기서는 그 값을 바꾸고 답변을 붙인다.
 * 동작마다 리뷰 줄을 FOR UPDATE로 잠그고 → 지금 상태를 확인하고 → 바꾸고 → 작업 로그를 같은 트랜잭션에 쓴다.
 * 잠그는 이유: 두 관리자가 동시에 숨기면 둘 다 "보이는 중"을 읽고 로그가 2줄 남는다. 잠그면 뒤 사람은 "이미 숨긴 리뷰"를 본다.
 *
 * - 숨김: 사유 필수 200자 (관리자 화면과 로그에만, 고객에게는 안 보임). 로그 review.hide {hidden} → {hidden, reason}
 * - 다시 보이기: 숨긴 리뷰만. 사유는 지운다(이력은 로그에). 로그 review.show {hidden} → {hidden}
 * - 답변: 1 ~ 1,000자, 리뷰당 하나. 고치면 덮어쓰고 예전 글은 로그 before에 남는다. 같은 글이면 아무것도 안 함
 * 거부는 AdminActionRejected(화면에 그대로 보일 이유). 그때는 아무것도 바뀌지 않고 로그도 없다.
 */
final class ReviewModeration
{
    public const MAX_REASON = 200;     // 재고·적립금·주문 취소 사유와 같다
    public const MAX_REPLY  = 1000;    // 상품 상세에서 답변이 리뷰보다 길게 늘어지지 않을 만큼

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
    ) {
    }

    /** @throws AdminActionRejected 사유가 없거나 길다, 이미 숨긴 리뷰 */
    public function hide(int $adminId, int $reviewId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            throw new AdminActionRejected('숨기는 사유를 ' . self::MAX_REASON . '자 안에서 적어 주세요. 관리자 화면과 작업 로그에만 보입니다.');
        }

        $this->change($reviewId, function (array $review) use ($adminId, $reviewId, $reason): void {
            if ((int) $review['is_hidden'] === 1) {
                throw new AdminActionRejected('이미 숨긴 리뷰입니다. 다른 관리자가 그사이 숨겼을 수 있습니다.');
            }
            $this->db->table('reviews')->where('id', $reviewId)->update(['is_hidden' => 1, 'hidden_reason' => $reason]);
            $this->activity->record($adminId, 'review.hide', 'review', $reviewId, ['hidden' => false], ['hidden' => true, 'reason' => $reason]);
        });
    }

    /** @throws AdminActionRejected 이미 보이는 리뷰 */
    public function show(int $adminId, int $reviewId): void
    {
        $this->change($reviewId, function (array $review) use ($adminId, $reviewId): void {
            if ((int) $review['is_hidden'] === 0) {
                throw new AdminActionRejected('이미 보이는 리뷰입니다. 다른 관리자가 그사이 다시 보이게 했을 수 있습니다.');
            }
            $this->db->table('reviews')->where('id', $reviewId)->update(['is_hidden' => 0, 'hidden_reason' => null]);
            $this->activity->record($adminId, 'review.show', 'review', $reviewId, ['hidden' => true], ['hidden' => false]);
        });
    }

    /**
     * 답변 쓰기·고치기. 숨긴 리뷰에도 쓸 수 있다(다시 보이면 함께 나온다).
     *
     * @return bool 바뀌었나 (같은 글이면 false: 로그도 없음)
     *
     * @throws AdminActionRejected 비었거나 1,000자 넘음
     */
    public function reply(int $adminId, int $reviewId, string $reply): bool
    {
        $reply = trim($reply);
        if ($reply === '' || mb_strlen($reply) > self::MAX_REPLY) {
            throw new AdminActionRejected('답변을 ' . number_format(self::MAX_REPLY) . '자 안에서 적어 주세요. 상품 상세에 "BuildMate 답변"으로 보입니다.');
        }

        return $this->change($reviewId, function (array $review) use ($adminId, $reviewId, $reply): bool {
            if ($review['reply'] === $reply) {
                return false;
            }
            $this->db->table('reviews')->where('id', $reviewId)->update(['reply' => $reply, 'replied_at' => date('Y-m-d H:i:s'), 'replied_by' => $adminId]);
            $this->activity->record($adminId, 'review.reply', 'review', $reviewId, ['reply' => $review['reply']], ['reply' => $reply]);

            return true;
        });
    }

    /**
     * 리뷰 줄을 잠그고 $apply(지금 줄)를 한 트랜잭션에서. 예외가 나면 전부 되돌린다.
     *
     * @throws PageNotFoundException 없는 리뷰
     * @throws AdminActionRejected $apply가 거부함
     */
    private function change(int $reviewId, callable $apply): mixed
    {
        $this->db->transBegin();
        try {
            $review = $this->db->query('SELECT is_hidden, reply FROM reviews WHERE id = ? FOR UPDATE', [$reviewId])->getRowArray();
            if ($review === null) {
                throw PageNotFoundException::forPageNotFound('없는 리뷰입니다.');
            }
            $result = $apply($review);
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
