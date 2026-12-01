<?php

namespace App\Controllers\Api;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * 경로 분기 확인용 임시 API (1단계 Task 2).
 *
 * 왜 있는가: nginx가 /api 경로를 레거시가 아니라 CI4로 보내는지 눈으로 확인하기 위한 것이다.
 * 실제 기능이 없으므로 Task 4에서 /api/me를 만들면서 이 파일과 경로를 지운다.
 */
class Ping extends BaseController
{
    /**
     * GET /api/ping → {"app":"ci4"}
     * 응답에 "ci4"가 보이면 요청이 CI4까지 도착했다는 뜻이다.
     */
    public function index(): ResponseInterface
    {
        return $this->response->setJSON(['app' => 'ci4']);
    }
}
