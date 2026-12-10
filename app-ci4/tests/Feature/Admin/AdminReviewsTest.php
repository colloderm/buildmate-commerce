<?php

namespace Tests\Feature\Admin;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 관리자 리뷰 화면 (4단계 Task 10). 구현보다 먼저 썼다.
 * 숨김·답변 규칙과 로그 값은 ReviewModerationTest가 보고, 여기서는 화면 경계를 본다:
 * - 목록: 보임/숨김, 답변 없음, 별점, 상품명으로 거르기. viewer에게는 작성자 이름을 가린다
 * - 리뷰 화면: 내용·사진·주문, 숨김/다시 보이기·답변 폼. 답변은 이스케이프해서 보여 준다
 * - 바꾸기: owner·operator만. 성공 303 + 안내, 틀린 입력 422 + 이유 + 입력값 유지. viewer는 폼이 없고 POST 403
 * - 관리자 사진 주소: 숨긴 리뷰 사진도 보인다(쇼핑몰 주소는 404). nosniff·CSP
 * - 첫 화면 "답변 없는 리뷰" 숫자, 작업 로그 화면의 이름과 대상
 */
final class AdminReviewsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReviewFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    /** 관리자 사진 주소가 읽는 폴더 (레거시 REVIEW_PHOTO_DIR과 같은 곳) */
    private const PHOTO_DIR = ROOTPATH . '../legacy/storage/review-photos';

    private BaseConnection $database;
    private int $productId;
    private int $reviewId;
    private ?string $photoFile = null;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database  = db_connect();
        $this->productId = $this->reviewProduct($this->database, '빌드메이트랩', '시뮬레이션 그래픽카드');
        $this->reviewId  = $this->review($this->database, $this->productId, 'kim.buyer@test.local', '김구매', 2, '팬 소음이 큽니다.');
    }

    protected function tearDown(): void
    {
        if ($this->photoFile !== null && is_file(self::PHOTO_DIR . '/' . $this->photoFile)) {
            unlink(self::PHOTO_DIR . '/' . $this->photoFile);
        }
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()]);

        return $id;
    }

    private function postWithCsrf(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** 목록에 나온 리뷰 번호들 (줄마다 data-review="번호"), 정렬해서 */
    private function listed(string $query = ''): array
    {
        preg_match_all('/data-review="(\d+)"/', (string) $this->get('/admin/reviews' . $query)->getBody(), $m);
        $ids = array_map('intval', $m[1]);
        sort($ids);

        return $ids;
    }

    private function row(): array
    {
        return $this->database->table('reviews')->where('id', $this->reviewId)->get()->getRowArray();
    }

    /** 리뷰에 사진 한 장 (1x1 PNG를 실제 폴더에 쓴다: 관리자 사진 주소가 파일을 읽는지까지 본다) */
    private function photo(): int
    {
        $this->photoFile = bin2hex(random_bytes(16)) . '.png';
        file_put_contents(self::PHOTO_DIR . '/' . $this->photoFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true));
        $this->database->table('review_photos')->insert([
            'review_id' => $this->reviewId, 'file_name' => $this->photoFile, 'mime' => 'image/png',
            'size' => filesize(self::PHOTO_DIR . '/' . $this->photoFile), 'sort_order' => 1, 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return (int) $this->database->insertID();
    }

    // ----- 목록 -----

    public function test_list_filters_by_state_reply_rating_and_product(): void
    {
        $this->loginAs('operator');
        $other   = $this->reviewProduct($this->database, '테스트전자', '조용한 파워 750W');
        $hidden  = $this->review($this->database, $other, 'lee@test.local', '이구매', 1, '광고 글', ['is_hidden' => 1, 'hidden_reason' => '광고']);
        $replied = $this->review($this->database, $other, 'park@test.local', '박구매', 5, '조용합니다.', ['reply' => '감사합니다.', 'replied_at' => date('Y-m-d H:i:s')]);

        $this->assertSame([$this->reviewId, $hidden, $replied], $this->listed());
        $this->assertSame([$hidden], $this->listed('?state=hidden'));
        $this->assertSame([$this->reviewId, $replied], $this->listed('?state=shown'));
        $this->assertSame([$this->reviewId, $hidden], $this->listed('?reply=none'));
        $this->assertSame([$replied], $this->listed('?rating=5'));
        $this->assertSame([$hidden, $replied], $this->listed('?q=' . urlencode('파워')));   // 상품명 가운데 글자도
        $this->assertSame([], $this->listed('?q=%25'));                                     // %는 글자 그대로
    }

    /** viewer(체험 관리자): 작성자 이름을 가리고, 폼이 없고, POST는 403. 아무것도 안 바뀐다 */
    /** 세기·건너뛰기는 리뷰 표만, 상품·회원은 보여 줄 줄만 읽는다 (6단계 Task 7: 리뷰 10만 건에서 0.3~0.7초였다) */
    public function test_products_and_members_are_read_only_for_the_shown_rows(): void
    {
        $this->loginAs('operator');
        $queries = [];
        $listen  = static function ($query) use (&$queries): void {
            $queries[] = (string) $query;
        };
        Events::on('DBQuery', $listen);
        $this->assertSame([$this->reviewId], $this->listed('?state=shown&q=' . urlencode('그래픽')));
        Events::removeListener('DBQuery', $listen);

        $joined = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'FROM `reviews`') && str_contains($sql, 'JOIN')));
        $this->assertCount(1, $joined);
        $this->assertMatchesRegularExpression('/`r`\.`id` IN \(/', $joined[0]);
    }

    public function test_viewer_sees_masked_author_and_cannot_change(): void
    {
        $this->loginAs('viewer');

        $list = $this->body($this->get('/admin/reviews'));
        $this->assertStringContainsString('김**', $list);
        $this->assertStringNotContainsString('김구매', $list);

        $page = $this->body($this->get("/admin/reviews/{$this->reviewId}"));
        $this->assertStringContainsString('팬 소음이 큽니다.', $page);
        $this->assertStringNotContainsString('김구매', $page);
        $this->assertStringNotContainsString('/hide"', $page);
        $this->assertStringNotContainsString('/reply"', $page);

        $this->postWithCsrf("/admin/reviews/{$this->reviewId}/hide", ['reason' => '광고'])->assertStatus(403);
        $this->postWithCsrf("/admin/reviews/{$this->reviewId}/reply", ['reply' => '안녕하세요'])->assertStatus(403);
        $this->assertSame('0', (string) $this->row()['is_hidden']);
        $this->assertNull($this->row()['reply']);
    }

    // ----- 리뷰 화면과 바꾸기 -----

    public function test_review_page_shows_content_order_and_forms(): void
    {
        $this->loginAs('owner');

        $body = $this->body($this->get("/admin/reviews/{$this->reviewId}"));

        $this->assertStringContainsString('김구매', $body);
        $this->assertStringContainsString('팬 소음이 큽니다.', $body);
        $this->assertStringContainsString('빌드메이트랩 시뮬레이션 그래픽카드', $body);
        $this->assertMatchesRegularExpression('#/admin/orders/BM-R[0-9a-f]{8}#', $body);
        $this->assertStringContainsString("/admin/reviews/{$this->reviewId}/hide", $body);
        $this->assertStringContainsString("/admin/reviews/{$this->reviewId}/reply", $body);
    }

    public function test_unknown_review_is_404(): void
    {
        $this->loginAs('owner');

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/reviews/' . ($this->reviewId + 999));
    }

    public function test_hide_then_show_redirect_with_result(): void
    {
        $this->loginAs('operator');

        $result = $this->postWithCsrf("/admin/reviews/{$this->reviewId}/hide", ['reason' => '욕설']);
        $result->assertStatus(303);
        $result->assertRedirectTo("/admin/reviews/{$this->reviewId}");
        $this->assertStringContainsString('숨겼습니다', session('admin_result')['message']);
        $this->assertSame('1', (string) $this->row()['is_hidden']);

        $this->assertStringContainsString('욕설', $this->body($this->get("/admin/reviews/{$this->reviewId}")));   // 숨긴 이유가 보인다

        $this->postWithCsrf("/admin/reviews/{$this->reviewId}/show")->assertStatus(303);
        $this->assertSame('0', (string) $this->row()['is_hidden']);
    }

    /** 사유 없는 숨김은 422로 같은 화면에 이유. 아무것도 안 바뀐다 */
    public function test_hide_without_reason_is_422(): void
    {
        $this->loginAs('operator');

        $result = $this->postWithCsrf("/admin/reviews/{$this->reviewId}/hide", ['reason' => ' ']);

        $result->assertStatus(422);
        $this->assertStringContainsString('사유를', $this->body($result));
        $this->assertSame('0', (string) $this->row()['is_hidden']);
    }

    /** 답변은 저장되고, 화면에는 이스케이프되어 글자로 보인다. 너무 길면 422 + 입력값 유지 */
    public function test_reply_is_saved_and_escaped(): void
    {
        $this->loginAs('operator');

        $this->postWithCsrf("/admin/reviews/{$this->reviewId}/reply", ['reply' => '<script>alert(1)</script> 교환해 드리겠습니다.'])->assertStatus(303);

        $raw = (string) $this->get("/admin/reviews/{$this->reviewId}")->getBody();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $raw);
        $this->assertStringContainsString('&lt;script&gt;', $raw);

        $long   = str_repeat('가', 1001);
        $result = $this->postWithCsrf("/admin/reviews/{$this->reviewId}/reply", ['reply' => $long]);
        $result->assertStatus(422);
        $this->assertStringContainsString('1,000자', $this->body($result));
        $this->assertStringContainsString($long, $this->body($result));
    }

    // ----- 사진 -----

    /** 관리자 주소는 숨긴 리뷰 사진도 내려 준다. 형식은 저장된 값으로 고정 + nosniff·CSP. 없는 번호는 404 */
    public function test_admin_photo_serves_hidden_review_photo_safely(): void
    {
        $photoId = $this->photo();
        $this->database->table('reviews')->where('id', $this->reviewId)->update(['is_hidden' => 1, 'hidden_reason' => '확인 중']);
        $this->loginAs('viewer');

        $this->assertStringContainsString("/admin/reviews/photos/{$photoId}", (string) $this->get('/admin/reviews')->getBody());   // 목록 썸네일

        $result = $this->get("/admin/reviews/photos/{$photoId}");
        $result->assertStatus(200);
        $result->assertHeader('Content-Type', 'image/png');
        $result->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("default-src 'none'", $result->response()->getHeaderLine('Content-Security-Policy'));
        // response()->getBody(): TestResponse::getBody()는 DOMParser를 거쳐 HTML로 감싸므로 이미지 바이트는 응답 객체에서 직접 읽는다
        $this->assertSame(file_get_contents(self::PHOTO_DIR . '/' . $this->photoFile), (string) $result->response()->getBody());

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/reviews/photos/' . ($photoId + 999));
    }

    // ----- 첫 화면 · 작업 로그 -----

    /** "답변 없는 리뷰" = 쇼핑몰에 보이는데 답변이 없는 리뷰. 누르면 그 목록으로 */
    public function test_home_counts_unanswered_visible_reviews(): void
    {
        $this->review($this->database, $this->productId, 'lee@test.local', '이구매', 1, '광고', ['is_hidden' => 1]);
        $this->review($this->database, $this->productId, 'park@test.local', '박구매', 5, '좋아요', ['reply' => '감사합니다.']);
        $this->loginAs('viewer');

        $body = (string) $this->get('/admin')->getBody();

        $this->assertMatchesRegularExpression('/data-count="unanswered-reviews">1</', $body);
        $this->assertStringContainsString('/admin/reviews?state=shown&amp;reply=none', $body);
    }

    public function test_logs_page_names_review_actions_and_target(): void
    {
        $this->loginAs('owner');
        $this->postWithCsrf("/admin/reviews/{$this->reviewId}/hide", ['reason' => '광고 글'])->assertStatus(303);
        $this->postWithCsrf("/admin/reviews/{$this->reviewId}/reply", ['reply' => '확인했습니다.'])->assertStatus(303);

        $body = $this->body($this->get('/admin/logs'));

        $this->assertStringContainsString('리뷰 숨김', $body);
        $this->assertStringContainsString('리뷰 답변', $body);
        $this->assertStringContainsString("리뷰 #{$this->reviewId} · 빌드메이트랩 시뮬레이션 그래픽카드", $body);
        $this->assertStringContainsString('쇼핑몰: 보임 → 숨김', $body);
        $this->assertStringContainsString('사유: 광고 글', $body);
        $this->assertStringContainsString('답변: (없음) → 확인했습니다.', $body);
    }
}
