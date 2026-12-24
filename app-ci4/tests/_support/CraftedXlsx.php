<?php

namespace Tests\Support;

use ZipArchive;

/**
 * 조작한 xlsx를 만드는 도우미 (14단계: XlsxReaderTest·ProductImportTest 공용).
 *
 * 왜 필요한가: XlsxWriter와 엑셀은 늘 맞는 숫자만 적는다. 파일을 직접 고친 사람처럼 "칸 수"·"줄 번호"를
 * 거짓으로 적은 파일은 정상 파일을 만든 뒤 시트 글자(xl/worksheets/sheet1.xml)를 바꿔야 얻을 수 있다.
 */
trait CraftedXlsx
{
    /**
     * 시트에 적힌 글자를 정규식으로 바꾼다.
     * 전체 범위(<dimension>)는 늘 지운다: 이것이 있으면 OpenSpout이 줄마다 적힌 칸 수(spans)를 보지 않는다.
     *
     * @param array<string, string> $replacements 찾을 정규식 => 바꿀 글자
     */
    private function craftSheet(string $path, array $replacements): string
    {
        $name = 'xl/worksheets/sheet1.xml';
        $zip  = new ZipArchive();
        $zip->open($path);
        $xml = $zip->getFromName($name);
        foreach (['/<dimension [^>]*>/' => ''] + $replacements as $pattern => $replacement) {
            $xml = preg_replace($pattern, $replacement, $xml, -1, $count);
            $this->assertGreaterThan(0, $count, "시트에서 바꿀 글자를 찾지 못함: {$pattern}");   // OpenSpout이 쓰는 모양이 바뀌면 시험이 헛돌지 않게
        }
        $zip->addFromString($name, $xml);
        $zip->close();

        return $path;
    }
}
