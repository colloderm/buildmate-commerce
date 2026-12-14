<?php

namespace Tests\Feature;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Tests\Support\QuestionFixture;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 상품 상세의 Q&A 구역과 질문 남기기 (8단계 Task 3). 구현보다 먼저 썼다.
 * 질문 자격·글자 수·비공개 규칙은 ProductQuestionsTest가 보고, 여기서는 화면 경계를 본다:
 * - 비로그인: 질문 목록(비공개는 가림) + 로그인 링크, 폼 없음
 * - 안 산 회원: 왜 못 쓰는지 안내, 폼 없음. 산 회원: 폼
 * - 질문 POST: 성공·거부 모두 303으로 상세의 Q&A 구역(?qna=코드#qna), 비로그인은 로그인 화면, 숨김 상품은 404
 * - 질문·답변은 이스케이프
 */
final class ProductQuestionsPageTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReviewFixture;
    use QuestionFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database  = db_connect();
        $this->productId = $this->reviewProduct($this->database, '빌드메이트랩', '시뮬레이션 RTX 12GB');
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 이스케이프 확인용: 한글 숫자 참조만 풀고 &lt; 같은 이스케이프는 그대로 둔다 */
    private function escaped(TestResponse $result): string
    {
        return preg_replace_callback('/&#(\d+);/', static fn (array $m): string => mb_chr((int) $m[1], 'UTF-8'), (string) $result->getBody());
    }

    private function loginAs(string $email): void
    {
        $this->member($this->database, $email);
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt($email, 'pass1234!'));
    }

    private function ask(array $fields): TestResponse
    {
        return $this->post("/products/{$this->productId}/questions", $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    public function test_guest_sees_questions_with_private_ones_masked_and_a_login_link(): void
    {
        $buyer = $this->purchase($this->database, $this->productId, 'buyer@test.local', 'paid', '김구매');
        $this->question($this->database, $this->productId, $buyer, '권장 파워는 몇 W인가요?', false, [
            'answer' => '650W 이상을 권장합니다.', 'answered_at' => date('Y-m-d H:i:s'),
        ]);
        $this->question($this->database, $this->productId, $buyer, '주문 배송지를 바꾸고 싶어요', true);

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('id="qna"', $body);
        $this->assertMatchesRegularExpression('/상품 Q&A <span class="total">2<\/span>/', $body);
        $this->assertStringContainsString('권장 파워는 몇 W인가요?', $body);
        $this->assertStringContainsString('650W 이상을 권장합니다.', $body);
        $this->assertStringNotContainsString('주문 배송지를 바꾸고 싶어요', $body);
        $this->assertStringContainsString('비공개 질문입니다', $body);
        $this->assertStringNotContainsString("action=\"/products/{$this->productId}/questions\"", $body);
        $this->assertStringContainsString("/login.php?return=%2Fproducts%2F{$this->productId}", $body);
    }

    public function test_member_who_did_not_buy_sees_why_and_no_form(): void
    {
        $this->loginAs('looker@test.local');

        $body = $this->body($this->get("/products/{$this->productId}"));

        $this->assertStringContainsString('이 상품을 구매한 회원만 질문할 수 있습니다', $body);
        $this->assertStringNotContainsString("action=\"/products/{$this->productId}/questions\"", $body);
    }

    public function test_buyer_asks_a_private_question_and_sees_it_with_a_notice(): void
    {
        $this->purchase($this->database, $this->productId, 'buyer@test.local', 'shipping');
        $this->loginAs('buyer@test.local');
        $this->assertStringContainsString("action=\"/products/{$this->productId}/questions\"", $this->body($this->get("/products/{$this->productId}")));

        $result = $this->ask(['content' => '설치 기사 방문이 되나요?', 'private' => '1']);

        $result->assertStatus(303);
        $result->assertRedirectTo("/products/{$this->productId}?qna=asked#qna");
        $row = $this->database->table('product_questions')->get()->getRowArray();
        $this->assertSame('설치 기사 방문이 되나요?', $row['content']);
        $this->assertSame(1, (int) $row['is_private']);

        $body = $this->body($this->get("/products/{$this->productId}?qna=asked"));
        $this->assertStringContainsString('질문을 남겼습니다', $body);
        $this->assertStringContainsString('설치 기사 방문이 되나요?', $body);   // 내 비공개 질문은 나에게 보인다
        $this->assertStringContainsString('내 질문', $body);
    }

    public function test_rejected_questions_come_back_with_the_reason(): void
    {
        $this->loginAs('looker@test.local');
        $this->ask(['content' => '살 수 있나요? 재고 문의입니다.'])->assertRedirectTo("/products/{$this->productId}?qna=buyer#qna");

        $this->purchase($this->database, $this->productId, 'looker@test.local', 'paid');
        $this->ask(['content' => '짧음'])->assertRedirectTo("/products/{$this->productId}?qna=content#qna");
        $this->assertSame(0, $this->database->table('product_questions')->countAllResults());

        $this->assertStringContainsString('5자 이상', $this->body($this->get("/products/{$this->productId}?qna=content")));
    }

    public function test_guest_post_goes_to_login_and_hidden_product_is_404(): void
    {
        $this->ask(['content' => '비로그인 질문입니다'])->assertRedirectTo("/login.php?return=%2Fproducts%2F{$this->productId}");

        $this->database->table('products')->where('id', $this->productId)->update(['status' => 'hidden']);
        $this->loginAs('looker@test.local');
        $this->ask(['content' => '숨긴 상품 질문입니다'])->assertStatus(404);
        $this->assertSame(0, $this->database->table('product_questions')->countAllResults());
    }

    public function test_question_and_answer_are_escaped(): void
    {
        $buyer = $this->purchase($this->database, $this->productId, 'buyer@test.local');
        $this->question($this->database, $this->productId, $buyer, '<script>alert(1)</script> 되나요?', false, [
            'answer' => '<b>됩니다</b>', 'answered_at' => date('Y-m-d H:i:s'),
        ]);

        $body = $this->escaped($this->get("/products/{$this->productId}"));

        $this->assertStringNotContainsString('<script>alert(1)</script>', $body);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; 되나요?', $body);
        $this->assertStringContainsString('&lt;b&gt;됩니다&lt;/b&gt;', $body);
    }

    // ===== 9단계 Task 3: 리뷰·Q&A 쪽 번호 (구현보다 먼저 썼다) =====

    /** 리뷰 21개·질문 21개(가장 오래된 질문은 비공개). 오래된 것부터 넣어 1번이 가장 오래된 글 */
    private function seedPages(): void
    {
        $author = $this->purchase($this->database, $this->productId, 'author@test.local');
        for ($i = 1; $i <= 21; $i++) {
            $this->review($this->database, $this->productId, "r{$i}@test.local", "회원{$i}", 5, "리뷰 {$i}번 내용", [
                'created_at' => date('Y-m-d H:i:s', strtotime('2026-12-01') + $i * 60),
            ]);
            $this->question($this->database, $this->productId, $author, "질문 {$i}번 내용", $i === 1);
        }
    }

    public function test_reviews_and_questions_page_separately_and_keep_each_others_page(): void
    {
        $this->seedPages();
        $id = $this->productId;

        $first = $this->body($this->get("/products/{$id}"));
        $this->assertSame(40, substr_count($first, '<li class="review'), '1쪽은 리뷰 20 + 질문 20');
        $this->assertStringContainsString("href=\"/products/{$id}?review_page=2#reviews\"", $first);
        $this->assertStringContainsString("href=\"/products/{$id}?qna_page=2#qna\"", $first);

        $both = $this->body($this->get("/products/{$id}?review_page=2&qna_page=2"));
        $this->assertStringContainsString('리뷰 1번 내용', $both);
        $this->assertStringNotContainsString('리뷰 2번 내용', $both);
        $this->assertStringContainsString('비공개 질문입니다.', $both, '2쪽에서도 비공개 질문은 가려진다');
        $this->assertStringNotContainsString('질문 1번 내용', $both);
        $this->assertStringNotContainsString('질문 2번 내용', $both);
        // 리뷰 1쪽으로 가는 링크는 Q&A 2쪽을, Q&A 1쪽으로 가는 링크는 리뷰 2쪽을 그대로 둔다
        $this->assertStringContainsString("href=\"/products/{$id}?qna_page=2#reviews\"", $both);
        $this->assertStringContainsString("href=\"/products/{$id}?review_page=2#qna\"", $both);
    }

    public function test_odd_page_numbers_fall_back_safely(): void
    {
        $this->seedPages();
        $id = $this->productId;

        $odd = $this->body($this->get("/products/{$id}?review_page=abc&qna_page[]=2"));
        $this->assertStringContainsString('리뷰 21번 내용', $odd, '글자·배열 쪽 번호는 1쪽');
        $this->assertStringContainsString('질문 21번 내용', $odd);

        $big = $this->body($this->get("/products/{$id}?review_page=999999999999&qna_page=50"));
        $this->assertStringContainsString('리뷰 1번 내용', $big, '없는 쪽은 마지막 쪽');
        $this->assertStringNotContainsString('리뷰 21번 내용', $big);
        $this->assertStringContainsString('비공개 질문입니다.', $big);
    }

    public function test_twenty_or_fewer_shows_no_pager(): void
    {
        $author = $this->purchase($this->database, $this->productId, 'author@test.local');
        $this->question($this->database, $this->productId, $author, '질문 하나입니다');

        $body = $this->body($this->get("/products/{$this->productId}"));
        $this->assertStringNotContainsString('qna_page=', $body);
        $this->assertStringNotContainsString('review_page=', $body);
    }
}
