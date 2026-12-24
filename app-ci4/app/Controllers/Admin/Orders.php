<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Masking;
use App\Libraries\Pagination;
use App\Repositories\OrderRepository;
use App\Services\OrderStatus;
use App\Services\Spreadsheet\XlsxWriter;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\DownloadResponse;
use Config\AdminPermissions;
use DateTimeImmutable;

/**
 * 관리자 주문 조회와 엑셀 다운로드 (4단계 Task 3), 상태 진행·취소·환불 (Task 4).
 *
 * GET /admin/orders          목록 (admin:orders.view, 모든 역할). 기본 최근 30일, 새 주문부터 50건씩
 *     ?from=&to=&status=&order_no=&email=&product=&page=
 * GET /admin/orders/export   지금 검색 조건 그대로 xlsx (admin:orders.export, owner·operator)
 * GET /admin/orders/{번호}   상세: 주문 상품별 상태 이력(누가 바꿨나), 결제·취소 기록
 *
 * 처리 (Task 4, 전부 admin:orders.manage = owner·operator. POST는 전역 CSRF 필터가 먼저 검사):
 * POST /admin/orders/advance                         체크한 주문들에서 고른 단계인 상품만 한 칸 진행 (최대 100건)
 * POST /admin/orders/{번호}/items/{id}/advance        상품 한 줄 다음 단계로
 * POST /admin/orders/{번호}/items/{id}/cancel         관리자 취소 (사유 필수)
 * POST /admin/orders/{번호}/items/{id}/refund         환불 (사유 필수, restock=1이면 재고 되돌림)
 * 성공은 303 + 결과 안내(세션 admin_result, 한 번만 보임), 거절은 422 + 이유를 같은 화면에.
 * 규칙(어떤 상태에서 무엇을 할 수 있나)은 OrderStatus·OrderCancellation에만 있다. 여기서는 고르고 부르기만 한다.
 *
 * 개인정보: 엑셀 권한이 없는 역할(조회 전용)에게는 이메일·이름·전화·주소를 가려 보인다(Masking).
 * 기간은 최대 1년: 엑셀 한 번에 개인정보를 너무 많이 가져가지 않게, 그리고 한 번에 세는 주문이 너무 많아지지 않게.
 *
 * 주문을 읽는 쿼리는 OrderRepository에 있다 (13단계 Task 1). 여기서는 입력 정리, 개인정보 가리기, 안내 문구와 이동만 한다.
 */
class Orders extends BaseController
{
    /** 일괄·한 줄 진행의 단계 → 결과 문구 ("상품준비중으로 바꿨습니다"). 배송완료 → 구매 확정은 고객이 한다 */
    public const STEPS = [
        OrderStatus::PAID      => '상품준비중으로',
        OrderStatus::PREPARING => '배송중으로',
        OrderStatus::SHIPPING  => '배송완료로',
    ];

    private const PER_PAGE     = 50;
    private const DEFAULT_DAYS = 30;
    /** 엑셀 한 번의 최대 줄 수. 넘으면 기간을 줄이라고 안내한다 (파일이 너무 커지고 오래 걸림) */
    private const EXPORT_LIMIT = 100_000;
    /** 엑셀은 이만큼씩 읽어 쓴다: 전체를 한 번에 메모리에 올리지 않으려고 */
    private const EXPORT_CHUNK = 1_000;

    public function index(): string
    {
        return $this->listPage();
    }

    public function show(string $orderNo): string
    {
        return $this->detailPage($orderNo);
    }

    /**
     * 체크한 주문들에서 고른 단계(from)인 주문 상품만 한 칸 진행한다.
     * 고른 단계 상품이 없는 주문, 그사이 다른 관리자가 바꾼 줄은 "건너뜀"으로 이유와 함께 알려 준다.
     */
    public function advance(): \CodeIgniter\HTTP\RedirectResponse|string
    {
        $from     = self::text($this->request->getPost('from'));
        $orderIds = array_values(array_unique(array_filter(array_map('intval', (array) $this->request->getPost('order_ids')), static fn (int $id): bool => $id > 0)));
        if (! isset(self::STEPS[$from])) {
            return $this->listRefused('진행할 단계를 고르세요.');
        }
        if ($orderIds === []) {
            return $this->listRefused('주문을 하나 이상 고르세요.');
        }

        $orders = service('orderRepository')->numbers($orderIds);
        $items  = service('orderRepository')->itemsIn($orderIds, $from);
        if (count($items) > OrderStatus::ADVANCE_LIMIT) {
            return $this->listRefused('한 번에 ' . OrderStatus::ADVANCE_LIMIT . '건까지 진행할 수 있습니다. 지금 고른 주문에는 '
                . OrderStatus::label($from) . '인 상품이 ' . count($items) . '건 있습니다. 주문을 나눠서 진행하세요.');
        }

        $result  = service('orders')->advanceByAdmin($this->adminId(), array_map('intval', array_column($items, 'id')), $from);
        $byId    = array_column($items, null, 'id');
        $details = [];
        foreach (array_diff(array_keys($orders), array_column($items, 'order_id')) as $orderId) {
            $details[] = "{$orders[$orderId]}: " . OrderStatus::label($from) . '인 상품이 없습니다.';
        }
        foreach ($result['skipped'] as $skip) {
            $item      = $byId[$skip['id']];
            $details[] = "{$orders[$item['order_id']]} {$item['product_name']}: {$skip['reason']}";
        }

        $message = count($result['changed']) . '건을 ' . self::STEPS[$from] . ' 바꿨습니다.' . ($details === [] ? '' : ' ' . count($details) . '건 건너뜀.');

        return $this->done($message, $details, $this->safeReturn(self::text($this->request->getPost('return'))));
    }

