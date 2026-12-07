<?php

namespace Tests\Services;

use App\Services\AdminActionRejected;
use App\Services\ReviewModeration;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 관리자 리뷰 숨김·다시 보이기·답변 (4단계 Task 10). 구현보다 먼저 썼다.
 * - 숨김: 사유 필수 200자. 이미 숨긴 리뷰는 거부(그사이 다른 관리자가 숨겼으면 알려 줌)
 * - 다시 보이기: 숨긴 리뷰만. 숨김 사유는 지운다(이력은 작업 로그에 남음)
 * - 답변: 1~1,000자, 리뷰당 하나(고치면 덮어씀). 같은 내용이면 아무것도 안 바뀌고 로그도 없음
 * - 작업 로그 review.hide|show|reply: 대상 = 리뷰, 바뀐 칸 전후 (같은 트랜잭션). 거부되면 로그도 없다
 * 쇼핑몰에서 빠지는지(목록·평균·사진)는 AdminReviewsTest와 check-admin.sh가 본다.
 */
final class ReviewModerationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use ReviewFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ReviewModeration $reviews;
    private int $adminId;
    private int $reviewId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->adminId  = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->reviews  = Services::reviewModeration(false);
        $productId      = $this->reviewProduct($this->database, '빌드메이트랩', '시뮬레이션 그래픽카드');
        $this->reviewId = $this->review($this->database, $productId, 'buyer@test.local', '구매자', 2, '팬 소음이 큽니다.');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function row(): array
    {
        return $this->database->table('reviews')->where('id', $this->reviewId)->get()->getRowArray();
    }

    /** @return list<array{action: string, target_type: string, target_id: int, before: mixed, after: mixed}> 리뷰 작업 로그만 */
    private function logs(): array
    {
        return array_map(static fn (array $r): array => [
            'action'      => $r['action'],
            'target_type' => $r['target_type'],
            'target_id'   => (int) $r['target_id'],
            'before'      => $r['before_data'] === null ? null : json_decode($r['before_data'], true),
            'after'       => $r['after_data'] === null ? null : json_decode($r['after_data'], true),
        ], $this->database->table('admin_action_logs')->like('action', 'review.', 'after')->orderBy('id')->get()->getResultArray());
    }

    private function assertRejected(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail('거부되어야 합니다.');
        } catch (AdminActionRejected $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    // ----- 숨김 · 다시 보이기 -----

    public function test_hide_stores_reason_and_logs(): void
    {
        $this->reviews->hide($this->adminId, $this->reviewId, '  욕설이 들어 있음  ');

        $row = $this->row();
        $this->assertSame('1', (string) $row['is_hidden']);
        $this->assertSame('욕설이 들어 있음', $row['hidden_reason']);
        $logs = $this->logs();
        $this->assertCount(1, $logs);
        $this->assertSame(['review.hide', 'review', $this->reviewId], [$logs[0]['action'], $logs[0]['target_type'], $logs[0]['target_id']]);
        $this->assertSame(['hidden' => false], $logs[0]['before']);
        $after = $logs[0]['after'];
        ksort($after);   // MySQL JSON은 키 순서를 바꿔 저장한다
        $this->assertSame(['hidden' => true, 'reason' => '욕설이 들어 있음'], $after);
    }

    public function test_hide_needs_a_reason_within_200_chars(): void
    {
        $this->assertRejected(fn () => $this->reviews->hide($this->adminId, $this->reviewId, '   '), '사유');
        $this->assertRejected(fn () => $this->reviews->hide($this->adminId, $this->reviewId, str_repeat('가', 201)), '200자');

        $this->assertSame('0', (string) $this->row()['is_hidden']);
        $this->assertSame([], $this->logs());
    }

    /** 다른 관리자가 그사이 숨긴 리뷰를 또 숨기면: 아무것도 안 바뀌고 로그 1줄 그대로 */
    public function test_hiding_twice_is_rejected(): void
    {
        $this->reviews->hide($this->adminId, $this->reviewId, '광고');

        $this->assertRejected(fn () => $this->reviews->hide($this->adminId, $this->reviewId, '다른 사유'), '이미 숨긴');
        $this->assertSame('광고', $this->row()['hidden_reason']);
        $this->assertCount(1, $this->logs());
    }

    public function test_show_brings_back_a_hidden_review_and_clears_the_reason(): void
    {
        $this->reviews->hide($this->adminId, $this->reviewId, '확인 중');

        $this->reviews->show($this->adminId, $this->reviewId);

        $row = $this->row();
        $this->assertSame('0', (string) $row['is_hidden']);
        $this->assertNull($row['hidden_reason']);
        $logs = $this->logs();
        $this->assertSame('review.show', $logs[1]['action']);
        $this->assertSame(['hidden' => true], $logs[1]['before']);
        $this->assertSame(['hidden' => false], $logs[1]['after']);
    }

    public function test_show_on_a_visible_review_is_rejected(): void
    {
        $this->assertRejected(fn () => $this->reviews->show($this->adminId, $this->reviewId), '이미 보이는');
        $this->assertSame([], $this->logs());
    }

    // ----- 답변 -----

    public function test_reply_saves_who_and_when_and_can_be_edited(): void
    {
        $this->assertTrue($this->reviews->reply($this->adminId, $this->reviewId, "  불편을 드려 죄송합니다.\n교환 안내드리겠습니다.  "));

        $row = $this->row();
        $this->assertSame("불편을 드려 죄송합니다.\n교환 안내드리겠습니다.", $row['reply']);
        $this->assertSame($this->adminId, (int) $row['replied_by']);
        $this->assertNotNull($row['replied_at']);

        $this->assertTrue($this->reviews->reply($this->adminId, $this->reviewId, '교환해 드렸습니다.'));
        $this->assertSame('교환해 드렸습니다.', $this->row()['reply']);

        $logs = $this->logs();
        $this->assertSame(['review.reply', 'review.reply'], array_column($logs, 'action'));
        $this->assertSame(['reply' => null], $logs[0]['before']);
        $this->assertSame(['reply' => "불편을 드려 죄송합니다.\n교환 안내드리겠습니다."], $logs[0]['after']);
        $this->assertSame(['reply' => '교환해 드렸습니다.'], $logs[1]['after']);
    }

    /** 같은 내용을 다시 저장해도 아무것도 안 바뀐다 (로그가 쌓이지 않게) */
    public function test_same_reply_changes_nothing(): void
    {
        $this->reviews->reply($this->adminId, $this->reviewId, '감사합니다.');

        $this->assertFalse($this->reviews->reply($this->adminId, $this->reviewId, ' 감사합니다. '));
        $this->assertCount(1, $this->logs());
    }

    public function test_reply_must_be_1_to_1000_chars(): void
    {
        $this->assertRejected(fn () => $this->reviews->reply($this->adminId, $this->reviewId, ''), '1,000자');
        $this->assertRejected(fn () => $this->reviews->reply($this->adminId, $this->reviewId, str_repeat('가', 1001)), '1,000자');

        $this->assertNull($this->row()['reply']);
        $this->assertSame([], $this->logs());
    }

    /** 숨긴 리뷰에도 답변할 수 있다 (다시 보이면 답변과 함께 나온다) */
    public function test_hidden_review_can_be_replied(): void
    {
        $this->reviews->hide($this->adminId, $this->reviewId, '확인 중');

        $this->assertTrue($this->reviews->reply($this->adminId, $this->reviewId, '확인했습니다.'));
    }

    public function test_unknown_review_is_not_found(): void
    {
        $this->expectException(PageNotFoundException::class);
        $this->reviews->hide($this->adminId, $this->reviewId + 999, '사유');
    }
}
