<?php

namespace App\Services;

use App\Services\Payment\PaymentDeclined;
use App\Services\Payment\PaymentGateway;
use BuildMate\Shared\SpecialDeals;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use RuntimeException;

/**
 * 주문 생성과 결제 (3단계 Task 5, 설계 5.3 · 9.2). 주문서 POST와 모의 결제창이 이 클래스만 부른다.
 *
 * 흐름: placeOrder(주문 + 결제 준비, 결제대기) → 고객이 결제창에서 결제 → approve(승인) 또는 fail(실패)
 *
 * 중복을 막는 세 장치 (모두 "읽고 판단"이 아니라 DB가 한 건만 통과시킨다)
 * - 주문: order_key 유일 제약. 같은 키로 연타·새로고침하면 처음 주문 번호를 돌려준다
 * - 승인: 결제 상태를 "ready일 때만 processing으로" 조건부 UPDATE. 통과한 요청 하나만 PG 승인을 부른다
 * - 상태: OrderStatus::transition도 "지금 상태일 때만" 바꾼다
 *
 * 승인 뒤 우리 쪽 처리(재고 확정, 적립금 사용, 상태 변경, 장바구니 비우기)는 한 트랜잭션이다.
 * 하나라도 실패하면 전부 되돌리고, 이미 승인된 결제는 망취소해서 "돈은 나갔는데 주문은 없는" 상태를 남기지 않는다.
 * PG 오류로 승인됐는지 모를 때도 망취소한다. 그것도 못 했거나 처리 중 서버가 꺼져 "승인 중"에 멈춘 결제는
 * recoverStuckPayments()(spark payments:recover, 5분마다)가 마무리한다 (14단계).
 *
 * 특가(Task 6): 가격은 레거시 화면과 같은 SpecialDeals로 정한다. 1인 1개는 여기서 이유를 보여 주고,
 * 동시 요청은 선점의 deal_key 유일 제약이 막는다 (StockReservation).
 */
final class Checkout
{
    /** 주문한 뒤 결제할 수 있는 시간 = 재고를 잡아 두는 시간. 가격은 주문할 때 정해지므로, 제한이 없으면 끝난 특가 가격이 계속 남는다 (14단계) */
    public const PAYMENT_TTL_SECONDS = StockReservation::TTL_SECONDS;

