<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 즉시 검사 API (5단계 Task 9). GET /api/builder/check?cpu=1&mainboard=5…
 *
 * 견적 화면(/builder)과 같은 PcBuilder::review() 결과를 JSON으로 돌려준다: 칸별 부품·상태, 문제·확인할 수 없음·확인 전·통과,
 * 칸별 대체 추천, 합계, 빠진 필수 부품, 안내. 로그인 없이 쓰고 아무것도 바꾸지 않는다(GET).
 * 선택 상자 목록(candidates)은 화면 전용이라 싣지 않는다. 이상한 주소 값은 화면과 같이 무시하고 200.
 */
class Builder extends BaseController
{
    public function check(): ResponseInterface
    {
        return $this->response->setJSON(service('pcBuilder')->review($this->request->getGet()));
    }
}
