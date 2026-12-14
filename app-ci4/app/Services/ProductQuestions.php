<?php

namespace App\Services;

use App\Services\Mail\Mailer;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * 상품 Q&A (8단계 Task 3, 사용자 요청 2026-12-13). 사용: service('productQuestions')
 *
 * - 질문: 그 상품을 결제 완료 이상으로 산 회원만 (사용자 결정: 배송 전 문의가 많아 구매확정까지 기다리지 않는다).
 *   취소·환불·결제대기 줄은 세지 않는다. 내용은 앞뒤 공백을 뺀 5 ~ 1,000자, 비공개 선택
 * - 상세 목록: 최근 20건 + 전체 수. 비공개 질문은 쓴 사람에게만 내용·답변, 다른 사람에게는 가린다(답변 여부·날짜·이름 첫 글자는 보인다)
 * - 답변(관리자): 1 ~ 1,000자, 고치면 덮어쓴다. 질문 줄을 잠그고 → 바뀐 때만 저장 + 작업 로그를 같은 트랜잭션으로
 *   (리뷰 답변 ReviewModeration::reply와 같은 규칙)
 * - 답변 메일(9단계 Task 4): 처음 답변할 때만 커밋 뒤 질문한 회원에게(시뮬레이션 파일 보관함). 고친 답변은 안 보낸다.
 *   메일은 남에게 보일 수 있고 비공개 질문일 수도 있어 질문·답변 내용은 넣지 않고 주소만. 실패해도 답변은 남고 로그만 남긴다
 */
final class ProductQuestions
{
    public const MIN_CONTENT = 5;
    public const MAX_CONTENT = 1000;
    public const MAX_ANSWER  = 1000;
    public const LIST_LIMIT  = 20;   // 상세 한 쪽에 보이는 수 (리뷰와 같다)

    /** "산 사람"으로 세는 주문 상품 상태 = 결제 완료부터 구매확정까지 */
    public const BUYER_STATUSES = [
        OrderStatus::PAID, OrderStatus::PREPARING, OrderStatus::SHIPPING, OrderStatus::DELIVERED, OrderStatus::CONFIRMED,
    ];

