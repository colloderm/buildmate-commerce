<?php

namespace App\Controllers;

use App\Libraries\Pagination;
use App\Services\ProductQuestions;
use App\Services\QuestionRejected;
use App\Services\ProductSearch;
use App\Services\ProductSpecs;
use BuildMate\Shared\Cart;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 쇼핑몰 상품 목록·검색(5단계 Task 4), 상세(Task 5)와 담기. 레거시 products.php·product.php·cart_add.php에서 CI4로 이관.
 *
 * 레거시와 같은 주소·같은 결과·같은 화면이 목표다 (scripts/compare-migration.sh로 이관 전후 비교).
 * 검색 규칙은 App\Services\ProductSearch, 담기 규칙은 레거시와 같은 BuildMate\Shared\Cart가 맡는다.
 * 비로그인도 보는 화면이라 member 필터를 붙이지 않는다. 담기 POST는 전역 CSRF 필터가 먼저 검사한다.
 * Task 7: 목록·상세에 "비교 담기"와 비교함 막대 (비교함 규칙은 App\Services\CompareList, 담기 POST는 Controllers\Compare)
 * 12단계 Task 2: 목록·상세의 찜하기 버튼과 찜하기·빼기 POST (규칙은 App\Services\Wishlist, 찜 목록 화면은 Controllers\Wishlist)
 * 8단계 Task 3: 상세 리뷰 아래 상품 Q&A 목록과 질문 남기기 (규칙은 App\Services\ProductQuestions)
 */
class Products extends BaseController
{
    /**
     * 목록 (GET /products?category=gpu&q=…&sort=price_asc&page=2). 입력 규칙은 레거시와 같다: 배열·형식 오류는 기본값.
     * Task 6: 카테고리를 고르면 스펙 필터(spec[gpu.chipset][]=12&spec[gpu.length]=300)와 항목별 개수(패싯)를 더한다
     */
    public function index(): string|ResponseInterface
    {
        helper('member');
        $layout = $this->shopLayoutData(current_member());

        $slug  = $this->getString('category');
        $query = ProductSearch::query($this->getString('q'));
        $sort  = ProductSearch::sort($this->getString('sort'));
        $page  = Pagination::page($this->request->getGet('page'));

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

        // 스펙 필터 (Task 6): 카테고리가 있을 때만. 필터 항목 정의에 맞는 주소 값만 쓴다 (나머지는 에러 없이 무시)
        $definitions = [];
        $filters     = [];
        if ($category !== null) {
            $definitions = array_values(array_filter(
                service('productSpecs')->definitions((int) $category['id']),
                static fn (array $d): bool => $d['filterable'] && ($d['type'] === 'option' || $d['ranges'] !== null),
            ));
            $filters = ProductSearch::filters($definitions, $this->request->getGet('spec'));
        }

        $search   = service('productSearch');
        $result   = $search->search($category === null ? null : (int) $category['id'], $query, $sort, $page, $filters);
        $products = $result['products'];
        // 주소에 다시 쓰는 모양: 선택지 항목 = 번호 목록, 숫자 항목 = 구간 값
        $spec     = array_map(static fn (array $f): array|int => $f['type'] === 'option' ? $f['options'] : $f['value'], $filters);
        $state    = ['category' => $category['slug'] ?? '', 'q' => $query, 'sort' => $sort, 'page' => $page, 'spec' => $spec];
        $heading  = $category['name'] ?? ($query !== '' ? '검색 결과' : '전체 상품');
        $compare  = $this->compareBox();   // Task 7: 줄마다 "비교 담기/빼기", 아래 비교함 막대

        return view('products/index', $layout + [
            'pageTitle'       => $heading,
            'currentCategory' => $category['slug'] ?? null,
            'searchQuery'     => $query,
            'shopNotice'      => $this->compareNotice($compare, true) ?? $this->cartAddNotice() ?? $this->wishNotice(),
            'compareBox'      => $compare,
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
            // 12단계 Task 2: 이 페이지 상품 중 찜한 것 (쿼리 한 번). 비로그인은 읽지 않는다
            'wishedIds'       => $layout['member'] === null ? [] : service('wishlist')->among((int) $layout['member']['id'], array_map('intval', array_column($products, 'id'))),
            'listUrl'         => static fn (array $changes): string => self::listUrl($state, $changes),
            // 스펙 필터 칸 (Task 6): 필터 항목, 고른 값(주소 모양), 항목별 개수
            'filterDefinitions' => $definitions,
            'spec'              => $spec,
            'facets'            => $definitions === [] ? [] : $search->facets((int) $category['id'], $query, $definitions, $filters),
        ]);
    }

