<?php

namespace App\Services;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;

/**
 * 쇼핑몰 상품 목록·검색 (5단계 Task 4, 레거시 products.php에서 CI4로 이관). 사용: service('productSearch')
 *
 * 레거시와 같은 결과를 내는 것이 목표다 (이관 전후 비교: scripts/compare-migration.sh, 규칙 테스트: ProductSearchTest).
 * - 판매 중(on_sale) 상품만. 숨김 상품은 목록·검색 어디에도 나오지 않는다
 * - 검색어는 공백으로 나눈 단어(최대 5개)가 "브랜드 + 이름"에 모두 들어 있어야 한다(AND)
 * - 정렬은 허용 목록의 고정 SQL만 쓴다 (ORDER BY는 바인딩할 수 없어서 사용자 값을 SQL에 넣지 않는다)
 *
 * 스펙 필터와 패싯 카운트 (Task 6, 규칙 테스트: ProductSearchFilterTest):
 * - 같은 항목 안의 선택지는 또는(IN), 다른 항목끼리는 그리고. 숫자 항목은 정의에 적은 구간 하나("300 이하")만
 * - 패싯 개수 = 그 항목만 뺀 나머지 조건의 결과 수 → 하나를 골라도 같은 항목의 다른 선택지가 0이 되지 않는다
 * - 주소 값은 filters()가 카테고리 정의에 맞는 것만 남긴다 (나머지는 에러 없이 무시, SQL에는 정리한 번호만 바인딩)
 *
 * 속도 (6단계 Task 6, 상품 5만 개 기준 측정: docs/results/2026-12-performance.md):
 * - 찾기·세기·정렬은 listing 인덱스만 읽어 상품 번호를 얻고, 보여 줄 20개만 본문을 읽는다
 * - 패싯은 "값 => 그 값을 가진 상품 번호들"을 한 번만 읽고, 겹치는 번호를 PHP에서 센다 (항목마다 같은 조건을 다시 찾지 않는다)
 */
class ProductSearch
{
    public const PER_PAGE = 20;

    /** 주소가 길어도 SQL이 커지지 않게: 한 번에 쓰는 필터 항목·선택지 수의 상한 (5단계 계획서 "필터 주소") */
    public const MAX_FILTER_ATTRIBUTES = 10;
    public const MAX_FILTER_OPTIONS    = 30;

    /**
     * 정렬 허용 목록: 주소 값 → [화면 이름, ORDER BY 절]. 같은 값끼리는 번호로 한 번 더 정렬해서
     * 페이지를 넘길 때 순서가 흔들리지 않게 한다 (레거시와 같은 순서).
     */
    public const SORTS = [
        'new'        => ['신상품순', 'p.created_at DESC, p.id DESC'],
        'price_asc'  => ['낮은 가격순', 'p.price ASC, p.id DESC'],
        'price_desc' => ['높은 가격순', 'p.price DESC, p.id DESC'],
        'name'       => ['이름순', 'p.name ASC, p.id ASC'],
    ];

    /**
     * 정렬·검색에 쓰는 칸을 모두 담은 인덱스를 쓰라는 지시 (마이그레이션 AddProductListingIndex).
     * MySQL은 앞 칸(status)이 같은 작은 인덱스를 골라 상품 본문을 5만 번 읽곤 해서 직접 정해 준다 (검색 0.08초 → 0.02초).
     */
    private const USE_LISTING = '/*+ INDEX(p listing) */ ';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** 검색어 정리: 앞뒤 공백을 지우고 50자까지 (화면에 다시 보여 주는 값도 이것) */
    public static function query(string $query): string
    {
        return mb_substr(trim($query), 0, 50);
    }

    /** 정렬 값: 허용 목록에 없으면 신상품순 */
    public static function sort(string $sort): string
    {
        return isset(self::SORTS[$sort]) ? $sort : 'new';
    }

