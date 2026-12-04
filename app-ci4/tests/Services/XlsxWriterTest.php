<?php

namespace Tests\Services;

use App\Services\Spreadsheet\XlsxWriter;
use CodeIgniter\Test\CIUnitTestCase;
use ZipArchive;

/**
 * 엑셀 쓰기 (4단계 Task 3). 구현보다 먼저 썼다.
 *
 * 핵심: 고객이 입력한 글자(받는 사람 이름, 주소 등)가 "="로 시작해도 엑셀에서 수식으로 실행되면 안 된다(수식 주입).
 * OpenSpout은 "="로 시작하는 글자를 자동으로 수식 칸으로 만들기 때문에, XlsxWriter가 글자를 항상 글자 칸으로 쓰는지 본다.
 * 확인은 xlsx(zip) 안의 시트 XML을 직접 열어서 한다: 수식 칸은 <f> 요소로 저장된다.
 */
final class XlsxWriterTest extends CIUnitTestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'xlsx-test-');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function sheetXml(): string
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->path) === true, 'xlsx가 zip으로 열려야 함');
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        return $xml;
    }

    public function test_text_starting_with_equals_is_stored_as_text_not_a_formula(): void
    {
        $writer = new XlsxWriter($this->path);
        $writer->addRow(['받는 사람', '금액']);
        $writer->addRow(['=HYPERLINK("http://evil.example","눌러")', 1000]);
        $writer->addRow(['+1+1', -5]);
        $writer->close();

        $xml = $this->sheetXml();
        $this->assertStringNotContainsString('<f>', $xml);
        $this->assertStringContainsString('=HYPERLINK(', html_entity_decode($xml, ENT_QUOTES | ENT_XML1));
        $this->assertSame(3, substr_count($xml, '<row '));
    }

    public function test_numbers_stay_numbers_and_empty_values_are_allowed(): void
    {
        $writer = new XlsxWriter($this->path);
        $writer->addRow([469000, null, '']);
        $writer->close();

        // 숫자 칸은 <v>숫자</v>, 글자 칸(inlineStr)이 아니다: 엑셀에서 합계를 낼 수 있게
        $this->assertMatchesRegularExpression('#<c r="A1"[^>]*><v>469000</v></c>#', $this->sheetXml());
    }
}
