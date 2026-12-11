<?php

namespace App\Controllers;

use App\Libraries\Pagination;
use App\Services\BuildRejected;
use App\Services\Builds;
use App\Services\PcBuilder;
use App\Services\ProductSearch;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * PC 견적 화면 (5단계 Task 9·10, 설계 5.1). 처음부터 CI4 화면이다 (nginx가 /builder를 CI4로 보냄).
 *
 * 견적은 주소에만 있다: GET /builder?cpu=1&mainboard=5… → 서버가 검사해 다시 그린다.
 * 부품 고르기 (6단계 Task 7): /builder?…&pick=gpu(&q=…&sort=…&page=…) → 그 칸 아래에 상품 20개씩. 상품 목록과 같은 ProductSearch를 쓴다.
 *   예전에는 칸마다 판매 중 상품을 전부 선택 상자에 넣어 상품 5만 개에서 화면이 7.4MB였다. pick은 화면 상태라 저장·공유 주소에는 없다.
 * 계산은 전부 PcBuilder (즉시 검사 API Api\Builder와 같은 결과). 여기서는 화면에 필요한 값만 모은다.
 *
 * 견적 전체 장바구니 담기 (Task 9, 사용자 요청): POST /builder/cart
 * - 로그인: 부품마다 공용 Cart::add(수량 1) → 결과를 주소에 담아 견적 화면으로 303. 일부가 거부돼도 담긴 것은 남긴다
 * - 비로그인: 담을 견적을 쿠키 bm_build_cart(HttpOnly·Lax·10분, 경로 /builder)에 두고 로그인 화면으로 보낸다.
 *   로그인하면 /builder?…&cart=resume로 돌아오고, 그때 쿠키의 견적이 주소의 견적과 같으면 담고 쿠키를 지운다.
 *   GET에서 장바구니를 바꾸지만 안전하다: 쿠키는 CSRF 토큰을 확인한 POST만 만들 수 있고(다른 사이트가 못 만듦), 한 번 쓰면 지운다.
 * - 바로 주문 (Task 10): 같은 담기에 then=checkout. 전부 담기면 /checkout, 하나라도 못 담으면 견적 화면에 이유 + "주문서로 가기"
 *
 * 견적 저장·공유 (Task 10): POST /builder/save(로그인 회원) → 공유 화면 /builder/s/{토큰}(로그인 없이 읽기),
 * 내 견적 GET /builder/saved·삭제 POST /builder/saved/{번호}/delete (member 필터, 남의 견적은 404). 규칙은 Services\Builds.
 */
class Builder extends BaseController
{
    /** 로그인 뒤 담을 견적을 기다리는 쿠키 */
    public const PENDING_COOKIE = 'bm_build_cart';

    private const PENDING_SECONDS = 600;

    /** 담기 거부 이유(Cart) → 결과 안내의 짧은 말. 여기 없는 값이 주소에 오면 무시한다 */
    private const REFUSED = [
        'sold_out'    => '품절',
        'unavailable' => '판매하지 않는 상품',
        'limit'       => '장바구니 최대 수량',
        'deal_limit'  => '특가 1인 1개, 이미 담김',
    ];

    /** GET /builder */
    public function index(): string|ResponseInterface
    {
        helper('member');
        $member  = current_member();
        $review  = service('pcBuilder')->review($this->request->getGet());
        $resume  = $this->request->getGet('cart') === 'resume' && $member !== null;

        // 로그인하고 돌아온 담기: 쿠키의 견적이 지금 주소의 견적과 같을 때만 (남이 보낸 resume 링크로는 아무것도 안 담김)
        if ($resume && $review['query'] !== [] && $this->request->getCookie(self::PENDING_COOKIE) === http_build_query($review['query'])) {
            $response = $this->addAll((int) $member['id'], $review['query'], $this->request->getGet('then') === 'checkout');
            $response->deleteCookie(self::PENDING_COOKIE, '', '/builder');   // 한 번만: 새로고침해도 두 번 담기지 않게

            return $response;
        }

        $saveError = Builds::message(self::text($this->request->getGet('save')));

        // 6단계 Task 1: 화면에 보이는 호환성 문제마다 한 줄 (규칙 + 걸린 부품들, 같은 내용은 하루 1번)
        foreach ($review['problems'] as $problem) {
            $products = [];
            foreach ($problem['slots'] as $slot) {
                if (isset($review['parts'][$slot])) {
                    $products[] = (int) $review['parts'][$slot]['id'];
                }
            }
            $this->track('build_problem', $this->response, $member, ['data' => ['rule' => (int) $problem['rule'], 'products' => $products]]);
        }

        $layout = $this->shopLayoutData($member);

        return view('builder/index', $layout + [
            'pageTitle'       => 'PC 견적',
            'currentCategory' => 'builder',   // 머리글 "PC 견적" 링크를 지금 화면으로 표시
            'review'          => $review,
            'picker'          => $this->picker($layout['categories']),
            'shopNotice'      => match (true) {
                $resume             => ['type' => 'info', 'message' => '로그인했습니다. 장바구니에 담으려면 담기 버튼을 다시 눌러 주세요.'],
                $saveError !== null => ['type' => 'error', 'message' => $saveError],
                default             => $this->cartNotice(),
            },
        ]);
    }

