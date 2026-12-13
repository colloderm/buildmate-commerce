<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Exceptions\PageNotFoundException;
use Throwable;

/**
 * 관리자 상품 등록·수정 (4단계 Task 5). 사용: service('productCatalog')
 * 부르는 곳: /admin/products (Admin\Products), Task 7 엑셀 일괄 등록이 check()·create()를 같은 규칙으로 다시 쓴다.
 *
 * 규칙:
 * - 입력은 check() 한 곳에서 검사·정리한다(앞뒤 공백 제거, 가격은 쉼표 없는 정수). 틀리면 칸마다 이유를 담아 ProductRejected
 * - (브랜드, 이름)은 겹칠 수 없다. 미리 세지 않고 DB UNIQUE(brand_name)가 낸 1062 오류를 안내로 바꾼다:
 *   미리 세면 두 관리자가 동시에 같은 상품을 등록할 때 둘 다 통과하지만, UNIQUE는 둘째를 반드시 막는다
 * - 재고는 여기서 다루지 않는다. 새 상품은 0으로 시작하고, 수정은 재고를 건드리지 않는다.
 *   재고는 선점(StockReservation)이 동시에 빼고 있어 "재고를 17로" 같은 덮어쓰기는 위험하다 → Task 6 증감으로만
 * - 가격을 바꿔도 이미 한 주문은 그대로다: 주문 상품(order_items)이 주문 때 이름·가격을 복사해 두었다(3단계)
 * - 변경과 작업 로그(product.create / product.update)를 한 트랜잭션에. 수정은 바뀐 칸만 남기고, 바뀐 것이 없으면 로그도 없다
 * - 스펙(5단계 Task 2): updateSpecs()가 ProductSpecs::save + 로그 product.specs를 한 트랜잭션에.
 *   카테고리를 바꾸면 이전 카테고리의 스펙은 그 카테고리에서만 뜻이 있으므로 같은 트랜잭션에서 지우고 product.specs로 남긴다
 */
final class ProductCatalog
{
    /** 판매 상태 → 화면 이름. 숨김 = 쇼핑몰 목록·검색·상세·장바구니 어디에도 안 보임 (2단계부터의 규칙) */
    public const STATUSES = ['on_sale' => '판매중', 'hidden' => '숨김'];

    public const MAX_PRICE       = 100_000_000;   // 1억 원. 이보다 비싼 PC 부품은 없고, 0을 하나 더 친 실수를 막는다
    public const MAX_DESCRIPTION = 5_000;

