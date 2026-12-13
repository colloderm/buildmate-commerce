<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\OrderStatus;
use App\Services\Stats;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 관리자 첫 화면 = 운영 대시보드 (4단계 Task 1 "오늘 할 일" + 6단계 Task 4, 설계 5.4). 경로 필터: admin:dashboard.view (모든 역할)
 *
 * GET /admin?from=&to=&unit= : 기간을 주소에 두어 같은 화면을 그대로 공유할 수 있다. 비우면 최근 30일.
 * 숫자는 전부 Services\Stats(= JSON API와 같은 값)에서 받아 서버가 표까지 그린다. 차트만 JS가 API로 그린다(admin-charts.js).
 *
 * 오늘 할 일 (누르면 그 조건의 목록으로)
 * - 배송 대기: 결제완료·상품준비중인 주문 상품 (배송을 시작해야 하는 줄)
 * - 재고 5개 이하: 판매 중인 상품 (판매 중지 상품은 다시 들여올 대상이 아님)
 * - 답변 없는 리뷰, 답변 대기 상품 Q&A(8단계 Task 3, 설계의 "미답변 문의")
 */
class Home extends BaseController
{
    /** 재고가 이만큼 이하면 "곧 품절"로 보고 첫 화면에 센다 */
    public const LOW_STOCK = 5;   // 상품 목록의 "재고 적음"(Task 5)도 이 값을 쓴다

    /**
     * 기간 바로 가기 [이름, 시작일(오늘 기준), 단위].
     * 1년·2년은 월별로 합친다(사용자 요청 2026-12-10). 첫 달이 잘리지 않게 1일에서 시작해 이번 달까지 12개월·24개월
     */
    private const PRESETS = [
        ['7일', '-6 days', 'day'], ['30일', '-29 days', 'day'], ['90일', '-89 days', 'day'],
        ['1년', 'first day of -11 months', 'month'], ['2년', 'first day of -23 months', 'month'],
    ];

    public function index(): string
    {
        $db    = db_connect();
        $stats = single_service('stats');   // 읽은 날을 기억하는 객체라 요청마다 새로 (Stats::$loaded)
        $now   = new DateTimeImmutable('now');

        $periodError = null;
        try {
            // 날짜 칸을 비우고 보내면 from= 처럼 빈 글자가 온다 = 안 정한 것
            $period = Stats::period(array_filter($this->request->getGet(), static fn ($value): bool => $value !== ''), $now);
        } catch (InvalidArgumentException $e) {
            $periodError = $e->getMessage() . ' 최근 30일로 보여 드립니다.';
            $period      = Stats::period([], $now);
        }
        ['from' => $from, 'to' => $to, 'unit' => $unit] = $period;

        $today   = $now->format('Y-m-d');
        $presets = [];
        foreach (self::PRESETS as [$label, $startsAt, $presetUnit]) {
            $start     = $now->modify($startsAt)->format('Y-m-d');
            $presets[] = [
                'label'   => $label,
                'href'    => '/admin?' . http_build_query(['from' => $start, 'to' => $today, 'unit' => $presetUnit]),
                'current' => $from === $start && $to === $today,
            ];
        }

        return view('admin/home', [
            'pageTitle' => '대시보드',
            'admin'     => service('adminAuth')->current(),
            // 오늘 할 일
            'awaitingShipment' => $db->table('order_items')
                ->whereIn('status', [OrderStatus::PAID, OrderStatus::PREPARING])
                ->countAllResults(),
            'lowStock' => $db->table('products')
                ->where('status', 'on_sale')
                ->where('stock <=', self::LOW_STOCK)
                ->countAllResults(),
            'lowStockLimit' => self::LOW_STOCK,
            // 쇼핑몰에 보이는데 아직 답변이 없는 리뷰 (Task 10). 숨긴 리뷰는 고객이 보지 않으니 할 일에서 뺀다
            'unansweredReviews' => $db->table('reviews')->where('is_hidden', 0)->where('reply', null)->countAllResults(),
            // 답변 대기 상품 Q&A (8단계 Task 3). (answered_at, created_at) 인덱스만 읽는다
            'waitingQuestions' => $db->table('product_questions')->where('answered_at', null)->countAllResults(),
            // 기간
            'period'      => $period,
            'periodError' => $periodError,
            'presets'     => $presets,
            'today'       => $today,
            'rolledAt'    => $stats->rolledAt(),
            // 숫자 (Stats가 한 번 읽은 날은 다시 읽지 않으므로 여러 번 불러도 된다)
            'sales'      => $stats->sales($from, $to, $unit),
            'todaySales' => $stats->today($now),
            'points'     => $stats->cachedPoints($now),
            'orders'     => $stats->orderStatus($from, $to),
            'funnel'     => $stats->funnel($from, $to)['steps'],
            'conversion' => $stats->buildConversion($from, $to),
            'problems'   => $stats->problemCombos($from, $to),
            'deals'      => array_reverse($stats->deals($from, $to)),   // 최근에 시작한 특가부터
        ]);
    }
}
