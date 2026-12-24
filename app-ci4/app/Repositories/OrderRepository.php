<?php

namespace App\Repositories;

use App\Libraries\Like;
use App\Services\OrderStatus;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * 화면에 보여 줄 주문 읽기 (13단계 Task 1). 사용: service('orderRepository')
 *
 * Repository = 화면이 읽는 조회만 모은 클래스. 컨트롤러는 "무엇이 필요한가"만 말하고, 어느 표를 어떻게 읽는지는 여기만 안다.
 * - 읽기만 한다. 상태 변경·취소·환불은 규칙과 트랜잭션이 있는 OrderStatus·OrderCancellation이 한다
 * - 없는 것은 null로 알린다. 404로 바꾸는 일은 컨트롤러가 한다
 * - 개인정보를 가리지 않는다. 누가 보는지는 컨트롤러만 안다
 *
 * 관리자 검색의 속도 (6단계 Task 5, docs/results/2026-12-performance.md): 조건에 맞는 주문 번호(id)만 인덱스에서 먼저 찾고(ids),
 * 보여 줄 주문만 자세히 읽는다(summaries). 뒤쪽 페이지도 건너뛰는 주문의 본문을 읽지 않는다.
 */
final class OrderRepository
{
    /** 상태 검색의 묶음 선택지 "배송 대기": 첫 화면 "배송을 시작할 주문 상품"과 같은 기준 */
    public const AWAITING = 'awaiting';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    // ----- 관리자 목록·엑셀 -----

