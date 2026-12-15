<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 상품 상세 화면과 상세의 담기 (5단계 Task 5, 레거시 product.php에서 CI4로 이관 + 스펙표). 구현보다 먼저 썼다.
 * 레거시와 같은 화면인지는 scripts/compare-migration.sh(detail)가, 담기 규칙은 Tests\Shared\CartTest가 본다. 여기서는:
 * - 판매 중인 상품만. 숨김·없는 번호·0·앞에 0이 붙은 번호·아주 큰 번호는 모두 같은 404 문구 (500이 아니라)
 * - 담기 폼: CI4 주소와 토큰, 수량 한도 min(99, 재고), 품절이면 비활성 버튼, 특가면 1개
 * - 리뷰: 숨긴 리뷰는 개수·평균·목록에서 빠짐, 최근 20건, 작성자는 첫 글자 + **, 답변·내용은 이스케이프
 * - 스펙표: 카테고리 항목 순서대로 값이 있는 항목만, 숫자는 단위, 여러 값은 쉼표로. 값이 하나도 없으면 표 없음
 * - 상세에서 담으면 그 상세로 돌아오고 안내가 보인다
 */
final class ProductsDetailTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReviewFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $productId;   // 그래픽카드, 재고 3, 스펙 있음
    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database   = db_connect();
        $this->productId  = $this->reviewProduct($this->database, '빌드메이트랩', '시뮬레이션 RTX 12GB');
        $this->categoryId = (int) $this->database->table('products')->where('id', $this->productId)->get()->getRow()->category_id;
        $this->database->table('products')->where('id', $this->productId)->update([
            'stock' => 3, 'price' => 899000, 'description' => "첫 줄 <b>굵게</b>\n둘째 줄",
        ]);
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function body(TestResponse $result): string
    {
        // 테스트 환경의 응답 본문은 한글이 HTML 문자 참조로 바뀌어 있어 풀어서 비교한다
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 이스케이프 확인용: 한글 숫자 참조(&#51339;)만 풀고 &lt; 같은 이스케이프는 그대로 둔다 */
    private function escaped(TestResponse $result): string
    {
        return preg_replace_callback('/&#(\d+);/', static fn (array $m): string => mb_chr((int) $m[1], 'UTF-8'), (string) $result->getBody());
    }

    private function product(string $name, int $stock, string $status = 'on_sale'): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $this->categoryId, 'brand' => '테스트', 'name' => $name, 'price' => 100000,
            'stock' => $stock, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    private function attribute(string $code, string $name, string $type, int $order, ?string $unit = null, bool $multiple = false, bool $filterable = true): int
    {
        $this->database->table('spec_attributes')->insert([
            'category_id' => $this->categoryId, 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
            'is_multiple' => (int) $multiple, 'is_filterable' => (int) $filterable, 'sort_order' => $order,
        ]);

        return (int) $this->database->insertID();
    }

    private function option(int $attributeId, string $name, int $order): int
    {
        $this->database->table('spec_options')->insert(['attribute_id' => $attributeId, 'name' => $name, 'sort_order' => $order]);

        return (int) $this->database->insertID();
    }

    private function login(string $email = 'buyer@test.local'): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => $email, 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT), 'name' => '구매자',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt($email, 'pass1234!'));
    }

    // ----- 화면 -----

    public function test_guest_sees_the_product_with_a_ci4_add_form(): void
    {
        $result = $this->get("/products/{$this->productId}");

        $result->assertStatus(200);
        $body = $this->body($result);
        $this->assertStringContainsString('<title>시뮬레이션 RTX 12GB - BuildMate</title>', $body);
        $this->assertStringContainsString('<a href="/products?category=gpu">그래픽카드</a></div>', $body);   // 위치 표시
        $this->assertStringContainsString('<a href="/products?category=gpu" aria-current="page">그래픽카드</a>', $body);   // 머리글 강조
        $this->assertStringContainsString('<div class="brand">빌드메이트랩</div>', $body);
        $this->assertStringContainsString('<h1>시뮬레이션 RTX 12GB</h1>', $body);
        $this->assertStringContainsString('<p class="price">899,000<small>원</small></p>', $body);
        $this->assertStringContainsString('3개 남음', $body);
        $this->assertStringContainsString("action=\"/products/{$this->productId}/cart\"", $body);
        $this->assertStringContainsString('name="csrf_test_name"', $body);
        $this->assertStringContainsString("name=\"return\" value=\"/products/{$this->productId}\"", $body);
        $this->assertStringContainsString('name="quantity" value="1" min="1" max="3" required', $body);
        $this->assertStringContainsString("<a href=\"/login.php?return=%2Fproducts%2F{$this->productId}\">로그인</a>", $body);
        // 설명: 줄바꿈은 살리고 HTML은 글자로
        $this->assertStringContainsString('<p>첫 줄 &lt;b&gt;굵게&lt;/b&gt;<br>', $this->escaped($result));
    }

    public function test_hidden_missing_and_malformed_numbers_are_the_same_404(): void
    {
        $hidden = $this->product('숨긴 상품', 5, 'hidden');

        foreach ([$hidden, 999999, '0', '0012', '99999999999999999999'] as $id) {
            $result = $this->get("/products/{$id}");

            $result->assertStatus(404);
            $body = $this->body($result);
            $this->assertStringContainsString('<h1>찾는 상품이 없습니다.</h1>', $body, "/products/{$id}");
            $this->assertStringContainsString('class="site-head"', $body);   // CI4 기본 404가 아니라 쇼핑몰 화면
        }
    }

    public function test_sold_out_product_has_a_disabled_button_and_no_form(): void
    {
        $soldOut = $this->product('품절 상품', 0);

        $body = $this->body($this->get("/products/{$soldOut}"));

        $this->assertStringContainsString('<button class="btn" type="button" disabled>품절</button>', $body);
        $this->assertStringNotContainsString("/products/{$soldOut}/cart", $body);
    }

    public function test_deal_product_allows_only_one(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('special_deals')->insert([
            'product_id' => $this->productId, 'deal_price' => 799000, 'starts_at' => date('Y-m-d H:i:s', time() - 60),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600), 'created_at' => $now, 'updated_at' => $now,
        ]);

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('899,000원</s> <b class="off">11%</b>', $body);
        $this->assertStringContainsString('<p class="deal-rule">특가 상품은 한 사람이 1개만 살 수 있습니다.</p>', $body);
        $this->assertStringContainsString('name="quantity" value="1" min="1" max="1" required', $body);
        $this->assertStringContainsString('/assets/js/deal-countdown.js', $body);
    }

    public function test_reviews_skip_hidden_ones_and_escape_text(): void
    {
        $this->review($this->database, $this->productId, 'a@test.local', '김철수', 5, "좋아요 <script>\n둘째 줄", ['reply' => '<i>감사</i>합니다', 'replied_at' => '2026-12-05 10:00:00']);
        $this->review($this->database, $this->productId, 'b@test.local', '이영희', 2, '숨긴 광고 리뷰', ['is_hidden' => 1]);
        $reviewId = $this->review($this->database, $this->productId, 'c@test.local', '박민수', 4, '사진 있는 리뷰');
        $this->database->table('review_photos')->insert([
            'review_id' => $reviewId, 'file_name' => str_repeat('a', 32) . '.jpg', 'mime' => 'image/jpeg', 'size' => 100,
            'sort_order' => 1, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $photoId = (int) $this->database->insertID();

        $result = $this->get("/products/{$this->productId}");
        $body   = $this->body($result);
        $raw    = $this->escaped($result);

        $this->assertStringContainsString('<span class="total">2</span>', $body);   // 숨긴 리뷰는 세지 않는다
        $this->assertStringContainsString('<strong>4.5</strong>', $body);
        $this->assertStringContainsString('aria-label="평균 별점 5점 중 4.5점"', $body);
        $this->assertStringNotContainsString('숨긴 광고 리뷰', $body);
        $this->assertStringContainsString('<span>김**</span>', $body);
        $this->assertStringNotContainsString('김철수', $body);
        $this->assertStringContainsString('좋아요 &lt;script&gt;<br>', $raw);
        $this->assertStringContainsString('BuildMate 답변 <span>2026.12.05</span>', $body);
        $this->assertStringContainsString('&lt;i&gt;감사&lt;/i&gt;', $raw);
        $this->assertStringContainsString("<img src=\"/review_photo.php?id={$photoId}\" alt=\"리뷰 사진 1\"", $body);
    }

    /** 레거시 리뷰 쓰기가 ?review=written#reviews로 돌려보낸다 → 리뷰 구역 안에 안내. 다른 값·배열은 안내 없음 */
    public function test_written_review_notice_is_shown_inside_the_review_section(): void
    {
        $notice  = '리뷰를 등록했습니다.';
        $section = strstr($this->body($this->get("/products/{$this->productId}?review=written")), 'id="reviews"');

        $this->assertStringContainsString($notice, (string) $section);
        foreach (['', '?review=other', '?review[]=written'] as $query) {
            $this->assertStringNotContainsString($notice, $this->body($this->get("/products/{$this->productId}{$query}")));
        }
    }

    public function test_only_the_latest_20_reviews_are_listed(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $this->review($this->database, $this->productId, "r{$i}@test.local", "회원{$i}", 5, "리뷰 번호 {$i}번", [
                'created_at' => date('Y-m-d H:i:s', strtotime('2026-12-01') + $i * 60),
            ]);
        }

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('<span class="total">21</span>', $body);
        $this->assertSame(20, substr_count($body, '<li class="review">'));
        $this->assertStringContainsString('리뷰 번호 21번', $body);
        $this->assertStringNotContainsString('리뷰 번호 1번<', $body);   // 가장 오래된 것이 빠진다
    }

    public function test_no_reviews_shows_how_to_write_one(): void
    {
        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('<span class="total">0</span>', $body);
        $this->assertStringContainsString('아직 리뷰가 없습니다.', $body);
        $this->assertStringNotContainsString('reviews-average', $body);
    }

    // ----- 스펙표 -----

    public function test_spec_table_lists_only_filled_items_in_order(): void
    {
        $length  = $this->attribute('gpu.length', '길이', 'number', 3, 'mm');
        $chipset = $this->attribute('gpu.chipset', '칩셋', 'option', 1);
        $ports   = $this->attribute('gpu.ports', '출력 단자', 'option', 2, multiple: true);
        $this->attribute('gpu.power', '소비전력', 'number', 4, 'W');   // 값 없음 → 표시 안 함
        $rtx  = $this->option($chipset, 'RTX <5070>', 1);
        $dp   = $this->option($ports, 'DP', 1);
        $hdmi = $this->option($ports, 'HDMI', 2);
        $this->database->table('product_spec_numbers')->insert(['product_id' => $this->productId, 'attribute_id' => $length, 'value' => 1305]);
        foreach ([[$chipset, $rtx], [$ports, $hdmi], [$ports, $dp]] as [$attributeId, $optionId]) {
            $this->database->table('product_spec_options')->insert(['product_id' => $this->productId, 'attribute_id' => $attributeId, 'option_id' => $optionId]);
        }

        $result = $this->get("/products/{$this->productId}");
        $body   = $this->body($result);

        $this->assertMatchesRegularExpression(
            '#<th scope="row">칩셋</th>\s*<td>RTX <5070></td>.*<th scope="row">출력 단자</th>\s*<td>DP, HDMI</td>.*<th scope="row">길이</th>\s*<td>1,305mm</td>#s',
            $body,
        );
        $this->assertStringNotContainsString('소비전력', $body);
        $this->assertStringContainsString('RTX &lt;5070&gt;', $this->escaped($result));   // 선택지 이름도 이스케이프
    }

    public function test_spec_table_splits_main_and_detail_groups(): void
    {
        // 8단계 Task 4: 필터에 쓰는 항목 = 주요 스펙, 그 밖 = 상세 스펙 (각 묶음 안은 정의 순서)
        $length = $this->attribute('gpu.length', '길이', 'number', 1, 'mm');
        $boost  = $this->attribute('gpu.boost_clock', '부스트 클럭', 'number', 2, 'MHz', filterable: false);
        $fans   = $this->attribute('gpu.fans', '팬 수', 'number', 3, '개', filterable: false);
        foreach ([[$length, 281], [$boost, 2565], [$fans, 3]] as [$attributeId, $value]) {
            $this->database->table('product_spec_numbers')->insert(['product_id' => $this->productId, 'attribute_id' => $attributeId, 'value' => $value]);
        }

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertMatchesRegularExpression(
            '#<caption>주요 스펙</caption>.*<th scope="row">길이</th>\s*<td>281mm</td>.*</table>.*'
            . '<caption>상세 스펙</caption>.*<th scope="row">부스트 클럭</th>\s*<td>2,565MHz</td>.*<th scope="row">팬 수</th>\s*<td>3개</td>#s',
            $body,
        );
    }

    public function test_spec_table_without_detail_values_shows_only_main_group(): void
    {
        $length = $this->attribute('gpu.length', '길이', 'number', 1, 'mm');
        $this->attribute('gpu.fans', '팬 수', 'number', 2, '개', filterable: false);   // 값 없음 → 상세 묶음 자체가 없음
        $this->database->table('product_spec_numbers')->insert(['product_id' => $this->productId, 'attribute_id' => $length, 'value' => 281]);

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('<caption>주요 스펙</caption>', $body);
        $this->assertStringNotContainsString('상세 스펙', $body);
    }

    public function test_product_without_specs_has_no_spec_table(): void
    {
        $this->attribute('gpu.length', '길이', 'number', 1, 'mm');

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringNotContainsString('spec-table', $body);
    }

    // ----- 상세에서 담기 -----

    public function test_guest_add_from_detail_returns_there_after_login(): void
    {
        $result = $this->post("/products/{$this->productId}/cart", [
            'quantity' => '2', 'return' => "/products/{$this->productId}", 'csrf_test_name' => service('security')->getHash(),
        ]);

        $result->assertStatus(303);
        $result->assertRedirectTo("/login.php?return=%2Fproducts%2F{$this->productId}&reason=cart");
    }

    public function test_member_add_from_detail_comes_back_with_a_notice(): void
    {
        $this->login();

        $result = $this->post("/products/{$this->productId}/cart", [
            'quantity' => '2', 'return' => "/products/{$this->productId}", 'csrf_test_name' => service('security')->getHash(),
        ]);

        $result->assertRedirectTo("/products/{$this->productId}?cart=added");
        $this->assertSame(2, (int) $this->database->table('cart_items')->where('product_id', $this->productId)->get()->getRow()->quantity);

        $body = $this->body($this->get("/products/{$this->productId}?cart=added"));
        $this->assertMatchesRegularExpression('/<p class="flash flash-success" role="status">\s*장바구니에 담았습니다\./', $body);
        $this->assertStringContainsString("name=\"return\" value=\"/products/{$this->productId}\"", $body);
    }

    public function test_add_with_a_huge_product_number_is_refused_not_500(): void
    {
        $this->login();

        $result = $this->post('/products/99999999999999999999/cart', [
            'quantity' => '1', 'return' => '/products', 'csrf_test_name' => service('security')->getHash(),
        ]);

        $result->assertStatus(303);
        $result->assertRedirectTo('/products?cart=unavailable');
    }

    // ----- 8단계 Task 2: 가격 변동 -----

    /** 최근 1년 판매가: 정가 949,000 → 899,000, 그 사이 특가 849,000 일주일. 지금·최저(특가)·최고, 그래프, 바뀐 날 표, 시뮬레이션 표기 */
    public function test_detail_shows_price_history_with_the_deal_as_the_low(): void
    {
        $at = static fn (string $ago): string => date('Y-m-d 10:00:00', strtotime($ago));
        foreach ([[949000, '-200 days'], [899000, '-50 days']] as [$price, $ago]) {
            $this->database->table('product_price_history')->insert(['product_id' => $this->productId, 'price' => $price, 'starts_at' => $at($ago)]);
        }
        $this->database->table('special_deals')->insert([
            'product_id' => $this->productId, 'deal_price' => 849000, 'starts_at' => $at('-20 days'), 'ends_at' => $at('-13 days'),
            'created_at' => $at('-21 days'), 'updated_at' => $at('-21 days'),
        ]);

        $html = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('<section class="price-history" aria-labelledby="price-title">', $html);
        $this->assertLessThan(strpos($html, 'class="desc"'), strpos($html, 'class="price-history"'), '구매 상자 아래, 설명 위');
        $this->assertMatchesRegularExpression('#<svg class="price-chart"[^>]*role="img"[^>]*aria-label="최근 1년 판매가: 최저 849,000원, 최고 949,000원, 지금 899,000원"#', $html);
        $this->assertStringContainsString('class="price-line"', $html);
        $this->assertSame(1, substr_count($html, 'class="price-deal"'), '특가 구간 하나');
        $this->assertMatchesRegularExpression('#<dt>지금</dt>\s*<dd>899,000원</dd>#', $html);
        $this->assertMatchesRegularExpression('#<dt>최저</dt>\s*<dd>849,000원 <span class="price-tag">특가</span>#', $html);
        $this->assertMatchesRegularExpression('#<dt>최고</dt>\s*<dd>949,000원#', $html);
        // 바뀐 날 표: 정가 949,000(기간 첫날) → 특가 849,000 → 정가 899,000. 최신이 위
        preg_match_all('#<tr><td><time[^>]*>[^<]+</time></td><td>([\d,]+원)</td><td>(정가|특가)</td></tr>#', $html, $rows, PREG_SET_ORDER);
        $this->assertSame([['899,000원', '정가'], ['849,000원', '특가'], ['899,000원', '정가'], ['949,000원', '정가']],
            array_map(static fn (array $r): array => [$r[1], $r[2]], $rows));
        $this->assertStringContainsString('가격 이력은 시뮬레이션 값입니다.', $html);
    }

    public function test_product_without_history_still_shows_its_flat_price(): void
    {
        $html = $this->body($this->get("/products/{$this->productId}"));

        $this->assertMatchesRegularExpression('#aria-label="[^"]*최저 899,000원, 최고 899,000원, 지금 899,000원"#', $html);
        $this->assertStringNotContainsString('class="price-deal"', $html);
    }
}