    /** 이보다 오래 "승인 중"이면 멈춘 결제로 본다. 정상 승인은 몇 초면 끝나고, 웹 요청은 길어야 1분(nginx)이라 넉넉하다 */
    public const STUCK_SECONDS = 600;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly PaymentGateway $gateway,
        private readonly SpecialDeals $deals,
        private readonly StockReservation $reservations,
        private readonly PointLedger $points,
        private readonly EventLog $events,   // 결제 승인 이벤트 (6단계 Task 1): 커밋 뒤에 기록
    ) {
    }

    /**
     * 주문서를 열 때: 장바구니 상품마다 재고를 30분 잡고, 살 수 있는 것과 없는 것으로 나눈다 (13단계 Task 3, 컨트롤러에서 옮김).
     * 다시 열어도 같은 선점을 쓴다 (StockReservation::reserve).
     *
     * @return array{items: list<array>, blocked: list<array>, hold_until: ?string}
     *         items = cartLines 줄 + line_total, expires_at / blocked = issue에 이유가 적힌 줄 /
     *         hold_until = 가장 먼저 풀리는 선점 시각: 이때까지 결제해야 모든 상품이 확보된 채로 주문된다
     */
    public function reserveCart(int $memberId): array
    {
        $items   = [];
        $blocked = [];

        foreach ($this->cartLines($memberId) as $line) {
            if ($line['issue'] !== null) {
                $blocked[] = $line;

                continue;
            }

            $reservationId = $this->reservations->reserve($memberId, $line['product_id'], $line['quantity'], $line['deal']['id'] ?? null);
            if ($reservationId === null) {
                // 위에서 판단한 뒤 이 순간에 다른 고객이 먼저 잡았거나 다른 탭에서 샀다: 다시 읽어 지금 이유를 보여 준다
                $latest    = array_column($this->cartLines($memberId), 'issue', 'product_id');
                $blocked[] = ['issue' => $latest[$line['product_id']] ?? '재고를 확보하지 못했습니다. 주문서를 다시 열어 주세요.'] + $line;

                continue;
            }

            $items[] = $line + ['line_total' => $line['unit_price'] * $line['quantity'], 'expires_at' => $this->reservations->expiresAt($reservationId)];
        }

        return ['items' => $items, 'blocked' => $blocked, 'hold_until' => $items === [] ? null : min(array_column($items, 'expires_at'))];
    }

    /**
     * 장바구니 전체로 주문을 만든다: 주문 + 주문 상품(결제대기) + 결제(준비). 적립금은 아직 빼지 않는다(승인 때).
     *
     * @param array{name: string, phone: string, address: string} $receiver 형식 검사는 컨트롤러가 끝낸 값
     * @param int $expectedTotal 고객이 본 주문서의 상품 합계. 그사이 가격·수량이 바뀌었으면 다른 금액으로 결제되지 않게 거부한다
     *
     * @return string 주문 번호
     *
     * @throws CheckoutRejected 주문할 수 없음 (주문은 하나도 생기지 않는다)
     */
    public function placeOrder(int $memberId, string $orderKey, array $receiver, int $points, int $expectedTotal): string
    {
        $existing = $this->orderNoByKey($memberId, $orderKey);
        if ($existing !== null) {
            return $existing;
        }

        $lines = $this->cartLines($memberId);
        if ($lines === []) {
            throw new CheckoutRejected('장바구니가 비어 있습니다.');
        }
        // 주문 상품 순서 = 상품 번호 순 (화면 순서와 무관하게 같은 장바구니면 같은 주문)
        usort($lines, static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);

        $total = 0;
        foreach ($lines as &$line) {
            if ($line['issue'] !== null) {
                throw new CheckoutRejected("{$line['name']}: {$line['issue']}");
            }
            $line['line_total'] = $line['unit_price'] * $line['quantity'];
            $total += $line['line_total'];
        }
        unset($line);

        if ($total !== $expectedTotal) {
            throw new CheckoutRejected('주문서를 연 뒤 장바구니나 가격이 바뀌었습니다. 주문서를 다시 확인해 주세요.');
        }
        if ($points < 0 || $points > $total) {
            throw new CheckoutRejected('적립금은 0원부터 상품 합계까지 쓸 수 있습니다.');
        }
        if ($points > $this->points->balance($memberId)) {
            throw new CheckoutRejected('보유 적립금보다 많이 쓸 수 없습니다.');
        }

        // 재고 선점은 주문 트랜잭션 밖에서: reserve()는 스스로 트랜잭션을 열고 닫는다 (안에 넣으면 실패 시 되돌리기가 바깥에 묶인다).
        // 주문서를 열 때 이미 잡았으면 같은 선점을 그대로 돌려받는다
        foreach ($lines as &$line) {
            $line['reservation_id'] = $this->reservations->reserve($memberId, $line['product_id'], $line['quantity'], $line['deal']['id'] ?? null);
            if ($line['reservation_id'] === null) {
                throw new CheckoutRejected($line['deal'] === null
                    ? "재고가 부족합니다: {$line['name']}. 장바구니에서 수량을 확인해 주세요."
                    // 위 검사 뒤 다른 탭에서 먼저 산 경우도 여기로 온다 (deal_key 유일 제약)
                    : "특가 상품을 확보하지 못했습니다: {$line['name']}. 품절이거나 이미 구매한 특가입니다 (1인 1개).");
            }
        }
        unset($line);

        $shares  = self::splitPoints($points, array_column($lines, 'line_total'));
        $orderNo = 'BM' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $paid    = $total - $points;
        $tid     = $this->gateway->prepare($orderNo, $paid);
        $now     = date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            $this->db->table('orders')->insert([
                'order_no' => $orderNo, 'member_id' => $memberId, 'order_key' => $orderKey,
                'items_total' => $total, 'points_used' => $points, 'paid_total' => $paid,
                'receiver_name' => $receiver['name'], 'receiver_phone' => $receiver['phone'], 'address' => $receiver['address'],
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $orderId = (int) $this->db->insertID();

            foreach ($lines as $i => $line) {
                $this->db->table('order_items')->insert([
                    'order_id' => $orderId, 'product_id' => $line['product_id'],
                    'product_name' => $line['name'], 'unit_price' => $line['unit_price'], 'quantity' => $line['quantity'],
                    'reservation_id' => $line['reservation_id'], 'line_total' => $line['line_total'],
                    'points_used' => $shares[$i], 'paid_amount' => $line['line_total'] - $shares[$i],
                    'status' => OrderStatus::PENDING_PAYMENT, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $this->db->table('payments')->insert([
                'order_id' => $orderId, 'provider' => 'mock', 'tid' => $tid, 'amount' => $paid,
                'status' => 'ready', 'created_at' => $now, 'updated_at' => $now,
            ]);

            $this->db->transCommit();

            return $orderNo;
        } catch (DatabaseException $e) {
            $this->db->transRollback();
            // 1062 = 유일 제약 위반: 같은 주문 키로 동시에 들어온 다른 요청이 먼저 만들었다. 그 주문을 돌려준다
            if ($e->getCode() === 1062 && ($first = $this->orderNoByKey($memberId, $orderKey)) !== null) {
                return $first;
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /**
     * 장바구니 줄과 그 줄의 판매 가격·주문할 수 없는 이유. 장바구니 화면·주문서·placeOrder가 같이 쓴다 (판단은 여기 한 곳, 10단계 Task 2).
     * 순서: 최근에 담은 것부터.
     *
     * 살 수 있는 수량(available)은 products.stock만 보면 안 된다: 주문서를 열면 내 몫이 stock에서 빠지므로,
     * 내가 잡아 둔 수량을 더해야 주문서를 새로고침하거나 장바구니로 돌아왔을 때 내 상품이 품절로 보이지 않는다.
     *
     * @param bool $onCartPage 장바구니 화면이면 true: "장바구니에서 수량을 줄여 주세요"에서 "장바구니에서"를 뺀다
     *
     * @return list<array{id: int, product_id: int, available: int, quantity: int, name: string, brand: string, price: string, stock: string,
     *     status: string, category_slug: string, unit_price: int, deal: array{id: int, price: int, ends_at: string}|null, issue: string|null}>
     *     price = 정가(DB 값 그대로), unit_price = 지금 판매 가격(특가 중이면 특가), issue = null이면 주문할 수 있음
     */
    public function cartLines(int $memberId, bool $onCartPage = false): array
    {
        $lines = $this->db->table('cart_items ci')
            ->select('ci.id, ci.quantity, p.id AS product_id, p.name, p.brand, p.price, p.stock, p.status, c.slug AS category_slug')
            ->join('products p', 'p.id = ci.product_id')
            ->join('categories c', 'c.id = p.category_id')
            ->where('ci.member_id', $memberId)
            ->orderBy('ci.created_at', 'DESC')->orderBy('ci.id', 'DESC')
            ->get()->getResultArray();
        if ($lines === []) {
            return [];
        }

        $productIds = array_map('intval', array_column($lines, 'product_id'));
        $deals      = $this->deals->active($productIds);
        $bought     = $this->deals->purchasedBy($memberId, array_column($deals, 'id'));
        $held       = $this->reservations->reclaimable($memberId, $productIds);
        $where      = $onCartPage ? '' : '장바구니에서 ';

        foreach ($lines as &$line) {
            $line['id']         = (int) $line['id'];
            $line['product_id'] = (int) $line['product_id'];
            $line['quantity']   = (int) $line['quantity'];
            $line['available']  = (int) $line['stock'] + ($held[$line['product_id']] ?? 0);
            $line['deal']       = $deals[$line['product_id']] ?? null;
            $line['unit_price'] = $line['deal']['price'] ?? (int) $line['price'];
            $line['issue']      = match (true) {
                $line['status'] !== 'on_sale' => '판매 중지된 상품입니다. 장바구니에서 빼 주세요.',
                $line['deal'] !== null && in_array($line['deal']['id'], $bought, true) => '이미 구매한 특가 상품입니다 (1인 1개). 장바구니에서 빼 주세요.',
                $line['deal'] !== null && $line['quantity'] > SpecialDeals::MAX_PER_MEMBER => "특가 상품은 1인 1개만 살 수 있습니다. {$where}수량을 1개로 바꿔 주세요.",
                $line['available'] <= 0       => '품절된 상품입니다.',
                $line['quantity'] > $line['available'] => "재고가 {$line['available']}개 남았습니다. {$where}수량을 줄여 주세요.",
                default                       => null,
            };
        }
        unset($line);

        return $lines;
    }

    /**
     * 결제 승인. 고객이 모의 결제창에서 "결제"를 눌렀을 때.
     *
     * @return string 결제 상태: approved | failed | processing(다른 요청이 처리 중이거나, 망취소를 못 해 정리 명령을 기다림)
     *
     * @throws PageNotFoundException 없는 주문이거나 남의 주문
     */
    public function approve(int $memberId, string $orderNo, ?string $visitorId = null): string
    {
        $order   = $this->findOrder($memberId, $orderNo);
        $payment = $this->paymentOf((int) $order['id']);

        // 승인 요청은 한 건만 통과: ready → processing에 성공한 요청만 아래로 내려간다 (연타·새로고침·동시 요청)
        $this->db->table('payments')->where('id', $payment['id'])->where('status', 'ready')
            ->update(['status' => 'processing', 'updated_at' => date('Y-m-d H:i:s')]);
        if ($this->db->affectedRows() !== 1) {
            return $this->paymentOf((int) $order['id'])['status'];
        }

        if ($order['created_at'] <= date('Y-m-d H:i:s', time() - self::PAYMENT_TTL_SECONDS)) {
            $reason = '결제 시간이 지났습니다. 장바구니에서 다시 주문해 주세요.';

            return $this->failPayment($order, (int) $payment['id'], 'processing', $reason, 'system', null);
        }

        $items = $this->db->table('order_items')->where('order_id', $order['id'])->orderBy('id')->get()->getResultArray();

        // 두 탭 구매(Task 6 측정에서 발견, Task 7): 같은 선점을 다른 주문이 이미 확정했으면 PG 승인 전에 거절한다.
        // 고객에게 "승인 → 취소" 문자가 가지 않게. 읽기 검사라 두 탭이 같은 순간 승인하면 통과할 수 있는데,
        // 그때는 아래 consume()이 막고 망취소한다 (최종 보장은 그대로 조건부 UPDATE)
        $reservationIds = array_filter(array_column($items, 'reservation_id'));
        if ($reservationIds !== [] && $this->db->table('stock_reservations')->whereIn('id', $reservationIds)
            ->where('status', 'consumed')->where('order_id !=', $order['id'])->countAllResults() > 0) {
            $reason = '같은 상품을 다른 주문에서 이미 결제했습니다. 주문 내역을 확인해 주세요.';

            return $this->failPayment($order, (int) $payment['id'], 'processing', $reason, 'system', null);
        }

        try {
            $this->gateway->approve($payment['tid'], (int) $payment['amount']);
        } catch (PaymentDeclined $e) {
            // 거절: 돈이 빠져나가지 않았으니 취소 기록 없이 실패 처리만
            return $this->failPayment($order, (int) $payment['id'], 'processing', $e->getMessage(), 'system', null);
        } catch (\Throwable $e) {
            // 응답 시간 초과 같은 오류: 승인됐는지 알 수 없다. 돈이 나갔을 수 있으니 망취소한다
            log_message('error', "결제 승인 결과를 모름, 망취소함 (주문 {$orderNo}): {$e->getMessage()}");

            return $this->cancelUnfinished($order, '결제 대행사의 응답을 받지 못해 결제를 취소했습니다. 장바구니에서 다시 주문해 주세요.');
        }

        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            // 결제 줄을 먼저 바꾼다: 정리 명령(cancelUnfinished)과 같은 순서로 잠가야 서로 기다리다 막히지(교착) 않는다.
            // 그사이 정리 명령이 취소했으면 여기서 0줄이라 아래 catch로 간다
            $this->db->table('payments')->where('id', $payment['id'])->where('status', 'processing')
                ->update(['status' => 'approved', 'approved_at' => $now, 'updated_at' => $now]);
            if ($this->db->affectedRows() !== 1) {
                throw new RuntimeException('승인을 기다리는 사이 결제가 이미 끝났습니다.');
            }

            foreach ($items as $item) {
                // 선점이 만료로 풀렸어도 재고가 남아 있으면 다시 잡아 확정한다. 재고가 없으면 여기서 실패
                if ($item['reservation_id'] === null || ! $this->reservations->consume((int) $item['reservation_id'], (int) $order['id'])) {
                    throw new RuntimeException("재고 확정 실패: 주문 상품 {$item['id']}");
                }
            }
            if ((int) $order['points_used'] > 0) {
                $this->points->use($memberId, (int) $order['points_used'], (int) $order['id']);   // 그사이 잔액이 줄었으면 예외
            }
            foreach ($items as $item) {
                OrderStatus::transition($this->db, (int) $item['id'], OrderStatus::PENDING_PAYMENT, OrderStatus::PAID, 'member', $memberId);
            }
            // 산 상품만 장바구니에서 뺀다 (주문 뒤에 새로 담은 상품은 남긴다)
            $this->db->table('cart_items')->where('member_id', $memberId)
                ->whereIn('product_id', array_column($items, 'product_id'))->delete();

            $this->db->transCommit();

            // 6단계 Task 1: 커밋된 승인만 이벤트로 (롤백·망취소·이미 승인된 결제를 다시 누른 요청은 여기까지 오지 않는다)
            if ($visitorId !== null) {
                $this->events->record('payment_approved', $visitorId, $memberId, ['order_id' => (int) $order['id']]);
            }

            return 'approved';
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('error', "결제 승인 후 처리 실패, 망취소함 (주문 {$orderNo}): {$e->getMessage()}");

            return $this->cancelUnfinished($order, '주문 처리 중 문제가 생겨 결제를 취소했습니다. 재고나 적립금을 확인한 뒤 다시 주문해 주세요.');
        }
    }

    /**
     * "승인 중"에 멈춘 결제를 망취소하고 실패로 끝낸다 (14단계, spark payments:recover).
     * 멈추는 경우: 승인을 처리하던 서버가 꺼졌거나, PG 오류 뒤 망취소까지 실패했다.
     *
     * 결제가 많아도 (status, approved_at) 인덱스로 "승인 중"인 줄만 읽는다 (평소 0줄)
     *
     * @return int 이번에 마무리한 결제 수 (이번에도 취소하지 못한 결제는 남겨 두고 다음 실행 때 다시 한다)
     */
    public function recoverStuckPayments(): int
    {
        $orders = $this->db->table('payments p')->select('o.*')->join('orders o', 'o.id = p.order_id')
            ->where('p.status', 'processing')
            ->where('p.updated_at <=', date('Y-m-d H:i:s', time() - self::STUCK_SECONDS))
            ->orderBy('p.id')->get()->getResultArray();

        $recovered = 0;
        foreach ($orders as $order) {
            if ($this->cancelUnfinished($order, '결제가 끝까지 처리되지 않아 취소했습니다. 장바구니에서 다시 주문해 주세요.') === 'failed') {
                $recovered++;
            }
        }

        return $recovered;
    }

    /**
     * 결제창에서 실패 (잔액 부족 흉내, 결제 포기). 주문 상품은 취소, 재고는 반환. 적립금은 아직 쓰지 않았으니 그대로.
     *
     * @return string 결제 상태: failed, 이미 승인·처리 중이면 그 상태 (늦게 도착한 실패 요청은 아무것도 바꾸지 않는다)
     *
     * @throws PageNotFoundException 없는 주문이거나 남의 주문
     */
    public function fail(int $memberId, string $orderNo, string $reason): string
    {
        $order = $this->findOrder($memberId, $orderNo);

        return $this->failPayment($order, (int) $this->paymentOf((int) $order['id'])['id'], 'ready', $reason, 'member', $memberId);
    }

    /**
     * 화면용 주문 조회: 주문 + items(주문 상품) + payment(결제).
     *
     * @throws PageNotFoundException 없는 주문이거나 남의 주문
     */
    public function order(int $memberId, string $orderNo): array
    {
        $order            = $this->findOrder($memberId, $orderNo);
        $order['items']   = $this->db->table('order_items')->where('order_id', $order['id'])->orderBy('id')->get()->getResultArray();
        $order['payment'] = $this->paymentOf((int) $order['id']);

        return $order;
    }

    /**
     * 적립금을 줄 금액 비율로 나눈다 (원 미만 버림, 남는 원은 마지막 줄).
     * 합계는 언제나 $points와 같고, 어느 줄도 그 줄 금액을 넘지 않는다 (실결제액이 음수가 되지 않게).
     *
     * 공개인 이유: 성능 측정용 생성기(Perf\DataGenerator)도 주문을 같은 규칙으로 나눠야 해서 (6단계 Task 2)
     *
     * @param list<int> $lineTotals
     * @return list<int>
     */
    public static function splitPoints(int $points, array $lineTotals): array
    {
        $total  = array_sum($lineTotals);
        $last   = count($lineTotals) - 1;
        $shares = [];
        foreach ($lineTotals as $i => $lineTotal) {
            $shares[$i] = $i === $last ? $points - array_sum($shares) : intdiv($points * $lineTotal, $total);
        }

        // 적립금이 합계에 가까우면 버린 원이 쌓여 마지막 줄 몫이 그 줄 금액을 넘을 수 있다 → 넘친 만큼 앞줄의 남는 칸으로 옮긴다
        $over = $shares[$last] - $lineTotals[$last];
        for ($i = 0; $over > 0 && $i < $last; $i++) {
            $move = min($over, $lineTotals[$i] - $shares[$i]);
            $shares[$i]    += $move;
            $shares[$last] -= $move;
            $over          -= $move;
        }

        return $shares;
    }

    /**
     * 망취소: 승인됐거나 승인됐을지 모르는 결제를 PG에 전액 취소 요청하고, 기록을 남기고, 실패로 끝낸다.
     *
     * 결제 줄을 잠그고 "아직 승인 중"인지 다시 본다 → 승인 요청과 정리 명령이 겹쳐도 한쪽만 처리한다.
     * PG 취소가 실패하면 아무것도 바꾸지 않고 "승인 중"으로 남긴다: 돈이 나갔을 수 있는데 실패로 끝내면 아무도 다시 취소하지 않는다.
     *
     * @return string 결제 상태: failed, 취소하지 못했으면 processing, 이미 끝난 결제면 그 상태
     */
    private function cancelUnfinished(array $order, string $reason): string
    {
        $payments = $this->db->prefixTable('payments');

        $this->db->transBegin();
        try {
            $payment = $this->db->query("SELECT * FROM {$payments} WHERE order_id = ? FOR UPDATE", [$order['id']])->getRowArray();
            if ($payment['status'] !== 'processing') {
                $this->db->transRollback();

                return $payment['status'];
            }

            $this->gateway->cancel($payment['tid'], (int) $payment['amount'], $reason);
            $this->db->table('payment_cancels')->insert([
                'payment_id' => $payment['id'], 'amount' => $payment['amount'], 'reason' => $reason, 'created_at' => date('Y-m-d H:i:s'),
            ]);
            $status = $this->failPayment($order, (int) $payment['id'], 'processing', $reason, 'system', null);

            $this->db->transCommit();

            return $status;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            log_message('critical', "망취소 실패, 정리 명령이 다시 시도함 (주문 {$order['order_no']}): {$e->getMessage()}");

            return 'processing';
        }
    }

    /**
     * 결제를 실패로 끝낸다: 결제 실패(이유) + 주문 상품 취소 + 선점 해제를 한 트랜잭션으로.
     * 결제가 $from 상태일 때만 바꾼다. 아니면(이미 승인·실패) 아무것도 바꾸지 않고 지금 상태를 돌려준다.
     */
    private function failPayment(array $order, int $paymentId, string $from, string $reason, string $actorType, ?int $actorId): string
    {
        $now = date('Y-m-d H:i:s');

        $this->db->transBegin();
        try {
            $this->db->table('payments')->where('id', $paymentId)->where('status', $from)
                ->update(['status' => 'failed', 'fail_reason' => mb_substr($reason, 0, 200), 'updated_at' => $now]);
            if ($this->db->affectedRows() !== 1) {
                $this->db->transRollback();

                return $this->paymentOf((int) $order['id'])['status'];
            }

            $items = $this->db->table('order_items')->where('order_id', $order['id'])
                ->where('status', OrderStatus::PENDING_PAYMENT)->get()->getResultArray();
            foreach ($items as $item) {
                OrderStatus::transition($this->db, (int) $item['id'], OrderStatus::PENDING_PAYMENT, OrderStatus::CANCELLED, $actorType, $actorId);
                if ($item['reservation_id'] !== null) {
                    $this->reservations->release((int) $item['reservation_id']);   // 이미 풀린 선점이면 아무 일도 없다
                }
            }

            $this->db->transCommit();

            return 'failed';
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    /** 내 주문만 찾는다. 남의 주문 번호는 "없는 주문"과 똑같이 404 (주문이 있다는 사실도 알려 주지 않는다) */
    private function findOrder(int $memberId, string $orderNo): array
    {
        $order = $this->db->table('orders')->where('order_no', $orderNo)->where('member_id', $memberId)->get()->getRowArray();

        return $order ?? throw PageNotFoundException::forPageNotFound();
    }

    private function paymentOf(int $orderId): array
    {
        return $this->db->table('payments')->where('order_id', $orderId)->get()->getRowArray()
            ?? throw new RuntimeException("결제가 없는 주문입니다: {$orderId}");
    }

    private function orderNoByKey(int $memberId, string $orderKey): ?string
    {
        $row = $this->db->table('orders')->select('order_no')
            ->where('order_key', $orderKey)->where('member_id', $memberId)->get()->getRow();

        return $row?->order_no;
    }
}
