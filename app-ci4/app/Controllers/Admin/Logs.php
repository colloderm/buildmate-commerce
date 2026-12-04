<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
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
    ];

    /** before/after 칸 이름 → 화면 이름 (conditions·rows: 주문 엑셀의 검색 조건과 줄 수) */
    private const FIELDS = ['email' => '이메일', 'name' => '이름', 'role' => '역할', 'is_active' => '상태', 'conditions' => '조건', 'rows' => '줄 수'];

    public function index(): string
    {
        $today   = new DateTimeImmutable('today');
        $from    = self::date((string) $this->request->getGet('from')) ?? $today->modify('-' . self::DEFAULT_DAYS . ' days');
        $to      = self::date((string) $this->request->getGet('to')) ?? $today;
        $adminId = (int) $this->request->getGet('admin');
        $action  = (string) $this->request->getGet('action');
        $action  = isset(self::ACTIONS[$action]) ? $action : '';
        $page    = max(1, (int) $this->request->getGet('page'));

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

        $logs = array_map(static fn (array $row): array => [
            'id'      => (int) $row['id'],
            'at'      => substr($row['created_at'], 0, 16),
            'actor'   => $row['admin_id'] === null ? null : ($admins[$row['admin_id']]['name'] ?? '#' . $row['admin_id']),
            'action'  => self::ACTIONS[$row['action']] ?? $row['action'],
            'target'  => self::target($row, $admins),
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
        if ($row['target_id'] === null) {
            return '검색 결과';   // 주문 엑셀처럼 한 대상이 아니라 조건에 맞는 여러 건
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
            default     => (string) $value,
        };
    }
}
