<?php

namespace Tests\Services;

use App\Services\AdminActionRejected;
use App\Services\Mail\Mailer;
use App\Services\ProductQuestions;
use App\Services\QuestionRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\QuestionFixture;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 상품 Q&A 규칙 (8단계 Task 3). 구현보다 먼저 썼다.
 * - 질문: 그 상품을 결제 완료 이상(결제완료·상품준비중·배송중·배송완료·구매확정)으로 산 회원만. 결제대기·취소·환불 줄은 세지 않는다
 * - 내용: 앞뒤 공백을 뺀 5 ~ 1,000자. 거부되면 아무것도 저장되지 않는다
 * - 상세 목록: 최근 20건 + 전체 수. 비공개 질문은 쓴 사람에게만 내용·답변이 보이고, 다른 사람(비로그인 포함)에게는 가린다
 * - 답변: 1 ~ 1,000자, 고치면 덮어쓴다. 바뀐 때만 저장 + 작업 로그(question.answer)를 같은 트랜잭션으로
 * - 답변 메일(9단계 Task 4): 처음 답변할 때만 커밋 뒤 질문한 회원에게. 내용은 넣지 않고 주소만. 메일이 실패해도 답변은 남는다
 */
final class ProductQuestionsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use ReviewFixture;
    use QuestionFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductQuestions $questions;
    /** 보낸 메일 [받는 사람, 제목, 본문] (가짜 메일러가 쌓는다) */
    private array $sent = [];
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database  = db_connect();
        $this->sent      = [];
        $sent            = &$this->sent;
        $this->questions = new ProductQuestions($this->database, Services::adminActivity(false), new class ($sent) implements Mailer {
            public function __construct(private array &$sent)
            {
            }

            public function send(string $to, string $subject, string $body): void
            {
                $this->sent[] = [$to, $subject, $body];
            }
        });
        $this->productId = $this->reviewProduct($this->database, '빌드메이트랩', '시뮬레이션 그래픽카드');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function rejectedReason(callable $call): string
    {
        try {
            $call();
        } catch (QuestionRejected $e) {
            return $e->reason;
        }
        $this->fail('QuestionRejected가 나야 한다');
    }

    // ----- 질문 자격 -----

    public function test_paid_buyer_can_ask_and_the_question_is_stored(): void
    {
        $memberId = $this->purchase($this->database, $this->productId, 'buyer@test.local', 'paid');

        $this->assertTrue($this->questions->canAsk($memberId, $this->productId));
        $id = $this->questions->ask($memberId, $this->productId, "  배송은 며칠 걸리나요?  ", true);

        $row = $this->database->table('product_questions')->where('id', $id)->get()->getRowArray();
        $this->assertSame('배송은 며칠 걸리나요?', $row['content']);   // 앞뒤 공백은 뺀다
        $this->assertSame(1, (int) $row['is_private']);
        $this->assertNull($row['answer']);
    }

    public function test_every_status_from_paid_to_confirmed_counts_as_bought(): void
    {
        foreach (['paid', 'preparing', 'shipping', 'delivered', 'confirmed'] as $status) {
            $memberId = $this->purchase($this->database, $this->productId, "{$status}@test.local", $status);
            $this->assertTrue($this->questions->canAsk($memberId, $this->productId), $status);
        }
    }

    public function test_unpaid_cancelled_refunded_or_other_products_do_not_count(): void
    {
        $other = $this->reviewProduct($this->database, '빌드메이트랩', '다른 상품');
        foreach (['pending_payment', 'cancelled', 'refunded'] as $status) {
            $memberId = $this->purchase($this->database, $this->productId, "{$status}@test.local", $status);
            $this->assertFalse($this->questions->canAsk($memberId, $this->productId), $status);
        }
        $otherBuyer = $this->purchase($this->database, $other, 'other@test.local', 'confirmed');
        $this->assertFalse($this->questions->canAsk($otherBuyer, $this->productId));

        $this->assertSame('buyer', $this->rejectedReason(fn () => $this->questions->ask($otherBuyer, $this->productId, '살 수 있을까요?', false)));
        $this->assertSame(0, $this->database->table('product_questions')->countAllResults());
    }

    public function test_content_must_be_5_to_1000_characters(): void
    {
        $memberId = $this->purchase($this->database, $this->productId, 'buyer@test.local');

        $this->assertSame('content', $this->rejectedReason(fn () => $this->questions->ask($memberId, $this->productId, '    ', false)));
        $this->assertSame('content', $this->rejectedReason(fn () => $this->questions->ask($memberId, $this->productId, '네 글자', false)));
        $this->assertSame('content', $this->rejectedReason(fn () => $this->questions->ask($memberId, $this->productId, str_repeat('가', 1001), false)));
        $this->assertSame(0, $this->database->table('product_questions')->countAllResults());

        $this->questions->ask($memberId, $this->productId, '다섯 글자', false);
        $this->questions->ask($memberId, $this->productId, str_repeat('가', 1000), false);
        $this->assertSame(2, $this->database->table('product_questions')->countAllResults());
    }

    // ----- 상세 목록 -----

    public function test_private_question_is_visible_only_to_its_author(): void
    {
        $author = $this->purchase($this->database, $this->productId, 'author@test.local', 'paid', '김작성');
        $other  = $this->member($this->database, 'other@test.local', '이다른');
        $this->question($this->database, $this->productId, $author, '배송지를 바꿀 수 있나요?', true, [
            'answer' => '고객센터로 연락 주세요.', 'answered_at' => date('Y-m-d H:i:s'),
        ]);

        foreach ([null, $other] as $viewer) {
            $row = $this->questions->forProduct($this->productId, $viewer)['questions'][0];
            $this->assertTrue($row['private']);
            $this->assertFalse($row['mine']);
            $this->assertNull($row['content']);
            $this->assertNull($row['answer']);
            $this->assertTrue($row['answered']);   // 답변이 달렸는지는 누구에게나 보인다
            $this->assertSame('김', $row['initial']);
        }

        $mine = $this->questions->forProduct($this->productId, $author)['questions'][0];
        $this->assertTrue($mine['mine']);
        $this->assertSame('배송지를 바꿀 수 있나요?', $mine['content']);
        $this->assertSame('고객센터로 연락 주세요.', $mine['answer']);
    }

    public function test_list_is_newest_first_limited_to_20_with_the_full_count(): void
    {
        $author = $this->purchase($this->database, $this->productId, 'author@test.local');
        // 오래된 것부터 넣는다: 질문 번호 순서 = 쓴 순서 (목록은 (product_id, id) 인덱스로 번호 역순)
        for ($i = 22; $i >= 1; $i--) {
            $this->question($this->database, $this->productId, $author, "질문 {$i}번입니다", false, [
                'created_at' => date('Y-m-d H:i:s', strtotime("-{$i} hours")),
            ]);
        }
        $other = $this->reviewProduct($this->database, '빌드메이트랩', '다른 상품');
        $this->question($this->database, $other, $author, '다른 상품 질문입니다');

        $list = $this->questions->forProduct($this->productId, null);

        $this->assertSame(22, $list['total']);
        $this->assertCount(ProductQuestions::LIST_LIMIT, $list['questions']);
        $this->assertSame('질문 1번입니다', $list['questions'][0]['content']);
        $this->assertSame('질문 20번입니다', $list['questions'][19]['content']);
    }

    /** 9단계 Task 3: 쪽 나누기. 2쪽에 나머지, 쪽 수, 너무 큰 쪽은 마지막 쪽 */
    public function test_second_page_has_the_rest_and_too_big_pages_clamp_to_the_last(): void
    {
        $author = $this->purchase($this->database, $this->productId, 'author@test.local');
        for ($i = 22; $i >= 1; $i--) {
            $this->question($this->database, $this->productId, $author, "질문 {$i}번입니다");
        }

        $second = $this->questions->forProduct($this->productId, null, 2);
        $this->assertSame([2, 2], [$second['page'], $second['pages']]);
        $this->assertSame(['질문 21번입니다', '질문 22번입니다'], array_column($second['questions'], 'content'));

        $this->assertSame(2, $this->questions->forProduct($this->productId, null, 999)['page'], '없는 쪽은 마지막 쪽');
        $this->assertSame([1, 1], array_values(array_intersect_key($this->questions->forProduct($this->reviewProduct($this->database, '빌드메이트랩', '질문 없는 상품'), null, 5), ['page' => 0, 'pages' => 0])), '질문이 없으면 1쪽/1쪽');
    }

    // ----- 답변 -----

    public function test_answer_saves_with_a_log_and_the_same_text_changes_nothing(): void
    {
        $adminId    = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $author     = $this->purchase($this->database, $this->productId, 'author@test.local');
        $questionId = $this->question($this->database, $this->productId, $author, '정품 등록하면 보증이 늘어나나요?');

        $this->assertTrue($this->questions->answer($adminId, $questionId, '  3년으로 늘어납니다.  '));
        $this->assertTrue($this->questions->answer($adminId, $questionId, '정품 등록 시 3년입니다.'));
        $this->assertFalse($this->questions->answer($adminId, $questionId, '정품 등록 시 3년입니다.'));

        $row = $this->database->table('product_questions')->where('id', $questionId)->get()->getRowArray();
        $this->assertSame('정품 등록 시 3년입니다.', $row['answer']);
        $this->assertSame($adminId, (int) $row['answered_by']);
        $this->assertNotNull($row['answered_at']);

        $logs = $this->database->table('admin_action_logs')->where(['action' => 'question.answer', 'target_id' => $questionId])
            ->orderBy('id')->get()->getResultArray();
        $this->assertCount(2, $logs);   // 같은 글로 다시 저장한 것은 로그가 없다
        $this->assertSame('question', $logs[0]['target_type']);
        $this->assertSame(['answer' => null], json_decode($logs[0]['before_data'], true));
        $this->assertSame(['answer' => '3년으로 늘어납니다.'], json_decode($logs[0]['after_data'], true));
        $this->assertSame(['answer' => '3년으로 늘어납니다.'], json_decode($logs[1]['before_data'], true));
    }

    // ----- 답변 메일 (9단계 Task 4) -----

    public function test_first_answer_mails_the_asker_once_without_the_texts(): void
    {
        $adminId    = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $author     = $this->purchase($this->database, $this->productId, 'author@test.local', 'paid', '김질문');
        $questionId = $this->question($this->database, $this->productId, $author, '비공개로 묻는 배송 주소 질문입니다', true);

        $this->questions->answer($adminId, $questionId, '내일 출고됩니다.');
        $this->questions->answer($adminId, $questionId, '내일 오전에 출고됩니다.');   // 고친 답변은 메일 없음

        $this->assertCount(1, $this->sent);
        [$to, $subject, $body] = $this->sent[0];
        $this->assertSame('author@test.local', $to);
        $this->assertStringContainsString('답변', $subject);
        $this->assertStringContainsString("/products/{$this->productId}#qna", $body);
        $this->assertStringContainsString('시뮬레이션 그래픽카드', $body);
        $this->assertStringNotContainsString('배송 주소', $body, '질문 내용은 메일에 넣지 않는다');
        $this->assertStringNotContainsString('출고', $body, '답변 내용도 넣지 않는다');
    }

    public function test_answer_is_kept_even_if_the_mail_fails(): void
    {
        $adminId    = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $author     = $this->purchase($this->database, $this->productId, 'author@test.local');
        $questionId = $this->question($this->database, $this->productId, $author, '메일 실패 확인 질문입니다');
        $failing    = new ProductQuestions($this->database, Services::adminActivity(false), new class () implements Mailer {
            public function send(string $to, string $subject, string $body): void
            {
                throw new \RuntimeException('메일 보관함에 쓸 수 없음');
            }
        });

        $this->assertTrue($failing->answer($adminId, $questionId, '답변은 남아야 합니다.'));
        $this->assertSame('답변은 남아야 합니다.', $this->database->table('product_questions')->where('id', $questionId)->get()->getRow()->answer);
        $this->assertSame(1, $this->database->table('admin_action_logs')->where('action', 'question.answer')->countAllResults());
    }

    public function test_answer_must_be_1_to_1000_characters(): void
    {
        $adminId    = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $author     = $this->purchase($this->database, $this->productId, 'author@test.local');
        $questionId = $this->question($this->database, $this->productId, $author, '박스 개봉 후 반품 되나요?');

        foreach (['   ', str_repeat('가', 1001)] as $answer) {
            try {
                $this->questions->answer($adminId, $questionId, $answer);
                $this->fail('AdminActionRejected가 나야 한다');
            } catch (AdminActionRejected) {
            }
        }
        $this->assertNull($this->database->table('product_questions')->where('id', $questionId)->get()->getRow()->answer);
        $this->assertSame(0, $this->database->table('admin_action_logs')->where('action', 'question.answer')->countAllResults());
    }

    public function test_answering_a_missing_question_is_404(): void
    {
        $adminId = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');

        $this->expectException(PageNotFoundException::class);
        $this->questions->answer($adminId, 999999, '답변입니다.');
    }
}
