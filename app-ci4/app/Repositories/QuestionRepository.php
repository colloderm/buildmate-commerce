<?php

namespace App\Repositories;

use App\Libraries\Like;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * 관리자 화면에 보여 줄 상품 Q&A 읽기 (13단계 Task 4). 사용: service('questionRepository')
 *
 * 계층 규칙은 OrderRepository와 같다: 읽기만 하고, 작성자 이름을 가리는 일은 컨트롤러가 한다.
 * 질문·답변 쓰기와 상품 상세의 Q&A(비공개 질문 가리기)는 규칙이라 ProductQuestions에 있다.
 */
final class QuestionRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 질문 목록, 새 질문부터. 세기·건너뛰기는 질문 표만 보고 번호를 찾은 뒤, 보여 줄 질문만 상품·회원을 붙인다 (리뷰 목록과 같은 방식)
     *
     * @param array{state: string, visibility: string, days: int, q: string, whole_email?: bool} $filters state = waiting|done|all, 빈 글자·0 = 조건 없음, whole_email = 이메일은 전체가 같을 때만
     * @return array{total: int, rows: list<array>}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $find = $this->db->table('product_questions q')->select('q.id');
        if ($filters['state'] === 'waiting') {
            $find->where('q.answered_at', null);
        } elseif ($filters['state'] === 'done') {
            $find->where('q.answered_at IS NOT NULL', null, false);
        }
        if ($filters['visibility'] !== '') {
            $find->where('q.is_private', $filters['visibility'] === 'private' ? 1 : 0);
        }
        if ($filters['days'] > 0) {
            $find->where('q.created_at >=', date('Y-m-d H:i:s', strtotime("-{$filters['days']} days")));
        }
        if ($filters['q'] !== '') {
            // 상품 이름·브랜드 어디에나 / 질문 내용 어디에나 / 회원 이메일 앞부분(whole_email이면 전체가 같을 때만). %·_는 글자 그대로 (Like::literal)
            // shortcut: 질문 내용은 LIKE '%…%'로 훑는다. 기간·상태로 먼저 좁히고, 질문이 수십만 건이 되면 전문 검색을 붙인다
            $literal = Like::literal($filters['q']);
            $find->groupStart()
                ->whereIn('q.product_id', static fn (BaseBuilder $products): BaseBuilder => $products->select('p.id')->from('products p')
                    ->like('p.name', $literal)->orLike('p.brand', $literal))
                ->orLike('q.content', $literal)
                ->orWhereIn('q.member_id', static function (BaseBuilder $members) use ($filters, $literal): BaseBuilder {
                    $members->select('m.id')->from('members m');

                    return ($filters['whole_email'] ?? false) ? $members->where('m.email', $filters['q']) : $members->like('m.email', $literal, 'after');
                })
                ->groupEnd();
        }
        $total = (int) $find->countAllResults(false);
        $ids   = array_column($find->orderBy('q.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'id');

        return ['total' => $total, 'rows' => $ids === [] ? [] : $this->db->table('product_questions q')
            ->select('q.id, q.content, q.is_private, q.answer, q.answered_at, q.created_at, p.id AS product_id, p.brand, p.name AS product_name, m.name AS author, a.name AS answerer')
            ->join('products p', 'p.id = q.product_id')
            ->join('members m', 'm.id = q.member_id')
            ->join('admins a', 'a.id = q.answered_by', 'left')
            ->whereIn('q.id', $ids)->orderBy('q.id', 'DESC')->get()->getResultArray()];
    }

    /** 답변을 기다리는 질문 수 (첫 화면). (answered_at, created_at) 인덱스만 읽는다 */
    public function waitingCount(): int
    {
        return (int) $this->db->table('product_questions')->where('answered_at', null)->countAllResults();
    }
}
