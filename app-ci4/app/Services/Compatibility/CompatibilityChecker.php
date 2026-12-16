<?php

namespace App\Services\Compatibility;

use App\Repositories\RuleRepository;
use App\Services\ProductSpecs;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;

/**
 * 견적 부품의 호환성 검사와 대체 부품 찾기 (5단계 Task 8·9). 사용: service('compatibilityChecker'). 부르는 곳: PcBuilder(견적 화면·API)
 *
 * 규칙 종류 3가지의 계산은 여기 한 곳에만 있다 (설계 5.1 "if문을 흩어 두지 않는다"). 대상·값은 RuleRepository가 DB에서 읽는다.
 * - option_match: 두 항목의 선택지 "이름"이 하나라도 겹치면 통과. 이름으로 비교하는 이유: CPU의 AM5와 메인보드의 AM5는
 *   서로 다른 항목의 선택지라 번호가 다르다. 여러 값 항목(케이스 지원 폼팩터)은 그중 하나만 맞아도 통과
 * - size_fit: 앞 숫자 ≤ 뒤 숫자 (그래픽카드 길이 ≤ 케이스 최대 길이)
 * - power_capacity: 파워 W × 100 ≥ (고른 소비 부품 W 합 + 기본 W) × 여유율(백분율). 정수로만 계산해 "정확히 같으면 통과"가 지켜진다
 *
 * 결과는 규칙마다 넷 중 하나:
 * - problems: 걸림. detail = 실제 값 설명 ("CPU 소켓 AM5 · 메인보드 소켓 LGA1700")
 * - unknown:  고른 부품에 그 스펙 값이 없음 → 확인할 수 없음 (실패 아님). missing = 값이 없는 칸들
 * - pending:  비교할 칸이 비어 있음 → 확인 전 (실패 아님). 파워 규칙은 파워가 비었거나 소비 부품이 하나도 없을 때.
 *             고르지 않은 소비 부품(그래픽카드를 안 넣은 견적)은 0W로 센다
 * - passed
 * 꺼진 규칙은 결과 어디에도 없다.
 */
