<?php

namespace Tests\Shared;

use BuildMate\Shared\ShopFormat;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * 쇼핑몰 가격·재고 표시 공용 클래스 (5단계 Task 4, 레거시 bootstrap.php의 함수에서 옮김). 구현보다 먼저 썼다.
 *
 * 레거시 화면(메인·장바구니·상세)과 CI4로 옮긴 목록이 같은 HTML을 내야 하므로 글자 하나까지 확인한다.
 * 레거시 쪽 결과는 check-legacy-shop.sh(특가 표시 54단계 등)가 그대로 본다.
 */
final class ShopFormatTest extends CIUnitTestCase
{
    public function testPriceHasThousandsSeparators(): void
    {
        $this->assertSame('899,000', ShopFormat::price(899000));
        $this->assertSame('0', ShopFormat::price(0));
    }

    public function testStockStatusSaysSoldOutFewLeftOrInStock(): void
    {
        $this->assertSame(['out', '품절'], ShopFormat::stockStatus(0));
        $this->assertSame(['low', '3개 남음'], ShopFormat::stockStatus(3));
        $this->assertSame(['low', '5개 남음'], ShopFormat::stockStatus(ShopFormat::LOW_STOCK));
        $this->assertSame(['', '재고 있음'], ShopFormat::stockStatus(6));
    }

    public function testDealRemainingTextShowsDaysOnlyFromOneDay(): void
    {
        $this->assertSame('1일 01:01:01', ShopFormat::dealRemainingText(86400 + 3661));
        $this->assertSame('00:00:59', ShopFormat::dealRemainingText(59));
        $this->assertSame('00:00:00', ShopFormat::dealRemainingText(-5));
    }

    public function testPriceHtmlWithoutDealIsJustThePrice(): void
    {
        $this->assertSame('<p class="price">899,000<small>원</small></p>', ShopFormat::priceHtml(899000, null, 'p'));
    }

    public function testPriceHtmlWithDealShowsWasNowOffAndRemainingSeconds(): void
    {
        $now  = strtotime('2026-12-07 10:00:00');
        $html = ShopFormat::priceHtml(339000, ['price' => 299000, 'ends_at' => '2026-12-07 11:00:00'], 'span', $now);

        $this->assertStringStartsWith('<span class="price is-deal">', $html);
        $this->assertStringContainsString('339,000원</s> <b class="off">11%</b>', $html);   // 할인율은 내림 (11.8% → 11%)
        $this->assertStringContainsString('299,000<small>원</small>', $html);
        $this->assertStringContainsString('title="12월 7일 11:00까지"', $html);
        $this->assertStringContainsString('data-deal-remaining="3600">01:00:00</span>', $html);
    }
}
