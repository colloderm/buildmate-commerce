<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Pagination;
use App\Services\ProductCatalog;
use Config\AdminPermissions;
use DateTimeImmutable;

/**
 * 관리자 작업 로그 보기 (4단계 Task 2). 경로 필터: admin:logs.view (owner만). 읽기만 한다(지우기·고치기 없음).
 *
 * GET /admin/logs?from=YYYY-MM-DD&to=YYYY-MM-DD&admin=관리자번호&action=종류&page=N
 * 기본은 최근 30일, 새것부터 50건씩. 바뀐 칸은 "역할: 운영자 → 조회 전용"처럼 사람 말로 바꿔 보여 준다.
 */
class Logs extends BaseController
{
    private const PER_PAGE     = 50;
    private const DEFAULT_DAYS = 30;

    /** 로그 종류 → 화면 이름. 뒤 Task에서 종류가 생기면 여기에 더한다 (필터 선택 상자도 이 목록) */
    public const ACTIONS = [
        'admin.create'   => '계정 만들기',
        'admin.update'   => '계정 수정',
        'admin.password' => '비밀번호 변경',
        'order.export'   => '주문 엑셀 다운로드',   // Task 3
        'order_item.advance' => '주문 상태 변경',   // Task 4
        'order_item.cancel'  => '관리자 취소',
        'order_item.refund'  => '환불',
        'product.create'     => '상품 등록',   // Task 5
        'product.update'     => '상품 수정',
        'product.stock'      => '재고 변경',   // Task 6
        'product.import'     => '상품 엑셀 등록',   // Task 7 (업로드 1번에 1줄)
        'deal.create'        => '특가 만들기',   // Task 8
        'deal.update'        => '특가 수정',
        'deal.end'           => '특가 지금 끝내기',
        'deal.cancel'        => '특가 취소',
        'point.grant'        => '적립금 지급',   // Task 9
        'point.revoke'       => '적립금 회수',
        'review.hide'        => '리뷰 숨김',   // Task 10
        'review.show'        => '리뷰 다시 보이기',
        'review.reply'       => '리뷰 답변',
        'question.answer'    => '상품 Q&A 답변',   // 8단계 Task 3
        'product.specs'      => '스펙 수정',   // 5단계 Task 2 (카테고리를 바꿔 지운 스펙도 이 종류)
        'rule.create'        => '호환성 규칙 추가',   // 5단계 Task 8
        'rule.update'        => '호환성 규칙 수정',
    ];

    /**
     * before/after 칸 이름 → 화면 이름. conditions·rows: 주문 엑셀(Task 3),
     * status·amount·reason·restock: 주문 상품 처리(Task 4. status는 주문 상품 상태, is_active는 관리자 계정 상태)
     * category·brand·price·description: 상품(Task 5. name·status는 위 칸을 같이 쓴다. status는 판매중/숨김), stock: 재고 증감(Task 6, 사유는 reason)
     * file·product_ids: 상품 엑셀 등록(Task 7. 줄 수는 rows를 같이 쓴다)
     * product·deal_price·starts_at·ends_at: 특가(Task 8. product는 그때의 "브랜드 이름": 취소한 특가는 줄이 지워져 여기서만 읽힌다)
     * kind~message: 호환성 규칙(5단계 Task 8. 값은 RuleRepository가 이미 사람 말로 담았다: "CPU 소켓", "100W", "1.3", "켜짐")
     */
    private const FIELDS = [
        'kind' => '종류', 'left' => '앞 항목', 'right' => '뒤 항목', 'consumers' => '소비전력 항목', 'base_watt' => '기본 전력',
        'margin' => '여유율', 'suggest' => '대체 추천', 'enabled' => '사용', 'message' => '안내 문구',
        'product' => '상품', 'deal_price' => '특가 가격', 'starts_at' => '시작', 'ends_at' => '끝',
        'email' => '이메일', 'category' => '카테고리', 'brand' => '브랜드', 'name' => '이름', 'role' => '역할', 'is_active' => '상태',
        'file' => '파일', 'conditions' => '조건', 'rows' => '줄 수', 'product_ids' => '등록한 상품',
        'price' => '가격', 'stock' => '재고', 'status' => '상태', 'balance' => '잔액', 'amount' => '금액', 'reason' => '사유',
        'restock' => '재고 되돌림', 'description' => '설명',
        'hidden' => '쇼핑몰', 'reply' => '답변',   // 리뷰 (Task 10. 숨김 사유는 reason)
        'answer' => '답변',   // 상품 Q&A (8단계 Task 3)
    ];

