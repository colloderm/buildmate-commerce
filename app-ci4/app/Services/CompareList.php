<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * 상품 비교함 규칙 (5단계 Task 7). 화면은 Controllers\Compare, 목록·상세의 "비교 담기"는 Controllers\Products.
 *
 * 비교함은 DB가 아니라 쿠키 bm_compare에 상품 번호만 담는다 (계획서 결정: 비교는 저장할 가치가 낮고 로그인 없이 쓴다).
 * 쿠키는 사용자가 마음대로 바꿀 수 있으므로 믿지 않는다: 읽을 때마다 parse로 모양을 정리하고,
 * load로 "판매 중 + 첫 상품과 같은 카테고리"만 남긴다. 그래서 숨김 상품이 보이거나 오류가 나는 일이 없다.
 * 같은 카테고리만 담는 이유: 스펙 항목이 같아야 나란히 비교할 의미가 있다.
 */
final class CompareList
{
    public const COOKIE = 'bm_compare';
    public const MAX    = 4;
    /** 쿠키 유지 기간 (30일). 비교는 며칠에 걸쳐 고르기도 해서 브라우저를 닫아도 남긴다 */
    public const LIFETIME = 30 * 86400;

    public function __construct(private readonly BaseConnection $db, private readonly ProductSpecs $specs)
    {
    }

    /**
     * 쿠키 글자 → 상품 번호 목록. 1 이상 정수(앞자리 0 없음, 19자리까지)만, 중복은 버리고 앞에서부터 MAX개.
     * 배열 모양 쿠키(bm_compare[]=1)·이상한 조각은 오류 없이 버린다.
     *
     * @return list<int>
     */
    public static function parse(mixed $raw): array
    {
        if (! is_string($raw)) {
            return [];
        }
        $ids = [];
        foreach (explode('.', substr($raw, 0, 200)) as $piece) {
            // 정규식으로 모양을, filter_var로 PHP 정수 범위를 본다 (99999999999999999999는 false)
            $id = preg_match('/\A[1-9][0-9]{0,18}\z/', $piece) === 1 ? filter_var($piece, FILTER_VALIDATE_INT) : false;
            if ($id !== false && ! in_array($id, $ids, true)) {
                $ids[] = $id;
                if (count($ids) === self::MAX) {
                    break;
                }
            }
        }

        return $ids;
    }

    /** @param list<int> $ids */
    public static function serialize(array $ids): string
    {
        return implode('.', $ids);
    }

    /**
     * 비교함의 실제 상품: 판매 중만, 남은 첫 상품의 카테고리와 같은 것만, 담은 순서대로.
     *
     * @param list<int> $ids parse 결과
     * @return array{ids: list<int>, products: list<array<string, mixed>>, category: array{id: int, slug: string, name: string}|null}
     */
    public function load(array $ids): array
    {
        $rows = $ids === [] ? [] : $this->db->table('products p')
            ->select('p.id, p.category_id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug, c.name AS category_name')
            ->join('categories c', 'c.id = p.category_id')
            ->where('p.status', 'on_sale')
            ->whereIn('p.id', $ids)
            ->get()->getResultArray();
        $byId = array_column($rows, null, 'id');

        $products = [];
        $category = null;
        foreach ($ids as $id) {
            $product = $byId[$id] ?? null;
            if ($product === null) {
                continue;
            }
            $category ??= ['id' => (int) $product['category_id'], 'slug' => $product['category_slug'], 'name' => $product['category_name']];
            if ((int) $product['category_id'] === $category['id']) {
                $products[] = $product;
            }
        }

        return ['ids' => array_map('intval', array_column($products, 'id')), 'products' => $products, 'category' => $category];
    }

    /**
     * 비교함에 하나 담기. 먼저 load로 정리한 뒤 규칙을 본다 (쿠키에 남은 숨김 상품이 자리를 차지하지 않게).
     * 이유 순서: 판매 중이 아님 → 이미 있음 → 다른 카테고리 → 가득 참 (가득 차 있어도 카테고리가 다르면 그 이유가 더 알맞다)
     *
     * @param list<int> $ids parse 결과
     * @return array{0: list<int>, 1: 'added'|'already'|'category'|'full'|'unavailable'} [정리된(담았으면 더한) 번호 목록, 이유]
     */
    public function add(array $ids, int $productId): array
    {
        $box     = $this->load($ids);
        $current = $box['ids'];
        $product = $productId < 1 ? null : $this->db->table('products')->select('id, category_id')
            ->where(['id' => $productId, 'status' => 'on_sale'])->get()->getRowArray();

        if ($product === null) {
            return [$current, 'unavailable'];
        }
        if (in_array($productId, $current, true)) {
            return [$current, 'already'];
        }
        if ($box['category'] !== null && (int) $product['category_id'] !== $box['category']['id']) {
            return [$current, 'category'];
        }
        if (count($current) >= self::MAX) {
            return [$current, 'full'];
        }

        return [[...$current, $productId], 'added'];
    }

    /**
     * 비교표 줄: 카테고리 항목 순서대로 [항목 이름, 상품별 값 글자(없으면 null), 값이 서로 다른가].
     * 모든 상품에 값이 없는 항목은 뺀다. 상품이 1개면 비교할 상대가 없으니 differs는 항상 false.
     *
     * @param list<int> $productIds 열 순서
     * @return list<array{name: string, values: list<string|null>, differs: bool}>
     */
    public function rows(int $categoryId, array $productIds): array
    {
        $values = $this->specs->of($productIds);
        $rows   = [];
        foreach ($this->specs->definitions($categoryId) as $definition) {
            $texts = array_map(
                static fn (int $id): ?string => ProductSpecs::text($definition, $values[$id][$definition['code']] ?? null),
                $productIds,
            );
            if (array_filter($texts, static fn (?string $t): bool => $t !== null) === []) {
                continue;
            }
            // "값 없음"도 하나의 값으로 본다: 한쪽만 모르는 것도 고를 때 알아야 할 차이다
            $rows[] = ['name' => $definition['name'], 'values' => $texts, 'differs' => count(array_unique($texts, SORT_REGULAR)) > 1];
        }

        return $rows;
    }

    /**
     * 결과 이유 코드(?compare=…) → 안내 문구. 모르는 코드는 null (주소를 바꿔 넣은 값은 무시).
     * category는 지금 비교함의 카테고리 이름을 넣는다 (화면이 쿠키를 읽어 넘긴다).
     */
    public static function message(string $reason, ?string $categoryName): ?string
    {
        return match ($reason) {
            'added'       => '비교함에 담았습니다.',
            'removed'     => '비교함에서 뺐습니다.',
            'cleared'     => '비교함을 비웠습니다.',
            'already'     => '이미 비교함에 있는 상품입니다.',
            'full'        => '비교함이 가득 찼습니다 (최대 ' . self::MAX . '개). 하나를 빼고 담아 주세요.',
            'category'    => '비교함에는 같은 카테고리 상품만 담을 수 있습니다' . ($categoryName !== null ? " (지금: {$categoryName})" : '') . '.',
            'unavailable' => '판매하지 않는 상품은 비교할 수 없습니다.',
            default       => null,
        };
    }
}
