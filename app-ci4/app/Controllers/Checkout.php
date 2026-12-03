<?php

namespace App\Controllers;

use App\Services\PointLedger;
use App\Services\StockReservation;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 원페이지 주문서 (3단계 Task 4). 레거시 장바구니의 "주문하기" 링크(GET /checkout)로 들어온다.
 *
 * 주문서를 여는 순간 담긴 상품마다 재고를 30분 잡아 둔다(설계 5.3, StockReservation).
 * 그래서 결제 직전에 "그사이 품절됐습니다"가 나오지 않는다. 새로고침해도 같은 선점을 다시 쓰고
 * 만료 시각은 늘어나지 않는다(StockReservation이 보장).
 *
 * 이 화면은 읽기·선점만 한다. 주문 생성·결제(POST /checkout)는 Task 5에서 만든다.
 * 회원 확인은 라우트의 member 필터가 먼저 했다 (비로그인이면 여기까지 오지 않음).
 */
class Checkout extends BaseController
{
    /** 주문서 배송지 주소 기본값. 실제 주소를 쓰지 않도록 가상의 주소를 채운다 (설계 2.3: 시뮬레이션 표기) */
    private const SAMPLE_ADDRESS = '가상시 부품구 조립로 1 (시뮬레이션 주소)';

    public function index(): string|RedirectResponse
    {
        helper('member');
        $member = current_member();
        $db     = db_connect();

        // 장바구니 (레거시 cart.php와 같은 순서: 최근에 담은 것부터)
        $cart = $db->table('cart_items ci')
            ->select('ci.quantity, p.id AS product_id, p.name, p.brand, p.price, p.stock, p.status, c.slug AS category_slug')
            ->join('products p', 'p.id = ci.product_id')
            ->join('categories c', 'c.id = p.category_id')
            ->where('ci.member_id', $member['id'])
            ->orderBy('ci.created_at', 'DESC')->orderBy('ci.id', 'DESC')
            ->get()->getResultArray();

        if ($cart === []) {
            // 주문할 것이 없다. 장바구니 화면이 "비어 있습니다" 안내를 보여 준다
            return redirect()->to('/cart.php');
        }

        $reservations = new StockReservation($db);
        $items        = [];   // 선점에 성공한 상품 = 이번 주문에 들어갈 상품
        $blocked      = [];   // 주문할 수 없는 상품과 이유

        foreach ($cart as $row) {
            $quantity = (int) $row['quantity'];

            if ($row['status'] !== 'on_sale') {
                $blocked[] = $row + ['issue' => '판매 중지된 상품입니다. 장바구니에서 빼 주세요.'];

                continue;
            }

            $reservationId = $reservations->reserve((int) $member['id'], (int) $row['product_id'], $quantity);
            if ($reservationId === null) {
                $blocked[] = $row + ['issue' => $this->shortageReason($db, (int) $member['id'], (int) $row['product_id'])];

                continue;
            }

            $expiresAt = $db->table('stock_reservations')->select('expires_at')->where('id', $reservationId)->get()->getRow()->expires_at;
            $items[]   = $row + ['line_total' => (int) $row['price'] * $quantity, 'expires_at' => $expiresAt];
        }

        $phone = $db->table('members')->select('phone')->where('id', $member['id'])->get()->getRow()->phone;

        return view('checkout/form', $this->shopLayoutData($member) + [
            'pageTitle'    => '주문서',
            'items'        => $items,
            'blocked'      => $blocked,
            'itemsTotal'   => array_sum(array_column($items, 'line_total')),
            // 가장 먼저 풀리는 선점 시각: 이때까지 결제해야 모든 상품이 확보된 채로 주문된다
            'holdUntil'    => $items === [] ? null : min(array_column($items, 'expires_at')),
            'pointBalance' => (new PointLedger($db))->balance((int) $member['id']),
            // 중복 결제 방지 키 (확정된 값: 무작위 32바이트). 같은 주문서에서 두 번 보내도 주문은 1건 (Task 5가 검사)
            'orderKey'     => bin2hex(random_bytes(32)),
            'receiver'     => ['name' => $member['name'], 'phone' => (string) $phone, 'address' => self::SAMPLE_ADDRESS],
        ]);
    }

    /**
     * 선점에 실패한 이유. 장바구니 화면과 같은 문구를 쓴다.
     *
     * 이 회원이 이미 잡아 둔 수량은 products.stock에서 빠져 있으므로 더해서 "이 회원이 살 수 있는 수량"을 계산한다.
     * (수량을 바꿔 다시 잡다가 실패하면 기존 선점은 그대로 남는다: StockReservation::reserve)
     */
    private function shortageReason(BaseConnection $db, int $memberId, int $productId): string
    {
        $stock = (int) $db->table('products')->select('stock')->where('id', $productId)->get()->getRow()->stock;
        $held  = $db->table('stock_reservations')->selectSum('quantity')
            ->where(['member_id' => $memberId, 'product_id' => $productId, 'status' => 'active'])
            ->get()->getRow()->quantity;
        $available = $stock + (int) $held;

        return $available <= 0
            ? '품절된 상품입니다.'
            : "재고가 {$available}개 남았습니다. 장바구니에서 수량을 줄여 주세요.";
    }
}
