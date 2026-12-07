<?php

namespace Tests\Services;

use App\Services\ProductSearch;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 상품 목록·검색 (5단계 Task 4, 레거시 products.php에서 CI4로 이관). 구현보다 먼저 썼다.
 * 레거시와 같은 규칙이어야 한다 (이관 전후 비교는 scripts/compare-migration.sh):
 * - 판매 중 상품만, 카테고리로 좁힘
 * - 검색어: 앞뒤 공백 지우고 50자까지, 공백으로 나눈 단어(최대 5개)가 "브랜드 + 이름"에 모두 들어 있어야 함(AND)
 * - %·_는 글자 그대로 찾음 (LIKE 특수문자로 쓰이지 않음)
 * - 정렬은 허용 목록 4개, 그 밖의 값은 신상품순. 같은 값이면 번호로 한 번 더 정렬
 * - 20개씩, 범위 밖 페이지는 빈 목록 + 전체 개수
 */
final class ProductSearchTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductSearch $search;
    /** @var array<string, int> slug => 카테고리 번호 */
    private array $categories = [];
    /** @var array<string, int> 상품 이름 => 번호 */
    private array $ids = [];
    private int $minute = 0;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->search   = new ProductSearch($this->database);
        $now            = date('Y-m-d H:i:s');

        foreach (['gpu' => '그래픽카드', 'cpu' => 'CPU'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->categories[$slug] = (int) $this->database->insertID();
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** 상품을 하나 넣는다. 넣는 순서대로 1분씩 늦게 만든 것으로 한다 (신상품순 확인용) */
    private function product(string $category, string $brand, string $name, int $price, string $status = 'on_sale'): int
    {
        $at = date('Y-m-d H:i:s', strtotime('2026-12-01 00:00:00') + 60 * $this->minute++);
        $this->database->table('products')->insert([
            'category_id' => $this->categories[$category], 'brand' => $brand, 'name' => $name, 'price' => $price,
            'stock' => 10, 'status' => $status, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return $this->ids[$name] = (int) $this->database->insertID();
    }

    private function sample(): void
    {
        $this->product('gpu', '테스트전자', 'RTX 4070 SUPER', 900000);
        $this->product('gpu', '테스트전자', 'RTX 4060', 500000);
        $this->product('gpu', '테스트전자', 'RTX 숨김', 100000, 'hidden');
        $this->product('cpu', '다른회사', '라이젠 7600', 300000);
        $this->product('cpu', '특수', 'a_b 모델', 200000);
        $this->product('cpu', '특수', 'axb 모델', 200000);
        $this->product('cpu', '특수', '100% 쿨러', 50000);
    }

    /** @return list<string> 결과 상품 이름 (순서대로) */
    private function names(?string $category = null, string $query = '', string $sort = 'new', int $page = 1): array
    {
        $result = $this->search->search($category === null ? null : $this->categories[$category], $query, $sort, $page);

        return array_column($result['products'], 'name');
    }

    public function testOnlyProductsOnSaleNewestFirstAndCategoryNarrowsIt(): void
    {
        $this->sample();

        $all = $this->search->search(null, '', 'new', 1);
        $this->assertSame(6, $all['total']);
        $this->assertSame(['100% 쿨러', 'axb 모델', 'a_b 모델', '라이젠 7600', 'RTX 4060', 'RTX 4070 SUPER'], array_column($all['products'], 'name'));
        $this->assertSame(['RTX 4060', 'RTX 4070 SUPER'], $this->names('gpu'));
        // 화면이 쓰는 값: 번호·브랜드·가격·재고·카테고리(아이콘)
        $first = $all['products'][0];
        $this->assertSame([$this->ids['100% 쿨러'], '특수', 50000, 10, 'cpu'], [(int) $first['id'], $first['brand'], (int) $first['price'], (int) $first['stock'], $first['category_slug']]);
    }

    public function testEveryWordMustAppearInBrandAndName(): void
    {
        $this->sample();

        $this->assertSame(['RTX 4060', 'RTX 4070 SUPER'], $this->names(null, '테스트전자 RTX'));   // 브랜드 + 이름을 이어서 찾는다
        $this->assertSame(['RTX 4070 SUPER'], $this->names(null, 'super 4070'));                // 순서·대소문자 상관없이 모두 포함
        $this->assertSame([], $this->names(null, 'RTX 라이젠'));
        $this->assertSame(['RTX 4060', 'RTX 4070 SUPER'], $this->names('gpu', 'RTX'));
        $this->assertSame([], $this->names(null, '숨김'));
    }

    public function testPercentAndUnderscoreAreSearchedLiterally(): void
    {
        $this->sample();

        $this->assertSame(['a_b 모델'], $this->names(null, 'a_b'));     // _가 "아무 글자 하나"면 axb도 나온다
        $this->assertSame(['100% 쿨러'], $this->names(null, '%'));      // %가 "아무 글자들"이면 전부 나온다
        $this->assertSame([], $this->names(null, '!'));                  // 이스케이프 문자 자체도 글자 그대로
    }

    public function testQueryIsTrimmedCutAtFiftyCharactersAndOnlyFiveWordsCount(): void
    {
        $this->assertSame('RTX 4070', ProductSearch::query('   RTX 4070  '));
        $this->assertSame(str_repeat('가', 50), ProductSearch::query(str_repeat('가', 60)));

        $this->sample();
        // 여섯 번째 단어("없는단어")는 쓰지 않는다
        $this->assertSame(['RTX 4070 SUPER'], $this->names(null, '테스트전자 RTX 4070 SUPER 테스트전자 없는단어'));
    }

    public function testSortsFromTheAllowListAndAnythingElseIsNewest(): void
    {
        $this->sample();

        // 같은 가격(a_b·axb 200,000원)은 번호가 큰 것(나중에 등록한 것)이 먼저 (레거시와 같은 p.id DESC)
        $this->assertSame(['라이젠 7600', 'axb 모델', 'a_b 모델', '100% 쿨러'], $this->names('cpu', '', 'price_desc'));
        $this->assertSame(['100% 쿨러', 'axb 모델', 'a_b 모델', '라이젠 7600'], $this->names('cpu', '', 'price_asc'));
        $this->assertSame('new', ProductSearch::sort('id;DROP TABLE products'));
        $this->assertSame('price_asc', ProductSearch::sort('price_asc'));
        $this->assertSame(['신상품순', '낮은 가격순', '높은 가격순', '이름순'], array_column(ProductSearch::SORTS, 0));
    }

    public function testTwentyPerPageAndPagesPastTheEndAreEmpty(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->product('gpu', '대량', sprintf('상품 %02d', $i), 1000 * $i);
        }

        $first  = $this->search->search(null, '', 'name', 1);
        $second = $this->search->search(null, '', 'name', 2);
        $past   = $this->search->search(null, '', 'name', 9);

        $this->assertSame(ProductSearch::PER_PAGE, count($first['products']));
        $this->assertSame('상품 01', $first['products'][0]['name']);
        $this->assertSame(['상품 21', '상품 22', '상품 23', '상품 24', '상품 25'], array_column($second['products'], 'name'));
        $this->assertSame([25, []], [$past['total'], $past['products']]);
    }
}
