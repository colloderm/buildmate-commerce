<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * 메인 "베스트" 순위 계산 (12단계 Task 1). spark stats:rollup(매일 새벽)과 시연 DB 초기화가 부른다.
 *
 * 순위 = 어제까지 최근 30일에 팔린 수량. 금액으로 세면 비싼 부품만 올라와서 수량으로 센다.
 * 오늘을 빼는 이유: 하루 한 번 계산하므로, 오늘을 넣으면 계산한 시각에 따라 순위가 달라진다.
 * 메인(레거시)은 CI4 클래스를 부르지 않으므로 best_sellers 표로만 주고받는다.
 */
class BestSellers
{
    private const DAYS = 30;

    /** 메인은 4개만 보여 준다. 그 사이 숨긴 상품을 빼고도 4개가 남도록 넉넉히 둔다 */
    private const KEEP = 40;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 순위를 다시 계산해 표를 통째로 바꾼다. 한 트랜잭션이라 메인이 빈 표를 보는 순간이 없다.
     *
     * @return int 저장한 상품 수
     */
    public function refresh(DateTimeImmutable $now): int
    {
        $today = $now->setTime(0, 0);
        $rows  = $this->db->table('order_items')
            ->select('product_id')->selectSum('quantity', 'sold')
            ->where('created_at >=', $today->modify('-' . self::DAYS . ' days')->format('Y-m-d H:i:s'))
            ->where('created_at <', $today->format('Y-m-d H:i:s'))
            ->whereNotIn('status', [OrderStatus::PENDING_PAYMENT, OrderStatus::CANCELLED, OrderStatus::REFUNDED])
            ->groupBy('product_id')
            ->orderBy('sold', 'DESC')->orderBy('product_id')
            ->limit(self::KEEP)
            ->get()->getResultArray();
        $rows = array_map(static fn (array $row): array => [
            'product_id' => $row['product_id'], 'quantity' => $row['sold'], 'computed_at' => $now->format('Y-m-d H:i:s'),
        ], $rows);

        $this->db->transStart();
        $this->db->table('best_sellers')->emptyTable();   // DELETE. TRUNCATE는 트랜잭션을 끊어 빈 표가 보인다
        if ($rows !== []) {
            $this->db->table('best_sellers')->insertBatch($rows);
        }
        $this->db->transComplete();

        return count($rows);
    }
}