    public function index(): string
    {
        $today   = new DateTimeImmutable('today');
        $from    = self::date(self::text($this->request->getGet('from'))) ?? $today->modify('-' . self::DEFAULT_DAYS . ' days');
        $to      = self::date(self::text($this->request->getGet('to'))) ?? $today;
        $adminId = (int) $this->request->getGet('admin');
        $action  = self::text($this->request->getGet('action'));
        $action  = isset(self::ACTIONS[$action]) ? $action : '';
        $page    = Pagination::page($this->request->getGet('page'));

        $db = db_connect();
        // 관리자 수는 많지 않아 한 번에 읽는다: 필터 선택 상자 + 로그의 "누가"·"대상" 이름에 함께 쓴다
        $admins = array_column(
            $db->table('admins')->select('id, name, email')->orderBy('id')->get()->getResultArray(),
            null,
            'id',
        );

        $builder = $db->table('admin_action_logs')
            ->where('created_at >=', $from->format('Y-m-d 00:00:00'))
            ->where('created_at <', $to->modify('+1 day')->format('Y-m-d 00:00:00'));   // 끝 날짜 하루 전체 포함
        if ($adminId > 0) {
            $builder->where('admin_id', $adminId);
        }
        if ($action !== '') {
            $builder->where('action', $action);
        }

        $total = $builder->countAllResults(false);   // false: 조건을 지우지 않고 아래 목록 조회에 그대로 쓴다
        $rows  = $builder->orderBy('id', 'DESC')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)
            ->get()->getResultArray();

        // 대상 이름은 이 페이지에 나온 것만 한 번에 읽는다: 주문 상품 "주문번호 · 상품명"(Task 4), 상품 "브랜드 이름"(Task 5)
        $idsOf  = static fn (string $type): array => array_column(array_filter($rows, static fn (array $r): bool => $r['target_type'] === $type), 'target_id');
        $labels = [];
        if (($itemIds = $idsOf('order_item')) !== []) {
            foreach ($db->table('order_items oi')->select('oi.id, o.order_no, oi.product_name')
                ->join('orders o', 'o.id = oi.order_id')->whereIn('oi.id', $itemIds)->get()->getResultArray() as $item) {
                $labels["order_item:{$item['id']}"] = "{$item['order_no']} · {$item['product_name']}";
            }
        }
        if (($productIds = $idsOf('product')) !== []) {
            foreach ($db->table('products')->select('id, brand, name')->whereIn('id', $productIds)->get()->getResultArray() as $product) {
                $labels["product:{$product['id']}"] = "{$product['brand']} {$product['name']}";
            }
        }
        if (($memberIds = $idsOf('member')) !== []) {   // 회원(Task 9 적립금): "회원 #번호 이름". 작업 로그는 대표만 보므로 가리지 않는다
            foreach ($db->table('members')->select('id, name')->whereIn('id', $memberIds)->get()->getResultArray() as $member) {
                $labels["member:{$member['id']}"] = "회원 #{$member['id']} {$member['name']}";
            }
        }
        if (($reviewIds = $idsOf('review')) !== []) {   // 리뷰(Task 10) "리뷰 #번호 · 브랜드 이름"
            foreach ($db->table('reviews r')->select('r.id, p.brand, p.name')->join('products p', 'p.id = r.product_id')
                ->whereIn('r.id', $reviewIds)->get()->getResultArray() as $review) {
                $labels["review:{$review['id']}"] = "리뷰 #{$review['id']} · {$review['brand']} {$review['name']}";
            }
        }
        if (($questionIds = $idsOf('question')) !== []) {   // 상품 Q&A(8단계 Task 3) "질문 #번호 · 브랜드 이름"
            foreach ($db->table('product_questions q')->select('q.id, p.brand, p.name')->join('products p', 'p.id = q.product_id')
                ->whereIn('q.id', $questionIds)->get()->getResultArray() as $question) {
                $labels["question:{$question['id']}"] = "질문 #{$question['id']} · {$question['brand']} {$question['name']}";
            }
        }
        if (($dealIds = $idsOf('deal')) !== []) {   // 특가(Task 8) "특가 #번호 · 브랜드 이름". 취소해 지운 특가는 target()이 처리
            foreach ($db->table('special_deals d')->select('d.id, p.brand, p.name')->join('products p', 'p.id = d.product_id')
                ->whereIn('d.id', $dealIds)->get()->getResultArray() as $deal) {
                $labels["deal:{$deal['id']}"] = "특가 #{$deal['id']} · {$deal['brand']} {$deal['name']}";
            }
        }

