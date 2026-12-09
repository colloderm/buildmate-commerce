<?php

namespace App\Controllers;

use App\Services\CompareList;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 상품 비교 (5단계 Task 7, 설계 5.2 "최대 4개까지 스펙을 나란히"). 처음부터 CI4 화면이다 (nginx가 /compare를 CI4로 보냄).
 *
 * 비교함은 쿠키 bm_compare (규칙은 App\Services\CompareList). 로그인 없이 쓰므로 member 필터가 없다.
 * 담기·빼기·비우기 POST는 전역 CSRF 필터가 먼저 검사하고, 결과는 담기(Products::addToCart)와 같은 방식으로
 * 보던 화면에 이유 코드(?compare=added 등)를 붙여 303으로 돌려보낸다 (고객 화면의 CI4에는 세션이 없어 flash를 못 씀).
 */
class Compare extends BaseController
{
    /** 비교 화면 (GET /compare): 열 = 상품(담은 순서), 줄 = 스펙 항목, 값이 서로 다른 줄 강조 */
    public function index(): string
    {
        helper('member');
        $layout = $this->shopLayoutData(current_member());
        $box    = $this->compareBox();

        return view('compare/index', $layout + [
            'pageTitle'  => '상품 비교',
            'shopNotice' => $this->compareNotice($box, false),   // 이미 비교 화면이라 "비교함 보기" 링크는 없음
            'box'        => $box,
            'rows'       => $box['category'] === null ? [] : service('compareList')->rows($box['category']['id'], $box['ids']),
            'deals'      => service('specialDeals')->active($box['ids']),
        ]);
    }

    /** 비교함에 담기 (POST /compare/add: product, return) */
    public function add(): RedirectResponse
    {
        $raw = $this->request->getCookie(CompareList::COOKIE);
        [$ids, $reason] = service('compareList')->add(CompareList::parse($raw), $this->postedProduct());

        return $this->back($this->shopReturn($this->request->getPost('return')), $reason, $raw, $ids);
    }

    /** 비교함에서 빼기 (POST /compare/remove: product, return). 없는 번호를 빼도 결과는 같다 */
    public function remove(): RedirectResponse
    {
        $raw = $this->request->getCookie(CompareList::COOKIE);
        $ids = array_values(array_diff(service('compareList')->load(CompareList::parse($raw))['ids'], [$this->postedProduct()]));

        return $this->back($this->shopReturn($this->request->getPost('return')), 'removed', $raw, $ids);
    }

    /** 비교함 비우기 (POST /compare/clear). 다른 카테고리를 비교하려면 먼저 비운다 */
    public function clear(): RedirectResponse
    {
        return $this->back('/compare', 'cleared', $this->request->getCookie(CompareList::COOKIE), []);
    }

    /** 폼의 상품 번호: 1 이상 정수가 아니면(abc, 배열) 0 → CompareList::add가 unavailable로 거부 */
    private function postedProduct(): int
    {
        return filter_var($this->request->getPost('product'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
    }

    /**
     * 돌아갈 주소 + ?compare=이유 로 303 (POST 뒤 GET, PRG). 쿠키는 바뀌었을 때만 다시 쓴다.
     * 리디렉트 응답은 $this->response와 다른 객체라 쿠키를 그 응답에 직접 붙인다.
     *
     * @param list<int> $ids
     */
    private function back(string $return, string $reason, mixed $raw, array $ids): RedirectResponse
    {
        $response = redirect()->to($return . (str_contains($return, '?') ? '&' : '?') . http_build_query(['compare' => $reason]), 303);
        $this->keepCompare($response, $raw, $ids);

        return $response;
    }
}