    /** POST /builder/cart (CSRF는 전역 필터). then=checkout이면 바로 주문 */
    public function cart(): RedirectResponse
    {
        helper('member');
        // 폼 값도 주소 값과 같은 규칙으로 읽는다: 숨김·없는 상품·이상한 값은 빠진다
        $query    = service('pcBuilder')->review($this->request->getPost(), false)['query'];
        $checkout = $this->request->getPost('then') === 'checkout';
        if ($query === []) {
            return redirect()->to('/builder?cart=empty', 303);
        }

        $member = current_member();
        if ($member === null) {
            $return   = '/builder?' . http_build_query($query) . '&cart=resume' . ($checkout ? '&then=checkout' : '');
            $response = redirect()->to('/login.php?return=' . rawurlencode($return) . '&reason=cart', 303);
            $response->setCookie(self::PENDING_COOKIE, http_build_query($query), self::PENDING_SECONDS, '', '/builder', '', getenv('COOKIE_SECURE') === '1', true, 'Lax');

            return $response;
        }

        return $this->addAll((int) $member['id'], $query, $checkout);
    }

    /** POST /builder/save — 이름 + 견적 부품. 저장하면 공유 화면으로, 거부되면 견적 화면에 이유 */
    public function save(): RedirectResponse
    {
        helper('member');
        $member = current_member();
        $query  = service('pcBuilder')->review($this->request->getPost(), false)['query'];
        $back   = '/builder' . ($query === [] ? '' : '?' . http_build_query($query));
        if ($member === null) {
            // 저장에는 이름 입력이 필요해 자동 저장하지 않는다: 로그인하고 같은 견적으로 돌아와 다시 누른다 (사용자 결정)
            return redirect()->to('/login.php?return=' . rawurlencode($back) . '&reason=build', 303);
        }

        $name = $this->request->getPost('name');
        try {
            // 폼 값 그대로 넘긴다: Builds::save가 같은 규칙(PcBuilder::review)으로 다시 읽는다
            $saved = service('builds')->save((int) $member['id'], is_string($name) ? $name : '', $this->request->getPost());
        } catch (BuildRejected $e) {
            return redirect()->to($back . (str_contains($back, '?') ? '&' : '?') . 'save=' . $e->reason, 303);
        }

        $response = redirect()->to("/builder/s/{$saved['token']}?saved=1", 303);
        // 6단계 Task 1: 견적→주문 전환율을 셀 때 견적이 지워져도 부품을 알 수 있게 부품 번호를 함께 남긴다
        $this->track('build_save', $response, $member, ['data' => ['build_id' => (int) $saved['id'], 'products' => array_values($query)]]);

        return $response;
    }

    /** GET /builder/s/{토큰} — 공유 화면. 로그인 없이 읽기. 부품은 지금 기준으로 다시 검사 (숨김이 된 부품은 빈칸 + 안내) */
    public function shared(string $token): string|ResponseInterface
    {
        helper('member');
        $member = current_member();
        $layout = $this->shopLayoutData($member) + ['currentCategory' => 'builder'];
        $build  = service('builds')->byToken($token);
        if ($build === null) {
            return $this->shopNotFound('찾는 견적이 없습니다. 공유 주소가 맞는지, 견적이 지워지지 않았는지 확인해 주세요.', $layout);
        }

        return view('builder/shared', $layout + [
            'pageTitle'  => $build['name'],
            'build'      => $build,
            'review'     => service('pcBuilder')->review(array_map('strval', $build['query']), false),
            'shareUrl'   => base_url("builder/s/{$build['token']}"),
            'isOwner'    => $member !== null && (int) $member['id'] === $build['member_id'],
            'shopNotice' => $this->request->getGet('saved') === '1'
                ? ['type' => 'success', 'message' => '견적을 저장했습니다. 아래 주소로 공유할 수 있습니다.', 'link' => '/builder/saved', 'linkText' => '내 견적 보기']
                : null,
        ]);
    }

    /** GET /builder/saved — 내 견적 (member 필터). 견적마다 지금 기준 합계·문제 수 */
    public function saved(): string
    {
        helper('member');
        $member = current_member();
        $builds = service('builds')->forMember((int) $member['id']);
        // 최대 50개를 한 번에 검사한다 (6단계 Task 7)
        $reviews = service('pcBuilder')->reviewMany(array_map(static fn (array $build): array => array_map('strval', $build['query']), $builds));
        $rows    = array_map(static fn (array $build, array $review): array => $build + ['review' => $review], $builds, $reviews);

        return view('builder/saved', $this->shopLayoutData($member) + [
            'pageTitle'       => '내 견적',
            'currentCategory' => 'builder',
            'builds'          => $rows,
            'shopNotice'      => $this->request->getGet('deleted') === '1' ? ['type' => 'success', 'message' => '견적을 지웠습니다.'] : null,
        ]);
    }

