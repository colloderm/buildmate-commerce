<?php

namespace Tests\Services;

use App\Services\Spreadsheet\UnreadableSpreadsheet;
use App\Services\Spreadsheet\XlsxReader;
use App\Services\Spreadsheet\XlsxWriter;
use CodeIgniter\Test\CIUnitTestCase;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\CraftedXlsx;
use ZipArchive;

/**
 * xlsx 읽기 도구 (4단계 Task 7 상품 엑셀 일괄 등록). 구현보다 먼저 썼다.
 * - 줄 번호는 엑셀에서 보이는 줄 번호 그대로 (빈 줄을 건너뛰어도 뒤 줄 번호가 당겨지지 않게: 오류 안내가 "몇 번째 줄"이라서)
 * - 칸 값은 전부 글자로: 숫자 129000 → "129000", 1.5 → "1.5", 빈 칸 → ""
 * - 수식 칸은 계산하지 않고 수식 글자 그대로 ("=1+2")
 * - xlsx가 아닌 파일, 압축을 풀면 너무 커지는 파일(압축 폭탄)은 열지 않고 거부
 * - 칸 수·줄 번호를 거짓으로 적은 작은 파일에 메모리나 시간을 다 쓰지 않는다 (14단계, GHSA-84qc-g7hh-cwgg)
 */
final class XlsxReaderTest extends CIUnitTestCase
{
    use CraftedXlsx;

    /** @var list<string> 테스트가 만든 파일 (끝나면 지움) */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    private function path(): string
    {
        return $this->paths[] = tempnam(sys_get_temp_dir(), 'xlsx-reader-test-');
    }

    /** @param list<list<string|int|float|null>> $rows 비어 있는 줄([])은 엑셀에서 빈 줄 */
    private function xlsx(array $rows): string
    {
        $path   = $this->path();
        $writer = new XlsxWriter($path);
        foreach ($rows as $row) {
            $writer->addRow($row);
        }
        $writer->close();

        return $path;
    }

    /** @return array<int, list<string>> */
    private function read(string $path): array
    {
        return iterator_to_array(XlsxReader::rows($path));
    }

    public function test_rows_keep_their_spreadsheet_row_numbers_and_skip_empty_rows(): void
    {
        $rows = $this->read($this->xlsx([['이름', '가격'], ['RTX', 129000], [], [null, ''], ['SSD', 1.5]]));

        $this->assertSame([1, 2, 5], array_keys($rows));
        $this->assertSame(['이름', '가격'], $rows[1]);
        $this->assertSame(['RTX', '129000'], $rows[2]);
        $this->assertSame(['SSD', '1.5'], $rows[5]);
    }

    public function test_formula_cells_are_read_as_their_formula_text_not_calculated(): void
    {
        $path   = $this->path();
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRow(new Row([new StringCell('상품'), new FormulaCell('=1+2', 3)]));
        $writer->close();

        $this->assertSame([1 => ['상품', '=1+2']], $this->read($path));
    }

    public function test_a_file_that_is_not_a_zip_is_rejected(): void
    {
        $path = $this->path();
        file_put_contents($path, "카테고리 코드,상품명\ncpu,테스트\n");   // 확장자만 바꾼 CSV 같은 파일

        $this->expectException(UnreadableSpreadsheet::class);
        $this->read($path);
    }

    public function test_a_zip_that_is_not_a_spreadsheet_is_rejected(): void
    {
        $path = $this->path();
        $zip  = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', '엑셀이 아닌 압축 파일');
        $zip->close();

        $this->expectException(UnreadableSpreadsheet::class);
        $this->read($path);
    }

