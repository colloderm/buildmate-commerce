<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Masking;
use App\Services\OrderStatus;
use App\Services\Spreadsheet\XlsxWriter;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\DownloadResponse;
use Config\AdminPermissions;
use DateTimeImmutable;

/**
 * 관리자 주문 조회와 엑셀 다운로드 (4단계 Task 3). 상태 변경·취소는 Task 4.
 *
 * GET /admin/orders          목록 (admin:orders.view, 모든 역할). 기본 최근 30일, 새 주문부터 50건씩
 *     ?from=&to=&status=&order_no=&email=&product=&page=
 * GET /admin/orders/export   지금 검색 조건 그대로 xlsx (admin:orders.export, owner·operator)
 * GET /admin/orders/{번호}   상세: 주문 상품별 상태 이력(누가 바꿨나), 결제·취소 기록
 *
 * 개인정보: 엑셀 권한이 없는 역할(조회 전용)에게는 이메일·이름·전화·주소를 가려 보인다(Masking).
 * 기간은 최대 1년: 엑셀 한 번에 개인정보를 너무 많이 가져가지 않게, 그리고 날짜 칸 색인 없는 지금 표에서 전체를 훑지 않게.
 * (orders.created_at 색인은 6단계 성능 측정에서 실제 쿼리를 보고 정한다)
 */
class Orders extends BaseController
{
    private const PER_PAGE     = 50;
    private const DEFAULT_DAYS = 30;
    /** 엑셀 한 번의 최대 줄 수. 넘으면 기간을 줄이라고 안내한다 (파일이 너무 커지고 오래 걸림) */
    private const EXPORT_LIMIT = 100_000;
    /** 엑셀은 이만큼씩 읽어 쓴다: 전체를 한 번에 메모리에 올리지 않으려고 */
    private const EXPORT_CHUNK = 1_000;

    /** 상태 검색의 묶음 선택지: 첫 화면 "배송을 시작할 주문 상품"과 같은 기준 */
    private const AWAITING = 'awaiting';

    public function index(): string
    {
        return $this->listPage();
    }

