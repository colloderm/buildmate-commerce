<?php

namespace App\Services\Compatibility;

use App\Services\AdminActivity;
use App\Services\ProductRejected;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * 호환성 규칙 읽기·추가·수정 (5단계 Task 8). 사용: service('ruleRepository'). 부르는 곳: CompatibilityChecker, /admin/rules (Admin\Rules)
 *
 * 규칙 "종류"(KINDS)는 코드에 고정이고, 관리자는 종류별 대상 항목과 값만 고친다 (설계 5.1·13-12, 범용 규칙 엔진 아님).
 * 종류마다 받는 칸:
 * - option_match: left·right = 선택지 항목, 서로 다른 카테고리, 같은 이름의 선택지가 하나 이상 (없으면 늘 실패하는 규칙이라 거부)
 * - size_fit:     left·right = 숫자 항목, 서로 다른 카테고리, 같은 단위 (mm끼리)
 * - power_capacity: left = W 단위 숫자 항목(파워), consumers = 다른 카테고리의 W 숫자 항목 1~5개, base_watt 0~1,000, margin 1.0~3.0
 * 틀리면 ProductRejected(칸 → 이유, 특가와 같은 칸별 거부), 아무것도 안 바뀌고 로그도 없다.
 * 변경과 작업 로그(rule.create|update)는 한 트랜잭션. 로그 값은 번호가 아니라 그때의 이름("CPU 소켓", "1.3")이다.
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

    public const MESSAGE_MAX   = 200;
    public const CONSUMERS_MAX = 5;
    public const BASE_WATT_MAX = 1000;
    /** 여유율 범위 (백분율 정수: 100 = 1.0배) */
    public const MARGIN_MIN = 100;
    public const MARGIN_MAX = 300;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
    ) {
    }

    // ----- 읽기 -----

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

    /**
     * 규칙 → 폼 칸 값 (수정 화면 기본값, 테스트가 "이 칸만 바꿔 저장"할 때). $override가 같은 칸을 덮는다.
     *
     * @return array{left: string, right: string, consumers: list<string>, base_watt: string, margin: string, suggest: string, enabled: string, message: string}
     */
    public static function formValues(array $rule, array $override = []): array
    {
        return $override + [
            'left'      => (string) $rule['left']['id'],
            'right'     => $rule['right'] === null ? '' : (string) $rule['right']['id'],
            'consumers' => array_map(static fn (array $a): string => (string) $a['id'], $rule['consumers']),
            'base_watt' => $rule['base_watt'] === null ? '' : (string) $rule['base_watt'],
            'margin'    => $rule['margin_percent'] === null ? '' : self::margin($rule['margin_percent']),
            'suggest'   => $rule['suggest'],
            'enabled'   => $rule['enabled'] ? '1' : '',
            'message'   => $rule['message'],
        ];
    }

    // ----- 쓰기 -----

    /**
     * 규칙을 추가한다.
     *
     * @param array<string, mixed> $input 폼 그대로 (left, right, consumers[], base_watt, margin, suggest, enabled, message)
     *
     * @throws ProductRejected 칸이 틀림 (칸 → 이유)
     */
    public function create(int $adminId, string $kind, array $input): int
    {
        if (! isset(self::KINDS[$kind])) {
            throw new ProductRejected(['kind' => '규칙 종류를 고르세요.']);
        }
        $data = $this->check($kind, $input);
        $now  = date('Y-m-d H:i:s');

        return $this->transaction(function () use ($adminId, $kind, $data, $now): int {
            $this->db->table('compatibility_rules')->insert(['kind' => $kind] + $data + ['created_at' => $now, 'updated_at' => $now]);
            $id = (int) $this->db->insertID();
            $this->activity->record($adminId, 'rule.create', 'rule', $id, null, ['kind' => self::KINDS[$kind]] + $this->describe($kind, $data));

            return $id;
        });
    }

    /**
     * 규칙을 고친다. 종류는 바꾸지 않는다 (다른 종류가 필요하면 새로 만든다).
     *
     * @return bool 바뀐 칸이 있었나 (없으면 아무것도 쓰지 않고 로그도 없다)
     *
     * @throws ProductRejected
     * @throws PageNotFoundException 없는 규칙
     */
    public function update(int $adminId, int $id, array $input): bool
    {
        return $this->transaction(function () use ($adminId, $id, $input): bool {
            // 두 관리자가 같은 규칙을 동시에 저장해도 "읽고 비교하고 쓰기"가 겹치지 않게 줄을 잠근다
            $row = $this->db->query('SELECT * FROM compatibility_rules WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if ($row === null) {
                throw PageNotFoundException::forPageNotFound('없는 규칙입니다.');
            }
            $data = $this->check($row['kind'], $input);

            // 바뀐 칸은 사람이 읽는 값으로 비교한다 (로그에 남길 모양 그대로. JSON 칸의 공백·키 순서 차이에 흔들리지 않는다)
            $before = $this->describe($row['kind'], $row);
            $after  = $this->describe($row['kind'], $data);
            $keys   = array_keys(array_filter($after, static fn (string $value, string $key): bool => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
            if ($keys === []) {
                return false;
            }

            $this->db->table('compatibility_rules')->where('id', $id)->update($data + ['updated_at' => date('Y-m-d H:i:s')]);
            $this->activity->record(
                $adminId,
                'rule.update',
                'rule',
                $id,
                array_intersect_key($before, array_flip($keys)),
                array_intersect_key($after, array_flip($keys)),
            );

            return true;
        });
    }

    // ----- 검사 -----

    /**
     * 종류별 칸 검사. 틀린 칸을 한 번에 모두 알려 준다.
     *
     * @return array{left_attribute_id: int, right_attribute_id: ?int, params: ?string, suggest: string, is_enabled: int, message: string} DB 줄
     */
    private function check(string $kind, array $input): array
    {
        $attributes = $this->attributes();
        $errors     = [];
        $pick       = static fn (mixed $value): ?array => is_string($value) && ctype_digit($value) ? ($attributes[(int) $value] ?? null) : null;
        $left       = $pick($input['left'] ?? null);
        $right      = null;
        $params     = null;
        $message    = trim((string) ($input['message'] ?? ''));

        if ($kind === 'power_capacity') {
            if ($left === null || $left['type'] !== 'number' || $left['unit'] !== 'W') {
                $errors['left'] = '파워 출력 항목(W 단위 숫자 항목)을 고르세요.';
            }

            $raw       = $input['consumers'] ?? [];
            $consumers = is_array($raw) ? array_map($pick, array_values(array_unique(array_map('strval', $raw)))) : [null];
            $wrong     = array_filter($consumers, static fn (?array $a): bool => $a === null || $a['type'] !== 'number' || $a['unit'] !== 'W'
                || ($left !== null && $a['slot'] === $left['slot']));
            if ($consumers === [] || count($consumers) > self::CONSUMERS_MAX || $wrong !== []) {
                $errors['consumers'] = '소비전력 항목을 1~' . self::CONSUMERS_MAX . '개 고르세요 (파워가 아닌 카테고리의 W 단위 숫자 항목).';
            }

            $base = (string) ($input['base_watt'] ?? '');
            if (preg_match('/^(0|[1-9][0-9]{0,3})$/', $base) !== 1 || (int) $base > self::BASE_WATT_MAX) {
                $errors['base_watt'] = '기본 전력은 0 ~ ' . number_format(self::BASE_WATT_MAX) . ' 사이 정수(W)로 적어 주세요.';
            }

            $margin = self::parseMargin((string) ($input['margin'] ?? ''));
            if ($margin === null) {
                $errors['margin'] = '여유율은 1.0 ~ 3.0 사이, 소수 둘째 자리까지 적어 주세요 (예: 1.3).';
            }

            if ($errors === []) {
                $params = json_encode([
                    'consumers'      => array_map(static fn (array $a): int => $a['id'], $consumers),
                    'base_watt'      => (int) $base,
                    'margin_percent' => $margin,
                ]);
            }
            $suggest = 'left';   // 파워 용량 문제는 늘 파워를 바꿔서 푼다
        } else {
            $type  = $kind === 'option_match' ? 'option' : 'number';
            $what  = $type === 'option' ? '선택지 항목' : '숫자 항목';
            $right = $pick($input['right'] ?? null);

            if ($left === null || $left['type'] !== $type) {
                $errors['left'] = "앞 항목은 {$what}을 고르세요.";
            }
            if ($right === null || $right['type'] !== $type) {
                $errors['right'] = "뒤 항목은 {$what}을 고르세요.";
            } elseif ($left !== null && $left['slot'] === $right['slot']) {
                $errors['right'] = '앞 항목과 다른 카테고리의 항목을 고르세요.';
            } elseif ($left !== null && $type === 'option' && array_intersect($left['options'], $right['options']) === []) {
                $errors['right'] = '두 항목에 같은 이름의 선택지가 없어 이 규칙은 늘 실패합니다. 같은 값(예: AM5)을 쓰는 항목끼리 고르세요.';
            } elseif ($left !== null && $type === 'number' && $left['unit'] !== $right['unit']) {
                $errors['right'] = '앞 항목과 단위가 같은 항목을 고르세요.';
            }

            $suggest = (string) ($input['suggest'] ?? '');
            if (! in_array($suggest, ['left', 'right'], true)) {
                $errors['suggest'] = '대체 부품을 추천할 쪽을 고르세요.';
            }
        }

        if ($message === '' || mb_strlen($message) > self::MESSAGE_MAX) {
            $errors['message'] = '고객에게 보일 안내 문구를 ' . self::MESSAGE_MAX . '자 이내로 적어 주세요.';
        }
        if ($errors !== []) {
            throw new ProductRejected($errors);
        }

        return [
            'left_attribute_id'  => $left['id'],
            'right_attribute_id' => $right['id'] ?? null,
            'params'             => $params,
            'suggest'            => $suggest,
            'is_enabled'         => ($input['enabled'] ?? '') === '1' ? 1 : 0,
            'message'            => $message,
        ];
    }

    /** "1.3" → 130. 1.0 ~ 3.0, 소수 둘째 자리까지. 소수(float)를 거치지 않고 글자로 나눠 정수로 만든다 */
    private static function parseMargin(string $value): ?int
    {
        if (preg_match('/^([1-3])(?:\.([0-9]{1,2}))?$/', $value, $m) !== 1) {
            return null;
        }
        $percent = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $percent >= self::MARGIN_MIN && $percent <= self::MARGIN_MAX ? $percent : null;
    }

    /**
     * DB 줄 값 → 작업 로그·비교용 사람 말 (항목은 그때의 이름, 여유율은 "1.3").
     *
     * @param array{left_attribute_id: int|string, right_attribute_id: int|string|null, params: ?string, suggest: string, is_enabled: int|string, message: string} $data
     * @return array<string, string>
     */
    private function describe(string $kind, array $data): array
    {
        $attributes = $this->attributes();
        $left       = $attributes[(int) $data['left_attribute_id']];
        $lines      = ['left' => $left['label']];

        if ($kind === 'power_capacity') {
            $params             = json_decode((string) $data['params'], true);
            $lines['consumers'] = implode(', ', array_map(static fn (int $id): string => $attributes[$id]['label'], $params['consumers']));
            $lines['base_watt'] = number_format($params['base_watt']) . 'W';
            $lines['margin']    = self::margin($params['margin_percent']);
        } else {
            $right            = $attributes[(int) $data['right_attribute_id']];
            $lines['right']   = $right['label'];
            $lines['suggest'] = ($data['suggest'] === 'left' ? $left : $right)['category'];
        }

        return $lines + [
            'enabled' => (int) $data['is_enabled'] === 1 ? '켜짐' : '꺼짐',
            'message' => $data['message'],
        ];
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

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $this->db->transBegin();
        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
