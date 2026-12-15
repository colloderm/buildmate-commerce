<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use DateTimeImmutable;
use Throwable;

/**
 * 관리자 특가 관리 (4단계 Task 8). 사용: service('dealCatalog'). 부르는 곳: /admin/deals (Admin\Deals)
 *
 * special_deals 줄을 만들고 고치기만 한다. "지금 특가인가"(시작 ≤ 지금 < 끝)와 가격 적용은 쇼핑몰·주문서가 함께 쓰는
 * BuildMate\Shared\SpecialDeals 한 곳 그대로다 (3단계 Task 6).
 *
 * 규칙
 * - 특가 가격은 1원 이상, 정가보다 낮게. 시작은 지금(분 단위로 내림) 이후, 끝은 시작보다 뒤
 * - 같은 상품에 기간이 겹치는 특가는 거부. 맞닿는 것(앞의 끝 = 뒤의 시작)은 괜찮다: 끝나는 순간부터 정가라서
 * - 상태는 화면을 연 때가 아니라 **저장하는 순간**의 시각으로 판단한다:
 *   예정 → 가격·시작·끝 수정, 취소(삭제) / 진행 중 → 끝 시각만, 지금 끝내기 / 끝남 → 아무것도 못 함
 *   진행 중 가격을 못 바꾸는 이유: 그 가격으로 이미 선점·결제한 고객과 금액이 어긋나지 않게 (조기 종료 후 새로 만들기)
 * - 겹침 검사와 저장 사이에 다른 관리자가 끼어들지 않게 **상품 줄을 먼저 잠근다**(FOR UPDATE).
 *   상품 정가 수정(ProductCatalog::update)도 같은 상품 줄을 먼저 잠그므로 "정가 > 특가" 검사도 서로 어긋나지 않는다
 * - 변경과 작업 로그(deal.create|update|end|cancel)를 한 트랜잭션에. 거부되면 아무것도 안 바뀌고 로그도 없다
 *
 * $now는 테스트가 시각을 정하려고 받는다. 화면은 넘기지 않는다(= 지금).
 */
final class DealCatalog
{
    /** 상태 → 화면 이름 */
    public const STATES = ['active' => '진행 중', 'upcoming' => '예정', 'ended' => '끝남'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
    ) {
    }

    /**
     * 특가 줄(starts_at, ends_at)의 지금 상태: SpecialDeals::active와 같은 경계 (시작 ≤ 지금 < 끝)
     *
     * @return 'upcoming'|'active'|'ended'
     */
    public static function state(array $deal, ?string $now = null): string
    {
        $now ??= date('Y-m-d H:i:s');

        return match (true) {
            $deal['starts_at'] > $now => 'upcoming',
            $deal['ends_at'] <= $now  => 'ended',
            default                   => 'active',
        };
    }

    /**
     * 특가를 만든다.
     *
     * @param array<string, mixed> $input deal_price, starts_at, ends_at (폼 그대로. 시각은 "2026-12-10T12:00")
     *
     * @throws ProductRejected       칸이 틀렸거나 기간이 겹침 (칸 → 이유)
     * @throws PageNotFoundException 없는 상품
     */
    public function create(int $adminId, int $productId, array $input, ?string $now = null): int
    {
        $now ??= date('Y-m-d H:i:s');

        return $this->transaction(function () use ($adminId, $productId, $input, $now): int {
            $product = $this->lockProduct($productId);
            $data    = $this->check($input, $product, $now);
            $this->rejectOverlap($productId, $data['starts_at'], $data['ends_at'], null);

            $this->db->table('special_deals')->insert(['product_id' => $productId] + $data + ['created_at' => $now, 'updated_at' => $now]);
            $id = (int) $this->db->insertID();
            $this->activity->record($adminId, 'deal.create', 'deal', $id, null, ['product' => $product['label']] + $data);

            return $id;
        });
    }

    /**
     * 특가를 고친다. 예정이면 세 칸 모두, 진행 중이면 끝 시각만 (가격·시작이 지금 값과 다르면 거부).
     * 진행 중 화면은 끝 칸만 보내므로, 보내지 않은 칸은 지금 값으로 본다.
     *
     * @return bool 바뀐 칸이 있었나 (바뀐 것이 없으면 아무것도 쓰지 않고 로그도 없다)
     *
     * @throws ProductRejected
     * @throws PageNotFoundException 없는 특가
     */
    public function update(int $adminId, int $dealId, array $input, ?string $now = null): bool
    {
        $now ??= date('Y-m-d H:i:s');

        return $this->transaction(function () use ($adminId, $dealId, $input, $now): bool {
            [$deal, $product] = $this->lockDeal($dealId);
            $current          = ['deal_price' => (int) $deal['deal_price'], 'starts_at' => $deal['starts_at'], 'ends_at' => $deal['ends_at']];

            $data = match (self::state($deal, $now)) {
                'ended'    => throw new ProductRejected(['deal' => '끝난 특가는 바꿀 수 없습니다. 새 특가를 만드세요.']),
                'active'   => $this->checkActive($input, $current, $now),
                'upcoming' => $this->check($input, $product, $now),
            };
            // 진행 중이어도 끝을 늘리면 다음 특가와 겹칠 수 있어 같은 검사를 한다
            $this->rejectOverlap((int) $deal['product_id'], $data['starts_at'], $data['ends_at'], $dealId);

            $changed = array_keys(array_filter($data, static fn ($value, string $key): bool => $value !== $current[$key], ARRAY_FILTER_USE_BOTH));
            if ($changed === []) {
                return false;
            }
            $before = array_intersect_key($current, array_flip($changed));
            $after  = array_intersect_key($data, array_flip($changed));

            $this->db->table('special_deals')->where('id', $dealId)->update($after + ['updated_at' => $now]);
            $this->activity->record($adminId, 'deal.update', 'deal', $dealId, $before, $after);

            return true;
        });
    }