    public function show(string $orderNo): string
    {
        $db    = db_connect();
        $order = $db->table('orders o')
            ->select('o.*, m.email, m.name AS member_name')
            ->join('members m', 'm.id = o.member_id')
            ->where('o.order_no', $orderNo)
            ->get()->getRowArray();
        if ($order === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        $items = $db->table('order_items')->where('order_id', $order['id'])->orderBy('id')->get()->getResultArray();

        $history = $db->table('order_item_status_logs')
            ->whereIn('order_item_id', array_column($items, 'id'))
            ->orderBy('id')
            ->get()->getResultArray();
        // "누가"의 관리자 이름. 이력에 나온 관리자만 읽는다
        $adminIds   = array_unique(array_column(array_filter($history, static fn (array $h): bool => $h['actor_type'] === 'admin'), 'actor_id'));
        $adminNames = $adminIds === [] ? [] : array_column(
            $db->table('admins')->select('id, name')->whereIn('id', $adminIds)->get()->getResultArray(),
            'name',
            'id',
        );
        foreach ($items as &$item) {
            $item['history'] = [];
            foreach ($history as $h) {
                if ((int) $h['order_item_id'] !== (int) $item['id']) {
                    continue;
                }
                $item['history'][] = [
                    'at'     => substr($h['created_at'], 0, 16),
                    'change' => ($h['from_status'] === null ? '' : OrderStatus::label($h['from_status']) . ' → ') . OrderStatus::label($h['to_status']),
                    'actor'  => match ($h['actor_type']) {
                        'member' => '고객',
                        'system' => '시스템',
                        default  => $adminNames[$h['actor_id']] ?? '관리자 #' . $h['actor_id'],
                    },
                ];
            }
        }
        unset($item);

        $payment = $db->table('payments')->where('order_id', $order['id'])->get()->getRowArray();
        $cancels = $payment === null ? [] : $db->table('payment_cancels c')
            ->select('c.*, i.product_name')
            ->join('order_items i', 'i.id = c.order_item_id', 'left')
            ->where('c.payment_id', $payment['id'])
            ->orderBy('c.id')
            ->get()->getResultArray();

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
        ]);
    }

    /**
     * 목록과 같은 조건의 주문을 xlsx로 내려준다. 한 주문 = 한 줄.
     * 개인정보를 통째로 가져가는 일이라 "누가, 어떤 조건으로, 몇 줄"을 작업 로그에 남긴다(파일이 만들어진 뒤).
     */
    public function export(): DownloadResponse|string
    {
        $filters = $this->filters();
        $total   = $this->search($filters['values'])->countAllResults();
        if ($total > self::EXPORT_LIMIT) {
            $this->response->setStatusCode(422);

            return $this->listPage('한 번에 ' . number_format(self::EXPORT_LIMIT) . '줄까지 내려받을 수 있습니다. 지금 조건은 '
                . number_format($total) . '줄입니다. 기간을 줄여 주세요.');
        }

        $path   = tempnam(sys_get_temp_dir(), 'orders-');
        $writer = new XlsxWriter($path);
        $writer->addRow(['주문 번호', '주문 일시', '회원 이메일', '회원 이름', '상품', '상품 줄 수', '주문 상태',
            '상품 합계', '적립금 사용', '결제 금액', '받는 사람', '연락처', '주소']);

        // id 기준으로 끊어 읽기(키셋): OFFSET과 달리 뒤로 갈수록 느려지지 않는다
        $rows   = 0;
        $lastId = PHP_INT_MAX;
        do {
            $orders = $this->search($filters['values'])
                ->select('o.*, m.email, m.name AS member_name')
                ->where('o.id <', $lastId)
                ->orderBy('o.id', 'DESC')
                ->limit(self::EXPORT_CHUNK)
                ->get()->getResultArray();
            foreach ($this->withItems($orders) as $order) {
                $writer->addRow([
                    $order['order_no'], $order['created_at'], $order['email'], $order['member_name'], $order['title'],
                    $order['item_count'], $order['status_text'], (int) $order['items_total'], (int) $order['points_used'],
                    (int) $order['paid_total'], $order['receiver_name'], $order['receiver_phone'], $order['address'],
                ]);
                $rows++;
                $lastId = (int) $order['id'];
            }
        } while (count($orders) === self::EXPORT_CHUNK);
        $writer->close();
        register_shutdown_function(static fn () => @unlink($path));   // 응답을 다 보낸 뒤 임시 파일 삭제

        $db = db_connect();
        $db->transStart();   // AdminActivity::record는 트랜잭션 안에서만 쓴다 (다른 변경과 같은 규칙)
        service('adminActivity')->record((int) service('adminAuth')->current()['id'], 'order.export', 'order', null, null, [
            'conditions' => $filters['text'],
            'rows'       => $rows,
        ]);
        $db->transComplete();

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
        $page    = max(1, (int) $this->request->getGet('page'));

        $builder = $this->search($filters['values']);
        $total   = $builder->countAllResults(false);   // false: 조건을 지우지 않고 아래 목록 조회에 그대로 쓴다
        $orders  = $builder->select('o.*, m.email')
            ->orderBy('o.id', 'DESC')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)
            ->get()->getResultArray();

        $admin  = service('adminAuth')->current();
        $orders = array_map(fn (array $o): array => $this->protect($o, $admin['role']), $this->withItems($orders));

        return view('admin/orders/index', [
            'pageTitle' => '주문',
            'admin'     => $admin,
            'orders'    => $orders,
            'filters'   => $filters['values'],
            'clamped'   => $filters['clamped'],
            'statuses'  => [self::AWAITING => '배송 대기 (결제완료·상품준비중)']
                + array_combine(OrderStatus::ALL, array_map(OrderStatus::label(...), OrderStatus::ALL)),
            'canExport' => AdminPermissions::allows($admin['role'], 'orders.export'),
            'error'     => $error,
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /**
     * 주소의 검색 조건을 읽어 정리한다. 모르는 상태·틀린 날짜는 버리고, 기간이 1년을 넘으면 시작일을 당긴다.
     *
     * @return array{values: array<string, string>, clamped: bool, text: string}
     */
    private function filters(): array
    {
        $today   = new DateTimeImmutable('today');
        $to      = self::date((string) $this->request->getGet('to')) ?? $today;
        $from    = self::date((string) $this->request->getGet('from')) ?? $to->modify('-' . self::DEFAULT_DAYS . ' days');
        $oldest  = $to->modify('-1 year');
        $clamped = $from < $oldest;
        if ($clamped) {
            $from = $oldest;
        }
        $status = (string) $this->request->getGet('status');
        $status = $status === self::AWAITING || in_array($status, OrderStatus::ALL, true) ? $status : '';

        $values = [
            'from'     => $from->format('Y-m-d'),
            'to'       => $to->format('Y-m-d'),
            'status'   => $status,
            'order_no' => trim((string) $this->request->getGet('order_no')),
            'email'    => trim((string) $this->request->getGet('email')),
            'product'  => trim((string) $this->request->getGet('product')),
        ];

        // 작업 로그에 남길 사람 말 조건: "기간 2026-11-04 ~ 2026-12-04, 상태 배송중"
        $text = ["기간 {$values['from']} ~ {$values['to']}"];
        if ($status !== '') {
            $text[] = '상태 ' . ($status === self::AWAITING ? '배송 대기' : OrderStatus::label($status));
        }
        foreach (['order_no' => '주문 번호', 'email' => '이메일', 'product' => '상품명'] as $key => $label) {
            if ($values[$key] !== '') {
                $text[] = "{$label} {$values[$key]}";
            }
        }

        return ['values' => $values, 'clamped' => $clamped, 'text' => implode(', ', $text)];
    }

    /** 검색 조건을 건 주문 쿼리 (목록·건수·엑셀 공용). 값은 전부 쿼리 빌더가 바인딩한다 */
    private function search(array $f): BaseBuilder
    {
        $builder = db_connect()->table('orders o')
            ->join('members m', 'm.id = o.member_id')
            ->where('o.created_at >=', $f['from'] . ' 00:00:00')
            ->where('o.created_at <', (new DateTimeImmutable($f['to']))->modify('+1 day')->format('Y-m-d 00:00:00'));   // 끝 날짜 하루 전체 포함

        if ($f['status'] !== '') {
            $statuses = $f['status'] === self::AWAITING ? [OrderStatus::PAID, OrderStatus::PREPARING] : [$f['status']];
            // 주문 상품 중 하나라도 그 상태면 그 주문을 보인다 (상태는 주문 상품 단위)
            $builder->whereIn('o.id', static fn (BaseBuilder $sub): BaseBuilder => $sub->select('order_id')->from('order_items')->whereIn('status', $statuses));
        }
        if ($f['order_no'] !== '') {
            $builder->like('o.order_no', $f['order_no'], 'after');   // 앞부분 일치: UNIQUE 색인을 탄다
        }
        if ($f['email'] !== '') {
            $builder->like('m.email', $f['email'], 'after');         // 앞부분 일치: UNIQUE 색인을 탄다
        }
        if ($f['product'] !== '') {
            // shortcut: 상품명 중간 일치(LIKE '%…%')는 색인을 못 타 주문 상품을 전부 훑는다. 6단계 측정에서 느리면 전문 검색으로
            $builder->whereIn('o.id', static fn (BaseBuilder $sub): BaseBuilder => $sub->select('order_id')->from('order_items')->like('product_name', $f['product']));
        }

        return $builder;
    }

    /**
     * 주문마다 상품 요약을 붙인다: title("RTX 4060 Ti 외 1건"), item_count, summary(OrderStatus::summarize), status_text.
     * 고객 주문 내역(Controllers\Orders)과 같은 규칙이라 고객이 보는 상태와 관리자가 보는 상태가 같다.
     */
    private function withItems(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $items = db_connect()->table('order_items')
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