    /**
     * 조건에 맞는 주문 번호(id), 새 주문부터 (같은 초에 들어온 주문은 id가 큰 것부터)
     *
     * @param array{from: string, to: string, status: string, order_no: string, email: string, product: string, whole_email?: bool} $filters
     *        빈 글자 = 조건 없음, 날짜는 YYYY-MM-DD. email은 앞부분, whole_email이면 전체가 같을 때만(이메일을 가려서 보는 역할)
     * @return list<int>
     */
    public function ids(array $filters, int $limit, int $offset = 0): array
    {
        $result = $this->search($filters)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit($limit, $offset)->get();
        $ids    = [];
        while ($row = $result->getUnbufferedRow('array')) {   // 한 줄씩: 엑셀은 10만 줄이라 배열로 한꺼번에 만들지 않는다
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /** 조건에 맞는 주문 수 ($filters는 ids()와 같다) */
    public function count(array $filters): int
    {
        return (int) $this->search($filters)->countAllResults();
    }

    /**
     * 고른 주문들의 내용, 회원 이메일·이름, 상품 요약(withItems). 순서는 ids()와 같다
     *
     * @param list<int> $ids
     */
    public function summaries(array $ids): array
    {
        return $ids === [] ? [] : $this->withItems($this->db->table('orders o')
            ->select('o.*, m.email, m.name AS member_name')
            ->join('members m', 'm.id = o.member_id')
            ->whereIn('o.id', $ids)
            ->orderBy('o.created_at', 'DESC')->orderBy('o.id', 'DESC')
            ->get()->getResultArray());
    }

    // ----- 관리자 일괄 진행 -----

    /**
     * 주문 id → 주문 번호 (결과 안내에 쓴다)
     *
     * @param list<int> $orderIds
     * @return array<int, string>
     */
    public function numbers(array $orderIds): array
    {
        return $orderIds === [] ? [] : array_column(
            $this->db->table('orders')->select('id, order_no')->whereIn('id', $orderIds)->get()->getResultArray(),
            'order_no',
            'id',
        );
    }

    /**
     * 고른 주문들에서 지금 $status 단계인 주문 상품
     *
     * @param list<int> $orderIds
     * @return list<array> id, order_id, product_name
     */
    public function itemsIn(array $orderIds, string $status): array
    {
        return $orderIds === [] ? [] : $this->db->table('order_items')->select('id, order_id, product_name')
            ->whereIn('order_id', $orderIds)->where('status', $status)->orderBy('id')->get()->getResultArray();
    }

    // ----- 관리자 상세 -----

    /** 주문 + 회원 이메일·이름. 없으면 null */
    public function find(string $orderNo): ?array
    {
        return $this->db->table('orders o')
            ->select('o.*, m.email, m.name AS member_name')
            ->join('members m', 'm.id = o.member_id')
            ->where('o.order_no', $orderNo)
            ->get()->getRowArray();
    }

    /** 주문 상품 전부 (담은 순서) */
    public function items(int $orderId): array
    {
        return $this->db->table('order_items')->where('order_id', $orderId)->orderBy('id')->get()->getResultArray();
    }

    /** 그 주문 번호 아래에 있는 주문 상품. 다른 주문의 상품 번호를 섞어 보내면 null */
    public function item(string $orderNo, int $itemId): ?array
    {
        return $this->db->table('order_items oi')->select('oi.*')
            ->join('orders o', 'o.id = oi.order_id')
            ->where(['oi.id' => $itemId, 'o.order_no' => $orderNo])
            ->get()->getRowArray();
    }

    /**
     * 주문 상품마다 상태가 언제, 어떻게, 누구 때문에 바뀌었나 (오래된 것부터)
     *
     * @param list<int|string> $itemIds
     * @return array<int, list<array{at: string, change: string, actor: string}>> 주문 상품 번호 → 이력
     */
    public function history(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }
        $rows = $this->db->table('order_item_status_logs')
            ->whereIn('order_item_id', $itemIds)
            ->orderBy('id')
            ->get()->getResultArray();
        // "누가"의 관리자 이름. 이력에 나온 관리자만 읽는다
        $adminIds   = array_unique(array_column(array_filter($rows, static fn (array $row): bool => $row['actor_type'] === 'admin'), 'actor_id'));
        $adminNames = $adminIds === [] ? [] : array_column(
            $this->db->table('admins')->select('id, name')->whereIn('id', $adminIds)->get()->getResultArray(),
            'name',
            'id',
        );

        $history = [];
        foreach ($rows as $row) {
            $history[(int) $row['order_item_id']][] = [
                'at'     => substr($row['created_at'], 0, 16),
                'change' => ($row['from_status'] === null ? '' : OrderStatus::label($row['from_status']) . ' → ') . OrderStatus::label($row['to_status']),
                'actor'  => match ($row['actor_type']) {
                    'member' => '고객',
                    'system' => '시스템',
                    default  => $adminNames[$row['actor_id']] ?? '관리자 #' . $row['actor_id'],
                },
            ];
        }

        return $history;
    }

    /** 주문의 결제. 없으면 null */
    public function payment(int $orderId): ?array
    {
        return $this->db->table('payments')->where('order_id', $orderId)->get()->getRowArray();
    }

    /** 결제의 취소·환불 기록 전부 + 상품 이름과 지금 상태(취소인지 환불인지 화면에 구분) */
    public function cancels(int $paymentId): array
    {
        return $this->db->table('payment_cancels c')
            ->select('c.*, i.product_name, i.status AS item_status')
            ->join('order_items i', 'i.id = c.order_item_id', 'left')
            ->where('c.payment_id', $paymentId)
            ->orderBy('c.id')
            ->get()->getResultArray();
    }

    // ----- 고객 주문 내역·상세 -----

    /**
     * 내 주문 한 쪽, 새 주문부터. 결제가 승인된 주문만: 결제 실패·포기한 시도는 그 자리의 결과 화면에서 이미 봤다
     *
     * @return array{total: int, rows: list<array>}
     */
    public function approved(int $memberId, int $limit, int $offset): array
    {
        $approved = fn (): BaseBuilder => $this->db->table('orders o')->join('payments p', 'p.order_id = o.id')
            ->where('o.member_id', $memberId)->where('p.status', 'approved');

        return [
            'total' => (int) $approved()->countAllResults(),
            'rows'  => $this->withItems($approved()->select('o.id, o.order_no, o.paid_total, o.created_at')
                ->orderBy('o.id', 'DESC')->limit($limit, $offset)->get()->getResultArray()),
        ];
    }

    /**
     * 주문 상품 번호 → 그 줄의 취소 기록 (망취소는 줄이 없어 빠진다)
     *
     * @return array<int, array>
     */
    public function cancelsByItem(int $paymentId): array
    {
        return array_column(
            $this->db->table('payment_cancels')->where('payment_id', $paymentId)->where('order_item_id IS NOT NULL')
                ->get()->getResultArray(),
            null,
            'order_item_id',
        );
    }

    /**
     * 주문 상품들 중 리뷰를 이미 쓴 것의 번호
     *
     * @param list<int|string> $itemIds
     * @return list<string>
     */
    public function reviewedItemIds(array $itemIds): array
    {
        return $itemIds === [] ? [] : array_column(
            $this->db->table('reviews')->select('order_item_id')->whereIn('order_item_id', $itemIds)->get()->getResultArray(),
            'order_item_id',
        );
    }

    /** 이 주문 상품을 구매 확정하며 받은 적립금 (없으면 0) */
    public function earnedPoints(int $memberId, int $itemId): int
    {
        $row = $this->db->table('point_entries')->select('amount')
            ->where(['order_item_id' => $itemId, 'member_id' => $memberId, 'type' => 'earn'])->get()->getRow();

        return (int) ($row->amount ?? 0);
    }

    // ----- 안에서만 쓰는 것 -----

    /**
     * 검색 조건에 맞는 주문의 (created_at, id)만 고르는 쿼리 (목록·건수·엑셀 공용). 값은 전부 쿼리 빌더가 바인딩한다.
     *
     * 어느 표에서 시작하느냐가 속도를 정한다 (주문 100만 건에서 1년 + 구매확정 4초 → 1초 안, OrderRepositoryTest가 갈래를 지킴):
     * - 상태·상품명만 있으면 주문 상품 표에서. 기간과 조건이 한 인덱스에 다 있어(status_created_order, created_order_name) 본문을 안 읽는다.
     *   주문 상품의 created_at은 주문과 늘 같은 값이다 (Checkout::placeOrder가 같은 시각으로 넣음, CheckoutServiceTest가 지킴)
     * - 주문 번호·이메일이 있으면 주문 표에서. 그 조건이 주문을 몇 건으로 줄여 준다. 회원 표는 이메일로 찾을 때만 읽는다
     */
    private function search(array $f): BaseBuilder
    {
        $from     = $f['from'] . ' 00:00:00';
        $until    = (new DateTimeImmutable($f['to']))->modify('+1 day')->format('Y-m-d 00:00:00');   // 끝 날짜 하루 전체 포함
        $statuses = match ($f['status']) {
            ''             => [],
            self::AWAITING => [OrderStatus::PAID, OrderStatus::PREPARING],
            default        => [$f['status']],
        };
        $product = Like::literal($f['product']);   // 검색어의 %·_는 글자 그대로
        // 주문 상품 중 하나라도 맞으면 그 주문을 보인다. 상태와 상품명은 서로 다른 줄이 맞아도 된다
        $withStatus  = static fn (BaseBuilder $sub): BaseBuilder => $sub->select('order_id')->from('order_items')->whereIn('status', $statuses);
        $withProduct = static fn (BaseBuilder $sub): BaseBuilder => $sub->select('order_id')->from('order_items')->like('product_name', $product);

        if ($f['order_no'] === '' && $f['email'] === '' && ($statuses !== [] || $product !== '')) {
            $builder = $this->db->table('order_items t')->select('t.created_at, t.order_id AS id')
                ->groupBy('t.created_at, t.order_id');   // 맞는 상품이 여러 줄이어도 주문은 한 번
            if ($product !== '') {
                // shortcut: 중간 글자 일치라 기간 안의 상품명을 모두 견준다(1년 95만 줄 0.4초). 더 커지면 전문 검색으로
                $builder->like('t.product_name', $product);
                if ($statuses !== []) {
                    // 상태 쪽에도 기간을 걸면 읽을 줄이 절반이 된다. 구매확정만 예외: 주문 상품의 약 90%라 거의 안 줄고 더 느려진다(측정)
                    $builder->whereIn('t.order_id', $f['status'] === OrderStatus::CONFIRMED ? $withStatus
                        : static fn (BaseBuilder $sub): BaseBuilder => $withStatus($sub)->where('created_at >=', $from)->where('created_at <', $until));
                }
            } else {
                $builder->whereIn('t.status', $statuses);
            }
        } else {
            $builder = $this->db->table('orders t')->select('t.created_at, t.id');
            if ($f['order_no'] !== '') {
                $builder->like('t.order_no', Like::literal($f['order_no']), 'after');   // 앞부분 일치: UNIQUE 색인을 탄다
            }
            if ($f['email'] !== '') {
                // 어느 쪽이든 UNIQUE 색인 → 회원마다 member_created
                $builder->join('members m', 'm.id = t.member_id');
                ($f['whole_email'] ?? false) ? $builder->where('m.email', $f['email']) : $builder->like('m.email', Like::literal($f['email']), 'after');
            }
            if ($statuses !== []) {
                $builder->whereIn('t.id', $withStatus);
            }
            if ($product !== '') {
                $builder->whereIn('t.id', $withProduct);
            }
        }

        return $builder->where('t.created_at >=', $from)->where('t.created_at <', $until);
    }

    /**
     * 주문마다 상품 요약을 붙인다: title("RTX 4060 Ti 외 1건"), item_count, summary(OrderStatus::summarize), status_text.
     * 고객 주문 내역과 관리자 목록이 같은 함수를 써서 두 화면의 상태가 늘 같다.
     */
    private function withItems(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $items = $this->db->table('order_items')
            ->select('order_id, product_name, status')
            ->whereIn('order_id', array_column($orders, 'id'))
            ->orderBy('id')
            ->get()->getResultArray();
        $byOrder = [];
        foreach ($items as $item) {
            $byOrder[$item['order_id']][] = $item;
        }

        foreach ($orders as &$order) {
            $mine    = $byOrder[$order['id']] ?? [];
            $summary = OrderStatus::summarize(array_column($mine, 'status'));
            $order['title']       = ($mine[0]['product_name'] ?? '') . (count($mine) > 1 ? ' 외 ' . (count($mine) - 1) . '건' : '');
            $order['item_count']  = count($mine);
            $order['summary']     = $summary;
            $order['status_text'] = OrderStatus::label($summary['status']) . ($summary['partial_cancel'] ? ' (일부 취소)' : '');
        }
        unset($order);

        return $orders;
    }

    /** 배송을 시작해야 하는 주문 상품 수 (관리자 첫 화면). 상태 검색의 AWAITING과 같은 기준 */
    public function awaitingCount(): int
    {
        return (int) $this->db->table('order_items')->whereIn('status', [OrderStatus::PAID, OrderStatus::PREPARING])->countAllResults();
    }
}
