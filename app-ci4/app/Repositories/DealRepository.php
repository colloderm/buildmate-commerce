<?php

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;

/**
 * 관리자 화면에 보여 줄 특가 읽기 (13단계 Task 4). 사용: service('dealRepository')
 *
 * 계층 규칙은 OrderRepository와 같다(읽기만). 만들기·수정·끝내기·취소는 DealCatalog, 쇼핑몰의 지금 특가는 shared/src/SpecialDeals.
 * 지금 시각($now)은 부르는 쪽이 정한다: 목록을 거른 시각과 화면에 쓰는 상태(DealCatalog::state)의 시각이 같아야 한다.
 */
final class DealRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 특가 목록 + 상품 이름·정가, 팔린 수(sold). 늦게 시작하는 것부터
     *
     * @param string $state     upcoming|active|ended, 빈 글자 = 모두
     * @param int    $productId 0 = 모든 상품
     * @return array{total: int, rows: list<array>}
     */
    public function search(string $state, int $productId, string $now, int $limit, int $offset): array
    {
        // 팔린 수 = 이 특가로 결제까지 끝난 선점 수 (SpecialDeals::purchasedBy와 같은 기준: consumed)
        $builder = $this->db->table('special_deals d')
            ->select('d.id, d.product_id, d.deal_price, d.starts_at, d.ends_at, p.brand, p.name, p.price')
            ->select("(SELECT COUNT(*) FROM stock_reservations r WHERE r.deal_id = d.id AND r.status = 'consumed') AS sold", false)
            ->join('products p', 'p.id = d.product_id');
        match ($state) {   // 상태 경계는 DealCatalog::state·SpecialDeals::active와 같다 (시작 ≤ 지금 < 끝)
            'upcoming' => $builder->where('d.starts_at >', $now),
            'active'   => $builder->where('d.starts_at <=', $now)->where('d.ends_at >', $now),
            'ended'    => $builder->where('d.ends_at <=', $now),
            default    => null,
        };
        if ($productId > 0) {
            $builder->where('d.product_id', $productId);
        }
        $total = (int) $builder->countAllResults(false);

        return ['total' => $total, 'rows' => $builder->orderBy('d.starts_at', 'DESC')->orderBy('d.id', 'DESC')
            ->limit($limit, $offset)
            ->get()->getResultArray()];
    }

    /** 특가 하나. 없으면 null (시작 전에 취소한 특가는 줄이 지워진다) */
    public function find(int $id): ?array
    {
        return $this->db->table('special_deals')->select('id, product_id, deal_price, starts_at, ends_at, created_at')
            ->where('id', $id)->get()->getRowArray();
    }

    /** 이 상품의 아직 끝나지 않은 특가, 먼저 시작하는 것부터. $exceptId = 뺄 특가 (0이면 빼지 않음) */
    public function openOf(int $productId, string $now, int $exceptId): array
    {
        return $this->db->table('special_deals')->select('id, deal_price, starts_at, ends_at')
            ->where('product_id', $productId)->where('ends_at >', $now)
            ->where('id !=', $exceptId)->orderBy('starts_at')->get()->getResultArray();
    }
}
