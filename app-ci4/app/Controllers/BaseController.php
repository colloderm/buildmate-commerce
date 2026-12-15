<?php

namespace App\Controllers;

use App\Services\CompareList;
use App\Services\EventLog;
use App\Services\Wishlist as WishlistRules;
use BuildMate\Shared\Cart as CartRules;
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

    /** 이번 요청의 방문자 번호 (6단계 Task 1). 한 요청에서 이벤트를 여러 번 기록해도 같은 번호를 쓰도록 한 번만 정한다 */
    private ?string $visitorId = null;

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

    /**
     * 요청 값 하나를 글자로 (7단계 Task 3). 배열(?return[]=x, name[]=…)·없는 값은 빈 글자.
     * (string)으로 바꾸면 배열에서 "Array to string conversion" 오류가 나 운영 화면이 500이 된다 → 입력 값은 이것으로 읽는다.
     */
    protected static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * 담기·비교 담기·찜하기 뒤 돌아갈 주소 (5단계 Task 4~7, 처음엔 Products::cartReturn).
     * 상품 목록(/products, /products?…), 상세(/products/12), 비교(/compare), 찜 목록(/wishlist)만 받는다. 그 밖(다른 사이트·관리자·../)이면 /products.
     * 화면 폼이 보내는 값이 이 모양뿐이라 넓힐 필요가 없다 (오픈 리다이렉트 방지). 이전 안내 값(cart, max, compare, wish)은 떼어 낸다.
     */
    protected function shopReturn(mixed $return): string
    {
        if (! is_string($return) || preg_match('#\A(/products(?:/[1-9][0-9]{0,18})?|/compare|/wishlist)(\?[^\x00-\x1F\x7F\\\\]*)?\z#', $return, $match) !== 1) {
            return '/products';
        }
        parse_str((string) parse_url($return, PHP_URL_QUERY), $params);
        unset($params['cart'], $params['max'], $params['compare'], $params['wish']);

        return $match[1] . ($params === [] ? '' : '?' . http_build_query($params));
    }

    /**
     * 주소의 ?cart= 이유 코드 → 담기 결과 안내 (상품 목록·상세·찜 목록). 모르는 코드는 무시하고, 한도(max)는 1~99만 믿는다.
     * 12단계 Task 2에서 Products::cartNotice를 옮겼다 (이름이 다른 이유: Builder에 견적 담기용 cartNotice가 따로 있다)
     */
    protected function cartAddNotice(): ?array
    {
        $reason = self::text($this->request->getGet('cart'));
        $max    = (int) filter_var($this->request->getGet('max'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => CartRules::MAX_QUANTITY]]);
        if ($reason === '' || ($reason === 'limit' && $max === 0)) {
            return null;
        }
        $message = CartRules::message($reason, $max);
        if ($message === null) {
            return null;
        }

        return $reason === 'added'
            ? ['type' => 'success', 'message' => $message, 'link' => '/cart.php', 'linkText' => '장바구니 보기']
            : ['type' => 'error', 'message' => $message];
    }

    /** 주소의 ?wish= 이유 코드 → 찜하기 결과 안내 (12단계 Task 2). 찜 목록 밖에서 찜했으면 "찜한 상품 보기" 링크를 붙인다 */
    protected function wishNotice(bool $withLink = true): ?array
    {
        $reason  = self::text($this->request->getGet('wish'));
        $message = WishlistRules::message($reason);
        if ($message === null) {
            return null;
        }
        $notice = ['type' => in_array($reason, ['added', 'removed'], true) ? 'success' : 'error', 'message' => $message];

        return $withLink && $reason === 'added' ? $notice + ['link' => '/wishlist', 'linkText' => '찜한 상품 보기'] : $notice;
    }

    /**
     * 비교함 (5단계 Task 7): 쿠키를 정리해 읽는다 (CompareList::load = 판매 중·같은 카테고리만).
     * 쿠키 글자가 정리한 값과 다르면(숨김 상품·조작 값) 지금 응답에 고친 값을 다시 쓴다.
     *
     * @return array{ids: list<int>, products: list<array<string, mixed>>, category: array{id: int, slug: string, name: string}|null}
     */
    protected function compareBox(): array
    {
        $raw = $this->request->getCookie(CompareList::COOKIE);
        $box = service('compareList')->load(CompareList::parse($raw));
        $this->keepCompare($this->response, $raw, $box['ids']);

        return $box;
    }

    /**
     * 고객 행동 이벤트 한 줄 (6단계 Task 1, ADR 007). 실패해도 화면은 그대로 (EventLog::record가 예외를 삼킨다).
     *
     * @param ResponseInterface $response 실제로 돌려줄 응답. 방문자 쿠키를 처음 만들면 여기에 붙인다
     *                                    (리디렉트는 별도 응답 객체라 $this->response에 붙이면 브라우저에 가지 않는다)
     * @param array<string, mixed>|null $member current_member() 값 (비로그인 null)
     * @param array<string, mixed> $fields product_id · order_id · data
     */
    protected function track(string $type, ResponseInterface $response, ?array $member, array $fields = []): void
    {
        service('eventLog')->record($type, $this->visitorId($response), $member === null ? null : (int) $member['id'], $fields);
    }

    /**
     * 방문자 번호: 쿠키 bm_vid가 올바른 형식이면 그대로, 없거나 틀리면 새로 만들어 응답에 쿠키로 붙인다.
     * HttpOnly(스크립트가 읽을 일 없음)·SameSite=Lax·1년, HTTPS 문(시연)에서는 Secure. 로그인과 상관없이 같은 값.
     */
    protected function visitorId(ResponseInterface $response): string
    {
        if ($this->visitorId !== null) {
            return $this->visitorId;
        }
        $cookie = $this->request->getCookie(EventLog::COOKIE);
        if (EventLog::isVisitorId($cookie)) {
            return $this->visitorId = $cookie;
        }

        $this->visitorId = EventLog::newVisitorId();
        $response->setCookie(EventLog::COOKIE, $this->visitorId, EventLog::LIFETIME, '', '/', '', getenv('COOKIE_SECURE') === '1', true, 'Lax');

        return $this->visitorId;
    }

    /**
     * 비교함 쿠키 쓰기: 받은 글자와 새 값이 같으면 아무것도 안 하고, 비면 지운다.
     * HttpOnly(스크립트가 읽을 일 없음)·SameSite=Lax(다른 사이트의 POST에는 안 붙음)·30일. HTTPS 문(시연)에서는 Secure.
     *
     * @param list<int> $ids
     */
    protected function keepCompare(ResponseInterface $response, mixed $raw, array $ids): void
    {
        $value = CompareList::serialize($ids);
        if ($raw === $value || ($raw === null && $value === '')) {
            return;
        }
        if ($value === '') {
            $response->deleteCookie(CompareList::COOKIE);

            return;
        }
        $response->setCookie(CompareList::COOKIE, $value, CompareList::LIFETIME, '', '/', '', getenv('COOKIE_SECURE') === '1', true, 'Lax');
    }

    /**
     * 주소의 ?compare= 이유 코드 → 결과 안내 한 줄 (레이아웃 $shopNotice 모양). 모르는 코드는 null.
     * 비교함 화면 밖에서는 "비교함 보기" 링크를 붙인다 (담은 뒤 바로 비교하러 갈 수 있게).
     */
    protected function compareNotice(array $box, bool $withLink): ?array
    {
        $reason  = $this->request->getGet('compare');
        $message = is_string($reason) ? CompareList::message($reason, $box['category']['name'] ?? null) : null;
        if ($message === null) {
            return null;
        }
        $notice = ['type' => in_array($reason, ['added', 'removed', 'cleared'], true) ? 'success' : ($reason === 'already' ? 'info' : 'error'), 'message' => $message];

        return $withLink && ! in_array($reason, ['removed', 'cleared', 'unavailable'], true)
            ? $notice + ['link' => '/compare', 'linkText' => '비교함 보기']
            : $notice;
    }
}