    /**
     * 주소의 spec 값(spec[코드][]=선택지 번호, spec[코드]=구간 숫자)을 이 카테고리 정의에 맞는 필터로 정리한다.
     * 필터 항목이 아닌 것·모르는 코드·다른 항목의 선택지·구간에 없는 숫자·모양이 틀린 값(목록 자리에 글자 등)은 버린다.
     * 항목은 정의 순서대로 10개, 선택지는 모두 합쳐 30개까지만 쓴다.
     *
     * @param list<array> $definitions ProductSpecs::definitions()
     * @return array<string, array{attribute: int, type: 'option', options: list<int>}|array{attribute: int, type: 'number', op: string, value: int}>
     */
    public static function filters(array $definitions, mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $filters = [];
        $budget  = self::MAX_FILTER_OPTIONS;
        foreach ($definitions as $definition) {
            $raw = $input[$definition['code']] ?? null;
            if (! $definition['filterable'] || $raw === null || count($filters) === self::MAX_FILTER_ATTRIBUTES) {
                continue;
            }

            if ($definition['type'] === 'option') {
                $ids = [];
                foreach (is_array($raw) ? $raw : [] as $value) {
                    $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
                    if ($id !== false && isset($definition['options'][$id]) && ! in_array($id, $ids, true)) {
                        $ids[] = $id;
                    }
                }
                $ids = array_slice($ids, 0, $budget);
                if ($ids !== []) {
                    $budget -= count($ids);
                    $filters[$definition['code']] = ['attribute' => $definition['id'], 'type' => 'option', 'options' => $ids];
                }

                continue;
            }

            // 숫자 항목: 정의에 적은 구간 값 하나만 ("N 이하"/"N 이상"). 빈 값("제한 없음")·목록·그 밖의 숫자는 버린다
            $value = is_int($raw) || is_string($raw) ? filter_var($raw, FILTER_VALIDATE_INT) : false;
            if ($definition['ranges'] !== null && $value !== false && in_array($value, $definition['ranges']['values'], true)) {
                $filters[$definition['code']] = ['attribute' => $definition['id'], 'type' => 'number', 'op' => $definition['ranges']['op'], 'value' => $value];
            }
        }

        return $filters;
    }

    /**
     * @param int|null $categoryId null이면 전체 (스펙 필터는 카테고리가 있을 때만 의미가 있다: 컨트롤러가 빈 배열을 넘김)
     * @param string   $query      query()로 정리한 검색어
     * @param string   $sort       sort()로 고른 정렬
     * @param array    $filters    filters()로 정리한 스펙 필터
     * @return array{total: int, products: list<array{id: string, name: string, brand: string, price: string, stock: string, category_slug: string}>}
     */
    public function search(?int $categoryId, string $query, string $sort, int $page, array $filters = []): array
    {
        $sort   = self::sort($sort);
        $offset = (max(1, $page) - 1) * self::PER_PAGE;
        // 조건 없는 전체 상품 신상품순만은 (status, created_at) 인덱스가 이미 그 순서라 앞 20개에서 멈춘다 → 그때는 지정하지 않는다
        $hint   = $categoryId === null && $query === '' && $sort === 'new' ? '' : self::USE_LISTING;
        $find   = fn (string $select): BaseBuilder => $this->scope(
            $this->db->table('products p')->select(new RawSql($hint . $select)), $categoryId, $query, $filters,
        );

        $ids = array_column($find('p.id')->orderBy(self::SORTS[$sort][1], '', false)->limit(self::PER_PAGE, $offset)->get()->getResultArray(), 'id');
        // 한 쪽이 덜 찼으면 여기가 마지막 쪽이라 전체 개수를 이미 안다. 아닐 때만 따로 센다
        $total = count($ids) < self::PER_PAGE && ($ids !== [] || $offset === 0)
            ? $offset + count($ids)
            : (int) $find('COUNT(*) AS n')->get()->getRow()->n;

        $products = $ids === [] ? [] : $this->db->table('products p')
            ->select('p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug')
            ->join('categories c', 'c.id = p.category_id')
            ->whereIn('p.id', $ids)->get()->getResultArray();
        $order = array_flip($ids);   // IN은 순서를 지키지 않으므로 찾은 순서로 되돌린다
        usort($products, static fn (array $a, array $b): int => $order[$a['id']] <=> $order[$b['id']]);

        return ['total' => $total, 'products' => $products];
    }