    /**
     * 상세 (GET /products/{id}, 5단계 Task 5에서 레거시 product.php를 이관 + 스펙표).
     * 판매 중인 상품만 보여 준다. 숨김·없는 번호도 같은 404 문구: 다르게 답하면 번호를 넣어 보며 숨긴 상품을 알아낼 수 있다.
     */
    public function show(string $id): string|ResponseInterface
    {
        helper('member');
        $member    = current_member();
        $layout    = $this->shopLayoutData($member);
        $productId = self::productId($id);
        $db        = db_connect();

        $product = $productId === 0 ? null : $db->table('products p')
            ->select('p.id, p.category_id, p.name, p.brand, p.price, p.stock, p.description, c.slug AS category_slug, c.name AS category_name')
            ->join('categories c', 'c.id = p.category_id')
            ->where(['p.id' => $productId, 'p.status' => 'on_sale'])
            ->get()->getRowArray();
        if ($product === null) {
            return $this->shopNotFound('찾는 상품이 없습니다.', $layout);
        }

        $compare = $this->compareBox();   // Task 7: "비교 담기/빼기"와 비교함 막대

        // 6단계 Task 1: 상품 조회 이벤트 (404는 위에서 이미 돌아갔으므로 판매 중인 상품만, 같은 상품 30분에 1번)
        $this->track('product_view', $this->response, current_member(), ['product_id' => $productId]);

        // 특가 중이면 특가 가격, 수량은 1개까지 (진짜 검사는 담기(Cart)와 주문서가 한다)
        $deal = service('specialDeals')->active([$productId])[$productId] ?? null;

        // 리뷰: 숨기지 않은 리뷰의 수·평균과 한 쪽(20건, 최근 순), 그 사진들, 관리자 답변 (레거시와 같은 규칙)
        $stats   = $db->table('reviews')->select('COUNT(*) AS total, AVG(rating) AS average')
            ->where(['product_id' => $productId, 'is_hidden' => 0])->get()->getRowArray();
        // 9단계 Task 3: 쪽 나누기 (?review_page=N, 이상한 값은 1쪽, 마지막보다 크면 마지막 쪽)
        $reviewPages = max(1, (int) ceil((int) $stats['total'] / ProductQuestions::LIST_LIMIT));
        $reviewPage  = min(Pagination::page($this->request->getGet('review_page')), $reviewPages);
        // 번호 먼저 찾기: (product_id, is_hidden, created_at) 인덱스만으로 그 쪽 번호 20개 → 그 20개만 회원 이름과 함께 읽는다
        $reviewIds = array_column($db->table('reviews')->select('id')
            ->where(['product_id' => $productId, 'is_hidden' => 0])
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')
            ->limit(ProductQuestions::LIST_LIMIT, ($reviewPage - 1) * ProductQuestions::LIST_LIMIT)->get()->getResultArray(), 'id');
        $reviews = $reviewIds === [] ? [] : $db->table('reviews r')
            ->select('r.id, r.rating, r.content, r.created_at, r.reply, r.replied_at, m.name')
            ->join('members m', 'm.id = r.member_id')
            ->whereIn('r.id', $reviewIds)
            ->orderBy('r.created_at', 'DESC')->orderBy('r.id', 'DESC')->get()->getResultArray();
        $photos = [];   // 리뷰 번호 → 사진 번호 목록
        if ($reviews !== []) {
            $rows = $db->table('review_photos')->select('id, review_id')->whereIn('review_id', array_column($reviews, 'id'))
                ->orderBy('review_id')->orderBy('sort_order')->get()->getResultArray();
            foreach ($rows as $photo) {
                $photos[(int) $photo['review_id']][] = (int) $photo['id'];
            }
        }

        // 8단계 Task 3: Q&A 한 쪽 (9단계 Task 3에서 ?qna_page=N)
        $qna = service('productQuestions')->forProduct($productId, $member === null ? null : (int) $member['id'], Pagination::page($this->request->getGet('qna_page')));

        return view('products/show', $layout + [
            'pageTitle'       => $product['name'],
            'currentCategory' => $product['category_slug'],
            'shopNotice'      => $this->compareNotice($compare, true) ?? $this->cartAddNotice() ?? $this->wishNotice(),
            'compareBox'      => $compare,
            'product'         => $product,
            'deal'            => $deal,
            'wished'          => $member !== null && service('wishlist')->among((int) $member['id'], [$productId]) !== [],
            'maxQuantity'     => Cart::limit((int) $product['stock'], $deal !== null),
            'reviewTotal'     => (int) $stats['total'],
            'reviewAverage'   => (float) $stats['average'],
            'reviews'         => $reviews,
            'reviewPage'      => $reviewPage,
            'reviewPages'     => $reviewPages,
            'reviewPhotos'    => $photos,
            // 레거시 review_write.php가 등록 뒤 ?review=written#reviews로 보낸다 (10단계 Task 4)
            'reviewWritten'   => $this->getString('review') === 'written',
            'specs'           => $this->specRows((int) $product['category_id'], $productId),
            // 8단계 Task 2: 최근 1년 실제 판매가(정가 이력 + 특가). 쿼리 2번, 둘 다 (상품, 시각) 인덱스
            'priceSeries'     => service('priceHistory')->series($productId, date('Y-m-d H:i:s', strtotime('-1 year')), date('Y-m-d H:i:s')),
            // 8단계 Task 3: Q&A. 비공개 질문은 쓴 사람에게만 내용이 간다. canAsk: 비로그인 null(로그인 안내), 회원은 산 적 있나(폼 또는 안내)
            'qna'             => $qna,
            'pageUrls'        => [
                'reviews' => static fn (int $n): string => self::sectionPageUrl($productId, $n, $qna['page'], 'reviews'),
                'qna'     => static fn (int $n): string => self::sectionPageUrl($productId, $reviewPage, $n, 'qna'),
            ],
            'canAsk'          => $member === null ? null : service('productQuestions')->canAsk((int) $member['id'], $productId),
            // 질문 결과 안내 (?qna=코드, 모르는 코드는 null = 안내 없음). asked만 성공 색
            'qnaNotice'       => ProductQuestions::message($this->getString('qna')),
            'qnaAsked'        => $this->getString('qna') === 'asked',
        ]);
    }

