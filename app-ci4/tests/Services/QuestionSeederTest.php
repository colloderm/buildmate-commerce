<?php

namespace Tests\Services;

use App\Database\Seeds\QuestionSeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\QuestionFixture;
use Tests\Support\ResetTables;
use Tests\Support\ReviewFixture;

/**
 * 시뮬레이션 상품 Q&A 시더 (8단계 Task 3). 구현보다 먼저 썼다.
 * - 판매 중이고 결제 완료 이상으로 산 회원이 있는 상품에만, 그 구매자 이름으로 넣는다 (실제 규칙과 어긋난 질문을 만들지 않는다)
 * - 이미 질문이 있는 상품은 건드리지 않는다 → 두 번 실행해도 같다
 * - 질문 글에 "(시뮬레이션)" 표기, 답변한 질문의 답변자는 활성 대표 관리자(없으면 비움)
 * - 번호 순서 = 쓴 시각 순서 (상세 목록이 번호 역순으로 읽는다)
 */
final class QuestionSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use ReviewFixture;
    use QuestionFixture;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function rows(int $productId): array
    {
        return $this->database->table('product_questions')->where('product_id', $productId)->orderBy('id')->get()->getResultArray();
    }

    public function test_only_bought_on_sale_products_get_questions_from_their_buyers(): void
    {
        $ownerId  = Services::adminAccounts(false)->create(null, 'owner@test.local', '대표', 'owner', 'admin-pass-1234');
        $buyerIds = [];
        $bought   = [];
        for ($i = 1; $i <= 8; $i++) {   // 상품마다 0~3개라 하나로는 0개일 수 있어 여러 개로 본다
            $productId  = $this->reviewProduct($this->database, '빌드메이트랩', "구매된 상품 {$i}");
            $bought[]   = $productId;
            $buyerIds[] = $this->purchase($this->database, $productId, "buyer{$i}@test.local", 'confirmed');
        }
        $notBought = $this->reviewProduct($this->database, '빌드메이트랩', '아무도 안 산 상품');
        $cancelled = $this->reviewProduct($this->database, '빌드메이트랩', '취소만 된 상품');
        $this->purchase($this->database, $cancelled, 'cancel@test.local', 'cancelled');
        $hidden = $this->reviewProduct($this->database, '빌드메이트랩', '숨긴 상품');
        $this->purchase($this->database, $hidden, 'hidden@test.local', 'paid');
        $this->database->table('products')->where('id', $hidden)->update(['status' => 'hidden']);

        $this->seed(QuestionSeeder::class);

        $this->assertSame([], $this->rows($notBought));
        $this->assertSame([], $this->rows($cancelled));
        $this->assertSame([], $this->rows($hidden));

        $all = $this->database->table('product_questions')->orderBy('id')->get()->getResultArray();
        $this->assertNotSame([], $all);
        $previous = '';
        foreach ($all as $row) {
            $this->assertContains((int) $row['product_id'], $bought);
            $this->assertContains((int) $row['member_id'], $buyerIds);
            $this->assertStringEndsWith('(시뮬레이션)', $row['content']);
            $this->assertGreaterThanOrEqual($previous, $row['created_at']);   // 번호 순 = 시각 순
            $previous = $row['created_at'];
            if ($row['answer'] !== null) {
                $this->assertSame($ownerId, (int) $row['answered_by']);
                $this->assertGreaterThanOrEqual($row['created_at'], $row['answered_at']);
            }
        }
    }

    public function test_running_twice_changes_nothing_and_products_with_questions_are_left_alone(): void
    {
        $products = [];
        for ($i = 1; $i <= 6; $i++) {
            $products[$i] = $this->reviewProduct($this->database, '빌드메이트랩', "상품 {$i}");
            $buyer        = $this->purchase($this->database, $products[$i], "buyer{$i}@test.local", 'paid');
        }
        $this->question($this->database, $products[1], $buyer, '관리자 화면에서 받은 진짜 질문');

        $this->seed(QuestionSeeder::class);
        $first = $this->database->table('product_questions')->orderBy('id')->get()->getResultArray();
        $this->seed(QuestionSeeder::class);

        $this->assertSame($first, $this->database->table('product_questions')->orderBy('id')->get()->getResultArray());
        $this->assertCount(1, $this->rows($products[1]));
    }
}
