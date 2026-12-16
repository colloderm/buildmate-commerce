<?php

namespace App\Services\Compatibility;

use App\Repositories\RuleRepository;
use App\Services\AdminActivity;
use App\Services\ProductRejected;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * 호환성 규칙 추가·수정 (5단계 Task 8, 13단계 Task 3에서 읽기와 나눔). 사용: service('ruleCatalog'). 부르는 곳: /admin/rules (Admin\Rules)
 *
 * 관리자는 종류(RuleRepository::KINDS)별 대상 항목과 값만 고친다. 종류마다 받는 칸:
 * - option_match: left·right = 선택지 항목, 서로 다른 카테고리, 같은 이름의 선택지가 하나 이상 (없으면 늘 실패하는 규칙이라 거부)
 * - size_fit:     left·right = 숫자 항목, 서로 다른 카테고리, 같은 단위 (mm끼리)
 * - power_capacity: left = W 단위 숫자 항목(파워), consumers = 다른 카테고리의 W 숫자 항목 1~5개, base_watt 0~1,000, margin 1.0~3.0
 * 틀리면 ProductRejected(칸 → 이유, 특가와 같은 칸별 거부), 아무것도 안 바뀌고 로그도 없다.
 * 변경과 작업 로그(rule.create|update)는 한 트랜잭션. 로그 값은 번호가 아니라 그때의 이름("CPU 소켓", "1.3")이다.
 */
final class RuleCatalog
{
    public const MESSAGE_MAX   = 200;
    public const CONSUMERS_MAX = 5;
    public const BASE_WATT_MAX = 1000;
    /** 여유율 범위 (백분율 정수: 100 = 1.0배) */
    public const MARGIN_MIN = 100;
    public const MARGIN_MAX = 300;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
        private readonly RuleRepository $rules,
    ) {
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
            'margin'    => $rule['margin_percent'] === null ? '' : RuleRepository::margin($rule['margin_percent']),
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
        if (! isset(RuleRepository::KINDS[$kind])) {
            throw new ProductRejected(['kind' => '규칙 종류를 고르세요.']);
        }
        $data = $this->check($kind, $input);
        $now  = date('Y-m-d H:i:s');

        return $this->transaction(function () use ($adminId, $kind, $data, $now): int {
            $this->db->table('compatibility_rules')->insert(['kind' => $kind] + $data + ['created_at' => $now, 'updated_at' => $now]);
            $id = (int) $this->db->insertID();
            $this->activity->record($adminId, 'rule.create', 'rule', $id, null, ['kind' => RuleRepository::KINDS[$kind]] + $this->describe($kind, $data));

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
        $attributes = $this->rules->attributes();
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
        $attributes = $this->rules->attributes();
        $left       = $attributes[(int) $data['left_attribute_id']];
        $lines      = ['left' => $left['label']];

        if ($kind === 'power_capacity') {
            $params             = json_decode((string) $data['params'], true);
            $lines['consumers'] = implode(', ', array_map(static fn (int $id): string => $attributes[$id]['label'], $params['consumers']));
            $lines['base_watt'] = number_format($params['base_watt']) . 'W';
            $lines['margin']    = RuleRepository::margin($params['margin_percent']);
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