    /** MySQL "UNIQUE 키 중복" 오류 번호 */
    private const DUPLICATE_KEY = 1062;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
        private readonly ProductSpecs $specs,
        private readonly PriceHistory $prices,
    ) {
    }

    /**
     * 폼 입력을 검사하고 저장할 모양으로 정리한다. 틀린 칸이 있으면 모두 모아 한 번에 알려 준다.
     *
     * @param array<string, mixed> $input category_id, name, brand, price, status, description (폼 그대로, 모두 글자)
     * @return array{category_id: int, name: string, brand: string, price: int, status: string, description: string|null}
     *
     * @throws ProductRejected
     */
    public function check(array $input): array
    {
        $text = static fn (string $key): string => trim((string) ($input[$key] ?? ''));

        $categoryId  = $text('category_id');
        $name        = $text('name');
        $brand       = $text('brand');
        $price       = $text('price');
        $status      = $text('status');
        $description = $text('description');
        $errors      = [];

        if (! ctype_digit($categoryId) || ! isset($this->categoryNames()[(int) $categoryId])) {
            $errors['category_id'] = '카테고리를 고르세요.';
        }
        if ($name === '' || mb_strlen($name) > 200) {
            $errors['name'] = '상품명은 1~200자로 적어 주세요.';
        }
        if ($brand === '' || mb_strlen($brand) > 50) {
            $errors['brand'] = '브랜드는 1~50자로 적어 주세요.';
        }
        // 숫자만(쉼표·소수점·부호 없이), 0으로 시작하지 않게: "1,000"을 1로, "1.5"를 1로 잘못 읽는 일이 없게
        if (preg_match('/^[1-9][0-9]{0,8}$/', $price) !== 1 || (int) $price > self::MAX_PRICE) {
            $errors['price'] = '가격은 1원부터 ' . number_format(self::MAX_PRICE) . '원까지 쉼표 없이 숫자로만 적어 주세요.';
        }
        if (! isset(self::STATUSES[$status])) {
            $errors['status'] = '판매 상태는 판매중 또는 숨김입니다.';
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['description'] = '설명은 ' . number_format(self::MAX_DESCRIPTION) . '자까지 적을 수 있습니다.';
        }

        if ($errors !== []) {
            throw new ProductRejected($errors);
        }

        return [
            'category_id' => (int) $categoryId,
            'name'        => $name,
            'brand'       => $brand,
            'price'       => (int) $price,
            'status'      => $status,
            'description' => $description === '' ? null : $description,   // 설명 칸은 NULL 허용 (없으면 비워 둔다)
        ];
    }

    /**
     * 상품을 등록한다. 재고는 0으로 시작한다.
     *
     * @throws ProductRejected 입력이 틀렸거나 같은 브랜드·이름이 이미 있음
     */
    public function create(int $adminId, array $input): int
    {
        $data = $this->check($input);

        return $this->transaction(function () use ($adminId, $data): int {
            $now = date('Y-m-d H:i:s');
            $this->db->table('products')->insert($data + ['stock' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $id = (int) $this->db->insertID();

            $this->activity->record($adminId, 'product.create', 'product', $id, null, $this->forLog($data));
            $this->prices->record($id, $data['price'], $now);   // 첫 정가 (8단계 Task 1)

            return $id;
        });
    }

    /**
     * 상품을 고친다. 바뀐 칸만 저장·기록하고, 바뀐 것이 없으면 아무것도 쓰지 않는다. 재고(stock)는 받지 않는다.
     *
     * @return bool 바뀐 칸이 있었나 (화면의 "저장했습니다" / "바뀐 내용이 없습니다")
     *
     * @throws ProductRejected       입력이 틀렸거나 바꾼 브랜드·이름이 다른 상품과 겹침
     * @throws PageNotFoundException 없는 상품
     */
    public function update(int $adminId, int $productId, array $input): bool
    {
        $data = $this->check($input);

        return $this->transaction(function () use ($adminId, $productId, $data): bool {
            // 줄을 잠근다: 두 관리자가 동시에 고치면 둘째는 첫째가 끝난 값을 보고 "바뀐 칸"을 다시 계산한다 (로그 전후 값이 맞게)
            $row = $this->db->query(
                'SELECT category_id, name, brand, price, status, description, created_at FROM products WHERE id = ? FOR UPDATE',
                [$productId],
            )->getRowArray();
            if ($row === null) {
                throw PageNotFoundException::forPageNotFound('없는 상품입니다.');
            }
            $current = [
                'category_id' => (int) $row['category_id'],
                'name'        => $row['name'],
                'brand'       => $row['brand'],
                'price'       => (int) $row['price'],
                'status'      => $row['status'],
                'description' => $row['description'],
            ];

            $changed = array_keys(array_filter($data, static fn ($value, string $key): bool => $value !== $current[$key], ARRAY_FILTER_USE_BOTH));
            if ($changed === []) {
                return false;
            }
            $before = array_intersect_key($current, array_flip($changed));
            $after  = array_intersect_key($data, array_flip($changed));

            if (isset($after['price'])) {
                $this->rejectPriceUnderDeal($productId, $after['price']);
            }

            $now = date('Y-m-d H:i:s');
            $this->db->table('products')->where('id', $productId)->update($after + ['updated_at' => $now]);
            $this->activity->record($adminId, 'product.update', 'product', $productId, $this->forLog($before), $this->forLog($after));
            if (isset($after['price'])) {
                // 정가가 실제로 바뀐 때만 이력 한 줄 (8단계 Task 1). 이력이 없던 상품이면 옛 정가 줄을 등록 시각으로 먼저 남긴다
                $this->prices->recordChange($productId, $current['price'], $row['created_at'], $after['price'], $now);
            }
            if (isset($after['category_id'])) {
                // 빈 입력으로 저장하면 save()가 "지금 카테고리에 없는 항목"의 값만 지운다 (방금 바꾼 카테고리를 같은 트랜잭션에서 읽음)
                $this->recordSpecs($adminId, $productId, $this->specs->save($productId, []));
            }

            return true;
        });
    }

    /**
     * 상품 스펙 저장 (5단계 Task 2, 관리자 수정 화면의 스펙 칸). 입력 모양은 ProductSpecs::save와 같다.
     *
     * @return bool 바뀐 것이 있었는지 (없으면 로그도 없음)
     *
     * @throws ProductRejected 틀린 값(칸별 이유) 또는 없는 상품. 아무것도 바뀌지 않는다
     */
    public function updateSpecs(int $adminId, int $productId, array $input): bool
    {
        return $this->transaction(fn (): bool => $this->recordSpecs($adminId, $productId, $this->specs->save($productId, $input)));
    }

    /** 바뀐 스펙을 로그 product.specs로: 항목 이름과 값 글자("305mm", "HDMI, DP"), 항목 순서대로 */
    private function recordSpecs(int $adminId, int $productId, array $changes): bool
    {
        if ($changes === []) {
            return false;
        }
        $lines = $this->specs->describe($changes);
        $this->activity->record($adminId, 'product.specs', 'product', $productId, ['specs' => $lines['before']], ['specs' => $lines['after']]);

        return true;
    }

    /**
     * 진행 중·예정 특가가 있으면 정가는 그 특가 가격보다 높아야 한다 (Task 8): "특가"가 정가보다 비싸게 팔리는 일을 막는다.
     * 상품 줄을 잠근 뒤에 부른다. 특가 쪽(DealCatalog)도 상품 줄을 먼저 잠그므로 그사이 특가가 새로 생기지 않는다.
     */
    private function rejectPriceUnderDeal(int $productId, int $price): void
    {
        $dealPrice = $this->db->table('special_deals')->selectMax('deal_price')
            ->where('product_id', $productId)->where('ends_at >', date('Y-m-d H:i:s'))->get()->getRow()->deal_price;

        if ($dealPrice !== null && $price <= (int) $dealPrice) {
            throw new ProductRejected(['price' => '진행 중이거나 예정된 특가(' . number_format((int) $dealPrice) . '원)보다 높아야 합니다. 특가를 먼저 끝내거나 취소하세요.']);
        }
    }

    /** 카테고리 번호 → 이름 (몇 개 안 되어 한 번에 읽는다. 검사와 로그에 쓴다) */
    private function categoryNames(): array
    {
        return array_column($this->db->table('categories')->select('id, name')->get()->getResultArray(), 'name', 'id');
    }

    /** 로그에 남길 모양: 카테고리 번호 대신 그때의 카테고리 이름 (나중에 이름이 바뀌어도 당시 기록 그대로 읽힌다) */
    private function forLog(array $values): array
    {
        if (array_key_exists('category_id', $values)) {
            $values['category'] = $this->categoryNames()[$values['category_id']] ?? '#' . $values['category_id'];
            unset($values['category_id']);
        }

        return $values;
    }

    /**
     * 한 트랜잭션으로 실행한다. 오류면 전부 롤백하고, UNIQUE 중복(1062)만 "이미 있는 상품" 안내로 바꾼다.
     *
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
            if ($e instanceof DatabaseException && $e->getCode() === self::DUPLICATE_KEY) {
                throw new ProductRejected(['name' => '같은 브랜드에 같은 이름의 상품이 이미 있습니다. 숨긴 상품이면 그 상품을 판매중으로 바꾸세요.']);
            }
            throw $e;
        }
    }
}