    /** 상세 화면이 주소의 ?qna= 코드로 고르는 안내 (질문 결과는 담기처럼 주소로 돌려준다: 고객 화면 CI4에는 세션이 없다) */
    private const MESSAGES = [
        'asked'   => '질문을 남겼습니다. 답변이 달리면 이 목록에서 볼 수 있습니다.',
        'content' => '질문은 5자 이상 1,000자 이하로 적어 주세요.',   // MIN_CONTENT·MAX_CONTENT와 맞출 것 (상수식에서는 쉼표 숫자를 못 만든다)
        'buyer'   => '이 상품을 구매한 회원만 질문할 수 있습니다.',
    ];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
        private readonly Mailer $mailer,
    ) {
    }

    public static function message(string $code): ?string
    {
        return self::MESSAGES[$code] ?? null;
    }

    /** 이 회원이 이 상품을 결제 완료 이상으로 산 적이 있나. 회원의 주문(member_created 인덱스) → 그 주문 상품만 본다 */
    public function canAsk(int $memberId, int $productId): bool
    {
        return $this->db->table('order_items i')->select('1')
            ->join('orders o', 'o.id = i.order_id')
            ->where(['o.member_id' => $memberId, 'i.product_id' => $productId])
            ->whereIn('i.status', self::BUYER_STATUSES)
            ->limit(1)->get()->getRow() !== null;
    }

    /**
     * 질문 남기기. 돌려주는 값 = 새 질문 번호
     *
     * @throws QuestionRejected content(글자 수) | buyer(산 적 없음)
     */
    public function ask(int $memberId, int $productId, string $content, bool $private): int
    {
        $content = trim($content);
        $length  = mb_strlen($content);
        if ($length < self::MIN_CONTENT || $length > self::MAX_CONTENT) {
            throw new QuestionRejected('content', self::MESSAGES['content']);
        }
        if (! $this->canAsk($memberId, $productId)) {
            throw new QuestionRejected('buyer', self::MESSAGES['buyer']);
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('product_questions')->insert([
            'product_id' => $productId, 'member_id' => $memberId, 'content' => $content, 'is_private' => (int) $private,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * 상세 화면 목록 한 쪽 (9단계 Task 3에서 쪽 나누기). $viewerId = 보는 회원(비로그인 null): 비공개 질문은 쓴 사람에게만 내용과 답변을 준다
     * $page는 Pagination::page로 거른 값. 마지막 쪽보다 크면 마지막 쪽을 준다 (없는 쪽에 빈 목록 대신).
     * 번호 먼저 찾기: (product_id, id) 인덱스만으로 그 쪽 번호 20개를 찾고, 그 20개만 회원 이름과 함께 읽는다 → 뒤쪽도 느려지지 않는다
     *
     * @return array{total: int, page: int, pages: int, questions: list<array{id: int, initial: string, created_at: string, private: bool, mine: bool,
     *               content: string|null, answered: bool, answer: string|null, answered_at: string|null}>}
     */
    public function forProduct(int $productId, ?int $viewerId, int $page = 1): array
    {
        $total = $this->db->table('product_questions')->where('product_id', $productId)->countAllResults();
        $pages = max(1, (int) ceil($total / self::LIST_LIMIT));
        $page  = min(max(1, $page), $pages);

        $ids = $total === 0 ? [] : array_column($this->db->table('product_questions')->select('id')
            ->where('product_id', $productId)
            ->orderBy('id', 'DESC')->limit(self::LIST_LIMIT, ($page - 1) * self::LIST_LIMIT)->get()->getResultArray(), 'id');
        $rows = $ids === [] ? [] : $this->db->table('product_questions q')
            ->select('q.id, q.member_id, q.content, q.is_private, q.answer, q.answered_at, q.created_at, m.name')
            ->join('members m', 'm.id = q.member_id')
            ->whereIn('q.id', $ids)
            ->orderBy('q.id', 'DESC')->get()->getResultArray();

        return ['total' => $total, 'page' => $page, 'pages' => $pages, 'questions' => array_map(static function (array $row) use ($viewerId): array {
            $private = (int) $row['is_private'] === 1;
            $mine    = $viewerId !== null && (int) $row['member_id'] === $viewerId;
            $visible = ! $private || $mine;

            return [
                'id'          => (int) $row['id'],
                'initial'     => mb_substr($row['name'], 0, 1),
                'created_at'  => $row['created_at'],
                'private'     => $private,
                'mine'        => $mine,
                'content'     => $visible ? $row['content'] : null,
                'answered'    => $row['answer'] !== null,
                'answer'      => $visible ? $row['answer'] : null,
                'answered_at' => $row['answered_at'],
            ];
        }, $rows)];
    }

    /**
     * 답변 쓰기·고치기
     *
     * @return bool 바뀌었나 (같은 글이면 false: 로그도 없음)
     *
     * @throws AdminActionRejected 비었거나 1,000자 넘음
     * @throws PageNotFoundException 없는 질문
     */
    public function answer(int $adminId, int $questionId, string $answer): bool
    {
        $answer = trim($answer);
        if ($answer === '' || mb_strlen($answer) > self::MAX_ANSWER) {
            throw new AdminActionRejected('답변을 ' . number_format(self::MAX_ANSWER) . '자 안에서 적어 주세요. 상품 상세에 "BuildMate 답변"으로 보입니다.');
        }

        $this->db->transBegin();
        try {
            // 잠그는 이유: 두 관리자가 동시에 답하면 둘 다 옛 답변을 읽고 로그 before가 어긋난다. 잠그면 뒤 사람은 앞 사람 답변을 본다
            $row = $this->db->query('SELECT answer, member_id, product_id FROM product_questions WHERE id = ? FOR UPDATE', [$questionId])->getRowArray();
            if ($row === null) {
                throw PageNotFoundException::forPageNotFound('없는 질문입니다.');
            }
            if ($row['answer'] === $answer) {
                $this->db->transCommit();

                return false;
            }
            $now = date('Y-m-d H:i:s');
            $this->db->table('product_questions')->where('id', $questionId)
                ->update(['answer' => $answer, 'answered_at' => $now, 'answered_by' => $adminId, 'updated_at' => $now]);
            $this->activity->record($adminId, 'question.answer', 'question', $questionId, ['answer' => $row['answer']], ['answer' => $answer]);
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        // 커밋 뒤에 보낸다: 메일이 실패해도 답변을 되돌리지 않고, 커밋 전에 보냈다가 롤백되는 일도 없다
        if ($row['answer'] === null) {
            $this->mailAnswered((int) $row['member_id'], (int) $row['product_id'], $questionId);
        }

        return true;
    }

    /** 처음 답변 안내 메일. 실패는 답변에 영향을 주지 않고 로그만 남긴다 (적립금 소멸 안내와 같은 방식) */
    private function mailAnswered(int $memberId, int $productId, int $questionId): void
    {
        try {
            $member  = $this->db->table('members')->select('email, name')->where('id', $memberId)->get()->getRowArray();
            $product = $this->db->table('products')->select('name')->where('id', $productId)->get()->getRowArray();
            $this->mailer->send($member['email'], '[BuildMate] 상품 Q&A에 답변이 달렸습니다', implode("\n", [
                "{$member['name']}님, 남기신 상품 질문에 BuildMate 답변이 달렸습니다.",
                '',
                "상품: {$product['name']}",
                '답변 보기: ' . rtrim((string) getenv('APP_URL'), '/') . "/products/{$productId}#qna",
                '',
                '질문과 답변 내용은 로그인한 뒤 상품 화면에서 볼 수 있습니다.',
                '(BuildMate 포트폴리오의 시뮬레이션 메일입니다)',
            ]));
        } catch (Throwable $e) {
            log_message('error', "상품 Q&A 답변 메일 실패 (질문 {$questionId}): {$e->getMessage()}");
        }
    }
}
