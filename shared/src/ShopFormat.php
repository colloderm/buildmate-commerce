<?php

declare(strict_types=1);

namespace BuildMate\Shared;

/**
 * 쇼핑몰 가격·재고 표시 (5단계 Task 4, 레거시 bootstrap.php의 format_price·stock_status·deal_remaining_text·price_html에서 옮김).
 *
 * 왜 공용 클래스인가: 상품 목록은 CI4로 옮겼지만 메인·장바구니(레거시)도 같은 특가 가격 표시를 쓴다.
 * 복사본을 두면 특가 표시를 고칠 때 한쪽만 바뀌므로, SpecialDeals·Cart처럼 양쪽이 같은 코드를 쓴다.
 * 레거시 함수들은 이 클래스를 부르는 얇은 함수로 남아 있다 (레거시 화면 코드는 바꾸지 않음).
 *
 * HTML 이스케이프는 레거시 e()와 같은 방식(htmlspecialchars)으로 직접 한다: CI4 esc()와 결과 글자가 달라지면
 * 레거시 검증 스크립트·이관 비교가 어긋난다. 들어가는 값은 숫자와 날짜뿐이다.
 */
final class ShopFormat
{
    /** 재고가 이 수 이하면 "N개 남음"으로 강조한다 */
    public const LOW_STOCK = 5;

    /** 가격을 세 자리마다 쉼표로 (899000 → "899,000"). "원"은 화면에서 작은 글씨로 붙인다 */
    public static function price(int $price): string
    {
        return number_format($price);
    }

    /**
     * 재고 표시용 [CSS 클래스, 문구]. 모든 화면이 같은 기준을 쓰게 한 곳에 둔다.
     *   0 → ['out', '품절'] / 1~LOW_STOCK → ['low', 'N개 남음'] / 그 이상 → ['', '재고 있음']
     *
     * @return array{0: string, 1: string}
     */
    public static function stockStatus(int $stock): array
    {
        if ($stock <= 0) {
            return ['out', '품절'];
        }

        if ($stock <= self::LOW_STOCK) {
            return ['low', "{$stock}개 남음"];
        }

        return ['', '재고 있음'];
    }

    /**
     * 특가 남은 시간 글자: "6일 23:59:12", 하루 미만이면 "23:59:12".
     * 처음 화면은 서버가 이 글자로 그리고, 이후 1초마다 assets/js/deal-countdown.js가 같은 모양으로 바꾼다.
     */
    public static function dealRemainingText(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $clock   = sprintf('%02d:%02d:%02d', intdiv($seconds % 86400, 3600), intdiv($seconds % 3600, 60), $seconds % 60);

        return $seconds >= 86400 ? intdiv($seconds, 86400) . '일 ' . $clock : $clock;
    }

    /**
     * 가격 표시 HTML. 특가 중이면 정가(취소선)·할인율·특가 가격·남은 시간(초 단위로 줄어듦), 아니면 가격만.
     *
     * @param array{price: int, ends_at: string}|null $deal SpecialDeals::active()의 한 항목
     * @param int|null $now 지금 시각(테스트용). 남은 초를 서버 시계로 계산한다: 고객 PC 시계가 틀려도 서버 기준으로 0이 된다
     */
    public static function priceHtml(int $price, ?array $deal, string $tag = 'span', ?int $now = null): string
    {
        if ($deal === null) {
            return "<{$tag} class=\"price\">" . self::e(self::price($price)) . '<small>원</small></' . $tag . '>';
        }

        $off       = (int) floor(($price - $deal['price']) * 100 / $price);   // 할인율은 내림 (실제보다 크게 보이지 않게)
        $until     = date('n월 j일 H:i', strtotime($deal['ends_at']));
        $remaining = strtotime($deal['ends_at']) - ($now ?? time());

        // 한 요소 안에 모두 넣는다: 목록·장바구니의 격자 칸 배치가 특가 여부와 상관없이 같게
        return "<{$tag} class=\"price is-deal\">"
            . '<span class="was"><s><span class="sr-only">정가 </span>' . self::e(self::price($price)) . '원</s> <b class="off">' . $off . '%</b></span>'
            . '<span class="now"><span class="sr-only">특가 </span>' . self::e(self::price($deal['price'])) . '<small>원</small></span>'
            // 화면 읽기 프로그램에는 1초마다 바뀌는 숫자 대신 끝나는 시각을 한 번 읽어 준다
            . '<span class="deal-until" title="' . self::e($until) . '까지"><span class="deal-tag">특가</span>'
            . '<span class="sr-only">' . self::e($until) . '까지</span>'
            . '<span class="deal-clock" aria-hidden="true" data-deal-remaining="' . $remaining . '">' . self::e(self::dealRemainingText($remaining)) . '</span>'
            . '<span aria-hidden="true">남음</span></span>'
            . "</{$tag}>";
    }

    /** 레거시 e()와 같은 이스케이프 */
    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