    /**
     * 진행 중인 특가를 지금 끝낸다 (끝 시각 = 지금). 그 순간부터 쇼핑몰·주문서는 정가.
     *
     * @throws ProductRejected 예정(→ 취소하세요)이거나 이미 끝남
     */
    public function end(int $adminId, int $dealId, ?string $now = null): void
    {
        $now ??= date('Y-m-d H:i:s');

        $this->transaction(function () use ($adminId, $dealId, $now): void {
            [$deal] = $this->lockDeal($dealId);
            match (self::state($deal, $now)) {
                'upcoming' => throw new ProductRejected(['deal' => '아직 시작하지 않은 특가는 끝낼 수 없습니다. 취소하세요.']),
                'ended'    => throw new ProductRejected(['deal' => '이미 끝난 특가입니다.']),
                'active'   => null,
            };

            $this->db->table('special_deals')->where('id', $dealId)->update(['ends_at' => $now, 'updated_at' => $now]);
            $this->activity->record($adminId, 'deal.end', 'deal', $dealId, ['ends_at' => $deal['ends_at']], ['ends_at' => $now]);
        });
    }

    /**
     * 시작 전 특가를 취소(삭제)한다. 시작 전이라 이 특가로 잡힌 선점·주문이 있을 수 없다
     * (선점은 진행 중 특가에만 붙는다). 혹시 있으면 외래 키(RESTRICT)가 삭제를 막는다.
     * 지운 특가의 값은 작업 로그 before에 남는다.
     *
     * @throws ProductRejected 진행 중(→ 지금 끝내기)이거나 이미 끝남
     */
    public function cancel(int $adminId, int $dealId, ?string $now = null): void
    {
        $now ??= date('Y-m-d H:i:s');

        $this->transaction(function () use ($adminId, $dealId, $now): void {
            [$deal, $product] = $this->lockDeal($dealId);
            match (self::state($deal, $now)) {
                'active'   => throw new ProductRejected(['deal' => '진행 중인 특가는 지울 수 없습니다. 그 가격으로 산 고객이 있을 수 있으니 "지금 끝내기"를 쓰세요.']),
                'ended'    => throw new ProductRejected(['deal' => '이미 끝난 특가는 기록으로 남겨 둡니다.']),
                'upcoming' => null,
            };

            $this->db->table('special_deals')->where('id', $dealId)->delete();
            $this->activity->record($adminId, 'deal.cancel', 'deal', $dealId, [
                'product'    => $product['label'],
                'deal_price' => (int) $deal['deal_price'],
                'starts_at'  => $deal['starts_at'],
                'ends_at'    => $deal['ends_at'],
            ], null);
        });
    }

    // ----- 검사 -----

    /**
     * 예정·새 특가의 세 칸 검사. 틀린 칸을 한 번에 모두 알려 준다.
     *
     * @param array{price: int} $product 잠근 상품 줄 (정가 비교)
     * @return array{deal_price: int, starts_at: string, ends_at: string}
     */
    private function check(array $input, array $product, string $now): array
    {
        $price  = trim((string) ($input['deal_price'] ?? ''));
        // 시작 칸을 비우면 "저장하는 순간 시작" (분 단위): 폼을 열어 둔 사이 시간이 지나도 지금 시작이 거부되지 않게
        $starts = trim((string) ($input['starts_at'] ?? '')) === '' ? substr($now, 0, 16) . ':00' : self::time((string) $input['starts_at']);
        $ends   = self::time((string) ($input['ends_at'] ?? ''));
        $errors = [];

        // 상품 가격과 같은 모양(쉼표·소수점 없는 정수)으로만 받는다
        if (preg_match('/^[1-9][0-9]{0,8}$/', $price) !== 1 || (int) $price >= $product['price']) {
            $errors['deal_price'] = '특가 가격은 정가(' . number_format($product['price']) . '원)보다 낮게, 쉼표 없이 숫자로만 적어 주세요.';
        }
        // 화면은 분까지만 고르므로 "지금 분"에 시작하는 것은 지금 시작으로 본다
        if ($starts === null || $starts < substr($now, 0, 16) . ':00') {
            $errors['starts_at'] = '시작 시각은 지금 이후로 골라 주세요.';
        }
        if ($ends === null || ($starts !== null && $ends <= $starts)) {
            $errors['ends_at'] = '끝 시각은 시작 시각보다 뒤로 골라 주세요.';
        }
        if ($errors !== []) {
            throw new ProductRejected($errors);
        }

        return ['deal_price' => (int) $price, 'starts_at' => $starts, 'ends_at' => $ends];
    }