    /** 몇십 KB로 압축되지만 풀면 한도보다 큰 파일 (압축 폭탄 흉내). 진짜 시트가 아니어도 크기 검사에서 먼저 걸려야 한다 */
    private function bomb(): string
    {
        // 50MB 글자를 메모리에 만들지 않고 디스크에 1MB씩 쓴 파일을 넣는다 (전체 테스트 실행 중 메모리 한도 128MB를 넘었던 일, Task 8)
        $big    = $this->path();
        $handle = fopen($big, 'wb');
        $chunk  = str_repeat('0', 1024 * 1024);
        for ($written = 0; $written <= XlsxReader::MAX_UNPACKED_BYTES; $written += strlen($chunk)) {
            fwrite($handle, $chunk);
        }
        fclose($handle);

        $path = $this->path();
        $zip  = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFile($big, 'xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertLessThan(1024 * 1024, filesize($path), '압축된 크기는 작아야 테스트 뜻이 맞음');

        return $path;
    }

    public function test_a_zip_that_unpacks_beyond_the_limit_is_rejected_before_reading(): void
    {
        $path = $this->bomb();

        $this->expectException(UnreadableSpreadsheet::class);
        $this->expectExceptionMessage('너무 큽니다');
        $this->read($path);
    }

    // ----- 숫자를 거짓으로 적은 파일 (14단계) -----

    /** zip 목록에 "풀면 1,000바이트"라고 적었지만 실제로는 50MB가 넘는 파일. 적힌 숫자를 믿으면 크기 검사를 지나간다 */
    public function test_a_file_lying_about_its_unpacked_size_is_rejected_by_its_real_size(): void
    {
        $path = $this->bomb();
        $zip  = new ZipArchive();
        $zip->open($path);
        $size = $zip->statName('xl/worksheets/sheet1.xml')['size'];
        $zip->close();
        file_put_contents($path, str_replace(pack('V', $size), pack('V', 1000), (string) file_get_contents($path), $count));
        $this->assertGreaterThan(0, $count, '크기를 적은 자리를 찾아야 테스트 뜻이 맞음');

        $this->expectException(UnreadableSpreadsheet::class);
        $this->expectExceptionMessage('너무 큽니다');
        $this->read($path);
    }

    /** XML 읽기 도구가 한 번에 못 읽는 큰 칸(10MB 초과). 한도 안의 크기여도 서버 오류가 아니라 안내로 끝나야 한다 */
    public function test_a_cell_too_big_for_the_xml_parser_is_reported_as_unreadable(): void
    {
        $path = $this->craftSheet($this->xlsx([['값']]), ['/값/' => str_repeat('A', 12 * 1024 * 1024)]);

        $this->expectException(UnreadableSpreadsheet::class);
        $this->expectExceptionMessage('읽을 수 없습니다');
        $this->read($path);
    }

    /** 칸 수를 9억으로 적은 파일. openspout 5.16.0까지는 그만큼 자리를 잡다가 메모리 부족으로 PHP가 죽는다 (예외로 잡을 수 없음) */
    public function test_a_row_claiming_a_huge_number_of_columns_does_not_exhaust_memory(): void
    {
        $rows = $this->read($this->craftSheet($this->xlsx([['값']]), ['/spans="[^"]*"/' => 'spans="1:900000000"']));

        $this->assertSame('값', $rows[1][0]);
        $this->assertLessThanOrEqual(16384, count($rows[1]), '엑셀의 최대 칸 수까지만');
    }

    public function test_a_row_claiming_a_negative_number_of_columns_is_still_readable(): void
    {
        $rows = $this->read($this->craftSheet($this->xlsx([['값']]), ['/spans="[^"]*"/' => 'spans="1:-5"']));

        $this->assertSame([1 => ['값']], $rows);
    }

    /** 빈 줄도 번호를 맞추려고 하나씩 세므로, 줄 번호가 9억이면 9억 번을 돈다. 엑셀에 없는 줄 번호에서 멈춰야 한다 */
    public function test_a_row_number_beyond_the_excel_limit_is_rejected(): void
    {
        $path = $this->craftSheet($this->xlsx([['값'], ['값']]), ['/<row r="2"/' => '<row r="900000000"']);

        $this->expectException(UnreadableSpreadsheet::class);
        $this->read($path);
    }

    public function test_the_last_row_excel_allows_is_still_read(): void
    {
        $path = $this->craftSheet($this->xlsx([['값'], ['끝']]), ['/<row r="2"/' => '<row r="' . XlsxReader::MAX_ROW_NUMBER . '"']);

        $this->assertSame([1 => ['값'], 1_048_576 => ['끝']], $this->read($path));
    }
}