    /** POST /builder/saved/{번호}/delete (member 필터). 남의 견적·없는 견적은 404 (있는지조차 알리지 않음) */
    public function delete(string $id): ResponseInterface
    {
        helper('member');
        $member  = current_member();
        $buildId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($buildId === false || ! service('builds')->delete((int) $member['id'], $buildId)) {
            return $this->shopNotFound('찾는 견적이 없습니다.', $this->shopLayoutData($member) + ['currentCategory' => 'builder']);
        }

        return redirect()->to('/builder/saved?deleted=1', 303);
    }

    /**
     * 주소의 pick=칸 → 그 칸의 고르기 목록. pick이 없거나 모르는 칸이면 null (목록을 안 연다).
     * 상품 목록 화면과 같은 검색이라 판매 중 상품만 나온다. 품절은 보이되 화면이 못 고르게 한다.
     *
     * @param list<array> $categories 머리글이 이미 읽은 카테고리 (칸 이름 = 카테고리 slug)
     * @return array{slot: string, q: string, sort: string, page: int, pages: int, total: int, products: list<array>, deals: array<int, array>}|null
     */
    private function picker(array $categories): ?array
    {
        $text = fn (string $key): string => is_string($value = $this->request->getGet($key)) ? $value : '';   // 배열이 오면 빈 값
        $slot = $text('pick');
        $id   = array_column($categories, 'id', 'slug')[$slot] ?? null;
        if (! isset(PcBuilder::SLOTS[$slot]) || $id === null) {
            return null;
        }

        $q      = ProductSearch::query($text('q'));
        $sort   = ProductSearch::sort($text('sort'));
        $page   = Pagination::page($this->request->getGet('page'));
        $result = service('productSearch')->search((int) $id, $q, $sort, $page);

        return ['slot' => $slot, 'q' => $q, 'sort' => $sort, 'page' => $page, 'pages' => (int) ceil($result['total'] / ProductSearch::PER_PAGE)] + $result + [
            'deals' => service('specialDeals')->active(array_map('intval', array_column($result['products'], 'id'))),
        ];
    }

    /** 견적 부품을 하나씩 1개 담고, 결과(담은 수·거부된 칸과 이유)를 붙인 견적 주소로 303 (POST 뒤 GET). 바로 주문이고 다 담겼으면 주문서로 */
    private function addAll(int $memberId, array $query, bool $checkout = false): RedirectResponse
    {
        $cart  = service('cart');
        $added = [];   // 담긴 상품 번호
        $skip  = [];
        foreach ($query as $slot => $productId) {
            $result = $cart->add($memberId, $productId, 1);
            if ($result->added) {
                $added[] = $productId;
            } else {
                $skip[$slot] = $result->reason;
            }
        }
        if ($checkout && $skip === []) {
            $response = redirect()->to('/checkout', 303);
        } else {
            $params   = $query + ['cart' => 'done', 'added' => count($added)] + ($skip === [] ? [] : ['skip' => $skip]) + ($checkout ? ['then' => 'checkout'] : []);
            $response = redirect()->to('/builder?' . http_build_query($params), 303);
        }

        // 6단계 Task 1: 담긴 부품마다 한 줄 (상품 상세에서 담은 것과 같은 종류로 세어 퍼널에 들어간다)
        foreach ($added as $productId) {
            $this->track('cart_add', $response, ['id' => $memberId], ['product_id' => $productId, 'data' => ['quantity' => 1]]);
        }

        return $response;
    }

    /** 주소의 담기 결과 → 안내 한 줄. 주소는 누구나 고칠 수 있으므로 칸·이유·개수는 아는 값만 믿는다 */
    private function cartNotice(): ?array
    {
        $cart = $this->request->getGet('cart');
        if ($cart === 'empty') {
            return ['type' => 'error', 'message' => '담을 부품이 없습니다. 먼저 부품을 고르세요.'];
        }
        $added = filter_var($this->request->getGet('added'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => count(PcBuilder::SLOTS)]]);
        if ($cart !== 'done' || $added === false) {
            return null;
        }

        $skip    = $this->request->getGet('skip');
        $refused = [];
        foreach (PcBuilder::SLOTS as $slot => [$name]) {
            $reason = is_array($skip) ? ($skip[$slot] ?? null) : null;
            if (is_string($reason) && isset(self::REFUSED[$reason])) {
                $refused[] = $name . '(' . self::REFUSED[$reason] . ')';
            }
        }

        $tail = $refused === [] ? '' : ' 담지 못한 부품: ' . implode(', ', $refused);
        if ($added === 0) {
            return ['type' => 'error', 'message' => '견적 부품을 담지 못했습니다.' . $tail];
        }
        // 바로 주문에서 일부가 빠졌으면 주문서로 바로 가지 않았으므로, 확인한 뒤 갈 수 있게 주문서 링크를 준다
        $link = $this->request->getGet('then') === 'checkout' ? ['link' => '/checkout', 'linkText' => '주문서로 가기'] : ['link' => '/cart.php', 'linkText' => '장바구니 보기'];

        return ['type' => $refused === [] ? 'success' : 'info', 'message' => "견적 부품 {$added}개를 장바구니에 담았습니다." . $tail] + $link;
    }
}
