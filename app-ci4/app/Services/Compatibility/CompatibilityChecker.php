<?php

namespace App\Services\Compatibility;

use App\Services\ProductSpecs;
use CodeIgniter\Database\BaseConnection;

/**
 * 견적 부품의 호환성 검사 (5단계 Task 8). 사용: service('compatibilityChecker'). 부르는 곳: 견적 화면·즉시 검사 API (Task 9)
 *
 * 규칙 종류 3가지의 계산은 여기 한 곳에만 있다 (설계 5.1 "if문을 흩어 두지 않는다"). 대상·값은 RuleRepository가 DB에서 읽는다.
 * - option_match: 두 항목의 선택지 "이름"이 하나라도 겹치면 통과. 이름으로 비교하는 이유: CPU의 AM5와 메인보드의 AM5는
 *   서로 다른 항목의 선택지라 번호가 다르다. 여러 값 항목(케이스 지원 폼팩터)은 그중 하나만 맞아도 통과
 * - size_fit: 앞 숫자 ≤ 뒤 숫자 (그래픽카드 길이 ≤ 케이스 최대 길이)
 * - power_capacity: 파워 W × 100 ≥ (고른 소비 부품 W 합 + 기본 W) × 여유율(백분율). 정수로만 계산해 "정확히 같으면 통과"가 지켜진다
 *
 * 결과는 규칙마다 넷 중 하나:
 * - problems: 걸림. detail = 실제 값 설명 ("CPU 소켓 AM5 · 메인보드 소켓 LGA1700")
 * - unknown:  고른 부품에 그 스펙 값이 없음 → 확인할 수 없음 (실패 아님)
 * - pending:  비교할 칸이 비어 있음 → 확인 전 (실패 아님). 파워 규칙은 파워가 비었거나 소비 부품이 하나도 없을 때.
 *             고르지 않은 소비 부품(그래픽카드를 안 넣은 견적)은 0W로 센다
 * - passed
 * 꺼진 규칙은 결과 어디에도 없다.
 */
final class CompatibilityChecker
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProductSpecs $specs,
        private readonly RuleRepository $rules,
    ) {
    }

    /**
     * @param array<string, int|string> $parts 부품 칸(카테고리 slug: cpu, mainboard …) => 상품 번호.
     *                                         상품의 카테고리가 칸과 다르면(주소를 고친 경우) 그 칸은 빈 것으로 본다.
     *                                         판매 상태는 보지 않는다: 숨김·없는 상품을 빼고 안내하는 일은 견적 화면(Task 9)이 한다
     * @return array{problems: list<array>, unknown: list<array>, pending: list<array>, passed: list<array>}
     *         각 줄: {rule: 번호, name: 규칙 이름, slots: 관련 칸들, suggest: 대체 부품을 추천할 칸, message: 관리자 안내 문구, detail: ?string}
     */
    public function check(array $parts): array
    {
        $ids      = array_values(array_unique(array_filter(array_map('intval', $parts), static fn (int $id): bool => $id > 0)));
        $category = [];   // 상품 번호 => 카테고리 slug
        if ($ids !== []) {
            foreach ($this->db->table('products p')->select('p.id, c.slug')->join('categories c', 'c.id = p.category_id')
                ->whereIn('p.id', $ids)->get()->getResultArray() as $row) {
                $category[(int) $row['id']] = $row['slug'];
            }
        }
        $chosen = [];     // 칸 => 상품 번호 (칸과 카테고리가 맞는 것만)
        foreach ($parts as $slot => $id) {
            if (($category[(int) $id] ?? null) === $slot) {
                $chosen[$slot] = (int) $id;
            }
        }
        $values = $this->specs->of(array_values($chosen));

        $result = ['problems' => [], 'unknown' => [], 'pending' => [], 'passed' => []];
        foreach ($this->rules->enabled() as $rule) {
            [$state, $detail] = match ($rule['kind']) {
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
            ];
        }

        return $result;
    }

    // ----- 종류별 계산: [결과 이름, 설명] -----

    private function options(array $rule, array $chosen, array $values): array
    {
        [$left, $right] = [$rule['left'], $rule['right']];
        if (! isset($chosen[$left['slot']], $chosen[$right['slot']])) {
            return ['pending', null];
        }
        $a = self::value($left, $chosen, $values);
        $b = self::value($right, $chosen, $values);
        if ($a === null || $b === null) {
            return ['unknown', self::missing([$left, $a], [$right, $b])];
        }

        // 선택지 번호 → 이름 (여러 값 항목은 번호 목록)
        $names = static fn (array $attribute, int|array $value): array => array_values(array_intersect_key($attribute['options'], array_flip((array) $value)));
        $state = array_intersect($names($left, $a), $names($right, $b)) === [] ? 'problems' : 'passed';

        return [$state, self::pair($left, $a, $right, $b)];
    }

    private function size(array $rule, array $chosen, array $values): array
    {
        [$left, $right] = [$rule['left'], $rule['right']];
        if (! isset($chosen[$left['slot']], $chosen[$right['slot']])) {
            return ['pending', null];
        }
        $a = self::value($left, $chosen, $values);
        $b = self::value($right, $chosen, $values);
        if ($a === null || $b === null) {
            return ['unknown', self::missing([$left, $a], [$right, $b])];
        }

        return [$a <= $b ? 'passed' : 'problems', self::pair($left, $a, $right, $b)];
    }

    private function power(array $rule, array $chosen, array $values): array
    {
        $psu       = $rule['left'];
        $consumers = array_values(array_filter($rule['consumers'], static fn (array $a): bool => isset($chosen[$a['slot']])));
        if (! isset($chosen[$psu['slot']]) || $consumers === []) {
            return ['pending', null];
        }

        $watt  = self::value($psu, $chosen, $values);
        $loads = array_map(static fn (array $a): array => [$a, self::value($a, $chosen, $values)], $consumers);
        if ($watt === null || in_array(null, array_column($loads, 1), true)) {
            return ['unknown', self::missing([$psu, $watt], ...$loads)];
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

        return [$watt * 100 >= $need ? 'passed' : 'problems', $detail];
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

    /** 값이 없는 항목들: "CPU 소켓 정보가 없습니다." (여러 개면 쉼표) */
    private static function missing(array ...$pairs): string
    {
        $labels = array_map(static fn (array $pair): string => $pair[0]['label'], array_filter($pairs, static fn (array $pair): bool => $pair[1] === null));

        return implode(', ', $labels) . ' 정보가 없습니다.';
    }
}