    /**
     * 진행 중 특가: 끝 시각만 바꿀 수 있다. 보내지 않은 가격·시작 칸은 지금 값으로 보고,
     * 보냈는데 지금 값과 다르면(화면을 연 사이 특가가 시작된 경우) 조용히 무시하지 않고 거부한다.
     */
    private function checkActive(array $input, array $current, string $now): array
    {
        $errors = [];

        if (isset($input['deal_price']) && trim((string) $input['deal_price']) !== (string) $current['deal_price']) {
            $errors['deal_price'] = '시작된 특가의 가격은 바꿀 수 없습니다. 이미 이 가격으로 산 고객이 있을 수 있습니다. 지금 끝내고 새로 만드세요.';
        }
        if (isset($input['starts_at']) && self::time((string) $input['starts_at']) !== $current['starts_at']) {
            $errors['starts_at'] = '시작된 특가의 시작 시각은 바꿀 수 없습니다.';
        }
        $ends = self::time((string) ($input['ends_at'] ?? ''));
        if ($ends === null || $ends <= $now) {
            $errors['ends_at'] = '끝 시각은 지금 이후로 골라 주세요. 바로 끝내려면 "지금 끝내기"를 쓰세요.';
        }
        if ($errors !== []) {
            throw new ProductRejected($errors);
        }

        return ['deal_price' => $current['deal_price'], 'starts_at' => $current['starts_at'], 'ends_at' => $ends];
    }

    /** 같은 상품의 다른 특가와 기간이 겹치면 거부 (상품 줄을 잠근 뒤에 부른다) */
    private function rejectOverlap(int $productId, string $starts, string $ends, ?int $exceptId): void
    {
        $builder = $this->db->table('special_deals')->select('starts_at, ends_at')
            ->where('product_id', $productId)->where('starts_at <', $ends)->where('ends_at >', $starts);
        if ($exceptId !== null) {
            $builder->where('id !=', $exceptId);
        }
        $other = $builder->orderBy('starts_at')->get()->getRowArray();

        if ($other !== null) {
            throw new ProductRejected(['starts_at' => sprintf(
                '이 상품에는 기간이 겹치는 특가(%s ~ %s)가 있습니다. 그 특가가 끝난 뒤로 잡아 주세요.',
                substr($other['starts_at'], 0, 16),
                substr($other['ends_at'], 0, 16),
            )]);
        }
    }

    /** "2026-12-10T12:00" 또는 "2026-12-10 12:00(:00)" → "2026-12-10 12:00:00". 없는 날짜(2월 30일)·다른 모양은 null */
    private static function time(string $value): ?string
    {
        $value = str_replace('T', ' ', trim($value));
        foreach (['Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $time = DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($time !== false && $time->format($format) === $value) {
                return $time->format('Y-m-d H:i:s');
            }
        }

        return null;
    }

    // ----- 잠금·트랜잭션 -----

    /** @return array{price: int, label: string} 잠근 상품 (정가, 로그에 남길 "브랜드 이름") */
    private function lockProduct(int $productId): array
    {
        $row = $this->db->query('SELECT price, brand, name FROM products WHERE id = ? FOR UPDATE', [$productId])->getRowArray();
        if ($row === null) {
            throw PageNotFoundException::forPageNotFound('없는 상품입니다.');
        }

        return ['price' => (int) $row['price'], 'label' => $row['brand'] . ' ' . $row['name']];
    }

    /**
     * 특가와 그 상품을 잠근다. 순서는 늘 상품 → 특가 (create·ProductCatalog::update와 같은 순서라 서로 기다리다 멈추지 않는다).
     *
     * @return array{0: array, 1: array{price: int, label: string}}
     */
    private function lockDeal(int $dealId): array
    {
        $productId = $this->db->table('special_deals')->select('product_id')->where('id', $dealId)->get()->getRow()?->product_id;
        if ($productId === null) {
            throw PageNotFoundException::forPageNotFound('없는 특가입니다.');
        }
        $product = $this->lockProduct((int) $productId);
        $deal    = $this->db->query('SELECT id, product_id, deal_price, starts_at, ends_at FROM special_deals WHERE id = ? FOR UPDATE', [$dealId])->getRowArray();
        if ($deal === null) {   // 위에서 읽은 뒤 다른 관리자가 취소했다
            throw PageNotFoundException::forPageNotFound('없는 특가입니다.');
        }

        return [$deal, $product];
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $this->db->transBegin();
        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
