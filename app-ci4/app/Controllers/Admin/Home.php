<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\OrderStatus;

/**
 * 관리자 첫 화면 (4단계 Task 1). 경로 필터: admin:dashboard.view (모든 역할)
 *
 * "오늘 할 일" 숫자만 보여 준다(계획서 확정 값). 매출 차트·퍼널은 6단계 대시보드에서.
 * - 배송 대기: 결제완료·상품준비중인 주문 상품 (배송을 시작해야 하는 줄)
 * - 재고 5개 이하: 판매 중인 상품 (판매 중지 상품은 다시 들여올 대상이 아님)
 * "답변 없는 리뷰"는 답변 칸이 생기는 Task 10에서. 숫자를 누르면 그 조건의 목록으로 간다 (주문 Task 3, 상품 Task 5).
 */
class Home extends BaseController
{
    /** 재고가 이만큼 이하면 "곧 품절"로 보고 첫 화면에 센다 */
    public const LOW_STOCK = 5;   // 상품 목록의 "재고 적음"(Task 5)도 이 값을 쓴다

    public function index(): string
    {
        $db = db_connect();

        return view('admin/home', [
            'pageTitle' => '오늘 할 일',
            'admin'     => service('adminAuth')->current(),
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
        ]);
    }
}
