<?php

namespace Tests\Services;

use App\Services\ImportRejected;
use App\Services\ProductImport;
use App\Services\Spreadsheet\XlsxWriter;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CraftedXlsx;
use Tests\Support\ResetTables;

/**
 * 상품 엑셀 일괄 등록 규칙 (4단계 Task 7). 구현보다 먼저 썼다.
 * - 모든 줄을 먼저 검사한다. 한 줄이라도 틀리면 "줄 번호 · 칸 · 이유"를 모두 모아 알려 주고 아무것도 넣지 않는다
 * - 상품명·브랜드·가격·설명 규칙은 화면 등록(ProductCatalog::check)과 같다. 카테고리는 코드(slug), 판매 상태는 "판매중"/"숨김"
 * - 파일 안에서 겹치는 상품(브랜드+상품명), 이미 등록된 상품은 거부
 * - 최대 1,000줄, 첫 줄 칸 이름은 양식과 같아야 함
 * - 등록은 한 트랜잭션, 확인을 누를 때 다시 검사한다(미리보기와 확인 사이에 같은 상품이 등록될 수 있어서)
 * - 작업 로그는 업로드 1번에 1줄: 파일 이름, 줄 수, 등록한 상품 번호
 */
final class ProductImportTest extends CIUnitTestCase
{
    use CraftedXlsx;
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private ProductImport $import;
    private int $adminId;
    /** @var array<string, int> slug => 카테고리 번호 */
    private array $categories = [];
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');
        foreach (['gpu' => '그래픽카드', 'memory' => '메모리'] as $slug => $name) {
            $this->database->table('categories')->insert(['slug' => $slug, 'name' => $name, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $this->categories[$slug] = (int) $this->database->insertID();
        }
        $this->adminId = Services::adminAccounts(false)->create(null, 'op@test.local', '운영자', 'operator', 'admin-pass-1234');
        $this->import  = Services::productImport(false);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    /** 양식 첫 줄 + 주어진 줄들로 xlsx를 만든다 */
    private function file(array $rows, ?array $header = null): string
    {
        $path   = $this->paths[] = tempnam(sys_get_temp_dir(), 'import-test-');
        $writer = new XlsxWriter($path);
        $writer->addRow($header ?? ProductImport::COLUMNS);
        foreach ($rows as $row) {
            $writer->addRow($row);
        }
        $writer->close();

        return $path;
    }

    /** 맞는 줄 하나 (바꿀 칸만 덮어쓴다). 칸 순서 = 양식 순서 */
    private function row(array $override = []): array
    {
        $row = ['category' => 'gpu', 'name' => '테스트 RTX 5070', 'brand' => '테스트전자', 'price' => 829000, 'stock' => 7, 'status' => '판매중', 'description' => '설명'];

        return array_values(array_replace($row, $override));   // 칸 순서는 양식 순서 그대로 (+는 덮어쓴 칸을 앞으로 보냄)
    }

    /** @return list<array{row: ?int, column: ?string, reason: string}> */
    private function rejection(string $path): array
    {
        try {
            $this->import->inspect($path);
        } catch (ImportRejected $e) {
            return $e->errors;
        }
        $this->fail('거부되어야 함');
    }

    private function productCount(): int
    {
        return $this->database->table('products')->countAllResults();
    }

    // ----- 정상 -----

    public function test_a_valid_file_registers_every_row_in_one_go_with_one_log_line(): void
    {
        $path = $this->file([
            $this->row(),
            $this->row(['category' => 'memory', 'name' => '테스트 DDR5 32GB', 'price' => '129000', 'stock' => 0, 'status' => '숨김', 'description' => '']),
        ]);

        $preview = $this->import->inspect($path);
        $this->assertCount(2, $preview);
        $this->assertSame(['row' => 2, 'category_id' => $this->categories['gpu'], 'name' => '테스트 RTX 5070', 'brand' => '테스트전자',
            'price' => 829000, 'stock' => 7, 'status' => 'on_sale', 'description' => '설명'], $preview[0]);

        $ids = $this->import->import($this->adminId, $path, '9월 신상품.xlsx');

        $this->assertCount(2, $ids);
        $saved = $this->database->table('products')->whereIn('id', $ids)->orderBy('id')->get()->getResultArray();
        $this->assertSame(['테스트 RTX 5070', '테스트 DDR5 32GB'], array_column($saved, 'name'));
        $this->assertSame(['7', '0'], array_map('strval', array_column($saved, 'stock')));
        $this->assertSame(['on_sale', 'hidden'], array_column($saved, 'status'));
        $this->assertNull($saved[1]['description'], '빈 설명은 화면 등록처럼 NULL');

        $logs = $this->database->table('admin_action_logs')->where('action', 'product.import')->get()->getResultArray();
        $this->assertCount(1, $logs, '업로드 1번에 로그 1줄 (상품마다 product.create를 남기지 않음)');
        $this->assertSame(0, $this->database->table('admin_action_logs')->where('action', 'product.create')->countAllResults());
        $this->assertNull($logs[0]['target_id']);
        $after = json_decode($logs[0]['after_data'], true);
        ksort($after);
        $this->assertSame(['file' => '9월 신상품.xlsx', 'product_ids' => $ids, 'rows' => 2], $after);
    }

    public function test_empty_rows_are_skipped_and_numbers_typed_as_text_are_fine(): void
    {
        $path = $this->file([[], $this->row(['price' => '829000', 'stock' => '12'])]);

        $preview = $this->import->inspect($path);

        $this->assertSame(3, $preview[0]['row'], '빈 줄(2번째)을 건너뛰어도 엑셀 줄 번호 그대로');
        $this->assertSame(12, $preview[0]['stock']);
    }

    // ----- 줄 검사: 하나라도 틀리면 0건 -----

    public function test_one_bad_row_rejects_the_whole_file_with_row_column_and_reason(): void
    {
        $path = $this->file([$this->row(), $this->row(['name' => '두 번째 상품', 'price' => '1,000'])]);

        $errors = $this->rejection($path);

        $this->assertCount(1, $errors);
        $this->assertSame(3, $errors[0]['row']);
        $this->assertSame('가격', $errors[0]['column']);
        $this->assertStringContainsString('쉼표 없이', $errors[0]['reason']);

        try {
            $this->import->import($this->adminId, $path, 'a.xlsx');
            $this->fail('등록도 거부되어야 함');
        } catch (ImportRejected) {
        }
        $this->assertSame(0, $this->productCount());
        $this->assertSame(0, $this->database->table('admin_action_logs')->where('action', 'product.import')->countAllResults());
    }

    public function test_every_mistake_in_every_row_is_reported_at_once(): void
    {
        $path = $this->file([
            $this->row(['category' => 'cpu-x', 'name' => '']),
            $this->row(['name' => '재고 틀림', 'stock' => '-1', 'status' => '판매']),
            $this->row(['name' => '재고 큼', 'stock' => 10001, 'price' => 0]),
        ]);

        $errors = $this->rejection($path);
        $found  = array_map(static fn (array $e): string => $e['row'] . ':' . $e['column'], $errors);

        $this->assertSame(['2:카테고리 코드', '2:상품명', '3:재고', '3:판매 상태', '4:가격', '4:재고'], $found);
        $this->assertStringContainsString('gpu', $errors[0]['reason'], '카테고리 코드 목록을 알려 줌');
    }

    public function test_formulas_are_kept_as_text_so_a_formula_price_is_rejected(): void
    {
        $path   = $this->paths[] = tempnam(sys_get_temp_dir(), 'import-test-');
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(new Row(array_map(static fn (string $c) => new StringCell($c), ProductImport::COLUMNS)));
        $writer->addRow(new Row([new StringCell('gpu'), new StringCell('=HYPERLINK("http://evil.example","눌러")'), new StringCell('테스트전자'),
            new NumericCell(1000), new NumericCell(1), new StringCell('판매중'), new StringCell('')]));
        $writer->addRow(new Row([new StringCell('gpu'), new StringCell('수식 가격'), new StringCell('테스트전자'),
            new FormulaCell('=1000*2', 2000), new NumericCell(1), new StringCell('판매중'), new StringCell('')]));
        $writer->close();

        $errors = $this->rejection($path);

        $this->assertSame([[3, '가격']], array_map(static fn (array $e): array => [$e['row'], $e['column']], $errors), '수식 가격은 계산하지 않아서 숫자가 아님');
    }

    public function test_a_formula_looking_name_is_stored_as_plain_text(): void
    {
        $path = $this->file([$this->row(['name' => '=HYPERLINK("http://evil.example","눌러")'])]);

        $ids = $this->import->import($this->adminId, $path, 'a.xlsx');

        $this->assertSame('=HYPERLINK("http://evil.example","눌러")', $this->database->table('products')->where('id', $ids[0])->get()->getRow()->name);
    }

    // ----- 중복 -----

    public function test_the_same_product_twice_in_the_file_is_rejected_on_the_later_row(): void
    {
        $path = $this->file([$this->row(), $this->row(['name' => '다른 상품']), $this->row(['name' => '테스트 rtx 5070'])]);

        $errors = $this->rejection($path);

        $this->assertSame(4, $errors[0]['row']);
        $this->assertSame('상품명', $errors[0]['column']);
        $this->assertStringContainsString('2번째 줄', $errors[0]['reason']);
    }

    public function test_a_product_that_already_exists_is_rejected(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('products')->insert(['category_id' => $this->categories['gpu'], 'name' => '테스트 RTX 5070', 'brand' => '테스트전자',
            'price' => 1, 'stock' => 0, 'status' => 'hidden', 'created_at' => $now, 'updated_at' => $now]);

        $errors = $this->rejection($this->file([$this->row()]));

        $this->assertSame([2, '상품명'], [$errors[0]['row'], $errors[0]['column']]);
        $this->assertStringContainsString('이미 등록', $errors[0]['reason']);
    }

    public function test_import_checks_again_so_a_product_registered_after_the_preview_rejects_everything(): void
    {
        $path = $this->file([$this->row(['name' => '먼저 상품']), $this->row()]);
        $this->assertCount(2, $this->import->inspect($path));

        // 미리보기를 보는 사이 다른 관리자가 같은 상품을 화면에서 등록함
        Services::productCatalog(false)->create($this->adminId, [
            'category_id' => (string) $this->categories['gpu'], 'name' => '테스트 RTX 5070', 'brand' => '테스트전자',
            'price' => '829000', 'status' => 'on_sale', 'description' => '',
        ]);

        try {
            $this->import->import($this->adminId, $path, 'a.xlsx');
            $this->fail('다시 검사해서 거부되어야 함');
        } catch (ImportRejected $e) {
            $this->assertSame(3, $e->errors[0]['row']);
        }
        $this->assertSame(1, $this->productCount(), '먼저 상품도 들어가지 않음 (전부 아니면 0건)');
    }

    // ----- 파일 단위 거부 -----

    public function test_a_file_with_a_different_header_is_rejected(): void
    {
        $errors = $this->rejection($this->file([$this->row()], ['카테고리', '상품명', '브랜드', '가격', '재고', '판매 상태', '설명']));

        $this->assertSame(1, $errors[0]['row']);
        $this->assertStringContainsString('양식', $errors[0]['reason']);
    }

    public function test_a_file_without_products_is_rejected(): void
    {
        $errors = $this->rejection($this->file([]));

        $this->assertStringContainsString('등록할 상품이 없습니다', $errors[0]['reason']);
    }

    public function test_more_than_one_thousand_rows_is_rejected(): void
    {
        $rows = [];
        for ($i = 1; $i <= ProductImport::MAX_ROWS + 1; $i++) {
            $rows[] = $this->row(['name' => "상품 {$i}"]);
        }

        $errors = $this->rejection($this->file($rows));

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('1,000', $errors[0]['reason']);
    }

    /**
     * 줄마다 칸이 16,384개인 파일 (14단계). 양식에 없는 칸까지 들고 있으면 한 줄이 약 256KB, 1,000줄이면 메모리 한도 128MB를 넘는다.
     * 여기서는 200줄(다 들면 약 50MB)로 재서, 규칙이 깨져도 테스트 전체가 죽지 않고 이 테스트만 실패하게 한다.
     */
    #[DataProvider('wideRows')]
    public function test_columns_outside_the_template_are_not_kept_in_memory(string $pattern, string $replacement): void
    {
        $rows = [];
        for ($i = 1; $i <= 200; $i++) {
            $rows[] = $this->row(['name' => "상품 {$i}"]);
        }
        $path = $this->craftSheet($this->file($rows), [$pattern => $replacement]);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->assertCount(200, $this->import->inspect($path));

        $this->assertLessThan(10 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** @return array<string, array{string, string}> */
    public static function wideRows(): array
    {
        return [
            '빈 칸이 16,384개라고 적음'      => ['/spans="[^"]*"/', 'spans="1:16384"'],
            '설명을 엑셀의 맨 끝 칸(XFD)에 적음' => ['/r="G([2-9]|\d{2,})"/', 'r="XFD$1"'],
        ];
    }

    public function test_a_file_that_is_not_xlsx_is_rejected(): void
    {
        $path = $this->paths[] = tempnam(sys_get_temp_dir(), 'import-test-');
        file_put_contents($path, "카테고리 코드,상품명\ngpu,테스트\n");

        $errors = $this->rejection($path);

        $this->assertNull($errors[0]['row']);
        $this->assertStringContainsString('xlsx', $errors[0]['reason']);
    }
}
