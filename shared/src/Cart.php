<?php

declare(strict_types=1);

namespace BuildMate\Shared;

use PDO;
use PDOException;

/**
 * 장바구니 담기·수량 변경·빼기 (5단계 Task 3, 레거시 cart_add.php에서 옮김). 10단계 Task 2부터 CI4만 쓴다 (장바구니 화면까지 이관).
 *
 * 왜 공용 클래스인가: 담기 버튼은 레거시 상품 상세에도, CI4로 옮길 상품 상세(Task 5)와 견적 전체 담기(Task 10)에도 있다.
 * 같은 규칙을 두 곳에 구현하지 않으려고(설계 4.2) SpecialDeals처럼 PDO만 받는 순수 PHP 클래스로 둔다.
 * 요청 확인(POST·로그인·CSRF)과 화면 이동은 부르는 쪽이 하고, 여기서는 "담을 수 있나 + 담기"만 한다.
 *
 * 진짜 재고 확보는 주문서(재고 선점)에서 한다. 여기서는 "담을 때 한도 이하인지"만 확인한다.
 */
final class Cart
{
    /** 장바구니에 한 상품을 담을 수 있는 최대 수량. 재고가 더 적으면 재고가 한도가 된다 */
    public const MAX_QUANTITY = 99;

    public function __construct(private readonly PDO $pdo, private readonly SpecialDeals $deals)
    {
    }

    /**
     * 한 상품의 장바구니 수량 한도: 99개와 재고 중 작은 값. 특가 중이면 1개 (1인 1개).
     * 담기뿐 아니라 상세의 수량 칸 최대값, 장바구니 수량 변경도 이 값을 쓴다 (예전에는 세 곳에 같은 식이 복사돼 있었다).
     */
    public static function limit(int $stock, bool $isDeal): int
    {
        return min($isDeal ? SpecialDeals::MAX_PER_MEMBER : self::MAX_QUANTITY, $stock);
    }

    /** 회원 장바구니에 상품을 담는다. 이미 담긴 상품이면 줄을 늘리지 않고 수량을 합친다 */
    public function add(int $memberId, int $productId, int $quantity): CartResult
    {
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            return self::refused('quantity');
        }

        // 판매 중인 상품만 담는다. 숨김 상품과 없는 번호는 같은 문구 (숨긴 상품의 존재를 드러내지 않음)
        $stmt = $this->pdo->prepare("SELECT stock FROM products WHERE id = ? AND status = 'on_sale'");
        $stmt->execute([$productId]);
        $stock = $stmt->fetchColumn();

        if ($stock === false) {
            return self::refused('unavailable');
        }
        if ((int) $stock <= 0) {
            return self::refused('sold_out');
        }

        $isDeal = $this->deals->active([$productId]) !== [];
        $limit  = self::limit((int) $stock, $isDeal);
        $now    = date('Y-m-d H:i:s');   // 시간은 PHP에서 계산 (프로젝트 규칙)

        /*
         * 수량 합치기를 "읽고 → 계산하고 → 쓰기" 대신 조건부 UPDATE 한 번으로 한다.
         * 담기 버튼을 빠르게 두 번 누르면 두 요청이 같은 수량을 읽고 각자 써서 하나가 사라지거나 한도를 넘을 수 있다.
         * "지금 수량 + 추가 수량이 한도 이하일 때만 더한다"를 SQL에 넣으면 DB가 한 줄씩 차례로 판단해서 그런 일이 없다.
         *   - 바뀐 줄 1개: 이미 담겨 있었고 한도 안이라 더함
         *   - 바뀐 줄 0개: 처음 담는 상품이거나, 한도를 넘음 → INSERT를 시도해서 구분한다
         *     (INSERT가 중복 오류면 이미 담겨 있다는 뜻 = 한도 초과)
         * 드물게 UPDATE와 INSERT 사이에 다른 요청이 먼저 INSERT했다면, 한 번만 UPDATE를 다시 시도한다.
         */
        $update = $this->pdo->prepare(
            'UPDATE cart_items SET quantity = quantity + ?, updated_at = ?
              WHERE member_id = ? AND product_id = ? AND quantity + ? <= ?'
        );

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $update->execute([$quantity, $now, $memberId, $productId, $quantity, $limit]);
            if ($update->rowCount() === 1) {
                return new CartResult(true, null, self::message('added'));
            }

            if ($quantity > $limit) {
                break;   // 처음 담더라도 한도를 넘는다
            }

            try {
                $this->pdo->prepare(
                    'INSERT INTO cart_items (member_id, product_id, quantity, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
                )->execute([$memberId, $productId, $quantity, $now, $now]);

                return new CartResult(true, null, self::message('added'));
            } catch (PDOException $e) {
                // 1062 = 유일 제약(회원, 상품) 위반 = 이미 담겨 있음. 그 밖의 DB 오류는 숨기지 않고 그대로 던진다
                if (($e->errorInfo[1] ?? null) !== 1062) {
                    throw $e;
                }
            }
        }

        return self::refused($isDeal ? 'deal_limit' : 'limit', $limit);
    }

    /**
     * 장바구니 줄의 수량을 바꾼다 (13단계 Task 2, CI4 장바구니 컨트롤러에서 옮김). 수량이 한도 안인지는 부르는 쪽이 limit()으로 먼저 본다.
     * 쿼리에 member_id 조건을 둔다: 확인과 변경 사이에 무슨 일이 있어도 남의 줄은 못 건드리게
     */
    public function changeQuantity(int $memberId, int $itemId, int $quantity): void
    {
        $this->pdo->prepare('UPDATE cart_items SET quantity = ?, updated_at = ? WHERE id = ? AND member_id = ?')
            ->execute([$quantity, date('Y-m-d H:i:s'), $itemId, $memberId]);
    }

    /** 장바구니 줄을 뺀다. 본인 줄만 (changeQuantity와 같은 이유) */
    public function remove(int $memberId, int $itemId): void
    {
        $this->pdo->prepare('DELETE FROM cart_items WHERE id = ? AND member_id = ?')->execute([$itemId, $memberId]);
    }

    /**
     * 결과 이유 코드의 화면 문구. 담기 결과를 이유 코드로만 넘겨받는 화면(CI4 상품 목록: 돌아갈 주소에 ?cart=limit&max=3)도
     * 이 함수로 문구를 만든다: 문구가 한 곳에 있어 레거시 담기와 글자까지 같다.
     *
     * @param string $reason added | quantity | unavailable | sold_out | limit | deal_limit
     * @param int    $limit  limit일 때만 쓰는 한도 수량
     * @return string|null 모르는 코드면 null (주소로 받은 값을 그대로 믿지 않는다)
     */
    public static function message(string $reason, int $limit = 0): ?string
    {
        return match ($reason) {
            'added'       => '장바구니에 담았습니다.',
            'quantity'    => '수량은 1~' . self::MAX_QUANTITY . '개로 입력해 주세요.',
            'unavailable' => '담을 수 없는 상품입니다.',
            'sold_out'    => '품절된 상품입니다.',
            'limit'       => "더 담을 수 없습니다. 이 상품은 장바구니에 최대 {$limit}개까지 담을 수 있습니다.",
            'deal_limit'  => '특가 상품은 1인 1개만 살 수 있습니다. 이미 장바구니에 담겨 있습니다.',
            default       => null,
        };
    }

    private static function refused(string $reason, int $limit = 0): CartResult
    {
        return new CartResult(false, $reason, (string) self::message($reason, $limit), $limit);
    }
}
