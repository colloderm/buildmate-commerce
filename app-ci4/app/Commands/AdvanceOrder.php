<?php

namespace App\Commands;

use App\Services\OrderStatus;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * 개발용 배송 진행 (3단계 Task 7, 계획서 "확정된 값"의 개발용 orders:advance).
 *
 * 실행: php spark orders:advance <주문번호 | 주문상품번호>
 *   - 주문번호(BM…)면 그 주문의 상품 전부를, 숫자면 그 주문 상품 하나를 한 칸 진행한다
 *   - 결제완료 → 상품준비중 → 배송중 → 배송완료. 구매 확정은 고객이 주문 상세 화면에서 한다
 *
 * 관리자 배송 처리(4단계)가 생기기 전에 "배송완료 → 구매 확정 → 적립"을 화면에서 확인하기 위한 도구다.
 * 상태 규칙은 OrderStatus 한 곳을 그대로 쓴다 (이 명령이 규칙을 따로 갖지 않는다).
 */
class AdvanceOrder extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'orders:advance';
    protected $description = '(개발용) 주문 상품을 배송 흐름에서 한 칸 진행합니다.';
    protected $usage       = 'orders:advance <주문번호|주문상품번호>';

    public function run(array $params)
    {
        $target = (string) ($params[0] ?? '');
        $db     = db_connect();

        $query = $db->table('order_items oi')->select('oi.id, oi.product_name, oi.status')->join('orders o', 'o.id = oi.order_id')->orderBy('oi.id');
        if (ctype_digit($target)) {
            $query->where('oi.id', (int) $target);
        } elseif ($target !== '') {
            $query->where('o.order_no', $target);
        } else {
            CLI::error("사용법: php spark {$this->usage}");

            return EXIT_USER_INPUT;
        }

        $items = $query->get()->getResultArray();
        if ($items === []) {
            CLI::error("주문 상품을 찾지 못했습니다: {$target}");

            return EXIT_USER_INPUT;
        }

        foreach ($items as $item) {
            $next = OrderStatus::advanceDelivery($db, (int) $item['id']);
            CLI::write(sprintf(
                '%d %s: %s',
                $item['id'],
                $item['product_name'],
                $next === null
                    ? OrderStatus::label($item['status']) . ' (그대로)'
                    : OrderStatus::label($item['status']) . ' → ' . OrderStatus::label($next),
            ));
        }

        return EXIT_SUCCESS;
    }
}
