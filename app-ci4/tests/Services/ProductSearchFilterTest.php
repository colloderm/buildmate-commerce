<?php

namespace Tests\Services;

use App\Services\ProductSearch;
use App\Services\ProductSpecs;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\ResetTables;

/**
 * 스펙 필터와 패싯 카운트 (5단계 Task 6). 구현보다 먼저 썼다. 화면은 Tests\Feature\ProductsFilterTest.
 * - 같은 항목 안의 선택지는 또는, 다른 항목끼리는 그리고
 * - 숫자 항목은 정의에 적은 구간 하나만 ("N 이하"/"N 이상"), 값이 없는 상품은 그 필터에서 빠진다
 * - 패싯 개수 = 그 항목만 뺀 나머지 조건(카테고리·검색어·다른 항목)의 결과 수. 숨김 상품은 세지 않는다
 * - 주소 값 정리(filters): 모르는 항목·다른 항목의 선택지·구간에 없는 숫자·모양이 틀린 값은 무시, 항목 10개·선택지 30개까지
 */
final class ProductSearchFilterTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductSearch $search;
    /** @var array<string, int> slug => 카테고리 번호 */
    private array $categories = [];
    /** @var array<string, int> 항목 코드 => 번호 */
    private array $attributes = [];
    /** @var array<string, int> "항목 코드:선택지 이름" => 번호 */
    private array $options = [];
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

        // 그래픽카드: 칩셋·메모리(선택지), 길이(숫자, N mm 이하), 소비전력(필터 아님). CPU: 코어 수(숫자, N개 이상)
        $this->attribute('gpu', 'gpu.chipset', 'option', 1, ['RTX 4060', 'RTX 4060 Ti', 'RTX 4070 SUPER']);
        $this->attribute('gpu', 'gpu.memory', 'option', 2, ['8GB', '12GB']);
        $this->attribute('gpu', 'gpu.length', 'number', 3, [], ['op' => 'max', 'values' => [250, 300, 330]]);
        $this->attribute('gpu', 'gpu.power', 'number', 4, [], null, false);
        $this->attribute('cpu', 'cpu.cores', 'number', 1, [], ['op' => 'min', 'values' => [8, 12]]);

        // [이름, 칩셋, 메모리, 길이(null = 값 없음), 상태]
        foreach ([
            ['A 4060', 'RTX 4060', '8GB', 227, 'on_sale'],
            ['B 4060 Ti', 'RTX 4060 Ti', '8GB', 281, 'on_sale'],
            ['C 4070 SUPER', 'RTX 4070 SUPER', '12GB', 242, 'on_sale'],
            ['D 4070 SUPER', 'RTX 4070 SUPER', '12GB', 307, 'on_sale'],
            ['E 4060 길이 모름', 'RTX 4060', '8GB', null, 'on_sale'],
            ['H 4060 숨김', 'RTX 4060', '8GB', 200, 'hidden'],
        ] as [$name, $chipset, $memory, $length, $status]) {
            $id = $this->product('gpu', $name, $status);
            $this->optionValue($id, 'gpu.chipset', $chipset);
            $this->optionValue($id, 'gpu.memory', $memory);
            if ($length !== null) {
                $this->numberValue($id, 'gpu.length', $length);
            }
            $this->numberValue($id, 'gpu.power', 200);
        }
        foreach (['X 8코어' => 8, 'Y 12코어' => 12, 'Z 6코어' => 6] as $name => $cores) {
            $this->numberValue($this->product('cpu', $name), 'cpu.cores', $cores);
        }
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function attribute(string $category, string $code, string $type, int $order, array $options, ?array $ranges = null, bool $filterable = true): void
    {
        $this->database->table('spec_attributes')->insert([
            'category_id' => $this->categories[$category], 'code' => $code, 'name' => $code, 'type' => $type,
            'unit' => $type === 'number' ? 'mm' : null, 'is_multiple' => 0, 'is_filterable' => (int) $filterable,
            'filter_ranges' => $ranges === null ? null : json_encode($ranges), 'sort_order' => $order,
        ]);
        $this->attributes[$code] = (int) $this->database->insertID();
        foreach ($options as $i => $name) {
            $this->database->table('spec_options')->insert(['attribute_id' => $this->attributes[$code], 'name' => $name, 'sort_order' => $i + 1]);
            $this->options["{$code}:{$name}"] = (int) $this->database->insertID();
        }
    }

    /** 상품을 하나 넣는다. 넣는 순서대로 1분씩 늦게 만든 것으로 한다 (신상품순 확인용) */
    private function product(string $category, string $name, string $status = 'on_sale'): int
    {
        $at = date('Y-m-d H:i:s', strtotime('2026-12-01 00:00:00') + 60 * $this->minute++);
        $this->database->table('products')->insert([
            'category_id' => $this->categories[$category], 'brand' => '테스트', 'name' => $name, 'price' => 100000 + $this->minute,
            'stock' => 10, 'status' => $status, 'created_at' => $at, 'updated_at' => $at,
        ]);

        return $this->ids[$name] = (int) $this->database->insertID();
    }

    private function optionValue(int $productId, string $code, string $option): void
    {
        $this->database->table('product_spec_options')->insert([
            'product_id' => $productId, 'attribute_id' => $this->attributes[$code], 'option_id' => $this->options["{$code}:{$option}"],
        ]);
    }

    private function numberValue(int $productId, string $code, int $value): void
    {
        $this->database->table('product_spec_numbers')->insert(['product_id' => $productId, 'attribute_id' => $this->attributes[$code], 'value' => $value]);
    }

    private function definitions(string $category): array
    {
        return (new ProductSpecs($this->database))->definitions($this->categories[$category]);
    }

    /** 주소에 올 모양 그대로(spec[코드][]=번호, spec[코드]=숫자)를 정리한 필터 */
    private function filters(string $category, mixed $input): array
    {
        return ProductSearch::filters($this->definitions($category), $input);
    }

    /** @return list<string> 결과 상품 이름 (신상품순이 아닌 이름순으로 고정) */
    private function names(string $category, mixed $input, string $query = ''): array
    {
        $result = $this->search->search($this->categories[$category], $query, 'name', 1, $this->filters($category, $input));

        return array_column($result['products'], 'name');
    }

    private function opt(string $code, string $name): int
    {
        return $this->options["{$code}:{$name}"];
    }

    // ----- 필터 -----

    public function testOptionsAreOrWithinAnAttributeAndAndAcrossAttributes(): void
    {
        $chipsets = [$this->opt('gpu.chipset', 'RTX 4060'), $this->opt('gpu.chipset', 'RTX 4070 SUPER')];

        $this->assertSame(['A 4060', 'C 4070 SUPER', 'D 4070 SUPER', 'E 4060 길이 모름'], $this->names('gpu', ['gpu.chipset' => $chipsets]));
        $this->assertSame(['C 4070 SUPER', 'D 4070 SUPER'], $this->names('gpu', [
            'gpu.chipset' => $chipsets, 'gpu.memory' => [$this->opt('gpu.memory', '12GB')],
        ]));
        $this->assertSame([], $this->names('gpu', [
            'gpu.chipset' => [$this->opt('gpu.chipset', 'RTX 4060 Ti')], 'gpu.memory' => [$this->opt('gpu.memory', '12GB')],
        ]));
    }

    public function testNumberRangesUseTheDefinedBoundAndSkipProductsWithoutAValue(): void
    {
        // 이하(max): 숨김 상품(200mm)·길이 모르는 상품은 빠진다
        $this->assertSame(['A 4060', 'C 4070 SUPER'], $this->names('gpu', ['gpu.length' => '250']));
        $this->assertSame(['A 4060', 'B 4060 Ti', 'C 4070 SUPER'], $this->names('gpu', ['gpu.length' => '300']));
        // 이상(min)
        $this->assertSame(['X 8코어', 'Y 12코어'], $this->names('cpu', ['cpu.cores' => '8']));
        $this->assertSame(['Y 12코어'], $this->names('cpu', ['cpu.cores' => '12']));
    }

    public function testFiltersWorkWithSearchWordsSortAndPages(): void
    {
        $filters = $this->filters('gpu', ['gpu.memory' => [$this->opt('gpu.memory', '8GB')]]);
        $gpu     = $this->categories['gpu'];

        // 검색어 "4060"은 4060 Ti에도 들어 있다. 12GB(4070 SUPER만)와 함께면 결과 없음
        $this->assertSame(['A 4060', 'B 4060 Ti', 'E 4060 길이 모름'], $this->names('gpu', ['gpu.memory' => [$this->opt('gpu.memory', '8GB')]], '4060 테스트'));
        $this->assertSame([], $this->names('gpu', ['gpu.memory' => [$this->opt('gpu.memory', '12GB')]], '4060'));
        // 신상품순 = 나중에 넣은 것부터, 숨김 제외
        $newest = $this->search->search($gpu, '', 'new', 1, $filters);
        $this->assertSame([3, ['E 4060 길이 모름', 'B 4060 Ti', 'A 4060']], [$newest['total'], array_column($newest['products'], 'name')]);
        // 범위 밖 페이지: 빈 목록 + 필터를 반영한 전체 개수
        $past = $this->search->search($gpu, '', 'new', 5, $filters);
        $this->assertSame([3, []], [$past['total'], $past['products']]);
    }

    // ----- 패싯 개수 -----

    public function testFacetCountsLeaveOutOnlyTheirOwnAttribute(): void
    {
        $input  = ['gpu.chipset' => [$this->opt('gpu.chipset', 'RTX 4060')], 'gpu.length' => '300'];
        $facets = $this->search->facets($this->categories['gpu'], '', $this->definitions('gpu'), $this->filters('gpu', $input));

        // 칩셋: 길이 300 이하(A·B·C)만 반영. 고른 4060 말고 다른 칩셋도 0이 아니다
        $this->assertSame([
            $this->opt('gpu.chipset', 'RTX 4060') => 1, $this->opt('gpu.chipset', 'RTX 4060 Ti') => 1, $this->opt('gpu.chipset', 'RTX 4070 SUPER') => 1,
        ], $facets['gpu.chipset']);
        // 메모리: 칩셋 4060 + 길이 300 이하 = A 하나
        $this->assertSame([$this->opt('gpu.memory', '8GB') => 1, $this->opt('gpu.memory', '12GB') => 0], $facets['gpu.memory']);
        // 길이: 칩셋 4060만 반영 (A 227mm, E는 값 없음, 숨김 H는 세지 않음)
        $this->assertSame([250 => 1, 300 => 1, 330 => 1], $facets['gpu.length']);
        // 필터가 아닌 항목(소비전력)은 패싯이 없다
        $this->assertSame(['gpu.chipset', 'gpu.memory', 'gpu.length'], array_keys($facets));
    }

    public function testEveryFacetCountEqualsTheResultOfPickingThatValue(): void
    {
        // 직접 세어 비교: 각 선택지·구간을 "그 항목만 바꿔" 검색한 전체 개수와 패싯 개수가 같아야 한다 (검색어 포함)
        $definitions = $this->definitions('gpu');
        $gpu         = $this->categories['gpu'];
        foreach ([
            [],
            ['gpu.memory' => [$this->opt('gpu.memory', '8GB')]],
            ['gpu.chipset' => [$this->opt('gpu.chipset', 'RTX 4060'), $this->opt('gpu.chipset', 'RTX 4070 SUPER')], 'gpu.length' => '330'],
        ] as $input) {
            foreach (['', '테스트'] as $query) {
                $facets = $this->search->facets($gpu, $query, $definitions, $this->filters('gpu', $input));
                foreach ($definitions as $definition) {
                    if (! $definition['filterable']) {
                        continue;
                    }
                    $values = $definition['type'] === 'option' ? array_keys($definition['options']) : $definition['ranges']['values'];
                    foreach ($values as $value) {
                        $picked = [$definition['code'] => $definition['type'] === 'option' ? [$value] : (string) $value] + $input;
                        $total  = $this->search->search($gpu, $query, 'new', 1, $this->filters('gpu', $picked))['total'];
                        $this->assertSame($total, $facets[$definition['code']][$value], "{$definition['code']}={$value}, 검색어 '{$query}'");
                    }
                }
            }
        }
    }

    /** 값이 여러 개인 항목(메모리 DDR4·DDR5를 다 쓰는 CPU): 선택지마다 한 번씩 세고, 둘 다 골라도 상품은 한 번만 센다 */
    public function testProductsWithSeveralValuesAreCountedOncePerValue(): void
    {
        $this->attribute('cpu', 'cpu.memory', 'option', 2, ['DDR4', 'DDR5']);
        [$ddr4, $ddr5] = [$this->opt('cpu.memory', 'DDR4'), $this->opt('cpu.memory', 'DDR5')];
        foreach (['X 8코어' => ['DDR4', 'DDR5'], 'Y 12코어' => ['DDR5'], 'Z 6코어' => ['DDR4', 'DDR5']] as $name => $types) {
            foreach ($types as $type) {
                $this->optionValue($this->ids[$name], 'cpu.memory', $type);
            }
        }
        $facets = fn (array $input): array => $this->search->facets($this->categories['cpu'], '', $this->definitions('cpu'), $this->filters('cpu', $input));

        $this->assertSame(['cpu.cores' => [8 => 2, 12 => 1], 'cpu.memory' => [$ddr4 => 2, $ddr5 => 3]], $facets([]));
        $this->assertSame(['cpu.cores' => [8 => 2, 12 => 1], 'cpu.memory' => [$ddr4 => 2, $ddr5 => 3]], $facets(['cpu.memory' => [$ddr4, $ddr5]]));
        $this->assertSame(['cpu.cores' => [8 => 1, 12 => 0], 'cpu.memory' => [$ddr4 => 1, $ddr5 => 2]], $facets(['cpu.memory' => [$ddr4], 'cpu.cores' => '8']));
    }

    /** 개수를 세는 동안 쿼리는 3번까지(상품 번호, 선택지 값, 숫자 값): 항목이나 고른 필터가 늘어도 그대로 (6단계 Task 6) */
    public function testCountingTakesThreeQueriesHoweverManyFiltersArePicked(): void
    {
        $definitions = $this->definitions('gpu');
        $filters     = $this->filters('gpu', ['gpu.chipset' => [$this->opt('gpu.chipset', 'RTX 4060')], 'gpu.memory' => [$this->opt('gpu.memory', '8GB')], 'gpu.length' => '300']);
        $count       = 0;
        $listen      = static function () use (&$count): void {
            $count++;
        };

        Events::on('DBQuery', $listen);
        $this->search->facets($this->categories['gpu'], '', $definitions, $filters);
        $this->search->facets($this->categories['gpu'], '테스트', [...$definitions, ['code' => 'gpu.extra'] + $definitions[0]], []);
        Events::removeListener('DBQuery', $listen);

        $this->assertSame(6, $count);
    }

    // ----- 주소 값 정리 -----

    public function testOddAddressValuesAreIgnoredWithoutErrors(): void
    {
        $chip = $this->opt('gpu.chipset', 'RTX 4060');

        $this->assertSame([], $this->filters('gpu', null));
        $this->assertSame([], $this->filters('gpu', 'gpu.chipset'));                               // 배열이 아님
        $this->assertSame([], $this->filters('gpu', ['gpu.chipset' => (string) $chip]));           // 선택지는 목록이어야 함
        $this->assertSame([], $this->filters('gpu', ['gpu.length' => ['300']]));                    // 숫자는 하나
        $this->assertSame([], $this->filters('gpu', ['gpu.length' => '301']));                      // 정의한 구간이 아님
        $this->assertSame([], $this->filters('gpu', ['gpu.length' => '']));                         // "제한 없음"
        $this->assertSame([], $this->filters('gpu', ['gpu.power' => '200']));                       // 필터 항목이 아님
        $this->assertSame([], $this->filters('gpu', ['cpu.cores' => '8']));                         // 다른 카테고리 항목
        $this->assertSame([], $this->filters('gpu', ['nope' => ['1'], "gpu.chipset' OR 1=1" => ['1']]));
        $this->assertSame([], $this->filters('gpu', ['gpu.chipset' => [(string) $this->opt('gpu.memory', '8GB'), '0', '-1', 'abc', '1 OR 1=1', [$chip]]]));

        // 맞는 값만 남고, 같은 번호는 한 번만
        $this->assertSame(
            ['gpu.chipset' => ['attribute' => $this->attributes['gpu.chipset'], 'type' => 'option', 'options' => [$chip]]],
            $this->filters('gpu', ['gpu.chipset' => [(string) $chip, (string) $chip, 'abc']]),
        );
        $this->assertSame(
            ['gpu.length' => ['attribute' => $this->attributes['gpu.length'], 'type' => 'number', 'op' => 'max', 'value' => 300]],
            $this->filters('gpu', ['gpu.length' => '300']),
        );
    }

    public function testAtMostTenAttributesAndThirtyOptionsAreUsed(): void
    {
        // 선택지 40개짜리 항목: 앞의 30개만 쓴다 (주소가 길어도 SQL이 커지지 않게)
        $this->attribute('gpu', 'gpu.many', 'option', 5, array_map(static fn (int $i) => "선택지 {$i}", range(1, 40)));
        $many    = array_map(fn (int $i) => (string) $this->opt('gpu.many', "선택지 {$i}"), range(1, 40));
        $filters = $this->filters('gpu', ['gpu.many' => $many]);
        $this->assertCount(30, $filters['gpu.many']['options']);

        // 항목 11개: 앞의 10개만
        for ($i = 1; $i <= 11; $i++) {
            $this->attribute('gpu', "gpu.extra{$i}", 'option', 10 + $i, ['값']);
        }
        $input = [];
        for ($i = 1; $i <= 11; $i++) {
            $input["gpu.extra{$i}"] = [(string) $this->opt("gpu.extra{$i}", '값')];
        }
        $this->assertCount(10, $this->filters('gpu', $input));
    }
}