        $logs = array_map(static fn (array $row): array => [
            'id'      => (int) $row['id'],
            'at'      => substr($row['created_at'], 0, 16),
            'actor'   => $row['admin_id'] === null ? null : ($admins[$row['admin_id']]['name'] ?? '#' . $row['admin_id']),
            'action'  => self::ACTIONS[$row['action']] ?? $row['action'],
            'target'  => $labels["{$row['target_type']}:{$row['target_id']}"] ?? self::target($row, $admins),
            'changes' => self::changes($row),
            'ip'      => $row['ip'],
        ], $rows);

        return view('admin/logs/index', [
            'pageTitle' => '작업 로그',
            'admin'     => service('adminAuth')->current(),
            'logs'      => $logs,
            'admins'    => $admins,
            'actions'   => self::ACTIONS,
            'filters'   => [
                'from'   => $from->format('Y-m-d'),
                'to'     => $to->format('Y-m-d'),
                'admin'  => $adminId > 0 ? $adminId : '',
                'action' => $action,
            ],
            'total' => $total,
            'page'  => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /** YYYY-MM-DD만 받는다. 형식이 틀리거나 없는 날짜(2월 30일 등)면 null → 기본값 */
    private static function date(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    private static function target(array $row, array $admins): string
    {
        if ($row['target_type'] === 'admin' && isset($admins[$row['target_id']])) {
            $target = $admins[$row['target_id']];

            return "{$target['name']} ({$target['email']})";
        }
        if ($row['target_type'] === 'rule') {   // 호환성 규칙(5단계 Task 8): 규칙은 지우지 않으므로 지금 이름으로
            $rule = service('ruleRepository')->find((int) $row['target_id']);

            return '규칙 #' . $row['target_id'] . ($rule === null ? '' : ' · ' . $rule['name']);
        }
        if ($row['target_type'] === 'deal') {
            return '특가 #' . $row['target_id'] . ' (취소해 지움)';   // 위 이름 찾기에 없으면 지워진 특가뿐이다
        }
        if ($row['target_id'] === null) {
            // 한 대상이 아니라 여러 건: 주문 엑셀은 조건에 맞는 주문들, 상품 엑셀 등록은 올린 파일의 상품들
            return $row['action'] === 'product.import' ? '엑셀 파일' : '검색 결과';
        }

        return $row['target_type'] . ' #' . $row['target_id'];
    }

    /**
     * 바뀐 칸을 한 줄씩: 수정은 "역할: 운영자 → 조회 전용", 만들기는 "역할: 운영자", 값이 없는 로그(비밀번호)는 빈 목록.
     *
     * @return list<string>
     */
    private static function changes(array $row): array
    {
        $before = $row['before_data'] === null ? [] : json_decode($row['before_data'], true);
        $after  = $row['after_data'] === null ? [] : json_decode($row['after_data'], true);
        $lines  = [];
        if ($after === [] && $before !== []) {
            // 지우기(특가 취소, Task 8): 바뀐 뒤 값이 없으니 지운 값을 "칸: 값"으로 보여 준다
            [$after, $before] = [$before, []];
        }

        // 스펙 (5단계 Task 2): 칸이 카테고리마다 달라 FIELDS에 둘 수 없다. 로그가 [항목 이름, 글자] 목록을 항목 순서대로
        // before·after에 같은 길이로 담아 두었으므로 같은 자리끼리 짝짓는다. 값 없음(null)은 "(없음)"
        if (isset($after['specs'])) {
            foreach ($after['specs'] as $i => [$name, $value]) {
                $lines[] = $name . ': ' . ($before['specs'][$i][1] ?? '(없음)') . ' → ' . ($value ?? '(없음)');
            }

            return $lines;
        }

        // 칸 순서는 FIELDS 순서로 고정한다 (MySQL JSON은 키 순서를 자기 기준으로 바꿔 저장한다)
        foreach (self::FIELDS as $field => $label) {
            if (! array_key_exists($field, $after)) {
                continue;
            }
            $lines[] = array_key_exists($field, $before)
                ? $label . ': ' . self::value($field, $before[$field]) . ' → ' . self::value($field, $after[$field])
                : $label . ': ' . self::value($field, $after[$field]);
        }

        return $lines;
    }

    private static function value(string $field, mixed $value): string
    {
        return match ($field) {
            'role'      => AdminPermissions::ROLES[$value] ?? (string) $value,
            'is_active' => (int) $value === 1 ? '사용 중' : '꺼짐',
            // 상품 판매 상태(on_sale·hidden)와 주문 상품 상태는 값이 겹치지 않아 한 칸으로 읽는다
            'status'    => ProductCatalog::STATUSES[$value] ?? \App\Services\OrderStatus::label((string) $value),
            'amount', 'price', 'deal_price', 'balance' => number_format((int) $value) . '원',   // balance: 적립금 잔액 (Task 9)
            'starts_at', 'ends_at'          => substr((string) $value, 0, 16),   // 특가 기간: 분까지 (초는 "지금 끝내기"만 가짐)
            'stock'           => number_format((int) $value) . '개',   // Task 6 재고 증감: "재고: 4개 → 9개"
            // 설명은 길 수 있어 앞부분만 (전체 값은 로그 DB에 그대로 있다)
            'description', 'message' => $value === null ? '(없음)' : mb_strimwidth((string) $value, 0, 60, '…'),   // message: 규칙 안내 문구
            'restock'   => $value ? '예' : '아니오',
            'hidden'    => $value ? '숨김' : '보임',   // 리뷰 쇼핑몰 노출 (Task 10)
            // 리뷰 답변은 길 수 있어 앞부분만 (설명과 같다). 처음 쓴 답변의 before는 null
            'reply', 'answer' => $value === null ? '(없음)' : mb_strimwidth((string) $value, 0, 60, '…'),   // answer: 상품 Q&A 답변 (8단계 Task 3)
            // 상품 번호 목록: 1,000개도 될 수 있어 앞 20개만 (전체는 로그 DB에 그대로 있다)
            'product_ids' => implode(', ', array_map(static fn ($id): string => '#' . (int) $id, array_slice((array) $value, 0, 20)))
                . (count((array) $value) > 20 ? ' 외 ' . number_format(count((array) $value) - 20) . '개' : ''),
            default     => (string) $value,
        };
    }
}
