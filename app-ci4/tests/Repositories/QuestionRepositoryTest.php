<?php

namespace Tests\Repositories;

use App\Repositories\QuestionRepository;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 관리자 상품 Q&A 읽기 (13단계 Task 4). 구현보다 먼저 썼다. 답변 규칙은 ProductQuestions, 화면은 AdminQuestionsTest.
 */
final class QuestionRepositoryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private QuestionRepository $questions;

    /** @var array<string, int> 이름 → 번호 */
    private array $products = [];
    private array $members  = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database  = db_connect();
        $this->questions = new QuestionRepository($this->database);

        $at = ['created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1] + $at);
        $category = (int) $this->database->insertID();
        foreach (['RTX 4060' => '가나', 'SSD 1TB' => '다라'] as $name => $brand) {
            $this->database->table('products')->insert(['category_id' => $category, 'name' => $name, 'brand' => $brand, 'price' => 1000, 'stock' => 10, 'status' => 'on_sale'] + $at);
            $this->products[$name] = (int) $this->database->insertID();
        }
        foreach (['kim', 'lee'] as $name) {
            $this->database->table('members')->insert(['email' => "{$name}@test.local", 'password_hash' => 'x', 'name' => $name] + $at);
            $this->members[$name] = (int) $this->database->insertID();
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function question(string $content, string $product = 'RTX 4060', string $member = 'kim', bool $private = false, bool $answered = false, string $at = 'now'): int
    {
        $at = date('Y-m-d H:i:s', strtotime($at));
        $this->database->table('product_questions')->insert([
            'product_id' => $this->products[$product], 'member_id' => $this->members[$member], 'content' => $content, 'is_private' => $private ? 1 : 0,
            'answer' => $answered ? '답변' : null, 'answered_at' => $answered ? $at : null, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return (int) $this->database->insertID();
    }

    /** @return list<int> 찾은 질문 번호, 나온 순서대로 */
    private function found(array $filters): array
    {
        $result = $this->questions->search($filters + ['state' => 'all', 'visibility' => '', 'days' => 0, 'q' => ''], 50, 0);
        $this->assertSame(count($result['rows']), $result['total']);

        return array_map('intval', array_column($result['rows'], 'id'));
    }

    public function test_filters_by_answer_visibility_and_period(): void
    {
        $waiting = $this->question('언제 들어오나요');
        $done    = $this->question('무게는요', answered: true);
        $private = $this->question('주문 문의', private: true);
        $old     = $this->question('오래된 질문', at: '-8 days');

        $this->assertSame([$old, $private, $waiting], $this->found(['state' => 'waiting']));   // 새 질문(번호)부터
        $this->assertSame([$done], $this->found(['state' => 'done']));
        $this->assertSame([$private], $this->found(['visibility' => 'private']));
        $this->assertSame([$old, $done, $waiting], $this->found(['visibility' => 'public']));
        $this->assertSame([$private, $done, $waiting], $this->found(['days' => 7]));
        $this->assertSame(3, $this->questions->waitingCount());
    }

    /** 상품 이름·브랜드·질문 내용은 어디에 있어도, 이메일은 앞부분만. %는 글자 그대로 */
    public function test_search_word_matches_product_content_and_the_start_of_the_email(): void
    {
        $card = $this->question('길이가 궁금해요');
        $ssd  = $this->question('할인 10% 되나요', product: 'SSD 1TB', member: 'lee');

        $this->assertSame([$card], $this->found(['q' => '4060']));
        $this->assertSame([$ssd], $this->found(['q' => '다라']));
        $this->assertSame([$card], $this->found(['q' => '궁금']));
        $this->assertSame([$ssd], $this->found(['q' => 'lee@']));
        $this->assertSame([], $this->found(['q' => 'test.local']));
        $this->assertSame([$ssd], $this->found(['q' => '%']));
    }

    public function test_page_holds_the_product_author_and_total(): void
    {
        $this->question('첫 질문');
        $this->question('둘째 질문');

        $page = $this->questions->search(['state' => 'all', 'visibility' => '', 'days' => 0, 'q' => ''], 1, 1);

        $this->assertSame([2, '첫 질문', 'RTX 4060', 'kim', null], [$page['total'], ...array_values(array_intersect_key($page['rows'][0], array_flip(['content', 'product_name', 'author', 'answerer'])))]);
        $this->assertSame(['total' => 0, 'rows' => []], $this->questions->search(['state' => 'done', 'visibility' => '', 'days' => 0, 'q' => ''], 50, 0));
    }
}