final class CompatibilityChecker
{
    /** 칸마다 추천하는 대체 부품 수 */
    public const ALTERNATIVES = 3;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProductSpecs $specs,
        private readonly RuleRepository $rules,
    ) {
    }

    /**
     * @param array<string, int|string> $parts 부품 칸(카테고리 slug: cpu, mainboard …) => 상품 번호.
     *                                         상품의 카테고리가 칸과 다르면(주소를 고친 경우) 그 칸은 빈 것으로 본다.
     *                                         판매 상태는 보지 않는다: 숨김·없는 상품을 빼고 안내하는 일은 PcBuilder가 한다
     * @return array{problems: list<array>, unknown: list<array>, pending: list<array>, passed: list<array>}
     *         각 줄: {rule: 번호, name: 규칙 이름, slots: 관련 칸들, suggest: 대체 부품을 추천할 칸, message: 관리자 안내 문구,
     *                 detail: ?string, missing: 값이 없는 칸들(unknown일 때만 채움)}
     */
    public function check(array $parts): array
    {
        return $this->checkMany([$parts])[0];
    }

    /**
     * 견적 여러 개를 한 번에 (6단계 Task 7: 관리자 규칙 화면 200개, 내 견적 50개). 결과는 견적마다 check()와 같다.
     * 상품·스펙·규칙은 견적 수와 상관없이 한 번씩만 읽고, 견적마다 하는 일은 계산뿐이다.
     *
     * @param list<array<string, int|string>> $builds
     * @return list<array> check()의 결과들, 같은 순서
     */
    public function checkMany(array $builds): array
    {
        if ($builds === []) {
            return [];
        }
        $chosen = $this->chosen($builds);
        $values = $this->specs->of(array_values(array_unique(array_merge(...array_map('array_values', $chosen)))));
        $rules  = $this->rules->enabled();

        return array_map(fn (array $parts): array => $this->evaluate($parts, $values, $rules), $chosen);
    }

    /**
     * 대체 부품 (5단계 Task 9, 리뷰 포인트 9). 문제 규칙이 "바꾸라"고 하는 칸마다, 그 칸에 넣으면
     * - 그 칸 때문에 난 문제가 모두 사라지고
     * - 새 문제도, 새 "확인할 수 없음"도 생기지 않는 (원래 있던 다른 칸의 문제는 남아도 된다: 그건 그 칸의 추천이 푼다)
     * 판매 중·재고 있는 상품을, 지금 부품 정가와 가까운 순(같으면 싼 것, 번호 순)으로 최대 3개.
     *
     * 후보가 수천 개여도 규칙이 보는 스펙 값은 몇 가지뿐이라(소켓 2종, 길이 6종…), 값이 같은 부품은 한 번만 검사하고 결과를 다시 쓴다
     * (6단계 Task 7, 상품 5만 개에서 0.3초 → docs/results/2026-12-performance.md). 가격이 가까운 순서로 보다가 3개가 차면 멈춘다.
     *
     * @param array<string, int|string> $parts  check()와 같은 모양
     * @param array                     $result 그 견적의 check() 결과
     * @return array<string, list<int>> 칸 => 상품 번호들 (추천할 것이 없는 칸은 빈 목록, 문제가 없는 칸은 키 없음)
     */
    public function alternatives(array $parts, array $result): array
    {
        $fix = [];   // 칸 => 그 칸을 바꾸라는 문제 규칙 번호들
        foreach ($result['problems'] as $problem) {
            $fix[$problem['suggest']][] = $problem['rule'];
        }
        if ($fix === []) {
            return [];
        }

        [$chosen] = $this->chosen([$parts]);
        $rules    = $this->rules->enabled();
        $values   = $this->specs->of(array_values($chosen));
        $problems = array_column($result['problems'], 'rule');
        $unknown  = array_column($result['unknown'], 'rule');
        $out      = [];
        foreach ($fix as $slot => $ruleIds) {
            $specs = $this->slotSpecs($slot, $rules);
            // 이 스펙의 부품을 넣으면 맞나 (후보 번호 자리에 0을 넣고 그 값으로 계산)
            $solves = function (array $spec) use ($slot, $ruleIds, $chosen, $values, $rules, $problems, $unknown): bool {
                $after = $this->evaluate([$slot => 0] + $chosen, [0 => $spec] + $values, $rules);
                $now   = array_column($after['problems'], 'rule');

                return array_intersect($now, $ruleIds) === [] && array_diff($now, $problems) === []
                    && array_diff(array_column($after['unknown'], 'rule'), $unknown) === [];
            };

            $out[$slot] = [];
            $known      = [];   // 스펙 값 => 맞나
            foreach ($this->byPrice($slot, $chosen[$slot] ?? 0) as $id) {
                $spec = $specs[$id] ?? [];
                if ($known[json_encode($spec)] ??= $solves($spec)) {
                    $out[$slot][] = $id;
                    if (count($out[$slot]) === self::ALTERNATIVES) {
                        break;
                    }
                }
            }
        }

        return $out;
    }

    // ----- 내부 -----

    /**
     * @param list<array<string, int|string>> $builds
     * @return list<array<string, int>> 견적마다 칸 => 상품 번호 (칸과 카테고리가 맞는 것만)
     */
    private function chosen(array $builds): array
    {
        $ids      = array_merge(...array_map(static fn (array $parts): array => array_map('intval', array_values($parts)), $builds));
        $ids      = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        $category = [];   // 상품 번호 => 카테고리 slug
        if ($ids !== []) {
            foreach ($this->db->table('products p')->select('p.id, c.slug')->join('categories c', 'c.id = p.category_id')
                ->whereIn('p.id', $ids)->get()->getResultArray() as $row) {
                $category[(int) $row['id']] = $row['slug'];
            }
        }

        return array_map(static fn (array $parts): array => array_map(
            'intval',
            array_filter($parts, static fn (int|string $id, string $slot): bool => ($category[(int) $id] ?? null) === $slot, ARRAY_FILTER_USE_BOTH),
        ), $builds);
    }

    /** @return list<int> 이 칸의 판매 중·재고 있는 상품 번호, 지금 부품($currentId, 빼고) 정가와 가까운 순 → 싼 순 → 번호 순 */
    private function byPrice(string $slot, int $currentId): array
    {
        $current = $this->db->table('products')->select('price')->where('id', $currentId)->get()->getRow();
        // price는 음수가 없는 칸이라 그대로 빼면 MySQL이 오류를 낸다 → 부호 있는 수로 바꿔 뺀다
        $rows = $this->db->query(
            "SELECT p.id FROM products p JOIN categories c ON c.id = p.category_id
              WHERE c.slug = ? AND p.status = 'on_sale' AND p.stock > 0 AND p.id <> ?
              ORDER BY ABS(CAST(p.price AS SIGNED) - ?), p.price, p.id",
            [$slot, $currentId, $current === null ? 0 : (int) $current->price],
        )->getResultArray();

        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * 이 칸의 모든 상품의 스펙 중 규칙이 보는 항목만. 값마다 상품 번호를 JSON 한 줄로 받아 줄 수를 줄인다 (ProductSearch::facets와 같은 방식).
     *
     * @return array<int, array<string, int|list<int>>> ProductSpecs::of 모양
     */
    private function slotSpecs(string $slot, array $rules): array
    {
        $attributes = [];   // 항목 번호 => 항목
        foreach ($rules as $rule) {
            foreach (array_filter([$rule['left'], $rule['right'], ...$rule['consumers']]) as $attribute) {
                if ($attribute['slot'] === $slot) {
                    $attributes[$attribute['id']] = $attribute;
                }
            }
        }

        $specs = [];
        foreach (['option' => ['product_spec_options', 'option_id'], 'number' => ['product_spec_numbers', 'value']] as $type => [$table, $column]) {
            $ids = array_column(array_filter($attributes, static fn (array $a): bool => $a['type'] === $type), 'id');
            if ($ids === []) {
                continue;
            }
            $rows = $this->db->table($table)->select(new RawSql("attribute_id, {$column} AS value, JSON_ARRAYAGG(product_id) AS ids"))
                ->whereIn('attribute_id', $ids)->groupBy(['attribute_id', $column])->orderBy('attribute_id')->orderBy($column)->get()->getResultArray();
            foreach ($rows as $row) {
                $attribute = $attributes[(int) $row['attribute_id']];
                foreach (json_decode($row['ids']) as $id) {
                    if ($attribute['multiple']) {
                        $specs[$id][$attribute['code']][] = (int) $row['value'];
                    } else {
                        $specs[$id][$attribute['code']] = (int) $row['value'];
                    }
                }
            }
        }

        return $specs;
    }

    /** 규칙 계산만 (DB를 읽지 않는다). $values = ProductSpecs::of 모양 */
    private function evaluate(array $chosen, array $values, array $rules): array
    {
        $result = ['problems' => [], 'unknown' => [], 'pending' => [], 'passed' => []];
        foreach ($rules as $rule) {
            /** @var key-of<RuleRepository::KINDS> $kind 종류를 늘리고 갈래를 빠뜨리면 정적 분석이 잡는다 */
            $kind = $rule['kind'];
            [$state, $detail, $missing] = match ($kind) {
                'option_match'   => $this->options($rule, $chosen, $values),
                'size_fit'       => $this->size($rule, $chosen, $values),
                'power_capacity' => $this->power($rule, $chosen, $values),
            };
            $result[$state][] = [
                'rule'    => $rule['id'],
                'name'    => $rule['name'],
                'slots'   => $rule['kind'] === 'power_capacity'
                    ? [$rule['left']['slot'], ...array_map(static fn (array $a): string => $a['slot'], $rule['consumers'])]
                    : [$rule['left']['slot'], $rule['right']['slot']],
                'suggest' => $rule['suggest_slot'],
                'message' => $rule['message'],
                'detail'  => $detail,
                'missing' => $missing,
            ];
        }

        return $result;
    }

    // ----- 종류별 계산: [결과 이름, 설명, 값이 없는 칸들] -----

    private function options(array $rule, array $chosen, array $values): array
    {
        [$left, $right] = [$rule['left'], $rule['right']];
        if (! isset($chosen[$left['slot']], $chosen[$right['slot']])) {
            return ['pending', null, []];
        }
        $a = self::value($left, $chosen, $values);
        $b = self::value($right, $chosen, $values);
        if ($a === null || $b === null) {
            return ['unknown', ...self::missing([$left, $a], [$right, $b])];
        }

        // 선택지 번호 → 이름 (여러 값 항목은 번호 목록)
        $names = static fn (array $attribute, int|array $value): array => array_values(array_intersect_key($attribute['options'], array_flip((array) $value)));
        $state = array_intersect($names($left, $a), $names($right, $b)) === [] ? 'problems' : 'passed';

        return [$state, self::pair($left, $a, $right, $b), []];
    }

    private function size(array $rule, array $chosen, array $values): array
    {
        [$left, $right] = [$rule['left'], $rule['right']];
        if (! isset($chosen[$left['slot']], $chosen[$right['slot']])) {
            return ['pending', null, []];
        }
        $a = self::value($left, $chosen, $values);
        $b = self::value($right, $chosen, $values);
        if ($a === null || $b === null) {
            return ['unknown', ...self::missing([$left, $a], [$right, $b])];
        }

        return [$a <= $b ? 'passed' : 'problems', self::pair($left, $a, $right, $b), []];
    }

    private function power(array $rule, array $chosen, array $values): array
    {
        $psu       = $rule['left'];
        $consumers = array_values(array_filter($rule['consumers'], static fn (array $a): bool => isset($chosen[$a['slot']])));
        if (! isset($chosen[$psu['slot']]) || $consumers === []) {
            return ['pending', null, []];
        }

        $watt  = self::value($psu, $chosen, $values);
        $loads = array_map(static fn (array $a): array => [$a, self::value($a, $chosen, $values)], $consumers);
        if ($watt === null || in_array(null, array_column($loads, 1), true)) {
            return ['unknown', ...self::missing([$psu, $watt], ...$loads)];
        }

        // 백분율 정수로 계산: (합 + 기본) × 130 과 파워 × 100 을 비교 (소수 오차 없음)
        $need   = (array_sum(array_column($loads, 1)) + $rule['base_watt']) * $rule['margin_percent'];
        $text   = array_map(static fn (array $load): string => $load[0]['label'] . ' ' . ProductSpecs::text($load[0], $load[1]), $loads);
        $text[] = '기본 ' . number_format($rule['base_watt']) . 'W';
        $detail = sprintf(
            '필요 %sW = (%s) × %s · %s %s',
            number_format((int) ceil($need / 100)),
            implode(' + ', $text),
            RuleRepository::margin($rule['margin_percent']),
            $psu['label'],
            ProductSpecs::text($psu, $watt),
        );

        return [$watt * 100 >= $need ? 'passed' : 'problems', $detail, []];
    }

    // ----- 도우미 -----

    /** 칸에 고른 상품의 그 항목 값 (없으면 null) */
    private static function value(array $attribute, array $chosen, array $values): int|array|null
    {
        $value = $values[$chosen[$attribute['slot']]][$attribute['code']] ?? null;

        return $value === [] ? null : $value;
    }

    /** "CPU 소켓 AM5 · 메인보드 소켓 LGA1700" */
    private static function pair(array $left, int|array $a, array $right, int|array $b): string
    {
        return $left['label'] . ' ' . ProductSpecs::text($left, $a) . ' · ' . $right['label'] . ' ' . ProductSpecs::text($right, $b);
    }

    /** 값이 없는 항목들 → ["CPU 소켓 정보가 없습니다." (여러 개면 쉼표), 그 칸들] */
    private static function missing(array ...$pairs): array
    {
        $empty = array_filter($pairs, static fn (array $pair): bool => $pair[1] === null);

        return [
            implode(', ', array_map(static fn (array $pair): string => $pair[0]['label'], $empty)) . ' 정보가 없습니다.',
            array_values(array_unique(array_map(static fn (array $pair): string => $pair[0]['slot'], $empty))),
        ];
    }
}
