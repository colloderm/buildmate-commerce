<?php

namespace App\Controllers;

use App\Services\ProductSearch;
use BuildMate\Shared\Cart;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 쇼핑몰 상품 목록·검색과 목록의 담기 (5단계 Task 4, 레거시 products.php·cart_add.php에서 CI4로 이관).
 *
 * 레거시와 같은 주소·같은 결과·같은 화면이 목표다 (scripts/compare-migration.sh로 이관 전후 비교).
 * 검색 규칙은 App\Services\ProductSearch, 담기 규칙은 레거시와 같은 BuildMate\Shared\Cart가 맡는다.
 * 비로그인도 보는 화면이라 member 필터를 붙이지 않는다. 담기 POST는 전역 CSRF 필터가 먼저 검사한다.
 */
class Products extends BaseController
{
    /** 목록 (GET /products?category=gpu&q=…&sort=price_asc&page=2). 입력 규칙은 레거시와 같다: 배열·형식 오류는 기본값 */
    public function index(): string|ResponseInterface
    {
        helper('member');
        $layout = $this->shopLayoutData(current_member());

        $slug  = $this->getString('category');
        $query = ProductSearch::query($this->getString('q'));
        $sort  = ProductSearch::sort($this->getString('sort'));
        $page  = max(1, $this->getInt('page', 1));

        // 카테고리는 머리글이 이미 읽은 목록에서 찾는다. 없는 slug면 쇼핑몰 디자인 404 (레거시 not_found와 같은 문구)
        $category = null;
        if ($slug !== '') {
            foreach ($layout['categories'] as $item) {
                if ($item['slug'] === $slug) {
                    $category = $item;
                }
            }
            if ($category === null) {
                return $this->shopNotFound('찾는 카테고리가 없습니다.', $layout);
            }
        }

        $result   = service('productSearch')->search($category === null ? null : (int) $category['id'], $query, $sort, $page);
        $products = $result['products'];
        $state    = ['category' => $category['slug'] ?? '', 'q' => $query, 'sort' => $sort, 'page' => $page];
        $heading  = $category['name'] ?? ($query !== '' ? '검색 결과' : '전체 상품');

        return view('products/index', $layout + [
            'pageTitle'       => $heading,
            'currentCategory' => $category['slug'] ?? null,
            'searchQuery'     => $query,
            'shopNotice'      => $this->cartNotice(),
            'heading'         => $heading,
            'category'        => $category,
            'query'           => $query,
            'sort'            => $sort,
            'page'            => $page,
            'total'           => $result['total'],
            'totalPages'      => max(1, (int) ceil($result['total'] / ProductSearch::PER_PAGE)),
            'products'        => $products,
            // 이 페이지 상품 중 특가 중인 것. 정렬은 정가 기준이다 (레거시와 같음, 결과 문서에 한계로 적음)
            'deals'           => service('specialDeals')->active(array_map('intval', array_column($products, 'id'))),
            'listUrl'         => static fn (array $changes): string => self::listUrl($state, $changes),
        ]);
    }

    /**
     * 목록에서 1개 담기 (POST /products/{id}/cart: quantity, return). 레거시 cart_add.php와 같은 규칙·같은 문구.
     *
     * 고객 화면의 CI4에는 세션이 없어서(관리자 세션은 Path=/admin) 레거시처럼 flash를 못 쓴다.
     * 결과는 돌아갈 주소에 이유 코드(?cart=added, limit이면 &max=3)로 붙이고, 목록이 Cart::message()로 문구를 만든다.
     */
    public function addToCart(int $productId): RedirectResponse
    {
        $return = $this->listReturn($this->request->getPost('return'));

        // 비로그인: 로그인 화면으로 보내고, 로그인하면 보던 목록으로 돌아온다 (레거시 login.php가 reason=cart 안내를 보여 줌)
        helper('member');
        $member = current_member();
        if ($member === null) {
            return redirect()->to('/login.php?return=' . rawurlencode($return) . '&reason=cart', 303);
        }

        // 숫자가 아닌 수량(abc 등)은 0으로 보내 Cart가 범위 검사로 거부하게 한다 (레거시 post_int('quantity', 0)과 같음)
        $quantity = filter_var($this->request->getPost('quantity'), FILTER_VALIDATE_INT);
        $result   = service('cart')->add((int) $member['id'], $productId, $quantity === false ? 0 : $quantity);

        $params = ['cart' => $result->added ? 'added' : $result->reason];
        if ($result->reason === 'limit') {
            $params['max'] = $result->limit;
        }

        return redirect()->to($return . (str_contains($return, '?') ? '&' : '?') . http_build_query($params), 303);   // 303: POST 뒤 GET (PRG)
    }

    /**
     * 지금 조건(카테고리·검색어·정렬·페이지)에서 일부만 바꾼 목록 주소 (레거시 list_url과 같은 규칙).
     * 기본값(정렬 new, 1페이지, 빈 값)은 주소에서 빼서 짧게 유지한다. 뷰에서 출력할 때 이스케이프한다.
     */
    private static function listUrl(array $state, array $changes): string
    {
        $state = array_filter(array_merge($state, $changes), static fn ($value, $key) => ! (
            $value === '' || ($key === 'sort' && $value === 'new') || ($key === 'page' && (int) $value === 1)
        ), ARRAY_FILTER_USE_BOTH);

        return '/products' . ($state === [] ? '' : '?' . http_build_query($state));
    }

    /**
     * 담기 뒤 돌아갈 주소: 상품 목록(/products 또는 /products?…)만 받는다. 그 밖(다른 사이트·관리자·../)이면 /products.
     * 목록 폼이 보내는 값이 이 모양뿐이라 넓힐 필요가 없다 (오픈 리다이렉트 방지). 이전 안내 값(cart, max)은 떼어 낸다.
     */
    private function listReturn(mixed $return): string
    {
        if (! is_string($return) || preg_match('#\A/products(\?[^\x00-\x1F\x7F\\\\]*)?\z#', $return) !== 1) {
            return '/products';
        }
        parse_str((string) parse_url($return, PHP_URL_QUERY), $params);
        unset($params['cart'], $params['max']);

        return '/products' . ($params === [] ? '' : '?' . http_build_query($params));
    }

    /** 주소의 ?cart= 이유 코드를 결과 안내로. 모르는 코드는 무시하고, 한도(max)는 1~99만 믿는다 */
    private function cartNotice(): ?array
    {
        $reason = $this->getString('cart');
        $max    = $this->getInt('max', 0);
        if ($reason === '' || ($reason === 'limit' && ($max < 1 || $max > Cart::MAX_QUANTITY))) {
            return null;
        }
        $message = Cart::message($reason, $max);
        if ($message === null) {
            return null;
        }

        return $reason === 'added'
            ? ['type' => 'success', 'message' => $message, 'link' => '/cart.php', 'linkText' => '장바구니 보기']
            : ['type' => 'error', 'message' => $message];
    }

    /** 레거시 get_string과 같다: 없거나 배열(?q[]=x)이면 빈 값, 앞뒤 공백은 지운다 */
    private function getString(string $key): string
    {
        $value = $this->request->getGet($key);

        return is_string($value) ? trim($value) : '';
    }

    /** 레거시 get_int와 같다: 정수가 아니면(abc, 1.5, 배열) $default */
    private function getInt(string $key, int $default): int
    {
        $value = filter_var($this->request->getGet($key), FILTER_VALIDATE_INT);

        return $value === false ? $default : $value;
    }
}