    /** 상품 한 줄 다음 단계로 (상세 화면). from = 화면을 열었을 때의 상태: 그사이 바뀌었으면 422 */
    public function advanceItem(string $orderNo, string $itemId): \CodeIgniter\HTTP\RedirectResponse|string
    {
        $item = $this->itemOf($orderNo, (int) $itemId);
        $from = self::text($this->request->getPost('from'));
        if (! isset(self::STEPS[$from])) {
            return $this->detailRefused($orderNo, '다음 단계로 진행할 수 없는 상태입니다.');
        }

        $result = service('orders')->advanceByAdmin($this->adminId(), [(int) $item['id']], $from);
        if ($result['changed'] === []) {
            return $this->detailRefused($orderNo, '주문 상태가 그사이 바뀌었습니다. 화면을 새로고침해 확인하세요.');
        }

        return $this->done("{$item['product_name']}: " . self::STEPS[$from] . ' 바꿨습니다.', [], '/admin/orders/' . $orderNo);
    }

    public function cancelItem(string $orderNo, string $itemId): \CodeIgniter\HTTP\RedirectResponse|string
    {
        $item = $this->itemOf($orderNo, (int) $itemId);
        try {
            $result = service('orders')->cancelByAdmin($this->adminId(), (int) $item['id'], self::text($this->request->getPost('reason')));
        } catch (\App\Services\OrderActionRejected $e) {
            return $this->detailRefused($orderNo, $e->getMessage());
        }

        return $this->done("{$item['product_name']}: 취소하고 " . number_format($result['refunded']) . '원을 환불했습니다.', [], '/admin/orders/' . $orderNo);
    }

    public function refundItem(string $orderNo, string $itemId): \CodeIgniter\HTTP\RedirectResponse|string
    {
        $item    = $this->itemOf($orderNo, (int) $itemId);
        $restock = $this->request->getPost('restock') === '1';
        try {
            $result = service('orders')->refundByAdmin($this->adminId(), (int) $item['id'], self::text($this->request->getPost('reason')), $restock);
        } catch (\App\Services\OrderActionRejected $e) {
            return $this->detailRefused($orderNo, $e->getMessage());
        }
        // 선점 기록이 없는 옛 주문은 되돌릴 재고 기록이 없다 (OrderCancellation::reverse와 같은 조건)
        $stock = $restock && $item['reservation_id'] !== null ? " 재고 {$item['quantity']}개를 되돌렸습니다." : ' 재고는 그대로입니다.';

        return $this->done("{$item['product_name']}: " . number_format($result['refunded']) . '원을 환불했습니다.' . $stock, [], '/admin/orders/' . $orderNo);
    }

    /** 주문 번호 아래에 있는 주문 상품. 아니면 404 (다른 주문의 상품 번호를 섞어 보내도 처리하지 않는다) */
    private function itemOf(string $orderNo, int $itemId): array
    {
        return service('orderRepository')->item($orderNo, $itemId) ?? throw PageNotFoundException::forPageNotFound();
    }

    private function adminId(): int
    {
        return (int) service('adminAuth')->current()['id'];
    }

    /** 성공: 결과 안내를 다음 화면 한 번만 보이게 넣고 303 (새로고침해도 POST가 다시 가지 않게) */
    private function done(string $message, array $details, string $to): \CodeIgniter\HTTP\RedirectResponse
    {
        session()->setFlashdata('admin_result', ['message' => $message, 'details' => $details]);

        return redirect()->to($to, 303);
    }

