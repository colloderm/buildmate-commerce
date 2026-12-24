<?php

namespace App\Filters;

use CodeIgniter\Filters\InvalidChars;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Security\Exceptions\SecurityException;

/**
 * UTF-8이 아닌 글자나 제어 문자(NUL 등, 줄바꿈·탭은 허용)가 든 요청을 400으로 돌려보낸다 (14단계). 켜는 곳: Config\Filters의 POST.
 *
 * 왜: 그대로 두면 DB 저장이나 password_hash가 오류를 내 500이 된다. 브라우저 폼은 이런 값을 보내지 않는다.
 * 검사는 CI4의 InvalidChars가 하고, 여기서는 예외를 응답으로 바꾸기만 한다. 예외를 그대로 두면 보낸 값(비밀번호일 수도 있다)이
 * 로그에 적히고, 개발 모드의 오류 화면은 깨진 글자를 그리다 다시 500이 된다.
 */
class CleanInputFilter extends InvalidChars
{
    public function before(RequestInterface $request, $arguments = null): ?ResponseInterface
    {
        try {
            parent::before($request, $arguments);
        } catch (SecurityException) {
            return service('response')->setStatusCode(400)->setContentType('text/plain')
                ->setBody('잘못된 글자가 들어 있어 처리할 수 없습니다. 이전 화면으로 돌아가 다시 입력해 주세요.');
        }

        return null;
    }
}
