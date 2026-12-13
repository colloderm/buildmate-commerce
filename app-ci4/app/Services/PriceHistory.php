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

    /**
     * 상세 화면 가격 그래프 (8단계 Task 2): 기간 안 구간마다 그때 실제 판매가 = 특가 중이면 특가 가격, 아니면 정가.
     * 기간보다 오래된 정가 줄은 기간 첫 시각으로 잘라 쓰고, 상품이 기간보다 새것이면 첫 정가 시각부터 그린다.
     * 아직 시작하지 않은 특가는 넣지 않는다(starts_at < $to). 가격·특가 여부가 같은 구간이 이어지면 합친다.
     * 쿼리 두 번(정가 이력, 특가), 둘 다 (상품, 시각) 인덱스.
     *
     * @return array{segments: list<array{from: string, to: string, price: int, deal: bool}>, current: int,
     *               low: array{price: int, at: string, deal: bool}, high: array{price: int, at: string, deal: bool}}|null 없는 상품이면 null
     */
    public function series(int $productId, string $from, string $to): ?array
    {
        $rows = $this->rows($productId);
        if ($rows === []) {
            return null;
        }
        $start = max($from, $rows[0]['starts_at']);
        $deals = $this->db->table('special_deals')->select('deal_price, starts_at, ends_at')
            ->where('product_id', $productId)->where('starts_at <', $to)->where('ends_at >', $start)
            ->orderBy('starts_at')->get()->getResultArray();

        // 값이 바뀔 수 있는 시각을 모두 모아 그 사이 구간마다 판매가를 정한다 (특가는 관리자 규칙상 서로 겹치지 않는다)
        $points = [$start, $to];
        foreach ($rows as $row) {
            $points[] = $row['starts_at'];
        }
        foreach ($deals as $deal) {
            array_push($points, $deal['starts_at'], $deal['ends_at']);
        }
        $points = array_values(array_unique(array_filter($points, static fn (string $t): bool => $t >= $start && $t <= $to)));
        sort($points);
        if (count($points) === 1) {
            $points[] = $points[0];   // 방금 등록한 상품(시작 = 끝): 길이 0인 구간 하나로 그린다
        }

        $segments = [];
        for ($i = 0; $i + 1 < count($points); $i++) {
            $at    = $points[$i];
            $price = $rows[0]['price'];
            foreach ($rows as $row) {
                if ($row['starts_at'] <= $at) {
                    $price = $row['price'];   // 그 시각까지 마지막으로 정해진 정가
                }
            }
            $isDeal = false;
            foreach ($deals as $deal) {
                if ($deal['starts_at'] <= $at && $at < $deal['ends_at']) {
                    [$price, $isDeal] = [(int) $deal['deal_price'], true];
                }
            }
            $last = array_key_last($segments);
            if ($last !== null && $segments[$last]['price'] === $price && $segments[$last]['deal'] === $isDeal) {
                $segments[$last]['to'] = $points[$i + 1];
            } else {
                $segments[] = ['from' => $at, 'to' => $points[$i + 1], 'price' => $price, 'deal' => $isDeal];
            }
        }

        $low = $high = $segments[0];
        foreach ($segments as $segment) {
            $low  = $segment['price'] < $low['price'] ? $segment : $low;     // 같은 값이면 처음 시각을 남긴다
            $high = $segment['price'] > $high['price'] ? $segment : $high;
        }
        $mark = static fn (array $s): array => ['price' => $s['price'], 'at' => $s['from'], 'deal' => $s['deal']];

        return ['segments' => $segments, 'current' => $segments[array_key_last($segments)]['price'], 'low' => $mark($low), 'high' => $mark($high)];
    }
}
