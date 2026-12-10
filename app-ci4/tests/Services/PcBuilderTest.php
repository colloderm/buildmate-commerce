<?php

namespace Tests\Services;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Services\PcBuilder;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * PC 견적 (5단계 Task 9). 구현보다 먼저 썼다. 화면·API는 Tests\Feature\BuilderTest, 규칙 계산 자체는 CompatibilityTest.
 *
 * 샘플 상품·스펙·규칙 5개(시더)를 그대로 쓴다. 여기서 보는 것:
 * - 주소의 부품 7칸 읽기: 칸 이름과 양의 정수만, 없는·숨김·다른 카테고리 상품은 그 칸을 비우고 안내(숨김 상품 이름은 안 보임)
 * - 품절 부품은 빼지 않고 표시만, 합계는 쇼핑몰과 같은 특가 가격
 * - 칸 상태: 문제 규칙이 바꾸라고 하는 칸 = problem, 스펙 값이 없는 칸 = unknown
 * - 대체 추천(리뷰 포인트 9): 판매 중·재고 있음, 넣으면 그 칸 때문에 난 문제가 모두 사라지고 새 문제·새 "확인할 수 없음"이 없음,
 *   지금 부품 가격과 가까운 순 최대 3개
 */
final class PcBuilderTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private PcBuilder $builder;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();

        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);

        $this->database = db_connect();
        $this->builder  = Services::pcBuilder(false);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function product(string $name): int
    {
        $row = $this->database->table('products')->select('id')->like('name', $name, 'after')->get()->getRow();
        $this->assertNotNull($row, "샘플 상품 없음: {$name}");

        return (int) $row->id;
    }

    /** 주소 값 모양(글자)으로 견적을 만든다. 기본 = 문제없는 견적 (CompatibilityTest와 같은 부품) */
    private function query(array $override = []): array
    {
        return array_map('strval', $override + [
            'cpu'       => $this->product('라이젠7 7800X3D'),
            'mainboard' => $this->product('TUF GAMING B650-PLUS'),
            'memory'    => $this->product('DDR5-5600 16GB'),
            'gpu'       => $this->product('지포스 RTX 4070 SUPER'),
            'psu'       => $this->product('FOCUS GX-850'),
            'case'      => $this->product('LANCOOL 216'),
        ]);
    }

    /** 와이어프레임 시나리오: 인텔 CPU + AM5 보드 + DDR4 → 소켓(메인보드를 바꾸라)·메모리 규격(메모리를 바꾸라) 2건 */
    private function twoProblems(): array
    {
        return [
            'cpu'       => (string) $this->product('코어 i5-14400F'),
            'mainboard' => (string) $this->product('TUF GAMING B650-PLUS'),
            'memory'    => (string) $this->product('DDR4-3200'),
        ];
    }

    private function price(int $id): int
    {
        return (int) $this->database->table('products')->select('price')->where('id', $id)->get()->getRow()->price;
    }

    private function attributeId(string $code): int
    {
        return (int) $this->database->table('spec_attributes')->select('id')->where('code', $code)->get()->getRow()->id;
    }

    /** 새 상품 (스펙은 $options: 항목 코드 => 선택지 이름, $numbers: 항목 코드 => 숫자) */
    private function newProduct(string $slug, string $name, int $price, array $options = [], array $numbers = [], int $stock = 5): int
    {
        $categoryId = (int) $this->database->table('categories')->select('id')->where('slug', $slug)->get()->getRow()->id;
        $now        = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $categoryId, 'brand' => '테스트', 'name' => $name, 'price' => $price,
            'stock' => $stock, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $id = (int) $this->database->insertID();
        foreach ($options as $code => $option) {
            $attributeId = $this->attributeId($code);
            $optionId    = (int) $this->database->table('spec_options')->select('id')->where('attribute_id', $attributeId)->where('name', $option)->get()->getRow()->id;
            $this->database->table('product_spec_options')->insert(['product_id' => $id, 'attribute_id' => $attributeId, 'option_id' => $optionId]);
        }
        foreach ($numbers as $code => $value) {
            $this->database->table('product_spec_numbers')->insert(['product_id' => $id, 'attribute_id' => $this->attributeId($code), 'value' => $value]);
        }

        return $id;
    }

    private static function ruleNames(array $entries): array
    {
        return array_column($entries, 'name');
    }

    private static function ids(array $products): array
    {
        return array_column($products, 'id');
    }

    // ----- 주소 읽기 -----

    public function test_reads_the_parts_and_checks_them(): void
    {
        $query  = $this->query();
        $review = $this->builder->review($query);

        $this->assertSame([], $review['problems']);
        $this->assertCount(5, $review['passed']);
        $this->assertSame([], $review['notices']);
        $this->assertSame([], $review['missing'], '그래픽카드·저장장치 말고 필수 칸 5개가 다 찼다');
        $this->assertSame(array_map('intval', $query), $review['query']);

        // 칸 순서 고정, 빈 칸은 null
        $this->assertSame(array_keys(PcBuilder::SLOTS), array_keys($review['parts']));
        $this->assertNull($review['parts']['storage']);
        $this->assertSame('empty', $review['slots']['storage']['state']);
        $this->assertSame('ok', $review['slots']['cpu']['state']);
        $this->assertSame((int) $query['cpu'], $review['parts']['cpu']['id']);

        // 품절(LANCOOL 216 재고 0)은 빼지 않고 표시만
        $this->assertTrue($review['parts']['case']['sold_out']);
        $this->assertFalse($review['parts']['cpu']['sold_out']);

        $total = array_sum(array_map(fn (string $id): int => $this->price((int) $id), $query));
        $this->assertSame($total, $review['total']);
    }

    public function test_unavailable_parts_are_removed_with_a_notice_and_odd_values_are_ignored(): void
    {
        $hiddenPsu = $this->product('MAXWELL PRO 600W');   // 시더에서 숨김
        $review    = $this->builder->review([
            'cpu'       => (string) $this->product('TUF GAMING B650-PLUS'),   // 메인보드를 CPU 칸에
            'psu'       => (string) $hiddenPsu,
            'memory'    => '999999',                                         // 없는 상품
            'mainboard' => 'abc',                                            // 이상한 값: 안내 없이 무시
            'gpu'       => ['1'],                                            // 배열: 무시
            'storage'   => '0',
            'cooler'    => '1',                                              // 모르는 칸: 무시
        ]);

        foreach (array_keys(PcBuilder::SLOTS) as $slot) {
            $this->assertNull($review['parts'][$slot], "{$slot} 칸은 비어야 한다");
        }
        $this->assertSame([], $review['query']);
        $this->assertCount(3, $review['notices']);
        $notices = implode("\n", $review['notices']);
        $this->assertStringContainsString('CPU', $notices);
        $this->assertStringContainsString('파워', $notices);
        $this->assertStringContainsString('메모리', $notices);
        $this->assertStringNotContainsString('MAXWELL', $notices, '숨긴 상품 이름은 보이지 않는다');
        $this->assertSame(['CPU', '메인보드', '메모리', '파워', '케이스'], $review['missing']);
        $this->assertSame(0, $review['total']);
    }

    public function test_total_uses_the_active_deal_price(): void
    {
        $query = $this->query();
        $gpu   = (int) $query['gpu'];
        $this->database->table('special_deals')->insert([
            'product_id' => $gpu, 'deal_price' => 700000,
            'starts_at'  => date('Y-m-d H:i:s', time() - 3600), 'ends_at' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $review = $this->builder->review($query);

        $this->assertSame(700000, $review['parts']['gpu']['unit_price']);
        $this->assertSame($this->price($gpu), $review['parts']['gpu']['price']);
        $this->assertTrue($review['parts']['gpu']['deal']);
        $total = array_sum(array_map(fn (string $id): int => $this->price((int) $id), $query)) - $this->price($gpu) + 700000;
        $this->assertSame($total, $review['total']);
    }

    // ----- 칸 상태 -----

    public function test_problem_marks_the_slot_to_change(): void
    {
        $review = $this->builder->review($this->twoProblems());

        $this->assertSame(['CPU 소켓 ↔ 메인보드 소켓', '메모리 규격 ↔ 메인보드 메모리 규격'], self::ruleNames($review['problems']));
        $this->assertSame('problem', $review['slots']['mainboard']['state']);
        $this->assertSame('problem', $review['slots']['memory']['state']);
        $this->assertSame('ok', $review['slots']['cpu']['state']);
        $this->assertSame(['파워', '케이스'], $review['missing']);
    }

    public function test_part_without_specs_is_marked_unknown(): void
    {
        $blank  = $this->newProduct('cpu', '스펙 없는 CPU', 300000);
        $review = $this->builder->review($this->query(['cpu' => (string) $blank]));

        $this->assertSame('unknown', $review['slots']['cpu']['state']);
        $this->assertSame('ok', $review['slots']['mainboard']['state'], '값이 있는 쪽은 확인할 수 없음이 아니다');
        $this->assertSame([], $review['problems']);
    }

    // ----- 대체 추천 -----

    public function test_alternatives_fix_their_problem_without_adding_new_ones(): void
    {
        $query  = $this->twoProblems();
        $review = $this->builder->review($query);

        // 메인보드: LGA1700 보드 3개, 지금 보드(259,000원)와 가격이 가까운 순
        $this->assertSame(
            [$this->product('PRIME Z790-P D5'), $this->product('PRO B760M-A WIFI DDR5'), $this->product('B760M Pro RS D5')],
            self::ids($review['alternatives']['mainboard']),
        );
        // 메모리: DDR5만, 지금 메모리(49,000원)와 가까운 순 3개
        $memory = self::ids($review['alternatives']['memory']);
        $this->assertCount(3, $memory);
        $this->assertSame($this->product('DDR5-5600 16GB'), $memory[0]);

        // 추천을 넣으면 그 문제는 사라지고 남은 문제는 원래 있던 것뿐
        foreach (['mainboard' => '메모리 규격 ↔ 메인보드 메모리 규격', 'memory' => 'CPU 소켓 ↔ 메인보드 소켓'] as $slot => $remaining) {
            foreach ($review['alternatives'][$slot] as $alternative) {
                $after = $this->builder->review([$slot => (string) $alternative['id']] + $query);
                $this->assertSame([$remaining], self::ruleNames($after['problems']), "{$slot} 추천 #{$alternative['id']}");
                $this->assertFalse($alternative['sold_out']);
            }
        }
        $this->assertArrayNotHasKey('cpu', $review['alternatives'], '문제가 바꾸라고 하지 않는 칸은 추천하지 않는다');
    }

    public function test_alternatives_skip_hidden_sold_out_new_problem_and_unknown_parts(): void
    {
        $this->database->table('products')->where('id', $this->product('PRIME Z790-P D5'))->update(['status' => 'hidden']);
        $this->database->table('products')->where('id', $this->product('PRO B760M-A WIFI DDR5'))->update(['stock' => 0]);
        // 소켓은 고치지만 DDR5 메모리와 새 문제를 만드는 보드, 스펙이 없어 확인할 수 없는 보드 (둘 다 가격이 가장 가깝다)
        $ddr4Board = $this->newProduct('mainboard', 'LGA1700 DDR4 보드', 258000, [
            'mainboard.socket' => 'LGA1700', 'mainboard.memory' => 'DDR4', 'mainboard.form_factor' => 'ATX',
        ]);
        $blankBoard = $this->newProduct('mainboard', '스펙 없는 보드', 259000);

        $review = $this->builder->review(['memory' => (string) $this->product('DDR5-5600 16GB')] + $this->twoProblems());

        $this->assertSame(['CPU 소켓 ↔ 메인보드 소켓'], self::ruleNames($review['problems']));
        $ids = self::ids($review['alternatives']['mainboard']);
        $this->assertSame([$this->product('B760M Pro RS D5')], $ids);
        $this->assertNotContains($ddr4Board, $ids);
        $this->assertNotContains($blankBoard, $ids);
    }

    public function test_power_alternatives_are_big_enough_and_ordered_by_price(): void
    {
        // 7800X3D 120W + RTX 4070 Ti SUPER 285W → 필요 657W. 500W 테스트 파워(49,000원)는 부족
        $small  = $this->newProduct('psu', '테스트 파워 500W', 49000, [], ['psu.watt' => 500]);
        $review = $this->builder->review($this->query(['gpu' => (string) $this->product('지포스 RTX 4070 Ti SUPER'), 'psu' => (string) $small]));

        $this->assertSame(['파워 정격 출력 ≥ 소비전력 합계'], self::ruleNames($review['problems']));
        $this->assertSame('problem', $review['slots']['psu']['state']);
        $this->assertSame(
            [$this->product('Classic II 700W'), $this->product('LEADEX III GOLD 750W'), $this->product('FOCUS GX-850')],
            self::ids($review['alternatives']['psu']),
        );
    }

    public function test_case_alternatives_keep_every_supported_form_factor(): void
    {
        // 케이스의 지원 폼팩터는 값이 여러 개다. 스펙이 같은 부품끼리 묶어 검사해도 "그중 하나만 맞으면 통과"가 지켜져야 한다
        $small = $this->newProduct('case', 'Mini-ITX 전용 케이스', 80000, ['case.form_factor' => 'Mini-ITX'], ['case.gpu_max' => 400]);
        $both  = $this->newProduct('case', 'ITX·ATX 케이스', 80500, ['case.form_factor' => 'Mini-ITX'], ['case.gpu_max' => 400]);
        $this->database->table('product_spec_options')->insert([
            'product_id' => $both, 'attribute_id' => $this->attributeId('case.form_factor'),
            'option_id'  => $this->database->table('spec_options')->select('id')->where('attribute_id', $this->attributeId('case.form_factor'))->where('name', 'ATX')->get()->getRow()->id,
        ]);
        $other = $this->newProduct('case', '다른 Mini-ITX 케이스', 80100, ['case.form_factor' => 'Mini-ITX'], ['case.gpu_max' => 400]);

        $review = $this->builder->review($this->query(['case' => (string) $small]));

        $this->assertSame(['메인보드 폼팩터 ↔ 케이스 지원 폼팩터'], self::ruleNames($review['problems']));
        $ids = self::ids($review['alternatives']['case']);
        $this->assertSame($both, $ids[0], '가장 가까운 가격');
        $this->assertNotContains($other, $ids);
    }

    // ----- 견적 여러 개를 한 번에 (6단계 Task 7) -----

    public function test_many_builds_give_the_same_reviews_as_one_by_one(): void
    {
        $queries = [$this->query(), $this->twoProblems(), [], ['cpu' => 'abc', 'psu' => (string) $this->product('MAXWELL PRO 600W')]];

        $this->assertSame(
            array_map(fn (array $query): array => $this->builder->review($query, false), $queries),
            $this->builder->reviewMany($queries),
        );
        $this->assertSame([], $this->builder->reviewMany([]));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_builds(): void
    {
        // 관리자 규칙 화면(견적 200개)·내 견적(50개): 견적마다 읽으면 쿼리가 3,000번이었다
        $count = function (int $builds): int {
            $queries = array_fill(0, $builds, $this->twoProblems());
            $seen    = 0;
            $listen  = static function () use (&$seen): void {
                $seen++;
            };
            Events::on('DBQuery', $listen);
            $this->builder->reviewMany($queries);
            Events::removeListener('DBQuery', $listen);

            return $seen;
        };

        $one = $count(1);
        $this->assertSame($one, $count(30));
        $this->assertLessThanOrEqual(8, $one);
    }
}
