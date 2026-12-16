<?php

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;

/**
 * 호환성 규칙과 스펙 항목 읽기 (5단계 Task 8, 13단계 Task 3에서 저장을 RuleCatalog로 나눔). 사용: service('ruleRepository')
 * 부르는 곳: CompatibilityChecker, RuleCatalog, /admin/rules (Admin\Rules), 작업 로그 화면
 *
 * 규칙 "종류"(KINDS)는 코드에 고정이다 (설계 5.1·13-12, 범용 규칙 엔진 아님). 종류마다 받는 칸은 RuleCatalog.
 *
 * 규칙 한 줄의 모양 (all·find·enabled가 돌려주는 것):
 * {id, kind, name, left: 항목, right: 항목|null, consumers: list<항목>, base_watt: ?int, margin_percent: ?int,
 *  suggest: 'left'|'right', suggest_slot: 카테고리 slug, enabled: bool, message: string}
 * 항목 = attributes()의 한 줄 {id, code, name, label("CPU 소켓"), type, unit, multiple, options: [번호 => 이름], slot, category}
 */
final class RuleRepository
{
    /** 규칙 종류 → 화면 이름 (코드에 고정) */
    public const KINDS = [
        'option_match'   => '선택지 일치',
        'size_fit'       => '크기 비교',
        'power_capacity' => '파워 용량',
    ];

    /** 종류 → 비교 기호와 하는 일 (관리자 화면: 종류 고르기·규칙 화면 옆 설명) */
    public const KIND_HELP = [
        'option_match'   => ['↔', '두 부품의 값 중 같은 이름이 하나라도 있어야 통과합니다. 예: CPU 소켓 AM5와 메인보드 소켓 AM5'],
        'size_fit'       => ['≤', '앞 부품의 숫자가 뒤 부품의 숫자보다 크지 않아야 통과합니다. 예: 그래픽카드 길이와 케이스 그래픽카드 최대 길이'],
        'power_capacity' => ['≥', '파워 정격 출력이 (고른 부품들의 소비전력 합 + 기본 전력) × 여유율 이상이어야 통과합니다.'],
    ];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 모든 스펙 항목 (규칙 대상 고르기·이름 만들기). 카테고리 순서 → 항목 순서.
     * 부를 때마다 읽는다(항목 20여 개, 쿼리 2번): 공유 서비스 객체에 담아 두면 긴 실행(테스트)에서 지워진 번호를 들고 있게 된다.
     *
     * @return array<int, array{id: int, code: string, name: string, label: string, type: string, unit: ?string, multiple: bool,
     *                          options: array<int, string>, slot: string, category: string}> 항목 번호 => 항목
     */
    public function attributes(): array
    {
        $rows = $this->db->table('spec_attributes a')
            ->select('a.id, a.code, a.name, a.type, a.unit, a.is_multiple, c.slug, c.name AS category')
            ->join('categories c', 'c.id = a.category_id')
            ->orderBy('c.sort_order')->orderBy('c.id')->orderBy('a.sort_order')->orderBy('a.id')
            ->get()->getResultArray();
        $options = [];
        foreach ($this->db->table('spec_options')->orderBy('sort_order')->orderBy('id')->get()->getResultArray() as $option) {
            $options[(int) $option['attribute_id']][(int) $option['id']] = $option['name'];
        }

        $attributes = [];
        foreach ($rows as $row) {
            $attributes[(int) $row['id']] = [
                'id'       => (int) $row['id'],
                'code'     => $row['code'],
                'name'     => $row['name'],
                'label'    => $row['category'] . ' ' . $row['name'],
                'type'     => $row['type'],
                'unit'     => $row['unit'],
                'multiple' => (bool) $row['is_multiple'],
                'options'  => $options[(int) $row['id']] ?? [],
                'slot'     => $row['slug'],      // 견적 부품 칸 = 카테고리 slug (cpu, mainboard …)
                'category' => $row['category'],
            ];
        }

        return $attributes;
    }

    /** @return list<array> 모든 규칙 (관리자 목록), 만든 순서 */
    public function all(): array
    {
        return $this->load(false);
    }

    /** @return list<array> 켜진 규칙만 (검사기). 매번 DB에서 읽으므로 관리자가 고친 값이 다음 검사부터 반영된다 */
    public function enabled(): array
    {
        return $this->load(true);
    }

    public function find(int $id): ?array
    {
        $row = $this->db->table('compatibility_rules')->where('id', $id)->get()->getRowArray();

        return $row === null ? null : self::decode($row, $this->attributes());
    }

    /** 여유율 백분율 → 화면 글자 (130 → "1.3", 125 → "1.25", 200 → "2.0") */
    public static function margin(int $percent): string
    {
        $text = rtrim(sprintf('%d.%02d', intdiv($percent, 100), $percent % 100), '0');

        return str_ends_with($text, '.') ? $text . '0' : $text;
    }

    // ----- 내부 -----

    /** @return list<array> */
    private function load(bool $enabledOnly): array
    {
        $builder = $this->db->table('compatibility_rules');
        if ($enabledOnly) {
            $builder->where('is_enabled', 1);
        }

        $attributes = $this->attributes();   // 규칙마다 다시 읽지 않게 한 번만

        return array_map(static fn (array $row): array => self::decode($row, $attributes), $builder->orderBy('id')->get()->getResultArray());
    }

    /** DB 줄 → 규칙 모양 (위 클래스 설명). $attributes = attributes() */
    private static function decode(array $row, array $attributes): array
    {
        $left       = $attributes[(int) $row['left_attribute_id']];
        $right      = $row['right_attribute_id'] === null ? null : $attributes[(int) $row['right_attribute_id']];
        $params     = $row['params'] === null ? [] : json_decode($row['params'], true);
        $consumers  = array_map(static fn (int $id): array => $attributes[$id], $params['consumers'] ?? []);

        /** @var key-of<self::KINDS> $kind 종류를 늘리고 갈래를 빠뜨리면 정적 분석이 잡는다 */
        $kind = $row['kind'];
        $name = match ($kind) {
            'option_match'   => "{$left['label']} ↔ {$right['label']}",
            'size_fit'       => "{$left['label']} ≤ {$right['label']}",
            'power_capacity' => "{$left['label']} ≥ 소비전력 합계",
        };

        return [
            'id'             => (int) $row['id'],
            'kind'           => $row['kind'],
            'name'           => $name,
            'left'           => $left,
            'right'          => $right,
            'consumers'      => $consumers,
            'base_watt'      => $params['base_watt'] ?? null,
            'margin_percent' => $params['margin_percent'] ?? null,
            'suggest'        => $row['suggest'],
            'suggest_slot'   => ($row['suggest'] === 'right' && $right !== null ? $right : $left)['slot'],
            'enabled'        => (int) $row['is_enabled'] === 1,
            'message'        => $row['message'],
        ];
    }
}
