<?php

namespace Tests\Feature\Admin;

use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\AdminLogin;
use Tests\Support\QuestionFixture;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 관리자 상품 Q&A 화면 (8단계 Task 3). 구현보다 먼저 썼다. 답변 규칙·로그 값은 ProductQuestionsTest가 본다. 여기서는:
 * - 목록: 기본 = 답변 대기 + 최근 30일. 답변 상태·공개 여부·기간·검색어(상품 이름·브랜드, 질문 내용, 회원 이메일 앞부분)로 거르기
 * - 목록에서 바로 답변: 성공 303 + 안내로 같은 조건의 목록, 틀린 입력 422로 그 줄에 이유와 입력값. 돌아갈 주소는 /admin/questions만
 * - viewer: 회원 이름을 가리고 답변 칸이 없으며 POST는 403
 * - 첫 화면 "답변 대기 Q&A" 숫자, 작업 로그 화면의 이름과 대상
 */
final class AdminQuestionsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReviewFixture;
    use QuestionFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private int $productId;
    private int $buyerId;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database  = db_connect();
        $this->productId = $this->reviewProduct($this->database, '빌드메이트랩', '시뮬레이션 그래픽카드');
        $this->buyerId   = $this->purchase($this->database, $this->productId, 'kim.buyer@test.local', 'paid', '김구매');
        // 9단계 Task 4: 처음 답변하면 메일이 나간다. 테스트에서 진짜 보관함(writable/mail)에 파일이 쌓이지 않게 아무것도 안 하는 메일러로
        \Config\Services::injectMock('mailer', new class () implements \App\Services\Mail\Mailer {
            public function send(string $to, string $subject, string $body): void
            {
            }
        });
        \Config\Services::resetSingle('productQuestions');
    }

    protected function tearDown(): void
    {
        \Config\Services::resetSingle('mailer');
        \Config\Services::resetSingle('productQuestions');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function loginAs(string $role): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(AdminLogin::session($id));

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

    /** 목록에 나온 질문 번호들 (줄마다 data-question="번호"), 정렬해서 */
    private function listed(string $query = ''): array
    {
        preg_match_all('/data-question="(\d+)"/', (string) $this->get('/admin/questions' . $query)->getBody(), $m);
        $ids = array_map('intval', $m[1]);
        sort($ids);

        return $ids;
    }

    public function test_default_list_is_waiting_questions_from_the_last_30_days(): void
    {
        $this->loginAs('operator');
        $waiting = $this->question($this->database, $this->productId, $this->buyerId, '최근 대기 질문입니다');
        $done    = $this->question($this->database, $this->productId, $this->buyerId, '최근 답변한 질문입니다', false, [
            'answer' => '답변입니다.', 'answered_at' => date('Y-m-d H:i:s'),
        ]);
        $old     = $this->question($this->database, $this->productId, $this->buyerId, '오래된 대기 질문입니다', false, [
            'created_at' => date('Y-m-d H:i:s', strtotime('-40 days')),
        ]);

        $this->assertSame([$waiting], $this->listed());
        $this->assertSame([$waiting, $old], $this->listed('?days=0'));
        $this->assertSame([$done], $this->listed('?state=done'));
        $this->assertSame([$waiting, $done, $old], $this->listed('?state=all&days=0'));
    }

    public function test_filters_by_visibility_and_search_word(): void
    {
        $this->loginAs('operator');
        $other     = $this->reviewProduct($this->database, '다른브랜드', '시뮬레이션 파워');
        $otherBuy  = $this->purchase($this->database, $other, 'lee.power@test.local', 'paid', '이파워');
        $public    = $this->question($this->database, $this->productId, $this->buyerId, '팬 소음이 큰가요?');
        $private   = $this->question($this->database, $this->productId, $this->buyerId, '배송지 변경 문의', true);
        $powerQ    = $this->question($this->database, $other, $otherBuy, '케이블이 몇 개 들어 있나요?');

        $this->assertSame([$private], $this->listed('?visibility=private'));
        $this->assertSame([$public, $powerQ], $this->listed('?visibility=public'));
        $this->assertSame([$powerQ], $this->listed('?q=' . rawurlencode('파워')));        // 상품 이름
        $this->assertSame([$powerQ], $this->listed('?q=' . rawurlencode('다른브랜드')));  // 브랜드
        $this->assertSame([$public], $this->listed('?q=' . rawurlencode('소음')));        // 질문 내용
        $this->assertSame([$powerQ], $this->listed('?q=lee.power'));                       // 회원 이메일 앞부분
        $this->assertSame([], $this->listed('?q=power%40test'));                            // 이메일 중간은 아님
    }

    /** 조회 전용은 회원 이메일 전체로만 찾는다. 상품·질문 내용 검색은 그대로 (14단계) */
    public function test_viewer_finds_questions_only_by_the_whole_email(): void
    {
        $this->loginAs('viewer');
        $product  = $this->reviewProduct($this->database, '다른브랜드', '시뮬레이션 파워');
        $buyer    = $this->purchase($this->database, $product, 'lee.power@test.local', 'paid', '이파워');
        $question = $this->question($this->database, $product, $buyer, '케이블이 몇 개 들어 있나요?');

        $this->assertSame([], $this->listed('?q=lee.power'));
        $this->assertSame([$question], $this->listed('?q=lee.power@test.local'));
        $this->assertSame([$question], $this->listed('?q=' . rawurlencode('케이블')));
        $this->assertStringContainsString('이메일 전체', $this->body($this->get('/admin/questions')));
    }

    public function test_operator_answers_from_the_list_and_returns_to_the_same_filters(): void
    {
        $adminId    = $this->loginAs('operator');
        $questionId = $this->question($this->database, $this->productId, $this->buyerId, '정품 등록하면 보증이 늘어나나요?');

        $result = $this->postWithCsrf("/admin/questions/{$questionId}/answer", [
            'answer' => '정품 등록 시 3년입니다.', 'return' => '/admin/questions?state=all&q=%EB%B3%B4%EC%A6%9D',
        ]);

        $result->assertStatus(303);
        $result->assertRedirectTo('/admin/questions?state=all&q=%EB%B3%B4%EC%A6%9D');
        $this->assertStringContainsString('답변을 저장했습니다', session('admin_result')['message']);
        $row = $this->database->table('product_questions')->where('id', $questionId)->get()->getRowArray();
        $this->assertSame('정품 등록 시 3년입니다.', $row['answer']);
        $this->assertSame($adminId, (int) $row['answered_by']);

        // 돌아갈 주소는 Q&A 목록만: 다른 곳이면 기본 목록으로
        $this->postWithCsrf("/admin/questions/{$questionId}/answer", ['answer' => '바꾼 답변입니다.', 'return' => 'https://evil.example/'])
            ->assertRedirectTo('/admin/questions');
    }

    public function test_rejected_answer_shows_the_reason_and_keeps_the_typed_text(): void
    {
        $this->loginAs('operator');
        $questionId = $this->question($this->database, $this->productId, $this->buyerId, '박스 개봉 후 반품 되나요?');
        $tooLong    = str_repeat('가', 1001);

        $result = $this->postWithCsrf("/admin/questions/{$questionId}/answer", ['answer' => $tooLong, 'return' => '/admin/questions?state=all']);

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('1,000자 안에서', $body);
        $this->assertStringContainsString($tooLong, $body);
        $this->assertStringContainsString('name="return" value="/admin/questions?state=all"', $body);
        $this->assertNull($this->database->table('product_questions')->where('id', $questionId)->get()->getRow()->answer);
    }

    public function test_viewer_sees_masked_names_no_answer_form_and_cannot_post(): void
    {
        $this->loginAs('viewer');
        $questionId = $this->question($this->database, $this->productId, $this->buyerId, '비공개 문의입니다', true);

        $body = $this->body($this->get('/admin/questions'));

        $this->assertStringContainsString('비공개 문의입니다', $body);   // 관리자는 비공개 질문 내용도 본다
        $this->assertStringNotContainsString('김구매', $body);
        $this->assertStringNotContainsString("action=\"/admin/questions/{$questionId}/answer\"", $body);
        $this->postWithCsrf("/admin/questions/{$questionId}/answer", ['answer' => '답변입니다.'])->assertStatus(403);
    }

    public function test_home_counts_waiting_questions_and_logs_name_the_answer(): void
    {
        $this->loginAs('owner');
        $questionId = $this->question($this->database, $this->productId, $this->buyerId, '권장 파워는 몇 W인가요?');
        $this->question($this->database, $this->productId, $this->buyerId, '이미 답변한 질문입니다', false, [
            'answer' => '답변입니다.', 'answered_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertMatchesRegularExpression('/data-count="waiting-questions">1</', (string) $this->get('/admin')->getBody());

        $this->postWithCsrf("/admin/questions/{$questionId}/answer", ['answer' => '650W 이상을 권장합니다.']);
        $body = $this->body($this->get('/admin/logs'));
        $this->assertStringContainsString('상품 Q&A 답변', $body);
        $this->assertStringContainsString("질문 #{$questionId} · 빌드메이트랩 시뮬레이션 그래픽카드", $body);
    }
}
