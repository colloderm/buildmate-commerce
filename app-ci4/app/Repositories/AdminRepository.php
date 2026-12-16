<?php

namespace App\Repositories;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * 화면에 보여 줄 관리자 계정과 작업 로그 읽기 (13단계 Task 4). 사용: service('adminRepository')
 *
 * 둘 다 대표만 보는 화면이고 로그가 관리자 이름을 함께 써서 한 클래스에 둔다.
 * 계층 규칙은 OrderRepository와 같다(읽기만). 계정 만들기·수정은 AdminAccounts, 로그 쓰기는 AdminActivity.
 */
final class AdminRepository
{
    /** 화면에 쓰는 칸만. 비밀번호 해시는 읽지 않는다 */
    private const COLUMNS = 'id, email, name, role, is_active, last_login_at, created_at';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** 모든 관리자 계정, 먼저 만든 것부터 (꺼진 계정도) */
    public function all(): array
    {
        return $this->db->table('admins')->select(self::COLUMNS)->orderBy('id')->get()->getResultArray();
    }

    /** 관리자 계정 하나. 없으면 null */
    public function find(int $id): ?array
    {
        return $this->db->table('admins')->select(self::COLUMNS)->where('id', $id)->get()->getRowArray();
    }

    /**
     * 작업 로그, 새것부터
     *
     * @param array{from: string, to: string, admin: int, action: string} $filters 날짜는 YYYY-MM-DD(끝 날짜도 하루 전체 포함), 0·빈 글자 = 조건 없음
     * @return array{total: int, rows: list<array>}
     */
    public function logs(array $filters, int $limit, int $offset): array
    {
        $builder = $this->db->table('admin_action_logs')
            ->where('created_at >=', $filters['from'] . ' 00:00:00')
            ->where('created_at <', (new DateTimeImmutable($filters['to']))->modify('+1 day')->format('Y-m-d 00:00:00'));   // 끝 날짜 하루 전체 포함
        if ($filters['admin'] > 0) {
            $builder->where('admin_id', $filters['admin']);
        }
        if ($filters['action'] !== '') {
            $builder->where('action', $filters['action']);
        }
        $total = (int) $builder->countAllResults(false);   // false: 조건을 지우지 않고 아래 목록 조회에 그대로 쓴다

        return ['total' => $total, 'rows' => $builder->orderBy('id', 'DESC')->limit($limit, $offset)->get()->getResultArray()];
    }

    /**
     * 로그 줄들의 대상 이름. 종류마다 나온 번호만 한 번에 읽는다 (줄마다 읽지 않게).
     * 지워졌거나 이름이 없는 대상은 빠진다: 어떻게 보여 줄지는 화면(Admin\Logs::target)이 정한다
     *
     * @param list<array{target_type: string, target_id: string|null}> $rows logs()의 줄
     * @return array<string, string> "종류:번호" → 이름. 예: "order_item:3" → "BM20261204-719D3C · 상품명"
     */
    public function targetLabels(array $rows): array
    {
        $idsOf  = static fn (string $type): array => array_column(array_filter($rows, static fn (array $r): bool => $r['target_type'] === $type), 'target_id');
        $labels = [];
        if (($itemIds = $idsOf('order_item')) !== []) {
            foreach ($this->db->table('order_items oi')->select('oi.id, o.order_no, oi.product_name')
                ->join('orders o', 'o.id = oi.order_id')->whereIn('oi.id', $itemIds)->get()->getResultArray() as $item) {
                $labels["order_item:{$item['id']}"] = "{$item['order_no']} · {$item['product_name']}";
            }
        }
        if (($productIds = $idsOf('product')) !== []) {
            foreach ($this->db->table('products')->select('id, brand, name')->whereIn('id', $productIds)->get()->getResultArray() as $product) {
                $labels["product:{$product['id']}"] = "{$product['brand']} {$product['name']}";
            }
        }
        if (($memberIds = $idsOf('member')) !== []) {   // 회원(Task 9 적립금): "회원 #번호 이름". 작업 로그는 대표만 보므로 가리지 않는다
            foreach ($this->db->table('members')->select('id, name')->whereIn('id', $memberIds)->get()->getResultArray() as $member) {
                $labels["member:{$member['id']}"] = "회원 #{$member['id']} {$member['name']}";
            }
        }
        if (($reviewIds = $idsOf('review')) !== []) {   // 리뷰(Task 10) "리뷰 #번호 · 브랜드 이름"
            foreach ($this->db->table('reviews r')->select('r.id, p.brand, p.name')->join('products p', 'p.id = r.product_id')
                ->whereIn('r.id', $reviewIds)->get()->getResultArray() as $review) {
                $labels["review:{$review['id']}"] = "리뷰 #{$review['id']} · {$review['brand']} {$review['name']}";
            }
        }
        if (($questionIds = $idsOf('question')) !== []) {   // 상품 Q&A(8단계 Task 3) "질문 #번호 · 브랜드 이름"
            foreach ($this->db->table('product_questions q')->select('q.id, p.brand, p.name')->join('products p', 'p.id = q.product_id')
                ->whereIn('q.id', $questionIds)->get()->getResultArray() as $question) {
                $labels["question:{$question['id']}"] = "질문 #{$question['id']} · {$question['brand']} {$question['name']}";
            }
        }
        if (($dealIds = $idsOf('deal')) !== []) {   // 특가(Task 8) "특가 #번호 · 브랜드 이름". 취소해 지운 특가는 줄이 없어 빠진다
            foreach ($this->db->table('special_deals d')->select('d.id, p.brand, p.name')->join('products p', 'p.id = d.product_id')
                ->whereIn('d.id', $dealIds)->get()->getResultArray() as $deal) {
                $labels["deal:{$deal['id']}"] = "특가 #{$deal['id']} · {$deal['brand']} {$deal['name']}";
            }
        }

        return $labels;
    }
}
