<?php

namespace App\Repositories;

use App\Libraries\Like;
use CodeIgniter\Database\BaseConnection;

/**
 * 화면에 보여 줄 상품·카테고리 읽기 (13단계 Task 2). 사용: service('productRepository')
 *
 * 계층 규칙은 OrderRepository와 같다: 읽기만 하고, 없으면 null. 저장은 ProductCatalog, 재고는 StockAdjustment가 한다.
 * 쇼핑몰 상품 목록·검색(스펙 필터, 패싯)은 규칙이 많아 App\Services\ProductSearch가 따로 맡는다.
 */
final class ProductRepository
{
    /** 이 개수 이하면 "재고 적음": 관리자 첫 화면의 숫자와 상품 목록의 조건이 같은 값을 쓴다 */
    public const LOW_STOCK = 5;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** 쇼핑몰 상세: 판매 중인 상품 + 카테고리. 숨긴 상품과 없는 번호는 똑같이 null (다르게 답하면 숨긴 상품을 알아낼 수 있다) */
    public function findOnSale(int $id): ?array
    {
        return $this->db->table('products p')
            ->select('p.id, p.category_id, p.name, p.brand, p.price, p.stock, p.description, c.slug AS category_slug, c.name AS category_name')
            ->join('categories c', 'c.id = p.category_id')
            ->where(['p.id' => $id, 'p.status' => 'on_sale'])
            ->get()->getRowArray();
    }

    /** 판매 중인 상품인가 (내용은 필요 없을 때) */
    public function isOnSale(int $id): bool
    {
        return $this->db->table('products')->where(['id' => $id, 'status' => 'on_sale'])->countAllResults() > 0;
    }

    /** 관리자 수정 화면: 숨긴 상품도 찾는다. 없으면 null */
    public function find(int $id): ?array
    {
        return $this->db->table('products')
            ->select('id, category_id, name, brand, price, stock, status, description, created_at, updated_at')
            ->where('id', $id)->get()->getRowArray();
    }

    /**
     * 관리자 상품 목록, 새 상품부터
     *
     * @param array{category: string, status: string, q: string, stock: string} $filters 빈 글자 = 조건 없음, stock은 'low'(재고 적음)
     * @return array{total: int, rows: list<array>}
     */
    public function search(array $filters, int $limit, int $offset): array
    {
        $builder = $this->db->table('products p')
            ->select('p.id, p.name, p.brand, p.price, p.stock, p.status, c.name AS category_name')
            ->join('categories c', 'c.id = p.category_id');
        if ($filters['category'] !== '') {
            $builder->where('p.category_id', (int) $filters['category']);
        }
        if ($filters['status'] !== '') {
            $builder->where('p.status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            // 이름이나 브랜드에 들어 있으면. 검색어의 %·_는 글자 그대로 (Like::literal, 테스트로 확인)
            // shortcut: 앞뒤 %라 인덱스를 못 탄다, 6단계 대용량 측정에서 느리면 전문 검색(FULLTEXT)으로 바꾼다
            $literal = Like::literal($filters['q']);
            $builder->groupStart()->like('p.name', $literal)->orLike('p.brand', $literal)->groupEnd();
        }
        if ($filters['stock'] === 'low') {
            // 첫 화면 "재고 5개 이하 상품" 숫자와 같은 조건 (판매 중인 것만: 숨긴 상품은 다시 들여올 대상이 아님)
            $builder->where('p.status', 'on_sale')->where('p.stock <=', self::LOW_STOCK);
        }

        return [
            'total' => (int) $builder->countAllResults(false),   // false: 조건을 지우지 않고 아래 목록 조회에 그대로 쓴다
            'rows'  => $builder->orderBy('p.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(),
        ];
    }

    /**
     * 카테고리 전부, 쇼핑몰 메뉴 순서. 머리글 메뉴와 관리자 화면이 같은 순서로 쓴다 (예전에는 화면마다 조회가 조금씩 달랐다)
     *
     * @return list<array> id, slug, name
     */
    public function categories(): array
    {
        return $this->db->table('categories')->select('id, slug, name')->orderBy('sort_order')->orderBy('id')->get()->getResultArray();
    }

    /** 재고가 적은 판매 중 상품 수 (관리자 첫 화면). 숨긴 상품은 다시 들여올 대상이 아니라 뺀다. search()의 'low'와 같은 기준 */
    public function lowStockCount(): int
    {
        return (int) $this->db->table('products')->where('status', 'on_sale')->where('stock <=', self::LOW_STOCK)->countAllResults();
    }
}
