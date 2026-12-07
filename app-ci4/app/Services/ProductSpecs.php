<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use LogicException;

/**
 * 상품 스펙 (5단계 Task 1). 사용: service('productSpecs')
 *
 * 카테고리마다 다른 스펙 항목(spec_attributes)과 상품의 값을 읽고, 검사하고, 저장한다. 표 구조는 CreateProductSpecs 마이그레이션,
 * 왜 이렇게 저장하는지는 docs/decisions/005-product-specs.md.
 *
 * 값 모양 (읽을 때·저장할 때 같음):
 * - 선택지 항목: 선택지 번호(int). "여러 값" 항목은 번호 목록(list<int>, 작은 번호부터)
 * - 숫자 항목: int (0 ~ 1,000,000)
 * 저장 입력은 폼에서 온 글자 번호('12')도 받고, ''·null·[]은 "모름"으로 보고 그 항목 값을 지운다. 입력에 없는 항목은 그대로 둔다.
 *
 * 이 서비스를 쓰는 곳: 관리자 스펙 입력(Task 2), 상세 스펙표(Task 5), 필터·패싯(Task 6), 비교(Task 7), 호환성 검사(Task 8).
 * 항목 정의는 시더·마이그레이션으로만 만든다(호환성 규칙이 항목 코드를 가리키므로 화면에서 바꾸지 않음).
 */
final class ProductSpecs
{
    public const MAX_NUMBER = 1_000_000;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 카테고리의 스펙 항목과 선택지 (화면 순서 = sort_order).
     *
     * @return list<array{id: int, code: string, name: string, type: string, unit: ?string, multiple: bool, filterable: bool,
     *                    ranges: ?array, options: array<int, string>}> options = 선택지 번호 => 이름 (숫자 항목은 빈 배열)
     */
    public function definitions(int $categoryId): array
    {
        return $this->load('category_id', [$categoryId]);
    }

    /**
     * 바뀐 값(save()의 반환)을 사람이 읽는 글자로 (Task 2 작업 로그). 항목 순서대로 [항목 이름, 글자] 목록 두 개.
     * 로그에는 번호가 아니라 그때의 이름을 남긴다: 나중에 선택지 이름이 바뀌어도 당시 기록 그대로 읽힌다.
     * 목록으로 두는 이유: MySQL JSON은 객체 키 순서를 바꿔 저장하지만 목록 순서는 지킨다.
     *
     * @param array<string, array{before: int|list<int>|null, after: int|list<int>|null}> $changes
     * @return array{before: list<array{0: string, 1: ?string}>, after: list<array{0: string, 1: ?string}>}
     */
    public function describe(array $changes): array
    {
        $lines = ['before' => [], 'after' => []];
        if ($changes === []) {
            return $lines;
        }
        foreach ($this->load('code', array_keys($changes)) as $definition) {
            foreach (['before', 'after'] as $side) {
                $lines[$side][] = [$definition['name'], self::text($definition, $changes[$definition['code']][$side])];
            }
        }

        return $lines;
    }

    /**
     * 값 하나를 화면 글자로: 선택지는 이름(여러 개면 선택지 순서대로 ", "), 숫자는 천 단위 쉼표 + 단위("1,000GB"), 값 없음은 null.
     * Task 5 상세 스펙표도 이 모양을 쓴다.
     *
     * @param array{type: string, unit: ?string, options: array<int, string>} $definition definitions()의 한 줄
     */
    public static function text(array $definition, int|array|null $value): ?string
    {
        if ($value === null || $value === []) {
            return null;
        }
        if ($definition['type'] === 'number') {
            return number_format((int) $value) . ($definition['unit'] ?? '');
        }

        return implode(', ', array_values(array_intersect_key($definition['options'], array_flip((array) $value))));
    }

