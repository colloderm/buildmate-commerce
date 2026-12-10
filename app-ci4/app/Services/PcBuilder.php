<?php

namespace App\Services;

use App\Services\Compatibility\CompatibilityChecker;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Database\BaseConnection;

/**
 * PC 견적 (5단계 Task 9, 설계 5.1). 사용: service('pcBuilder'). 부르는 곳: 견적 화면 GET /builder, 즉시 검사 API GET /api/builder/check
 *
 * 견적은 주소에만 있다 (/builder?cpu=1&mainboard=5…): 저장 전에도 새로고침·뒤로가기·링크 공유가 안전하다 (저장은 Task 10).
 * 화면과 API가 이 클래스 하나로 같은 결과를 만든다 (검사 규칙은 CompatibilityChecker 한 곳).
 *
 * 주소 읽기 규칙
 * - 칸 이름(SLOTS)과 1 이상 정수만 받는다. 그 밖(글자, 배열, 모르는 칸)은 말없이 무시
 * - 상품이 없거나, 숨김이거나, 칸과 카테고리가 다르면 그 칸을 비우고 안내 한 줄. 숨김 상품 이름은 보여 주지 않는다
 * - 품절은 빼지 않는다 (공유한 견적이 재입고 뒤에도 그대로 살게). 담기에서 거부된다(Task 10)
 * 칸 상태: problem = 문제 규칙이 "이 칸을 바꾸라"고 함, unknown = 이 칸 부품에 필요한 스펙 값이 없음, ok, empty
 */
