<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\RawSql;

/**
 * 쇼핑몰 상품 목록·검색 (5단계 Task 4, 레거시 products.php에서 CI4로 이관). 사용: service('productSearch')
 *
 * 레거시와 같은 결과를 내는 것이 목표다 (이관 전후 비교: scripts/compare-migration.sh, 규칙 테스트: ProductSearchTest).
 * - 판매 중(on_sale) 상품만. 숨김 상품은 목록·검색 어디에도 나오지 않는다
 * - 검색어는 공백으로 나눈 단어(최대 5개)가 "브랜드 + 이름"에 모두 들어 있어야 한다(AND)
 * - 정렬은 허용 목록의 고정 SQL만 쓴다 (ORDER BY는 바인딩할 수 없어서 사용자 값을 SQL에 넣지 않는다)
 * Task 6에서 스펙 필터가 이 클래스에 붙는다.
 */
class ProductSearch
{
    public const PER_PAGE = 20;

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
     * @param int|null $categoryId null이면 전체
     * @param string   $query      query()로 정리한 검색어
     * @param string   $sort       sort()로 고른 정렬
     * @return array{total: int, products: list<array{id: string, name: string, brand: string, price: string, stock: string, category_slug: string}>}
     */
    public function search(?int $categoryId, string $query, string $sort, int $page): array
    {
        $builder = $this->db->table('products p')
            ->select('p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug')
            ->join('categories c', 'c.id = p.category_id')
            ->where('p.status', 'on_sale');

        if ($categoryId !== null) {
            $builder->where('p.category_id', $categoryId);
        }

        // 단어마다 "브랜드 + 이름"에 포함되는지. 값은 바인딩하고, %·_·!는 글자 그대로 찾도록 CI4의 이스케이프 문자 !로 막는다
        // (CI4 like()는 ESCAPE '!'만 붙이고 입력의 %·_는 그대로 둔다: 4단계 Task 5에서 알게 됨, BaseController::likeLiteral과 같은 처리)
        foreach (array_slice(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY), 0, 5) as $term) {
            $builder->like(new RawSql("CONCAT(p.brand, ' ', p.name)"), str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term));
        }

        $total = $builder->countAllResults(false);   // false: 조건을 지우지 않고 아래 목록 조회에 이어 쓴다

        $products = $builder->orderBy(self::SORTS[self::sort($sort)][1], '', false)
            ->limit(self::PER_PAGE, (max(1, $page) - 1) * self::PER_PAGE)
            ->get()->getResultArray();

        return ['total' => $total, 'products' => $products];
    }
}