    /**
     * 필터 항목별 개수 (패싯). 각 항목은 자기 조건만 빼고 나머지 조건(카테고리·검색어·다른 항목 필터)으로 센다.
     * 선택지 항목: [선택지 번호 => 개수] (모든 선택지, 0 포함). 숫자 항목: [구간 값 => 개수] (값이 없는 상품은 어느 구간에도 안 든다)
     * shortcut: 카테고리의 상품 번호와 값을 모두 읽는다(상품 7천 개에 0.02초). 한 카테고리가 수만 개가 되면 개수를 미리 세어 두는 표로
     *
     * @param list<array> $definitions ProductSpecs::definitions()
     * @param array       $filters     filters()로 정리한 스펙 필터
     * @return array<string, array<int, int>> 항목 코드 => 개수 (필터 항목만, 정의 순서)
     */
    public function facets(int $categoryId, string $query, array $definitions, array $filters): array
    {
        $definitions = array_filter($definitions, static fn (array $d): bool => $d['filterable'] && ($d['type'] === 'option' || $d['ranges'] !== null));

        // 상품 번호는 한 줄에 JSON 목록으로 묶어 받는다: 값 2만 개를 줄마다 배열로 만들지 않아 빠르고 메모리도 덜 쓴다.
        // 번호를 키로 둔 배열(집합)로 바꿔 두면 겹치는 번호는 array_intersect_key로 찾는다
        $set   = static fn (?string $json): array => array_flip(json_decode($json ?? '[]'));   // 맞는 줄이 없으면 NULL이 온다
        $found = $set($this->scope(
            $this->db->table('products p')->select(new RawSql(self::USE_LISTING . 'JSON_ARRAYAGG(p.id) AS ids')), $categoryId, $query, [],
        )->get()->getRow()->ids);

        $having = [];   // 항목 번호 => [선택지 번호 또는 숫자 값 => 그 값을 가진 상품 집합]
        foreach (['option' => ['product_spec_options', 'option_id'], 'number' => ['product_spec_numbers', 'value']] as $type => [$table, $column]) {
            $attributes = array_column(array_filter($definitions, static fn (array $d): bool => $d['type'] === $type), 'id');
            if ($attributes === []) {
                continue;
            }
            $rows = $this->db->table($table)->select(new RawSql("attribute_id, {$column} AS value, JSON_ARRAYAGG(product_id) AS ids"))
                ->whereIn('attribute_id', $attributes)->groupBy(['attribute_id', $column])->get()->getResultArray();
            foreach ($rows as $row) {
                $having[$row['attribute_id']][(int) $row['value']] = $set($row['ids']);
            }
        }

        $passing = [];   // 고른 필터의 항목 코드 => 그 필터를 만족하는 상품 집합
        foreach ($filters as $code => $filter) {
            $passing[$code] = [];
            foreach ($having[$filter['attribute']] ?? [] as $value => $products) {
                if ($filter['type'] === 'option' ? in_array($value, $filter['options'], true) : self::inRange($filter['op'], $value, $filter['value'])) {
                    $passing[$code] += $products;
                }
            }
        }

        $facets = [];
        foreach ($definitions as $definition) {
            $others = $passing;
            unset($others[$definition['code']]);
            $rest   = array_intersect_key($found, ...array_values($others));
            $counts = array_map(static fn (array $products): int => count(array_intersect_key($products, $rest)), $having[$definition['id']] ?? []);

            $facet = [];
            foreach ($definition['type'] === 'option' ? array_keys($definition['options']) : $definition['ranges']['values'] as $choice) {
                $facet[$choice] = $definition['type'] === 'option'
                    ? $counts[$choice] ?? 0
                    : array_sum(array_filter($counts, static fn (int $value): bool => self::inRange($definition['ranges']['op'], $value, $choice), ARRAY_FILTER_USE_KEY));
            }
            $facets[$definition['code']] = $facet;
        }

        return $facets;
    }

    /** 숫자 항목의 구간: max는 "N 이하", min은 "N 이상" */
    private static function inRange(string $op, int $value, int $bound): bool
    {
        return $op === 'max' ? $value <= $bound : $value >= $bound;
    }

    /**
     * 목록과 패싯이 같이 쓰는 조건: 판매 중, 카테고리, 검색어, 스펙 필터. $builder에는 products를 p로 붙여 둔다.
     * 스펙 필터는 항목마다 "p.id IN (그 조건을 만족하는 상품)" 하나: 같은 항목 안은 IN(또는), 항목끼리는 AND.
     * 값 표 인덱스 (attribute_id, option_id, product_id)·(attribute_id, value, product_id)로 찾는다 (Task 1, EXPLAIN은 docs/results)
     */
    private function scope(BaseBuilder $builder, ?int $categoryId, string $query, array $filters): BaseBuilder
    {
        $builder->where('p.status', 'on_sale');
        if ($categoryId !== null) {
            $builder->where('p.category_id', $categoryId);
        }

        // 단어마다 "브랜드 + 이름"에 포함되는지. 값은 바인딩하고, %·_·!는 글자 그대로 찾도록 CI4의 이스케이프 문자 !로 막는다
        // (CI4 like()는 ESCAPE '!'만 붙이고 입력의 %·_는 그대로 둔다: 4단계 Task 5에서 알게 됨, BaseController::likeLiteral과 같은 처리)
        foreach (array_slice(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $term) {
            $builder->like(new RawSql("CONCAT(p.brand, ' ', p.name)"), str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term));
        }

        foreach ($filters as $filter) {
            $builder->whereIn('p.id', static fn (BaseBuilder $sub): BaseBuilder => $filter['type'] === 'option'
                ? $sub->select('product_id')->from('product_spec_options')
                    ->where('attribute_id', $filter['attribute'])->whereIn('option_id', $filter['options'])
                : $sub->select('product_id')->from('product_spec_numbers')
                    ->where('attribute_id', $filter['attribute'])->where($filter['op'] === 'max' ? 'value <=' : 'value >=', $filter['value']));
        }

        return $builder;
    }
}