final class PcBuilder
{
    /** 칸 => [화면 이름, 필수]. 순서 = 화면·주소 순서. 칸 이름 = 카테고리 slug (호환성 규칙의 칸과 같다) */
    public const SLOTS = [
        'cpu'       => ['CPU', true],
        'mainboard' => ['메인보드', true],
        'memory'    => ['메모리', true],
        'gpu'       => ['그래픽카드', false],   // 내장 그래픽으로도 쓸 수 있다
        'storage'   => ['저장장치', false],     // 이미 가진 것을 쓸 수 있다
        'psu'       => ['파워', true],
        'case'      => ['케이스', true],
    ];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly CompatibilityChecker $checker,
        private readonly SpecialDeals $deals,
    ) {
    }

    /**
     * 주소 값 → 견적 결과 (화면·API 공용).
     *
     * @param array<string, mixed> $query GET 값 그대로
     * @param bool $alternatives 대체 추천까지 찾을지. 내 견적 목록처럼 견적 여러 개의 합계·문제 수만 필요하면 false (후보 검사를 건너뜀)
     * @return array{query: array<string, int>, parts: array<string, ?array>, slots: array<string, array{name: string, required: bool, state: string}>,
     *               notices: list<string>, problems: list<array>, unknown: list<array>, pending: list<array>, passed: list<array>,
     *               alternatives: array<string, list<array>>, total: int, missing: list<string>}
     *         부품 모양 = part(): {id, brand, name, price(정가), unit_price(특가면 특가), deal, sold_out}
     */
    public function review(array $query, bool $alternatives = true): array
    {
        $review = $this->reviewMany([$query])[0];
        if ($alternatives) {
            $ids                    = $this->checker->alternatives($review['query'], $review);
            $products               = $this->products(array_merge([], ...array_values($ids)));
            $review['alternatives'] = array_map(static fn (array $list): array => array_map(static fn (int $id): array => self::part($products[$id]), $list), $ids);
        }

        return $review;
    }

    /**
     * 견적 여러 개를 한 번에 (6단계 Task 7). 결과는 견적마다 review($query, false)와 같다.
     * 부르는 곳: 관리자 규칙 화면(최근 견적 200개), 내 견적(50개). 하나씩 부르면 견적마다 상품·스펙·규칙을 다시 읽어 쿼리가 3,000번이었다.
     *
     * @param list<array<string, mixed>> $queries
     * @return list<array> review()의 결과들, 같은 순서 (대체 추천은 빈 배열)
     */
    public function reviewMany(array $queries): array
    {
        $asked = [];   // 견적마다: 칸 => 주소의 상품 번호
        foreach ($queries as $i => $query) {
            $asked[$i] = [];
            foreach (self::SLOTS as $slot => $_) {
                $value = $query[$slot] ?? null;
                $id    = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
                if ($id !== false) {
                    $asked[$i][$slot] = $id;
                }
            }
        }
        $found = $this->products(array_values(array_unique(array_merge([], ...array_map('array_values', $asked)))));

        $builds = [];   // 견적마다: [부품, 안내, 남은 칸 => 상품 번호]
        foreach ($asked as $ids) {
            $parts   = [];
            $notices = [];
            foreach (self::SLOTS as $slot => [$name]) {
                $product = isset($ids[$slot]) ? ($found[$ids[$slot]] ?? null) : null;
                if (isset($ids[$slot]) && ($product === null || $product['slot'] !== $slot || $product['status'] !== 'on_sale')) {
                    $notices[] = "고른 {$name}는 지금 판매하지 않는 상품이라 뺐습니다.";
                    $product   = null;
                }
                $parts[$slot] = $product === null ? null : self::part($product);
            }
            $builds[] = [$parts, $notices, array_map(static fn (array $part): int => $part['id'], array_filter($parts))];
        }
        $results = $this->checker->checkMany(array_column($builds, 2));

        return array_map(static fn (array $build, array $result): array => self::summary($build[0], $build[1], $build[2], $result), $builds, $results);
    }

    // ----- 내부 -----

    /** 부품과 검사 결과 → review()가 돌려주는 모양 (칸 상태, 합계, 빠진 필수 부품) */
    private static function summary(array $parts, array $notices, array $chosen, array $result): array
    {
        $suggest = array_column($result['problems'], 'suggest');
        $noValue = array_merge([], ...array_column($result['unknown'], 'missing'));
        $slots   = [];
        foreach (self::SLOTS as $slot => [$name, $required]) {
            $slots[$slot] = ['name' => $name, 'required' => $required, 'state' => match (true) {
                $parts[$slot] === null          => 'empty',
                in_array($slot, $suggest, true) => 'problem',
                in_array($slot, $noValue, true) => 'unknown',
                default                         => 'ok',
            }];
        }

        return [
            'query'        => $chosen,
            'parts'        => $parts,
            'slots'        => $slots,
            'notices'      => $notices,
            ...$result,
            'alternatives' => [],
            'total'        => array_sum(array_column(array_filter($parts), 'unit_price')),
            'missing'      => array_values(array_map(
                static fn (array $s): string => $s['name'],
                array_filter($slots, static fn (array $s): bool => $s['required'] && $s['state'] === 'empty'),
            )),
        ];
    }

    /** @return array<int, array> 상품 번호 => 상품 줄 (+ slot, deal_price). 판매 상태는 거르지 않는다 (부르는 쪽이 판단) */
    private function products(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->table('products p')->select('p.id, p.brand, p.name, p.price, p.stock, p.status, c.slug')
            ->join('categories c', 'c.id = p.category_id')->whereIn('p.id', $ids)->get()->getResultArray();
        $deals = $this->deals->active(array_map('intval', array_column($rows, 'id')));

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = self::row($row, $deals);
        }

        return $out;
    }

    private static function row(array $row, array $deals): array
    {
        return [
            'id' => (int) $row['id'], 'brand' => $row['brand'], 'name' => $row['name'], 'price' => (int) $row['price'],
            'stock' => (int) $row['stock'], 'status' => $row['status'], 'slot' => $row['slug'],
            'deal_price' => $deals[(int) $row['id']]['price'] ?? null,
        ];
    }

    /** 화면·API에 내보내는 부품 모양 (재고 수·판매 상태 같은 내부 값은 빼고) */
    private static function part(array $product): array
    {
        return [
            'id'         => $product['id'],
            'brand'      => $product['brand'],
            'name'       => $product['name'],
            'price'      => $product['price'],
            'unit_price' => $product['deal_price'] ?? $product['price'],
            'deal'       => $product['deal_price'] !== null,
            'sold_out'   => $product['stock'] <= 0,
        ];
    }
}
