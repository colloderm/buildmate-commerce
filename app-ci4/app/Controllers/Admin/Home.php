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
 * "답변 없는 리뷰"는 답변 칸이 생기는 Task 10에서, 숫자를 누르면 목록으로 가는 연결은 목록 화면이 생기는 Task 3·5에서 더한다.
 */
class Home extends BaseController
{
    /** 재고가 이만큼 이하면 "곧 품절"로 보고 첫 화면에 센다 */
    private const LOW_STOCK = 5;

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
        ]);
    }
}
