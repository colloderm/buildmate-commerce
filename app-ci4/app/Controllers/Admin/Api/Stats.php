<?php

namespace App\Controllers\Admin\Api;

use App\Controllers\BaseController;
use App\Services\Stats as StatsService;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 통계 JSON API (6단계 Task 3, 설계 6.2). GET /admin/api/stats/{sales|funnel|orders|builds|deals|points}?from=&to=&unit=
 *
 * 숫자는 전부 Services\Stats가 계산한다(대시보드 화면과 같은 값). 경로 필터 admin:dashboard.view = 모든 관리자 역할:
 * 개인정보가 없는 합계라 조회 전용도 본다. 로그인이 없으면 AdminFilter가 401 JSON, 기간이 틀리면 여기서 422 JSON.
 * 아무것도 바꾸지 않으므로 GET만 둔다.
 * rolled_at = 마지막 일별 집계 시각(stats:rollup): 어제까지의 숫자는 이 시각 기준, 오늘은 바로 계산한 값.
 */
class Stats extends BaseController
{
    public function show(string $name): ResponseInterface
    {
        $now = new DateTimeImmutable('now');
        try {
            $period = StatsService::period($this->request->getGet(), $now);
        } catch (InvalidArgumentException $e) {
            return $this->response->setStatusCode(422)->setJSON(['error' => $e->getMessage()]);
        }

        $stats = single_service('stats');   // 읽은 날을 기억하는 객체라 요청마다 새로
        ['from' => $from, 'to' => $to, 'unit' => $unit] = $period;
        $data = match ($name) {
            'sales'  => ['sales' => $stats->sales($from, $to, $unit), 'today' => $stats->today($now)],
            'funnel' => ['funnel' => $stats->funnel($from, $to)],
            'orders' => ['orders' => $stats->orderStatus($from, $to)],
            'builds' => ['conversion' => $stats->buildConversion($from, $to), 'problems' => $stats->problemCombos($from, $to)],
            'deals'  => ['deals' => $stats->deals($from, $to)],
            'points' => ['points' => $stats->cachedPoints($now)],
            default  => throw PageNotFoundException::forPageNotFound(),
        };

        return $this->response->setJSON(['period' => $period, 'rolled_at' => $stats->rolledAt()] + $data);
    }
}