    /**
     * 상세의 리뷰·Q&A 쪽 주소 (9단계 Task 3). 한 구역의 쪽을 넘겨도 다른 구역은 보던 쪽 그대로 두고, 1쪽은 주소에서 뺀다.
     * #reviews·#qna로 그 구역 위치로 바로 간다.
     */
    private static function sectionPageUrl(int $productId, int $reviewPage, int $qnaPage, string $anchor): string
    {
        $query = http_build_query(array_filter(['review_page' => $reviewPage, 'qna_page' => $qnaPage], static fn (int $n): bool => $n > 1));

        return "/products/{$productId}" . ($query === '' ? '' : '?' . $query) . '#' . $anchor;
    }

    /**
     * 1개 이상 담기 (POST /products/{id}/cart: quantity, return). 목록(Task 4)과 상세(Task 5)가 쓴다. 레거시 cart_add.php와 같은 규칙·같은 문구.
     *
     * 고객 화면의 CI4에는 세션이 없어서(관리자 세션은 Path=/admin) 레거시처럼 flash를 못 쓴다.
     * 결과는 돌아갈 주소에 이유 코드(?cart=added, limit이면 &max=3)로 붙이고, 목록·상세가 Cart::message()로 문구를 만든다.
     * 번호를 string으로 받는 이유: int로 받으면 아주 큰 번호(99999999999999999999)가 TypeError로 500이 된다
     */
    public function addToCart(string $id): RedirectResponse
    {
        $productId = self::productId($id);   // 틀린 번호는 0 → Cart가 "판매하지 않는 상품"으로 거부 (레거시 post_int 기본값 0과 같음)
        $return    = $this->shopReturn($this->request->getPost('return'));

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

        $response = redirect()->to($return . (str_contains($return, '?') ? '&' : '?') . http_build_query($params), 303);   // 303: POST 뒤 GET (PRG)
        if ($result->added) {
            // 6단계 Task 1: 담기 성공만 기록. 방문자 쿠키는 리디렉트 응답에 붙여야 브라우저에 간다
            $this->track('cart_add', $response, $member, ['product_id' => $productId, 'data' => ['quantity' => $quantity]]);
        }

        return $response;
    }

    /**
     * 찜하기·찜 빼기 (POST /products/{id}/wish: action=add|remove, return). 12단계 Task 2. 목록·상세·찜 목록이 쓴다.
     * 비로그인 처리와 결과 안내(?wish=코드)는 담기와 같다. 상품 목록에서는 그 상품 자리(#p번호)로 돌아간다:
     * 여러 개를 이어서 찜할 때 매번 맨 위로 올라가지 않게. 하트가 채워진 것이 결과를 알려 준다.
     */
    public function wish(string $id): RedirectResponse
    {
        $productId = self::productId($id);
        $return    = $this->shopReturn($this->request->getPost('return'));

        helper('member');
        $member = current_member();
        if ($member === null) {
            return redirect()->to('/login.php?return=' . rawurlencode($return) . '&reason=wish', 303);
        }

        $action = $this->request->getPost('action');
        $reason = 'unknown';
        if ($action === 'add') {
            $reason = service('wishlist')->add((int) $member['id'], $productId) ? 'added' : 'unavailable';
        } elseif ($action === 'remove') {
            service('wishlist')->remove((int) $member['id'], $productId);
            $reason = 'removed';
        }

        $onList = preg_match('#\A/products(\?|\z)#', $return) === 1 && in_array($reason, ['added', 'removed'], true);

        return redirect()->to($return . (str_contains($return, '?') ? '&' : '?') . "wish={$reason}" . ($onList ? "#p{$productId}" : ''), 303);
    }

