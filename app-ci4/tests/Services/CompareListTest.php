<?php

namespace Tests\Services;

use App\Services\CompareList;
use App\Services\ProductSpecs;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 상품 비교함 규칙 (5단계 Task 7). 구현보다 먼저 썼다. 화면·쿠키 주고받기는 Tests\Feature\CompareTest.
 * - 비교함은 쿠키(상품 번호를 점으로 이은 글자)라 사용자가 마음대로 바꿀 수 있다 → 읽을 때마다 정리한다:
 *   숫자가 아닌 조각·0·음수·너무 큰 수·중복은 버리고 앞에서부터 4개까지 (parse)
 * - 판매 중 상품만, 첫 상품과 같은 카테고리만 남긴다 (load)
 * - 담기: 판매 중이 아니면 unavailable, 이미 있으면 already, 다른 카테고리면 category, 4개가 차 있으면 full
 * - 비교표 줄: 카테고리 항목 순서, 값이 없으면 null("정보 없음"), 모든 상품에 값이 없는 항목은 빼고, 값이 서로 다르면 differs
 */
final class CompareListTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private CompareList $compare;
    /** @var array<string, int> 상품 이름 => 번호 */
    private array $ids = [];
    private int $gpu;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->compare  = new CompareList($this->database, new ProductSpecs($this->database));
        $now            = date('Y-m-d H:i:s');

        $categories = [];
        foreach (['gpu' => '그래픽카드', 'cpu' => 'CPU'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $categories[$slug] = (int) $this->database->insertID();
        }
        $this->gpu = $categories['gpu'];

        // 그래픽카드 항목: 칩셋(선택지), 길이(숫자), 쿨러(선택지, 아무 상품에도 값 없음 = 비교표에서 빠짐)
        $attributes = [];
        $options    = [];
        foreach ([
            ['gpu.chipset', '칩셋', 'option', null, ['RTX 4060', 'RTX 4070']],
            ['gpu.length', '길이', 'number', 'mm', []],
            ['gpu.cooler', '쿨러', 'option', null, ['팬 2개']],
        ] as $order => [$code, $name, $type, $unit, $names]) {
            $this->database->table('spec_attributes')->insert([
                'category_id' => $this->gpu, 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
                'is_multiple' => 0, 'is_filterable' => 0, 'sort_order' => $order + 1,
            ]);
            $attributes[$code] = (int) $this->database->insertID();
            foreach ($names as $i => $option) {
                $this->database->table('spec_options')->insert(['attribute_id' => $attributes[$code], 'name' => $option, 'sort_order' => $i + 1]);
                $options[$option] = (int) $this->database->insertID();
            }
        }

        // [이름, 카테고리, 상태, 칩셋, 길이(null = 값 없음)]
        foreach ([
            ['A', 'gpu', 'on_sale', 'RTX 4060', 240],
            ['B', 'gpu', 'on_sale', 'RTX 4060', 281],
            ['C', 'gpu', 'on_sale', 'RTX 4070', null],
            ['D', 'gpu', 'on_sale', 'RTX 4070', 300],
            ['E', 'gpu', 'on_sale', 'RTX 4060', 250],
            ['숨김', 'gpu', 'hidden', 'RTX 4060', 200],
            ['CPU', 'cpu', 'on_sale', null, null],
        ] as [$name, $slug, $status, $chipset, $length]) {
            $this->database->table('products')->insert([
                'category_id' => $categories[$slug], 'brand' => '테스트', 'name' => $name, 'price' => 100000,
                'stock' => 3, 'status' => $status, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->ids[$name] = $id = (int) $this->database->insertID();
            if ($chipset !== null) {
                $this->database->table('product_spec_options')->insert(['product_id' => $id, 'attribute_id' => $attributes['gpu.chipset'], 'option_id' => $options[$chipset]]);
            }
            if ($length !== null) {
                $this->database->table('product_spec_numbers')->insert(['product_id' => $id, 'attribute_id' => $attributes['gpu.length'], 'value' => $length]);
            }
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    /** @param list<string> $names */
    private function idsOf(array $names): array
    {
        return array_map(fn (string $name): int => $this->ids[$name], $names);
    }

    public function test_parse_keeps_up_to_four_valid_unique_numbers_in_order(): void
    {
        $this->assertSame([3, 1, 5, 6], CompareList::parse('3.1.3.x.0.-2.99999999999999999999.1.5..6.7'));
        $this->assertSame([12], CompareList::parse('12'));
        $this->assertSame([], CompareList::parse(''));
        $this->assertSame([], CompareList::parse(null));
        $this->assertSame([], CompareList::parse(['1', '2']));     // 쿠키가 배열 모양으로 와도 무시
        $this->assertSame([], CompareList::parse('5e3.0x1A. 7.+8.007'));   // 숫자처럼 보이는 다른 표기도 버림
        // 100개를 넣어도 앞에서부터 4개
        $this->assertSame([1, 2, 3, 4], CompareList::parse(implode('.', range(1, 100))));
        $this->assertSame('3.1.5', CompareList::serialize([3, 1, 5]));
    }

    public function test_load_keeps_only_on_sale_products_of_the_first_category_in_order(): void
    {
        $box = $this->compare->load([$this->ids['숨김'], 999999, $this->ids['B'], $this->ids['CPU'], $this->ids['A']]);

        // 숨김·없는 번호는 빠지고, 남은 첫 상품(B)의 카테고리가 기준 → CPU도 빠짐
        $this->assertSame($this->idsOf(['B', 'A']), $box['ids']);
        $this->assertSame(['B', 'A'], array_column($box['products'], 'name'));
        $this->assertSame($this->gpu, $box['category']['id']);
        $this->assertSame('그래픽카드', $box['category']['name']);

        $empty = $this->compare->load([]);
        $this->assertSame([], $empty['ids']);
        $this->assertNull($empty['category']);
    }

    public function test_add_follows_the_rules(): void
    {
        [$ids, $reason] = $this->compare->add([], $this->ids['A']);
        $this->assertSame([$this->idsOf(['A']), 'added'], [$ids, $reason]);

        $this->assertSame([$ids, 'already'], $this->compare->add($ids, $this->ids['A']));
        $this->assertSame([$ids, 'unavailable'], $this->compare->add($ids, $this->ids['숨김']));
        $this->assertSame([$ids, 'unavailable'], $this->compare->add($ids, 999999));
        $this->assertSame([$ids, 'unavailable'], $this->compare->add($ids, 0));
        $this->assertSame([$ids, 'category'], $this->compare->add($ids, $this->ids['CPU']));

        $four = $this->idsOf(['A', 'B', 'C', 'D']);
        $this->assertSame([$four, 'full'], $this->compare->add($four, $this->ids['E']));
        // 가득 찬 비교함에 다른 카테고리를 담으면: 더 알맞은 이유인 category
        $this->assertSame([$four, 'category'], $this->compare->add($four, $this->ids['CPU']));
    }

    public function test_add_cleans_the_box_first(): void
    {
        // 쿠키에 남아 있던 숨김 상품은 빠지고 자리가 생긴다
        [$ids, $reason] = $this->compare->add($this->idsOf(['A', '숨김', 'B', 'C']), $this->ids['D']);

        $this->assertSame('added', $reason);
        $this->assertSame($this->idsOf(['A', 'B', 'C', 'D']), $ids);

        // 남은 것이 숨김 상품뿐이면 빈 비교함으로 보고 다른 카테고리도 담을 수 있다
        $this->assertSame([[$this->ids['CPU']], 'added'], $this->compare->add([$this->ids['숨김']], $this->ids['CPU']));
    }

    public function test_rows_line_up_values_and_mark_differences(): void
    {
        $rows = $this->compare->rows($this->gpu, $this->idsOf(['A', 'B', 'C']));

        // 쿨러는 셋 다 값이 없어 빠진다. 길이는 C에 값이 없어 null
        $this->assertSame([
            ['name' => '칩셋', 'values' => ['RTX 4060', 'RTX 4060', 'RTX 4070'], 'differs' => true],
            ['name' => '길이', 'values' => ['240mm', '281mm', null], 'differs' => true],
        ], $rows);

        // 값이 모두 같으면 differs false
        $same = $this->compare->rows($this->gpu, $this->idsOf(['A', 'E']));
        $this->assertSame(['name' => '칩셋', 'values' => ['RTX 4060', 'RTX 4060'], 'differs' => false], $same[0]);
        $this->assertTrue($same[1]['differs']);   // 240mm / 250mm

        // 1개만 있으면 비교할 상대가 없으니 강조하지 않는다
        $this->assertFalse($this->compare->rows($this->gpu, $this->idsOf(['C']))[0]['differs']);
    }

    public function test_message_explains_each_reason(): void
    {
        $this->assertSame('비교함에 담았습니다.', CompareList::message('added', null));
        $this->assertSame('비교함에서 뺐습니다.', CompareList::message('removed', null));
        $this->assertSame('이미 비교함에 있는 상품입니다.', CompareList::message('already', null));
        $this->assertSame('비교함이 가득 찼습니다 (최대 4개). 하나를 빼고 담아 주세요.', CompareList::message('full', null));
        $this->assertSame('비교함에는 같은 카테고리 상품만 담을 수 있습니다 (지금: 그래픽카드).', CompareList::message('category', '그래픽카드'));
        $this->assertSame('판매하지 않는 상품은 비교할 수 없습니다.', CompareList::message('unavailable', null));
        $this->assertNull(CompareList::message('nope', null));
    }
}
