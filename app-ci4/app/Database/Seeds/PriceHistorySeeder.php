<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * 시뮬레이션 가격 이력 (8단계 Task 2). 상품 상세의 가격 그래프가 비어 보이지 않게 한다. 값은 모두 시뮬레이션.
 *
 * 이력이 없는 판매 중 상품마다: 364일 전부터 첫 정가, 그 뒤 1년 안에 정가 변경 0~4번(±3~10%, 1,000원 단위),
 * 마지막 가격은 항상 지금 정가. 상품마다 같은 시드(SEED + 상품 번호)라 같은 상품은 늘 같은 모양이다.
 * 이미 이력이 있는 상품(관리자가 바꾼 것)과 숨긴 상품은 건드리지 않는다 → 두 번 실행해도 같다.
 * 사용: 개발 DB 처음 실행, CI, 시연 DB 매일 초기화(DemoDatabase, 생성 상품까지).
 */
class PriceHistorySeeder extends Seeder
{
    private const SEED = 20261213;

    public function run()
    {
        // 시더 연결($this->db)을 쓴다: 시연 DB를 만들 때 다른 DB에 붙어 있어서 (SpecSeeder·DemoAdminSeeder와 같은 이유)
        $products = $this->db->query(
            "SELECT p.id, p.price FROM products p WHERE p.status = 'on_sale'
             AND NOT EXISTS (SELECT 1 FROM product_price_history h WHERE h.product_id = p.id) ORDER BY p.id",
        )->getResultArray();

        $rows = [];
        foreach ($products as $product) {
            array_push($rows, ...$this->historyFor((int) $product['id'], (int) $product['price']));
        }
        // shortcut: 한 번에 넣는다(시연 DB 239개 × 최대 5줄). 상품이 수만 개인 DB에 돌리면 나눠 넣는다
        if ($rows !== []) {
            $this->db->table('product_price_history')->insertBatch($rows);
        }
    }

    /** @return list<array{product_id: int, price: int, starts_at: string}> 시각 순, 마지막 = 지금 정가 */
    private function historyFor(int $productId, int $current): array
    {
        $random  = new Randomizer(new Mt19937(self::SEED + $productId));
        $changes = $random->getInt(0, 4);
        $daysAgo = $changes === 0 ? [] : $random->pickArrayKeys(array_fill(1, 360, true), $changes);   // 서로 다른 날
        rsort($daysAgo);                                                                               // 오래된 날 먼저

        // 지금 정가에서 거꾸로: 과거 가격은 70% 확률로 더 비쌌다 (부품 값은 대개 시간이 지나며 내려간다)
        $prices = [$current];
        for ($i = 0; $i < $changes; $i++) {
            $rate     = 0.03 + $random->getFloat(0, 0.07);
            $previous = $prices[0] * ($random->getInt(1, 10) <= 7 ? 1 + $rate : 1 - $rate);
            array_unshift($prices, max(1000, (int) round($previous / 1000) * 1000));
        }

        $dates = [date('Y-m-d 10:00:00', strtotime('-364 days'))];
        foreach ($daysAgo as $days) {
            $dates[] = date('Y-m-d 10:00:00', strtotime("-{$days} days"));
        }

        return array_map(static fn (int $price, string $at): array => ['product_id' => $productId, 'price' => $price, 'starts_at' => $at], $prices, $dates);
    }
}