    /**
     * 질문 남기기 (POST /products/{id}/questions: content, private). 8단계 Task 3.
     * 결과는 담기처럼 주소 코드로 상세의 Q&A 구역에 돌려준다(?qna=asked|content|buyer#qna, 고객 화면 CI4에는 세션이 없다).
     * 비로그인은 로그인 화면으로(돌아오면 그 상세), 판매 중이 아닌 상품은 상세와 같은 404. CSRF는 전역 필터가 먼저 본다
     */
    public function askQuestion(string $id): string|ResponseInterface
    {
        $productId = self::productId($id);
        helper('member');
        $member = current_member();
        if ($member === null) {
            return redirect()->to('/login.php?return=' . rawurlencode("/products/{$productId}"), 303);
        }
        $onSale = $productId > 0 && db_connect()->table('products')->where(['id' => $productId, 'status' => 'on_sale'])->countAllResults() > 0;
        if (! $onSale) {
            return $this->shopNotFound('찾는 상품이 없습니다.', $this->shopLayoutData($member));
        }

        try {
            service('productQuestions')->ask((int) $member['id'], $productId, self::text($this->request->getPost('content')), $this->request->getPost('private') === '1');
            $code = 'asked';
        } catch (QuestionRejected $e) {
            // shortcut: 거부되면 쓴 글은 다시 채워 주지 않는다. 폼의 minlength·maxlength·required가 대부분 막고, 산 회원에게만 폼이 보인다
            $code = $e->reason;
        }

        return redirect()->to("/products/{$productId}?qna={$code}#qna", 303);
    }

    /**
     * 지금 조건(카테고리·검색어·정렬·페이지)에서 일부만 바꾼 목록 주소 (레거시 list_url과 같은 규칙).
     * 기본값(정렬 new, 1페이지, 빈 값)은 주소에서 빼서 짧게 유지한다. 뷰에서 출력할 때 이스케이프한다.
     */
    private static function listUrl(array $state, array $changes): string
    {
        $state = array_filter(array_merge($state, $changes), static fn ($value, $key) => ! (
            $value === '' || $value === [] || ($key === 'sort' && $value === 'new') || ($key === 'page' && (int) $value === 1)
        ), ARRAY_FILTER_USE_BOTH);

        // 스펙 필터 목록은 spec[코드][0]=… 대신 폼이 보내는 것과 같은 spec[코드][]=… 로 (주소가 짧고 폼 제출 결과와 같다)
        return '/products' . ($state === [] ? '' : '?' . preg_replace('/%5B\d+%5D/', '%5B%5D', http_build_query($state)));
    }

    /** 주소의 상품 번호: 레거시 get_int와 같이 1 이상 정수만 (0012·너무 큰 수는 0 = 없는 상품) */
    private static function productId(string $id): int
    {
        return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    }

    /**
     * 스펙표 줄: 묶음 이름 → 상품 카테고리의 항목 순서대로 [항목 이름, 값 글자]. 값이 없는 항목은 뺀다 (모르는 값을 "-"로 채우지 않음)
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private function specRows(int $categoryId, int $productId): array
    {
        $specs  = service('productSpecs');
        $values = $specs->of([$productId])[$productId] ?? [];
        // 8단계 Task 4: 필터에 쓰는 항목 = 주요 스펙, 그 밖(상세 스펙) = 보여 주기만. 값 없는 항목·빈 묶음은 뺀다
        $groups = ['주요 스펙' => [], '상세 스펙' => []];
        foreach ($specs->definitions($categoryId) as $definition) {
            $text = ProductSpecs::text($definition, $values[$definition['code']] ?? null);
            if ($text !== null) {
                $groups[$definition['filterable'] ? '주요 스펙' : '상세 스펙'][] = [$definition['name'], $text];
            }
        }

        return array_filter($groups);
    }

    /** 레거시 get_string과 같다: 없거나 배열(?q[]=x)이면 빈 값, 앞뒤 공백은 지운다 */
    private function getString(string $key): string
    {
        $value = $this->request->getGet($key);

        return is_string($value) ? trim($value) : '';
    }
}
