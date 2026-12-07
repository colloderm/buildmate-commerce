<?php

namespace Tests\Services;

use App\Services\ProductRejected;
use App\Services\ProductSpecs;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use LogicException;
use Tests\Support\ResetTables;

/**
 * 상품 스펙 저장 구조 (5단계 Task 1). 구현보다 먼저 썼다.
 *
 * 스펙 = 카테고리마다 다른 항목(spec_attributes)과 그 값.
 * - 선택지 항목(option): 정해 둔 선택지(spec_options) 중에서 고름. "여러 값" 항목(케이스 지원 폼팩터)은 여러 개
 * - 숫자 항목(number): 0 이상 1,000,000 이하 정수 (W, mm, GB, 코어 수)
 * 입력 모양: [항목 코드 => 선택지 번호 | 선택지 번호 목록 | 숫자 | ''(모름 → 지움)]. 입력에 없는 항목은 그대로 둔다.
 * 저장은 부르는 쪽 트랜잭션 안에서만(관리자 화면이 작업 로그와 함께 저장하므로, AdminActivity와 같은 규칙).
 */
final class ProductSpecsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductSpecs $specs;
    private int $cpuCategory;
    private int $boardCategory;
    private int $productId;
    /** @var array<string, int> 선택지 이름 => 번호 (테스트에서 읽기 쉽게) */
    private array $option = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->specs    = Services::productSpecs(false);

        $this->cpuCategory   = $this->category('cpu', 'CPU', 1);
        $this->boardCategory = $this->category('mainboard', '메인보드', 2);

        // 일부러 순서를 섞어 넣는다: definitions()는 sort_order 순서여야 한다
        $this->attribute($this->cpuCategory, 'cpu.cores', '코어 수', 'number', 3, unit: '개');
        $this->attribute($this->cpuCategory, 'cpu.socket', '소켓', 'option', 1, options: ['AM5', 'LGA1700']);
        $this->attribute($this->cpuCategory, 'cpu.memory', '지원 메모리', 'option', 2, multiple: true, options: ['DDR4', 'DDR5']);
        $this->attribute($this->boardCategory, 'mainboard.socket', '소켓', 'option', 1, options: ['AM5 보드용']);

        $this->productId = $this->product($this->cpuCategory, '시뮬레이션 CPU');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 준비 도우미 -----

    private function category(string $slug, string $name, int $order): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => $order, 'created_at' => $now, 'updated_at' => $now]);

        return (int) $this->database->insertID();
    }

    /** @param list<string> $options */
    private function attribute(int $categoryId, string $code, string $name, string $type, int $order, bool $multiple = false, array $options = [], ?string $unit = null): int
    {
        $this->database->table('spec_attributes')->insert([
            'category_id' => $categoryId, 'code' => $code, 'name' => $name, 'type' => $type, 'unit' => $unit,
            'is_multiple' => (int) $multiple, 'is_filterable' => 1, 'sort_order' => $order,
        ]);
        $attributeId = (int) $this->database->insertID();
        foreach ($options as $i => $option) {
            $this->database->table('spec_options')->insert(['attribute_id' => $attributeId, 'name' => $option, 'sort_order' => $i + 1]);
            $this->option[$option] = (int) $this->database->insertID();
        }

        return $attributeId;
    }

    private function product(int $categoryId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $categoryId, 'name' => $name, 'brand' => '빌드메이트랩', 'price' => 100000, 'stock' => 5,
            'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 트랜잭션 안에서 저장 (관리자 화면이 하는 것과 같게) */
    private function save(array $input): array
    {
        $this->database->transBegin();
        try {
            $changes = $this->specs->save($this->productId, $input);
            $this->database->transCommit();

            return $changes;
        } catch (\Throwable $e) {
            $this->database->transRollback();

            throw $e;
        }
    }

    private function values(): array
    {
        return $this->specs->of([$this->productId])[$this->productId] ?? [];
    }

    // ----- 정의 -----

    public function testDefinitionsAreTheCategoryAttributesInOrderWithOptions(): void
    {
        $definitions = $this->specs->definitions($this->cpuCategory);

        $this->assertSame(['cpu.socket', 'cpu.memory', 'cpu.cores'], array_column($definitions, 'code'));
        $this->assertSame(['AM5', 'LGA1700'], array_values($definitions[0]['options']));
        $this->assertTrue($definitions[1]['multiple']);
        $this->assertSame('number', $definitions[2]['type']);
        $this->assertSame('개', $definitions[2]['unit']);
        $this->assertSame([], $definitions[2]['options']);
    }

    // ----- 저장과 다시 읽기 -----

    public function testSavedValuesAreReadBackByType(): void
    {
        $this->save([
            'cpu.socket' => (string) $this->option['AM5'],                                  // 폼에서 오는 글자 번호
            'cpu.memory' => [(string) $this->option['DDR5'], (string) $this->option['DDR4']],
            'cpu.cores'  => '8',
        ]);

        $this->assertSame([
            'cpu.socket' => $this->option['AM5'],
            'cpu.memory' => [$this->option['DDR4'], $this->option['DDR5']],   // 번호 순으로 정리
            'cpu.cores'  => 8,
        ], $this->values());
    }

    public function testOfReturnsEmptyForProductsWithoutSpecs(): void
    {
        $other = $this->product($this->cpuCategory, '스펙 없는 CPU');

        $this->assertSame([], $this->specs->of([$other]));
        $this->assertSame([], $this->specs->of([]));
    }

    public function testEmptyValueClearsAndMissingCodeKeepsTheValue(): void
    {
        $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => 8]);

        $this->save(['cpu.cores' => '']);   // 소켓은 입력에 없음 → 그대로

        $this->assertSame(['cpu.socket' => $this->option['AM5']], $this->values());
    }

    public function testSaveReturnsOnlyChangedAttributes(): void
    {
        $first = $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => 8]);
        $this->assertSame([
            'cpu.socket' => ['before' => null, 'after' => $this->option['AM5']],
            'cpu.cores'  => ['before' => null, 'after' => 8],
        ], $first);

        $this->assertSame([], $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => '8']));   // 같은 값

        $this->assertSame(
            ['cpu.cores' => ['before' => 8, 'after' => 12]],
            $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => 12]),
        );
    }

    // ----- 검사 -----

    public function testNumbersMustBePlainIntegersInRange(): void
    {
        foreach (['8코어', '1,000', '-1', '1.5', '1000001'] as $bad) {
            $errors = $this->specs->check($this->cpuCategory, ['cpu.cores' => $bad]);
            $this->assertArrayHasKey('cpu.cores', $errors, "'{$bad}'는 거부되어야 함");
        }
        $this->assertSame([], $this->specs->check($this->cpuCategory, ['cpu.cores' => '0']));
        $this->assertSame([], $this->specs->check($this->cpuCategory, ['cpu.cores' => 1000000]));
    }

    public function testOptionMustBelongToThatAttribute(): void
    {
        // 같은 카테고리 다른 항목의 선택지(DDR5를 소켓 칸에), 다른 카테고리의 선택지, 없는 번호, 번호가 아닌 글자
        foreach ([$this->option['DDR5'], $this->option['AM5 보드용'], 999999, 'AM5'] as $bad) {
            $errors = $this->specs->check($this->cpuCategory, ['cpu.socket' => $bad]);
            $this->assertArrayHasKey('cpu.socket', $errors);
        }
    }

    public function testSingleValueAttributeRejectsAListAndMultipleRejectsAPlainValue(): void
    {
        $errors = $this->specs->check($this->cpuCategory, [
            'cpu.socket' => [$this->option['AM5'], $this->option['LGA1700']],
            'cpu.memory' => (string) $this->option['DDR5'],
        ]);

        $this->assertSame(['cpu.socket', 'cpu.memory'], array_keys($errors));
    }

    public function testUnknownOrOtherCategoryCodeIsRejected(): void
    {
        $errors = $this->specs->check($this->cpuCategory, ['cpu.clock' => '5', 'mainboard.socket' => $this->option['AM5 보드용']]);

        $this->assertSame(['cpu.clock', 'mainboard.socket'], array_keys($errors));
    }

    public function testRejectedSaveChangesNothing(): void
    {
        $this->save(['cpu.cores' => 8]);

        try {
            $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => '많음']);
            $this->fail('틀린 값이 있으면 거부되어야 함');
        } catch (ProductRejected $e) {
            $this->assertSame(['cpu.cores'], array_keys($e->errors));
        }

        $this->assertSame(['cpu.cores' => 8], $this->values());   // 맞는 소켓도 저장되지 않음
    }

    // ----- 트랜잭션·카테고리 변경·DB 제약 -----

    public function testSaveOutsideTransactionIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->specs->save($this->productId, ['cpu.cores' => 8]);
    }

    public function testValuesOfAnotherCategoryAreRemovedAfterCategoryChange(): void
    {
        $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => 8]);
        $this->database->table('products')->where('id', $this->productId)->update(['category_id' => $this->boardCategory]);

        $changes = $this->save(['mainboard.socket' => $this->option['AM5 보드용']]);

        $this->assertSame(['mainboard.socket' => $this->option['AM5 보드용']], $this->values());
        $this->assertSame(['cpu.socket', 'cpu.cores', 'mainboard.socket'], array_keys($changes));
        $this->assertNull($changes['cpu.cores']['after']);
    }

    public function testDatabaseRefusesAnOptionStoredUnderAnotherAttribute(): void
    {
        // 서비스를 거치지 않아도 DB가 막는다: 선택지 줄의 항목 번호는 그 선택지의 항목과 같아야 함 (복합 외래 키)
        $socket = (int) $this->database->table('spec_attributes')->where('code', 'cpu.socket')->get()->getRow()->id;

        $this->expectException(DatabaseException::class);
        $this->database->table('product_spec_options')->insert([
            'product_id' => $this->productId, 'attribute_id' => $socket, 'option_id' => $this->option['DDR5'],
        ]);
    }

    public function testDeletingAProductDeletesItsSpecValues(): void
    {
        $this->save(['cpu.socket' => $this->option['AM5'], 'cpu.cores' => 8]);

        $this->database->table('products')->where('id', $this->productId)->delete();

        $this->assertSame(0, $this->database->table('product_spec_options')->countAllResults());
        $this->assertSame(0, $this->database->table('product_spec_numbers')->countAllResults());
    }
}