    /**
     * 항목 정의를 읽는다 (카테고리로, 또는 코드 목록으로). 화면 순서 = sort_order.
     *
     * @param 'category_id'|'code' $column 상수로만 부른다 (입력값 아님)
     */
    private function load(string $column, array $values): array
    {
        $attributes = $this->db->table('spec_attributes')
            ->whereIn($column, $values)
            ->orderBy('sort_order')->orderBy('id')
            ->get()->getResultArray();
        if ($attributes === []) {
            return [];
        }

        $options = [];
        $rows    = $this->db->table('spec_options')
            ->whereIn('attribute_id', array_column($attributes, 'id'))
            ->orderBy('sort_order')->orderBy('id')
            ->get()->getResultArray();
        foreach ($rows as $row) {
            $options[(int) $row['attribute_id']][(int) $row['id']] = $row['name'];
        }

        return array_map(static fn (array $a) => [
            'id'         => (int) $a['id'],
            'code'       => $a['code'],
            'name'       => $a['name'],
            'type'       => $a['type'],
            'unit'       => $a['unit'],
            'multiple'   => (bool) $a['is_multiple'],
            'filterable' => (bool) $a['is_filterable'],
            'ranges'     => $a['filter_ranges'] === null ? null : json_decode($a['filter_ranges'], true),
            'options'    => $options[(int) $a['id']] ?? [],
        ], $attributes);
    }

    /**
     * 상품들의 스펙 값. 값이 하나도 없는 상품은 결과에 없다.
     *
     * @param list<int> $productIds
     * @return array<int, array<string, int|list<int>>> 상품 번호 => [항목 코드 => 값] (항목 순서 = sort_order)
     */
    public function of(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        // [상품 => [코드 => [sort_order, 항목 번호, 값]]] 으로 모은 뒤 항목 순서대로 정리한다
        $collected = [];
        $options   = $this->db->table('product_spec_options v')
            ->select('v.product_id, v.option_id, a.id AS attribute_id, a.code, a.is_multiple, a.sort_order')
            ->join('spec_attributes a', 'a.id = v.attribute_id')
            ->whereIn('v.product_id', $productIds)
            ->orderBy('v.option_id')
            ->get()->getResultArray();
        foreach ($options as $row) {
            $productId = (int) $row['product_id'];
            $multiple  = (bool) $row['is_multiple'];
            $collected[$productId][$row['code']] ??= [(int) $row['sort_order'], (int) $row['attribute_id'], $multiple ? [] : null];
            if ($multiple) {
                $collected[$productId][$row['code']][2][] = (int) $row['option_id'];
            } else {
                $collected[$productId][$row['code']][2] = (int) $row['option_id'];
            }
        }

        $numbers = $this->db->table('product_spec_numbers v')
            ->select('v.product_id, v.value, a.id AS attribute_id, a.code, a.sort_order')
            ->join('spec_attributes a', 'a.id = v.attribute_id')
            ->whereIn('v.product_id', $productIds)
            ->get()->getResultArray();
        foreach ($numbers as $row) {
            $collected[(int) $row['product_id']][$row['code']] = [(int) $row['sort_order'], (int) $row['attribute_id'], (int) $row['value']];
        }

        $result = [];
        foreach ($collected as $productId => $values) {
            uasort($values, static fn (array $x, array $y) => [$x[0], $x[1]] <=> [$y[0], $y[1]]);
            $result[$productId] = array_map(static fn (array $v) => $v[2], $values);
        }

        return $result;
    }

    /**
     * 입력 검사만 한다 (저장 전에 폼 오류를 보여 줄 때).
     *
     * @return array<string, string> 항목 코드 => 화면에 보여 줄 이유. 비어 있으면 통과
     */
    public function check(int $categoryId, array $input): array
    {
        return $this->normalize($this->definitions($categoryId), $input)[1];
    }