    private function listRefused(string $error): string
    {
        $this->response->setStatusCode(422);

        return $this->listPage($error);
    }

    private function detailRefused(string $orderNo, string $error): string
    {
        $this->response->setStatusCode(422);

        return $this->detailPage($orderNo, $error);
    }

    /** 돌아갈 주소는 주문 목록(검색 조건 포함)만. 그 밖(다른 사이트 등)은 목록 처음으로 */
    private function safeReturn(string $return): string
    {
        return preg_match('#^/admin/orders(\?[^\s\\\\]*)?$#', $return) === 1 ? $return : '/admin/orders';
    }

    private function detailPage(string $orderNo, ?string $error = null): string
    {
        $orders = service('orderRepository');
        $order  = $orders->find($orderNo) ?? throw PageNotFoundException::forPageNotFound();
        $items  = $orders->items((int) $order['id']);

        $history = $orders->history(array_column($items, 'id'));
        foreach ($items as &$item) {
            $item['history'] = $history[(int) $item['id']] ?? [];
        }
        unset($item);

        $payment = $orders->payment((int) $order['id']);
        $cancels = $payment === null ? [] : $orders->cancels((int) $payment['id']);

        $admin = service('adminAuth')->current();

        return view('admin/orders/show', [
            'pageTitle' => '주문 ' . $order['order_no'],
            'admin'     => $admin,
            'order'     => $this->protect($order, $admin['role']),
            'summary'   => OrderStatus::summarize(array_column($items, 'status')),
            'items'     => $items,
            'payment'   => $payment,
            'cancels'   => $cancels,
            'masked'    => ! AdminPermissions::allows($admin['role'], 'orders.export'),
            'canManage' => AdminPermissions::allows($admin['role'], 'orders.manage'),
            'steps'     => self::STEPS,
            'error'     => $error,
            'result'    => session('admin_result'),
        ]);
    }

    /**
     * 목록과 같은 조건의 주문을 xlsx로 내려준다. 한 주문 = 한 줄.
     * 개인정보를 통째로 가져가는 일이라 "누가, 어떤 조건으로, 몇 줄"을 작업 로그에 남긴다(파일이 만들어진 뒤).
     */
    public function export(): DownloadResponse|string
    {
        $filters = $this->filters();
        $orders  = service('orderRepository');
        $total   = $orders->count($filters['values']);
        if ($total > self::EXPORT_LIMIT) {
            $this->response->setStatusCode(422);

            return $this->listPage('한 번에 ' . number_format(self::EXPORT_LIMIT) . '줄까지 내려받을 수 있습니다. 지금 조건은 '
                . number_format($total) . '줄입니다. 기간을 줄여 주세요.');
        }

        $path   = tempnam(sys_get_temp_dir(), 'orders-');
        $writer = new XlsxWriter($path);
        register_shutdown_function($writer->discard(...));   // 응답을 보낸 뒤 지운다. 쓰다가 멈춰도 개인정보 파일·조각이 남지 않게
        $writer->addRow(['주문 번호', '주문 일시', '회원 이메일', '회원 이름', '상품', '상품 줄 수', '주문 상태',
            '상품 합계', '적립금 사용', '결제 금액', '받는 사람', '연락처', '주소']);

        // 번호는 한 번에 찾고(최대 10만 개의 정수라 가볍다) 내용만 나눠 읽는다: 검색을 조각마다 되풀이하지 않는다.
        // 한도는 여기서도 건다: 위에서 센 뒤에 새 주문이 들어올 수 있다
        $rows = 0;
        foreach (array_chunk($orders->ids($filters['values'], self::EXPORT_LIMIT), self::EXPORT_CHUNK) as $ids) {
            foreach ($orders->summaries($ids) as $order) {
                $writer->addRow([
                    $order['order_no'], $order['created_at'], $order['email'], $order['member_name'], $order['title'],
                    $order['item_count'], $order['status_text'], (int) $order['items_total'], (int) $order['points_used'],
                    (int) $order['paid_total'], $order['receiver_name'], $order['receiver_phone'], $order['address'],
                ]);
                $rows++;
            }
        }
        $writer->close();

        service('adminActivity')->recordAlone($this->adminId(), 'order.export', 'order', null, null, [
            'conditions' => $filters['text'],
            'rows'       => $rows,
        ]);

        // 임시 파일 이름에는 확장자가 없어 종류를 직접 적는다. 개인정보 파일이라 브라우저·중간 서버에 캐시하지 않게 한다
        return $this->response->download($path, null)
            ->setFileName('orders-' . date('Ymd-His') . '.xlsx')
            ->setContentType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', '')
            ->noCache();
    }

