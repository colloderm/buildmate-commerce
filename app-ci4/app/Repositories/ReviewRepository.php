<?php

namespace App\Repositories;

use App\Libraries\Like;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * 화면에 보여 줄 리뷰 읽기 (13단계 Task 2). 사용: service('reviewRepository')
 *
 * 계층 규칙은 OrderRepository와 같다: 읽기만 하고, 작성자 이름을 가리는 일은 컨트롤러가 한다. 숨김·답변은 ReviewModeration.
 *
 * 목록은 둘 다 "번호 먼저 찾기"다: 리뷰 표의 인덱스만 보고 한 쪽의 번호를 찾은 뒤, 그 리뷰들만 회원·상품과 함께 읽는다
 * (6단계 Task 7: 처음부터 붙이면 리뷰 10만 건에서 0.3~0.7초, docs/results/2026-12-performance.md)
 */
final class ReviewRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    // ----- 쇼핑몰 상품 상세: 숨기지 않은 리뷰만 -----

    /**
     * 상품의 리뷰 수와 평균 별점. 리뷰가 없으면 0과 0.0
     *
     * @return array{total: int, average: float}
     */
    public function stats(int $productId): array
    {
        $row = $this->db->table('reviews')->select('COUNT(*) AS total, AVG(rating) AS average')
            ->where(['product_id' => $productId, 'is_hidden' => 0])->get()->getRowArray();

        return ['total' => (int) $row['total'], 'average' => (float) $row['average']];
    }

    /** 상품의 리뷰 한 쪽, 최근 순 + 작성자 이름. (product_id, is_hidden, created_at) 인덱스만으로 번호를 찾는다 */
    public function shown(int $productId, int $limit, int $offset): array
    {
        $ids = array_column($this->db->table('reviews')->select('id')
            ->where(['product_id' => $productId, 'is_hidden' => 0])
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')
            ->limit($limit, $offset)->get()->getResultArray(), 'id');

        return $ids === [] ? [] : $this->db->table('reviews r')
            ->select('r.id, r.rating, r.content, r.created_at, r.reply, r.replied_at, m.name')
            ->join('members m', 'm.id = r.member_id')
            ->whereIn('r.id', $ids)
            ->orderBy('r.created_at', 'DESC')->orderBy('r.id', 'DESC')->get()->getResultArray();
    }

    // ----- 쇼핑몰·관리자 공용 -----

    /**
     * 리뷰 번호들 → 사진 번호 목록 (올린 순서). 한 번에 읽는다. 사진이 없는 리뷰는 빠진다
     *
     * @param list<int|string> $reviewIds
     * @return array<int, list<int>>
     */
    public function photos(array $reviewIds): array
    {
        if ($reviewIds === []) {
            return [];
        }
        $photos = [];
        foreach ($this->db->table('review_photos')->select('id, review_id')->whereIn('review_id', $reviewIds)
            ->orderBy('review_id')->orderBy('sort_order')->get()->getResultArray() as $photo) {
            $photos[(int) $photo['review_id']][] = (int) $photo['id'];
        }

        return $photos;
    }

    // ----- 관리자: 숨긴 리뷰도 -----

    /**
     * 관리자 리뷰 목록, 새 리뷰부터 (사진 번호는 photos()로 따로)
     *
     * @param array{state: string, reply: string, rating: int, q: string} $filters 빈 글자·0 = 조건 없음
     * @return array{total: int, rows: list<array>}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $find = $this->db->table('reviews r')->select('r.id');
        if ($filters['state'] !== '') {
            $find->where('r.is_hidden', $filters['state'] === 'hidden' ? 1 : 0);
        }
        if ($filters['reply'] === 'none') {
            $find->where('r.reply', null);   // CI4: null → IS NULL
        } elseif ($filters['reply'] === 'done') {
            $find->where('r.reply IS NOT NULL', null, false);
        }
        if ($filters['rating'] > 0) {
            $find->where('r.rating', $filters['rating']);
        }
        if ($filters['q'] !== '') {
            // 상품 이름·브랜드 어디에 있어도 (상품 목록과 같다). %·_는 글자 그대로 (Like::literal).
            // 맞는 상품 번호를 먼저 찾고(상품 인덱스만 읽음) 그 상품의 리뷰를 찾는다
            $literal = Like::literal($filters['q']);
            $find->whereIn('r.product_id', static fn (BaseBuilder $products): BaseBuilder => $products->select('p.id')->from('products p')
                ->like('p.name', $literal)->orLike('p.brand', $literal));
        }
        $total = (int) $find->countAllResults(false);
        $ids   = array_column($find->orderBy('r.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'id');

        return ['total' => $total, 'rows' => $ids === [] ? [] : $this->db->table('reviews r')
            ->select('r.id, r.rating, r.content, r.is_hidden, r.hidden_reason, r.reply, r.created_at, p.id AS product_id, p.brand, p.name AS product_name, m.name AS author')
            ->join('products p', 'p.id = r.product_id')
            ->join('members m', 'm.id = r.member_id')
            ->whereIn('r.id', $ids)->orderBy('r.id', 'DESC')->get()->getResultArray()];
    }

    /** 리뷰 하나 + 상품, 작성자, 주문 번호, 답변한 관리자 이름. 없으면 null */
    public function find(int $id): ?array
    {
        return $this->db->table('reviews r')
            ->select('r.*, p.brand, p.name AS product_name, m.name AS author, m.email AS author_email, o.order_no, a.name AS replier')
            ->join('products p', 'p.id = r.product_id')
            ->join('members m', 'm.id = r.member_id')
            ->join('order_items oi', 'oi.id = r.order_item_id')
            ->join('orders o', 'o.id = oi.order_id')
            ->join('admins a', 'a.id = r.replied_by', 'left')
            ->where('r.id', $id)->get()->getRowArray();
    }

    /** 사진 번호 → 파일 이름과 형식(file_name, mime). 없으면 null. 파일이 실제로 있는지는 보지 않는다 */
    public function photoFile(int $id): ?array
    {
        return $this->db->table('review_photos')->select('file_name, mime')->where('id', $id)->get()->getRowArray();
    }

    /** 쇼핑몰에 보이는데 아직 답변이 없는 리뷰 수 (관리자 첫 화면). 숨긴 리뷰는 고객이 보지 않으니 할 일에서 뺀다 */
    public function unansweredCount(): int
    {
        return (int) $this->db->table('reviews')->where('is_hidden', 0)->where('reply', null)->countAllResults();
    }
}