    /**
     * 상품 스펙을 저장한다. 부르는 쪽 트랜잭션 안에서만 (작업 로그와 함께 커밋·취소되도록).
     *
     * - 틀린 값이 하나라도 있으면 ProductRejected(칸별 이유), 아무것도 바꾸지 않는다
     * - 상품의 지금 카테고리에 없는 항목의 값(카테고리를 바꾼 뒤 남은 값)은 지운다
     *
     * @return array<string, array{before: int|list<int>|null, after: int|list<int>|null}> 바뀐 항목만 (작업 로그용)
     */
    public function save(int $productId, array $input): array
    {
        if ($this->db->transDepth === 0) {
            throw new LogicException('스펙은 부르는 쪽 트랜잭션 안에서만 저장합니다.');
        }

        // 상품 줄을 잠근다: 두 관리자가 같은 상품 스펙을 동시에 저장해도 "읽고 비교하고 쓰기"가 겹치지 않게
        $product = $this->db->query('SELECT id, category_id FROM products WHERE id = ? FOR UPDATE', [$productId])->getRowArray();
        if ($product === null) {
            throw new ProductRejected(['product' => '없는 상품입니다.']);
        }

        $definitions = $this->definitions((int) $product['category_id']);
        [$values, $errors] = $this->normalize($definitions, $input);
        if ($errors !== []) {
            throw new ProductRejected($errors);
        }

        $current = $this->of([$productId])[$productId] ?? [];
        $byCode  = array_column($definitions, null, 'code');
        $changes = [];

        // 1) 지금 카테고리에 없는 항목의 값 (카테고리를 바꾼 상품)
        foreach ($current as $code => $before) {
            if (! isset($byCode[$code])) {
                $changes[$code] = ['before' => $before, 'after' => null];
            }
        }
        if ($changes !== []) {
            $keep = array_column($definitions, 'id');
            foreach (['product_spec_options', 'product_spec_numbers'] as $table) {
                $delete = $this->db->table($table)->where('product_id', $productId);
                if ($keep !== []) {
                    $delete->whereNotIn('attribute_id', $keep);
                }
                $delete->delete();
            }
        }

        // 2) 입력한 항목 중 값이 바뀐 것만 지우고 다시 넣는다
        foreach ($values as $code => $after) {
            $before = $current[$code] ?? null;
            if ($before === $after) {
                continue;
            }
            $attribute = $byCode[$code];
            $table     = $attribute['type'] === 'number' ? 'product_spec_numbers' : 'product_spec_options';
            $this->db->table($table)->where('product_id', $productId)->where('attribute_id', $attribute['id'])->delete();

            if ($attribute['type'] === 'number' && $after !== null) {
                $this->db->table($table)->insert(['product_id' => $productId, 'attribute_id' => $attribute['id'], 'value' => $after]);
            } elseif ($after !== null) {
                foreach ((array) $after as $optionId) {
                    $this->db->table($table)->insert(['product_id' => $productId, 'attribute_id' => $attribute['id'], 'option_id' => $optionId]);
                }
            }
            $changes[$code] = ['before' => $before, 'after' => $after];
        }

        return $changes;
    }

    /**
     * 입력을 저장할 모양으로 바꾸고 틀린 칸을 모은다.
     *
     * @return array{0: array<string, int|list<int>|null>, 1: array<string, string>} [값(null = 지움), 오류]
     */
    private function normalize(array $definitions, array $input): array
    {
        $byCode = array_column($definitions, null, 'code');
        $values = [];
        $errors = [];

        foreach ($input as $code => $raw) {
            $code = (string) $code;
            if (! isset($byCode[$code])) {
                $errors[$code] = '이 카테고리에 없는 스펙 항목입니다.';

                continue;
            }
            $attribute = $byCode[$code];
            if ($raw === null || $raw === '' || $raw === []) {
                $values[$code] = null;

                continue;
            }

            if ($attribute['type'] === 'number') {
                $number = $this->number($raw);
                if ($number === null) {
                    $errors[$code] = '0 이상 1,000,000 이하 정수로 적어 주세요 (쉼표 없이).';
                } else {
                    $values[$code] = $number;
                }

                continue;
            }

            // 선택지 항목: 한 값 항목은 번호 하나, 여러 값 항목은 번호 목록만 받는다 (폼이 보내는 모양과 다르면 조작된 요청)
            if ($attribute['multiple'] !== is_array($raw)) {
                $errors[$code] = $attribute['multiple'] ? '목록에서 골라 주세요 (여러 개 고를 수 있습니다).' : '하나만 고를 수 있습니다.';

                continue;
            }
            $picked = [];
            foreach ((array) $raw as $item) {
                $optionId = $this->number($item);
                if ($optionId === null || ! isset($attribute['options'][$optionId])) {
                    $errors[$code] = '목록에 있는 값을 골라 주세요.';

                    continue 2;
                }
                $picked[$optionId] = $optionId;
            }
            sort($picked);
            $values[$code] = $attribute['multiple'] ? array_values($picked) : $picked[0];
        }

        return [$values, $errors];
    }

    /** 쉼표·소수점·부호 없는 0 ~ 1,000,000 정수만 int로, 나머지는 null */
    private function number(mixed $raw): ?int
    {
        if (is_int($raw)) {
            $number = $raw;
        } elseif (is_string($raw) && preg_match('/^\d{1,7}$/', $raw) === 1) {
            $number = (int) $raw;
        } else {
            return null;
        }

        return $number >= 0 && $number <= self::MAX_NUMBER ? $number : null;
    }
}
