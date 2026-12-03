<?php

declare(strict_types=1);

namespace BuildMate\Shared;

use PDO;

/**
 * 특가 규칙 (3단계 Task 6). 레거시(메인·목록·상세·장바구니 가격 표시)와 CI4(주문서·결제 금액)가 함께 쓴다.
 *
 * 왜 공용 클래스인가: 화면에 보이는 가격과 실제 결제 금액이 다르게 계산되면 안 된다. 같은 규칙을 두 곳에
 * 구현하지 않으려고(설계 4.2) SharedAuth처럼 PDO만 받는 순수 PHP 클래스로 둔다.
 *
 * 규칙
 * - 진행 중 = 시작 시각 ≤ 지금 < 끝 시각 (끝나는 순간부터 정가). 시간은 PHP에서 계산해 넘긴다 (NOW() 미사용)
 * - 1인 1개: 특가 기간에는 1개만 담을 수 있고, 회원당 그 특가를 한 번만 살 수 있다.
 *   "동시에 두 번"은 DB 유일 제약(stock_reservations.deal_key)이 막고, 이 클래스는 화면에 이유를 보여 주려고 "이미 샀나"를 알려 준다
 */
final class SpecialDeals
{
    /** 특가 상품을 한 회원이 살 수 있는 수량 */
    public const MAX_PER_MEMBER = 1;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * 지금 진행 중인 특가.
     *
     * @param list<int>|null $productIds 이 상품들만 (null이면 진행 중인 특가 전부: 메인 화면)
     * @return array<int, array{id: int, price: int, ends_at: string}> 상품 번호 => 특가.
     *         한 상품에 특가가 겹치면 가장 늦게 시작한 것 (관리자 등록 화면(4단계)에서 겹치지 않게 막는다)
     */
    public function active(?array $productIds = null, ?string $now = null): array
    {
        if ($productIds === []) {
            return [];
        }
        $now ??= date('Y-m-d H:i:s');

        $sql    = 'SELECT id, product_id, deal_price, ends_at FROM special_deals WHERE starts_at <= ? AND ends_at > ?';
        $params = [$now, $now];
        if ($productIds !== null) {
            // 물음표 개수만 만들고 값은 바인딩한다 (문자열로 값을 붙이지 않는다)
            $sql .= ' AND product_id IN (' . implode(',', array_fill(0, count($productIds), '?')) . ')';
            $params = [...$params, ...array_map('intval', $productIds)];
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY starts_at, id');
        $stmt->execute($params);

        $deals = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // 시작 순서로 읽으므로 겹치면 나중 것이 덮어쓴다 = 가장 늦게 시작한 특가
            $deals[(int) $row['product_id']] = ['id' => (int) $row['id'], 'price' => (int) $row['deal_price'], 'ends_at' => $row['ends_at']];
        }

        return $deals;
    }

    /**
     * 회원이 이미 산 특가 (결제로 확정된 특가 선점이 있는 것). 주문서에서 잡는 중인 것은 세지 않는다.
     *
     * @param list<int> $dealIds
     * @return list<int>
     */
    public function purchasedBy(int $memberId, array $dealIds): array
    {
        if ($dealIds === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT deal_id FROM stock_reservations WHERE member_id = ? AND status = 'consumed'
                AND deal_id IN (" . implode(',', array_fill(0, count($dealIds), '?')) . ') ORDER BY deal_id'
        );
        $stmt->execute([$memberId, ...array_map('intval', $dealIds)]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
