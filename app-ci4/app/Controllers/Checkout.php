<?php

namespace App\Controllers;

use App\Services\CheckoutRejected;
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
 * POST /checkout(Task 5)은 입력 형식을 확인하고 주문을 만든 뒤 모의 결제창(/checkout/pay/주문번호)으로 보낸다.
 * 주문 규칙(중복 방지, 금액·적립금 확인)은 App\Services\Checkout이 맡고, 이 컨트롤러는 화면과 입력 형식만 다룬다.
 * 회원 확인은 라우트의 member 필터가 먼저 했다 (비로그인이면 여기까지 오지 않음).
 */
class Checkout extends BaseController
{
    /** 주문서 배송지 주소 기본값. 실제 주소를 쓰지 않도록 가상의 주소를 채운다 (설계 2.3: 시뮬레이션 표기) */
    private const SAMPLE_ADDRESS = '가상시 부품구 조립로 1 (시뮬레이션 주소)';

    /** 주문서 칸의 형식 규칙. 숨은 칸(order_key, items_total)이 틀리면 화면을 거치지 않은 요청이다 */
    private const RULES = [
        'order_key'      => ['required', 'regex_match[/\A[0-9a-f]{64}\z/]'],
        'items_total'    => ['required', 'is_natural_no_zero'],
        'receiver_name'  => ['required', 'max_length[50]'],
        'receiver_phone' => ['required', 'regex_match[/\A[0-9-]{9,20}\z/]'],
        'address'        => ['required', 'max_length[200]'],
        'points_used'    => ['permit_empty', 'is_natural'],
    ];

    private const MESSAGES = [
        'order_key'      => ['required' => '주문서가 올바르지 않습니다. 주문서를 새로고침해 주세요.', 'regex_match' => '주문서가 올바르지 않습니다. 주문서를 새로고침해 주세요.'],
        'items_total'    => ['required' => '주문서가 올바르지 않습니다. 주문서를 새로고침해 주세요.', 'is_natural_no_zero' => '주문서가 올바르지 않습니다. 주문서를 새로고침해 주세요.'],
        'receiver_name'  => ['required' => '받는 분 이름을 입력해 주세요.', 'max_length' => '받는 분 이름은 50자까지 입력할 수 있습니다.'],
        'receiver_phone' => ['required' => '연락처를 입력해 주세요.', 'regex_match' => '연락처는 숫자와 하이픈(-)으로 9~20자를 입력해 주세요.'],
        'address'        => ['required' => '주소를 입력해 주세요.', 'max_length' => '주소는 200자까지 입력할 수 있습니다.'],
        'points_used'    => ['is_natural' => '적립금은 0 이상의 정수(원)로 입력해 주세요.'],
    ];

    public function index(): string|RedirectResponse
    {
        return $this->form();
    }

    /**
     * 주문 생성 (POST /checkout). 성공하면 결제창으로, 실패하면 주문서를 이유와 함께 다시 보여 준다(422).
     *
     * 실패 때 주문서로 리디렉트하지 않고 바로 다시 그리는 이유: 입력값·오류를 넘기려고 세션을 새로 도입하지 않기 위해서다.
     * 실패한 요청은 아무것도 만들지 않았으므로(주문 0건) 새로고침해도 문제가 없다.
     */
    public function place(): string|RedirectResponse
    {
        $fields = ['order_key', 'items_total', 'receiver_name', 'receiver_phone', 'address', 'points_used'];
        $input  = [];
        foreach ($fields as $field) {
            $value          = $this->request->getPost($field);
            $input[$field]  = is_string($value) ? trim($value) : '';   // 배열로 보낸 값 등은 빈 값 → 형식 오류
        }

        if (! $this->validateData($input, self::RULES, self::MESSAGES)) {
            return $this->rejected(array_values($this->validator->getErrors()), $input);
        }

        helper('member');
        try {
            $orderNo = service('checkout')->placeOrder(
                (int) current_member()['id'],
                $input['order_key'],
                ['name' => $input['receiver_name'], 'phone' => $input['receiver_phone'], 'address' => $input['address']],
                (int) $input['points_used'],
                (int) $input['items_total'],
            );
        } catch (CheckoutRejected $e) {
            return $this->rejected([$e->getMessage()], $input);
        }

        return redirect()->to("/checkout/pay/{$orderNo}");
    }

    /** 결제 결과 (GET /checkout/complete/주문번호). 아직 결제 전이면 결제창으로 */
    public function complete(string $orderNo): string|RedirectResponse
    {
        helper('member');
        $member = current_member();
        $order  = service('checkout')->order((int) $member['id'], $orderNo);   // 남의 주문이면 404

        if ($order['payment']['status'] === 'ready') {
            return redirect()->to("/checkout/pay/{$orderNo}");
        }

        return view('checkout/complete', $this->shopLayoutData($member) + [
            'pageTitle' => '결제 결과',
            'order'     => $order,
        ]);
    }

    /** 주문서를 오류와 입력값을 담아 다시 그린다 (422 = 형식은 받았지만 처리할 수 없는 요청) */
    private function rejected(array $errors, array $input): string|RedirectResponse
    {
        $this->response->setStatusCode(422);

        return $this->form($errors, $input);
    }

    /**
     * 주문서 화면. 처음 열 때와 제출이 거부되어 다시 그릴 때 같이 쓴다.
     *
     * @param list<string>          $errors 고객에게 보여 줄 거부 이유
     * @param array<string, string> $old    고객이 입력했던 값 (다시 그릴 때 그대로 채운다)
     */
    private function form(array $errors = [], array $old = []): string|RedirectResponse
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
            'errors'       => $errors,
            'old'          => $old,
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
