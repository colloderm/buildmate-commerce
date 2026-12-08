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
        $builder = $this->scope(
            $this->db->table('products p')
                ->select('p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug')
                ->join('categories c', 'c.id = p.category_id'),
            $categoryId, $query, $filters,
        );

        $total = $builder->countAllResults(false);   // false: 조건을 지우지 않고 아래 목록 조회에 이어 쓴다

        $products = $builder->orderBy(self::SORTS[self::sort($sort)][1], '', false)
            ->limit(self::PER_PAGE, (max(1, $page) - 1) * self::PER_PAGE)
            ->get()->getResultArray();

        return ['total' => $total, 'products' => $products];
    }

    /**
     * 필터 항목별 개수 (패싯). 각 항목은 자기 조건만 빼고 나머지 조건(카테고리·검색어·다른 항목 필터)으로 센다.
     * 선택지 항목: [선택지 번호 => 개수] (모든 선택지, 0 포함). 숫자 항목: [구간 값 => 개수] (값이 없는 상품은 어느 구간에도 안 든다)
     * shortcut: 항목마다 쿼리 1번(그래픽카드 3번). 대량 데이터 측정·튜닝은 6단계 (계획서 "성능")
     *
     * @param list<array> $definitions ProductSpecs::definitions()
     * @param array       $filters     filters()로 정리한 스펙 필터
     * @return array<string, array<int, int>> 항목 코드 => 개수 (필터 항목만, 정의 순서)
     */
    public function facets(int $categoryId, string $query, array $definitions, array $filters): array
    {
        $facets = [];
        foreach ($definitions as $definition) {
            $isOption = $definition['type'] === 'option';
            if (! $definition['filterable'] || (! $isOption && $definition['ranges'] === null)) {
                continue;
            }
            $others = $filters;
            unset($others[$definition['code']]);

            // 값 표에서 이 항목 줄을 값별로 센다 (숫자는 같은 값끼리 묶어 온 뒤 구간마다 PHP에서 더한다: 구간 값을 SQL에 넣지 않으려고)
            $column = $isOption ? 'v.option_id' : 'v.value';
            $rows   = $this->scope(
                $this->db->table(($isOption ? 'product_spec_options' : 'product_spec_numbers') . ' v')
                    ->select("{$column} AS value, COUNT(*) AS n")
                    ->join('products p', 'p.id = v.product_id')
                    ->where('v.attribute_id', $definition['id']),
                $categoryId, $query, $others,
            )->groupBy($column)->get()->getResultArray();

            if ($isOption) {
                $counts = array_fill_keys(array_keys($definition['options']), 0);
                foreach ($rows as $row) {
                    if (isset($counts[(int) $row['value']])) {
                        $counts[(int) $row['value']] = (int) $row['n'];
                    }
                }
            } else {
                $counts = [];
                foreach ($definition['ranges']['values'] as $bound) {
                    $counts[$bound] = 0;
                    foreach ($rows as $row) {
                        if ($definition['ranges']['op'] === 'max' ? (int) $row['value'] <= $bound : (int) $row['value'] >= $bound) {
                            $counts[$bound] += (int) $row['n'];
                        }
                    }
                }
            }
            $facets[$definition['code']] = $counts;
        }

        return $facets;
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
