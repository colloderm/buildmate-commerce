<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use LogicException;

/**
 * 상품 정가 변동 이력 (8단계 Task 1). 사용: service('priceHistory')
 *
 * 한 줄 = "이 시각부터 이 정가". 정가를 쓰는 서비스(ProductCatalog 등록·수정, ProductImport)가
 * 상품을 쓰는 것과 같은 트랜잭션 안에서 부른다. 트랜잭션 밖이면 예외: 따로 쓰면 "가격은 바뀌었는데 이력이 없음"이 생길 수 있다.
 *
 * 줄이 없는 상품(시더·생성기가 직접 넣은 것)은 "등록 시각부터 지금 정가" 한 줄로 읽는다.
 * 그런 상품의 정가가 처음 바뀔 때는 recordChange()가 그 옛 가격 줄을 먼저 남겨, 그 뒤로는 실제 줄만으로 맞게 읽힌다.
 */
final class PriceHistory
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** 새 상품의 첫 정가 (등록·엑셀 등록) */
    public function record(int $productId, int $price, string $startsAt): void
    {
        if ($this->db->transDepth === 0) {
            throw new LogicException('가격 이력은 상품 변경과 같은 트랜잭션 안에서만 씁니다.');
        }
        $this->db->table('product_price_history')->insert(['product_id' => $productId, 'price' => $price, 'starts_at' => $startsAt]);
    }

    /**
     * 정가가 바뀐 순간 (관리자 수정). 상품 줄을 잠근 뒤 부른다.
     * 이력이 없던 상품이면 옛 정가 줄(등록 시각부터)을 먼저 남긴다.
     */
    public function recordChange(int $productId, int $oldPrice, string $createdAt, int $newPrice, string $at): void
    {
        $hasRows = $this->db->table('product_price_history')->select('1')->where('product_id', $productId)->limit(1)->get()->getRow() !== null;
        if (! $hasRows) {
            $this->record($productId, $oldPrice, $createdAt);
        }
        $this->record($productId, $newPrice, $at);
    }

    /**
     * 시각 순 이력. 줄이 없으면 [등록 시각, 지금 정가] 한 줄, 없는 상품이면 빈 목록.
     *
     * @return list<array{price: int, starts_at: string}>
     */
    public function rows(int $productId): array
    {
        $rows = $this->db->table('product_price_history')->select('price, starts_at')->where('product_id', $productId)
            ->orderBy('starts_at')->orderBy('id')->get()->getResultArray();
        if ($rows === []) {
            $product = $this->db->table('products')->select('price, created_at AS starts_at')->where('id', $productId)->get()->getRowArray();
            $rows    = $product === null ? [] : [$product];
        }

        return array_map(static fn (array $row): array => ['price' => (int) $row['price'], 'starts_at' => $row['starts_at']], $rows);
    }
}