    /** 목록 화면 (검색·엑셀 거절 때 공용) */
    private function listPage(?string $error = null): string
    {
        $filters = $this->filters();
        $page    = Pagination::page($this->request->getGet('page'));

        $repository = service('orderRepository');
        $offset     = ($page - 1) * self::PER_PAGE;
        $ids        = $repository->ids($filters['values'], self::PER_PAGE, $offset);
        // 한 쪽이 덜 찼으면 여기가 마지막 쪽이라 전체 건수를 이미 안다. 아닐 때만 따로 센다(세는 쪽이 목록보다 오래 걸린다)
        $total = count($ids) < self::PER_PAGE && ($ids !== [] || $page === 1)
            ? $offset + count($ids)
            : $repository->count($filters['values']);

        $admin  = service('adminAuth')->current();
        $orders = array_map(fn (array $o): array => $this->protect($o, $admin['role']), $repository->summaries($ids));

        return view('admin/orders/index', [
            'pageTitle' => '주문',
            'admin'     => $admin,
            'orders'    => $orders,
            'filters'   => $filters['values'],
            'clamped'   => $filters['clamped'],
            'statuses'  => [OrderRepository::AWAITING => '배송 대기 (결제완료·상품준비중)']
                + array_combine(OrderStatus::ALL, array_map(OrderStatus::label(...), OrderStatus::ALL)),
            'canExport' => AdminPermissions::allows($admin['role'], 'orders.export'),
            'canManage' => AdminPermissions::allows($admin['role'], 'orders.manage'),
            'steps'     => self::STEPS,
            'result'    => session('admin_result'),
            'error'     => $error,
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /**
     * 주소의 검색 조건을 읽어 정리한다. 모르는 상태·틀린 날짜는 버리고, 기간이 1년을 넘으면 시작일을 당긴다.
     *
     * @return array{values: array{from: string, to: string, status: string, order_no: string, email: string, product: string, whole_email: bool}, clamped: bool, text: string}
     */
    private function filters(): array
    {
        $today   = new DateTimeImmutable('today');
        $to      = self::date(self::text($this->request->getGet('to'))) ?? $today;
        $from    = self::date(self::text($this->request->getGet('from'))) ?? $to->modify('-' . self::DEFAULT_DAYS . ' days');
        $oldest  = $to->modify('-1 year');
        $clamped = $from < $oldest;
        if ($clamped) {
            $from = $oldest;
        }
        $status = self::text($this->request->getGet('status'));
        $status = $status === OrderRepository::AWAITING || in_array($status, OrderStatus::ALL, true) ? $status : '';

        $values = [
            'from'     => $from->format('Y-m-d'),
            'to'       => $to->format('Y-m-d'),
            'status'   => $status,
            'order_no' => trim(self::text($this->request->getGet('order_no'))),
            'email'    => trim(self::text($this->request->getGet('email'))),
            'product'  => trim(self::text($this->request->getGet('product'))),
            // 이메일을 가려서 보는 역할은 전체를 적었을 때만 찾는다: 앞부분 검색으로 가린 글자를 알아낼 수 없게 (14단계)
            'whole_email' => ! AdminPermissions::allows(service('adminAuth')->current()['role'], 'orders.export'),
        ];

        // 작업 로그에 남길 사람 말 조건: "기간 2026-11-04 ~ 2026-12-04, 상태 배송중"
        $text = ["기간 {$values['from']} ~ {$values['to']}"];
        if ($status !== '') {
            $text[] = '상태 ' . ($status === OrderRepository::AWAITING ? '배송 대기' : OrderStatus::label($status));
        }
        foreach (['order_no' => '주문 번호', 'email' => '이메일', 'product' => '상품명'] as $key => $label) {
            if ($values[$key] !== '') {
                $text[] = "{$label} {$values[$key]}";
            }
        }

        return ['values' => $values, 'clamped' => $clamped, 'text' => implode(', ', $text)];
    }

    /** 엑셀 권한이 없는 역할이면 개인정보 칸을 가린 값으로 바꾼다 (화면용. DB 값은 그대로) */
    private function protect(array $order, string $role): array
    {
        if (AdminPermissions::allows($role, 'orders.export')) {
            return $order;
        }
        foreach (['email' => 'email', 'member_name' => 'name', 'receiver_name' => 'name', 'receiver_phone' => 'phone', 'address' => 'address'] as $key => $how) {
            if (isset($order[$key])) {
                $order[$key] = Masking::$how($order[$key]);
            }
        }

        return $order;
    }

    /** YYYY-MM-DD만 받는다. 형식이 틀리거나 없는 날짜(2월 30일 등)면 null → 기본값 */
    private static function date(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
