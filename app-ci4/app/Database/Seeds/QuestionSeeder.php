<?php

namespace App\Database\Seeds;

use App\Services\ProductQuestions;
use CodeIgniter\Database\Seeder;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * 시뮬레이션 상품 Q&A (8단계 Task 3). 상세의 Q&A 구역·관리자 Q&A 목록이 비어 보이지 않게 한다.
 * 실행: php spark db:seed QuestionSeeder (개발 DB 한 번, CI 시더 목록, 시연 DB 매일 초기화 = DemoDatabase::reset)
 *
 * 실제 규칙과 어긋난 질문은 만들지 않는다: 판매 중이고 결제 완료 이상으로 산 회원이 있는 상품에만, 그 구매자 이름으로 넣는다.
 * 그래서 주문이 없는 DB(CI의 빈 DB)에서는 아무것도 넣지 않는다.
 * 상품마다 0~3개, 상품 번호로 정한 고정 시드라 같은 DB면 같은 결과. 이미 질문이 있는 상품은 건드리지 않아 두 번 실행해도 같다.
 * 일부는 답변까지(답변자 = 활성 대표 관리자, 없으면 비움). 질문 글 끝에 "(시뮬레이션)".
 */
class QuestionSeeder extends Seeder
{
    private const SEED = 20261213;

    /** [질문, 답변, 비공개] — 어느 부품에도 어울리는 주문·배송·보증 문의 */
    private const TEMPLATES = [
        ['배송은 결제하고 며칠 걸리나요?', '평일 오후 2시 전 결제 건은 당일 출고하며, 보통 1~2일 안에 받으십니다.', false],
        ['정품 등록을 하면 보증 기간이 늘어나나요?', '제조사 정품 등록 시 기본 보증에 1년이 더해집니다. 자세한 조건은 제조사 안내를 확인해 주세요.', false],
        ['박스를 열어 본 뒤에도 단순 변심 반품이 되나요?', '제품 확인을 위한 개봉은 받은 날부터 7일 안에 반품할 수 있습니다. 사용 흔적이 있으면 어렵습니다.', false],
        ['다음 입고 예정일이 있을까요?', '다음 주 중 입고 예정입니다. 입고되면 상품 페이지 재고에 바로 반영됩니다.', false],
        ['기존에 쓰던 파워(650W)로도 충분할까요?', '함께 쓰는 부품에 따라 다릅니다. PC 견적 화면에 지금 부품을 넣어 보시면 전력 여유를 바로 확인할 수 있습니다.', false],
        ['주문할 때 배송지를 잘못 적었습니다. 바꿀 수 있을까요?', '출고 전이라 바꿔 드렸습니다. 주문 상세에서 바뀐 주소를 확인해 주세요.', true],
        ['세금계산서 발행이 가능한가요?', '사업자 정보를 비공개 질문으로 남겨 주시면 결제 완료 후 발행해 드립니다.', true],
    ];

    public function run()
    {
        $now = time();
        // 질문이 아직 없는 판매 중 상품의 구매자들 (결제 완료 이상). 상품·회원 순으로 고정해 시드 결과가 같게
        $pairs = $this->db->query(
            'SELECT i.product_id, o.member_id FROM order_items i'
            . ' JOIN orders o ON o.id = i.order_id JOIN products p ON p.id = i.product_id'
            . " WHERE p.status = 'on_sale' AND i.status IN ?"
            . ' AND NOT EXISTS (SELECT 1 FROM product_questions q WHERE q.product_id = i.product_id)'
            . ' GROUP BY i.product_id, o.member_id ORDER BY i.product_id, o.member_id',
            [ProductQuestions::BUYER_STATUSES],
        )->getResultArray();
        $buyers = [];
        foreach ($pairs as $pair) {
            $buyers[(int) $pair['product_id']][] = (int) $pair['member_id'];
        }
        $owner   = $this->db->query("SELECT id FROM admins WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1")->getRow();
        $ownerId = $owner === null ? null : (int) $owner->id;

        $rows = [];
        foreach ($buyers as $productId => $members) {
            $random = new Randomizer(new Mt19937(self::SEED + $productId));
            $count  = $random->getInt(0, 3);
            if ($count === 0) {
                continue;
            }
            foreach ((array) $random->pickArrayKeys(self::TEMPLATES, $count) as $key) {
                [$question, $answer, $private] = self::TEMPLATES[$key];
                $asked    = min($now - 3600, strtotime(date('Y-m-d', $now - $random->getInt(1, 60) * 86400)) + $random->getInt(9 * 3600, 21 * 3600));
                $answered = $random->getInt(1, 10) <= 6;   // 열 중 여섯은 답변까지
                $rows[] = [
                    'product_id'  => $productId,
                    'member_id'   => $members[$random->getInt(0, count($members) - 1)],
                    'content'     => "{$question} (시뮬레이션)",
                    'is_private'  => (int) $private,
                    'answer'      => $answered ? $answer : null,
                    'answered_at' => $answered ? date('Y-m-d H:i:s', min($now, $asked + $random->getInt(2, 30) * 3600)) : null,
                    'answered_by' => $answered ? $ownerId : null,
                    'created_at'  => date('Y-m-d H:i:s', $asked),
                    'updated_at'  => date('Y-m-d H:i:s', $asked),
                ];
            }
        }
        if ($rows === []) {
            return;
        }
        // 번호 순서 = 쓴 시각 순서로 넣는다 (상세·관리자 목록이 번호 역순 = 최근 순으로 읽는다)
        usort($rows, static fn (array $a, array $b): int => [$a['created_at'], $a['product_id']] <=> [$b['created_at'], $b['product_id']]);
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->table('product_questions')->insertBatch($chunk);
        }
    }
}
