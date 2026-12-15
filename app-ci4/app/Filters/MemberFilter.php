<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 회원 전용 화면 필터 (3단계 Task 4). Routes.php에서 /checkout(Task 7부터 /orders도)에 붙인다.
 *
 * 로그인은 레거시 화면에만 있다(설계: 로그인/회원가입은 레거시 유지). 그래서 비로그인이면
 * 레거시 로그인으로 보내고, 로그인한 뒤 지금 보던 CI4 화면으로 돌아오도록 return 주소를 담는다.
 * 주소 형식은 레거시 require_member()와 같다(/login.php?return=%2Fcheckout). 받는 쪽(login.php)이
 * safe_return_path()로 다시 검사하므로 이 주소가 외부 사이트로 바뀔 수는 없다.
 */
class MemberFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        helper('member');

        if (current_member() !== null) {
            return null;   // 통과
        }

        /** @var IncomingRequest $request 웹 요청에만 붙는 필터라 늘 이것이다 (getPath()는 인터페이스에 없음) */
        // getPath()는 앞의 '/' 없이 "checkout"처럼 준다. 쿼리(?a=1)가 있으면 함께 돌려보낸다
        $here  = '/' . ltrim($request->getPath(), '/');
        $query = $request->getUri()->getQuery();
        if ($query !== '') {
            $here .= '?' . $query;
        }

        return redirect()->to('/login.php?return=' . rawurlencode($here));
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
