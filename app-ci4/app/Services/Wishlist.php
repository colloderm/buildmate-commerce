<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * 찜하기 규칙 (12단계 Task 2). 로그인한 회원만 쓴다 (로그인 확인은 컨트롤러가 한다).
 *
 * "눌러서 뒤집기"가 아니라 찜하기와 빼기를 따로 둔다: 연타하거나 같은 요청이 두 번 와도 결과가 같다.
 */
class Wishlist
{
    public const PER_PAGE = 20;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 찜한다. 품절 상품도 된다 (다시 들어오기를 기다리며 찜하는 경우).
     *
     * @return bool 판매 중인 상품이 아니면 false. 숨긴 상품과 없는 번호를 구별하지 않는다 (숨긴 상품의 존재를 드러내지 않게)
     */
    public function add(int $memberId, int $productId): bool
    {
        if ($this->db->table('products')->where(['id' => $productId, 'status' => 'on_sale'])->countAllResults() === 0) {
            return false;
        }
        // 이미 찜했으면 그대로 둔다 (INSERT IGNORE). 찜한 시각도 처음 그대로라 목록에서 자리가 바뀌지 않는다
        $this->db->table('wishlist_items')->ignore(true)->insert([
            'member_id' => $memberId, 'product_id' => $productId, 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return true;
    }

    /** 찜에서 뺀다. 판매 중지된 상품도 뺄 수 있고, 찜하지 않은 상품이면 아무 일도 없다 */
    public function remove(int $memberId, int $productId): void
    {
        $this->db->table('wishlist_items')->where(['member_id' => $memberId, 'product_id' => $productId])->delete();
    }

    /**
     * 이 상품들 중 회원이 찜한 것. 목록 화면이 상품마다 묻지 않고 한 번에 읽는다.
     *
     * @param list<int> $productIds
     *
     * @return list<int>
     */
    public function among(int $memberId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->db->table('wishlist_items')->select('product_id')
            ->where('member_id', $memberId)->whereIn('product_id', $productIds)->get()->getResultArray();

        return array_map('intval', array_column($rows, 'product_id'));
    }

    /**
     * 찜 목록 한 쪽 (최근 찜한 순). 판매 중지된 상품도 status와 함께 준다: 말없이 빼면 잃어버린 줄 안다.
     * 마지막보다 큰 쪽은 마지막 쪽으로 (마지막 쪽에 하나 남은 찜을 빼고 돌아온 경우).
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function page(int $memberId, int $page): array
    {
        $total = $this->db->table('wishlist_items')->where('member_id', $memberId)->countAllResults();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page  = min($page, $pages);
        $items = $this->db->table('wishlist_items w')
            ->select('p.id, p.name, p.brand, p.price, p.stock, p.status, c.slug AS category_slug')
            ->join('products p', 'p.id = w.product_id')
            ->join('categories c', 'c.id = p.category_id')
            ->where('w.member_id', $memberId)
            ->orderBy('w.created_at', 'DESC')->orderBy('w.product_id', 'DESC')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)
            ->get()->getResultArray();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** 주소의 ?wish= 이유 코드 → 안내 문구. 모르는 코드는 null (문구를 주소에서 받지 않는다) */
    public static function message(string $reason): ?string
    {
        return match ($reason) {
            'added'       => '찜했습니다.',
            'removed'     => '찜에서 뺐습니다.',
            'unavailable' => '지금 판매하지 않는 상품이라 찜할 수 없습니다.',
            'unknown'     => '알 수 없는 요청입니다.',
            default       => null,
        };
    }
}
