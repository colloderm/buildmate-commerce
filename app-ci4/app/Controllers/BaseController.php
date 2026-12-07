<?php

namespace App\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\CLIRequest;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * BaseController provides a convenient place for loading components
 * and performing functions that are needed by all your controllers.
 *
 * Extend this class in any new controllers:
 * ```
 *     class Home extends BaseController
 * ```
 *
 * For security, be sure to declare any new methods as protected or private.
 */
abstract class BaseController extends Controller
{
    /**
     * Be sure to declare properties for any property fetch you initialized.
     * The creation of dynamic property is deprecated in PHP 8.2.
     */

    // protected $session;

    /**
     * @param CLIRequest|IncomingRequest $request
     *
     * @return void
     */
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        // Load here all helpers you want to be available in your controllers that extend BaseController.
        // Caution: Do not put the this below the parent::initController() call below.
        // $this->helpers = ['form', 'url'];

        // Caution: Do not edit this line.
        parent::initController($request, $response, $logger);

        // Preload any models, libraries, etc, here.
        // $this->session = service('session');
    }

    /**
     * 쇼핑몰 공통 레이아웃(Views/layouts/shop.php)에 넘길 값 (3단계 Task 4).
     *
     * 머리글은 레거시와 같은 모양이어야 하므로 레거시 layout_header.php가 보여 주는 것과 같은 값을 모은다:
     * 회원 이름, 장바구니에 담긴 상품 종류 수(배지), 카테고리 줄. 뷰는 DB를 직접 읽지 않고 이 값만 쓴다.
     *
     * 5단계 Task 4부터 상품 목록처럼 비로그인도 보는 화면이 생겨 $member가 null일 수 있다.
     * 그때 머리글은 로그인(지금 주소로 돌아오기)·회원가입 링크를 보여 준다 (레거시 머리글과 같은 주소).
     *
     * @param array{id: int, name: string}|null $member 로그인 회원 (current_member()), 비로그인이면 null
     */
    protected function shopLayoutData(?array $member): array
    {
        $db = db_connect();

        // 로그인하면 지금 보던 주소로 돌아온다 (MemberFilter와 같은 방법으로 경로 + 쿼리를 만든다)
        $here  = '/' . ltrim($this->request->getPath(), '/');
        $query = $this->request->getUri()->getQuery();

        return [
            'member'     => $member,
            'cartCount'  => $member === null ? 0 : $db->table('cart_items')->where('member_id', $member['id'])->countAllResults(),
            'categories' => $db->table('categories')->select('id, slug, name')->orderBy('sort_order')->get()->getResultArray(),
            'loginUrl'   => '/login.php?return=' . rawurlencode($query === '' ? $here : "{$here}?{$query}"),
        ];
    }

    /**
     * 쇼핑몰 디자인의 404 화면 (5단계 Task 4, 레거시 not_found()와 같은 모양·문구). 없는 카테고리, Task 5의 없는 상품.
     * CI4 기본 404(PageNotFoundException)는 쇼핑몰 머리글이 없는 다른 화면이라 이관한 화면에서는 이것을 쓴다.
     */
    protected function shopNotFound(string $message, array $layout): ResponseInterface
    {
        return $this->response->setStatusCode(404)->setBody(view('errors/shop_404', $layout + [
            'pageTitle' => '찾을 수 없음',
            'message'   => $message,
        ]));
    }

    /**
     * 검색어를 LIKE에 글자 그대로 넣을 수 있게 바꾼다 (4단계 Task 5, 관리자 상품·주문 검색 공용).
     * CI4 like()는 값을 바인딩하고 "ESCAPE '!'"만 붙일 뿐 입력의 %·_를 그대로 둔다 → "%"를 찾으면 전체가, "a_b"를 찾으면 "axb"도 나온다.
     * 그래서 CI4가 쓰는 이스케이프 문자 !로 직접 막는다 (! 자신을 먼저 바꿔야 두 번 바뀌지 않는다).
     */
    protected static function likeLiteral(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
