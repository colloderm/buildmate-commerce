<?php

namespace App\Controllers;

use App\Services\PcBuilder;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * PC 견적 화면 (5단계 Task 9, 설계 5.1). 처음부터 CI4 화면이다 (nginx가 /builder를 CI4로 보냄). 로그인 없이 쓴다.
 *
 * 견적은 주소에만 있다: GET /builder?cpu=1&mainboard=5… → 서버가 검사해 다시 그린다 (부품을 바꾸면 builder.js가 폼을 바로 보냄).
 * 계산은 전부 PcBuilder (즉시 검사 API Api\Builder와 같은 결과). 여기서는 화면에 필요한 값만 모은다.
 *
 * 견적 전체 장바구니 담기 (사용자 요청으로 Task 9에 더함, 계획서에서는 Task 10): POST /builder/cart
 * - 로그인: 부품마다 공용 Cart::add(수량 1) → 결과를 주소에 담아 견적 화면으로 303. 일부가 거부돼도 담긴 것은 남긴다
 * - 비로그인: 담을 견적을 쿠키 bm_build_cart(HttpOnly·Lax·10분, 경로 /builder)에 두고 로그인 화면으로 보낸다.
 *   로그인하면 /builder?…&cart=resume로 돌아오고, 그때 쿠키의 견적이 주소의 견적과 같으면 담고 쿠키를 지운다.
 *   GET에서 장바구니를 바꾸지만 안전하다: 쿠키는 CSRF 토큰을 확인한 POST만 만들 수 있고(다른 사이트가 못 만듦), 한 번 쓰면 지운다.
 *   그래서 resume 주소만 받은 사람(남이 보낸 링크)에게는 아무 일도 일어나지 않는다.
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
        $builder = service('pcBuilder');
        $review  = $builder->review($this->request->getGet());
        $resume  = $this->request->getGet('cart') === 'resume' && $member !== null;

        // 로그인하고 돌아온 담기: 쿠키의 견적이 지금 주소의 견적과 같을 때만 (남이 보낸 resume 링크로는 아무것도 안 담김)
        if ($resume && $review['query'] !== [] && $this->request->getCookie(self::PENDING_COOKIE) === http_build_query($review['query'])) {
            $response = $this->addAll((int) $member['id'], $review['query']);
            $response->deleteCookie(self::PENDING_COOKIE, '', '/builder');   // 한 번만: 새로고침해도 두 번 담기지 않게

            return $response;
        }

        return view('builder/index', $this->shopLayoutData($member) + [
            'pageTitle'       => 'PC 견적',
            'currentCategory' => 'builder',   // 머리글 "PC 견적" 링크를 지금 화면으로 표시
            'review'          => $review,
            'candidates'      => $builder->candidates(),
            'shopNotice'      => $resume ? ['type' => 'info', 'message' => '로그인했습니다. 장바구니에 담으려면 담기 버튼을 다시 눌러 주세요.'] : $this->cartNotice(),
        ]);
    }

    /** POST /builder/cart (CSRF는 전역 필터) */
    public function cart(): RedirectResponse
    {
        helper('member');
        // 폼 값도 주소 값과 같은 규칙으로 읽는다: 숨김·없는 상품·이상한 값은 빠진다
        $query = service('pcBuilder')->review($this->request->getPost())['query'];
        if ($query === []) {
            return redirect()->to('/builder?cart=empty', 303);
        }

        $member = current_member();
        if ($member === null) {
            $return   = '/builder?' . http_build_query($query) . '&cart=resume';
            $response = redirect()->to('/login.php?return=' . rawurlencode($return) . '&reason=cart', 303);
            $response->setCookie(self::PENDING_COOKIE, http_build_query($query), self::PENDING_SECONDS, '', '/builder', '', getenv('COOKIE_SECURE') === '1', true, 'Lax');

            return $response;
        }

        return $this->addAll((int) $member['id'], $query);
    }

    /** 견적 부품을 하나씩 1개 담고, 결과(담은 수·거부된 칸과 이유)를 붙인 견적 주소로 303 (POST 뒤 GET) */
    private function addAll(int $memberId, array $query): RedirectResponse
    {
        $cart  = service('cart');
        $added = 0;
        $skip  = [];
        foreach ($query as $slot => $productId) {
            $result = $cart->add($memberId, $productId, 1);
            if ($result->added) {
                $added++;
            } else {
                $skip[$slot] = $result->reason;
            }
        }

        $params = $query + ['cart' => 'done', 'added' => $added] + ($skip === [] ? [] : ['skip' => $skip]);

        return redirect()->to('/builder?' . http_build_query($params), 303);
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

        return [
            'type' => $refused === [] ? 'success' : 'info', 'message' => "견적 부품 {$added}개를 장바구니에 담았습니다." . $tail,
            'link' => '/cart.php', 'linkText' => '장바구니 보기',
        ];
    }
}
