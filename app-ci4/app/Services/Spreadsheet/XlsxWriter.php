<?php

namespace App\Services\Spreadsheet;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * xlsx 파일 쓰기 (4단계 Task 3). OpenSpout을 감싼 얇은 도구.
 *
 * 왜 감쌌나: OpenSpout의 기본 변환(Cell::fromValue)은 "="로 시작하는 글자를 수식 칸으로 만든다.
 * 주문 엑셀에는 고객이 입력한 글자(받는 사람 이름, 주소)가 들어가므로, 그대로 두면 엑셀을 연 관리자 PC에서
 * 고객이 적은 수식이 실행될 수 있다(수식 주입). 여기서는 글자를 항상 글자 칸으로만 쓴다. 수식은 쓰지 않는다.
 *
 * OpenSpout은 줄을 한 줄씩 파일에 흘려 써서, 줄이 많아도 메모리를 거의 쓰지 않는다.
 * 쓰는 곳: Admin\Orders::export. 사용: new → addRow(값 목록) 여러 번 → close().
 */
final class XlsxWriter
{
    private Writer $writer;

    public function __construct(string $path)
    {
        $this->writer = new Writer();
        $this->writer->openToFile($path);
    }

    /** @param list<string|int|float|null> $values 한 줄의 칸 값들 (왼쪽부터) */
    public function addRow(array $values): void
    {
        $this->writer->addRow(new Row(array_map(self::cell(...), $values)));
    }

    public function close(): void
    {
        $this->writer->close();
    }

    /** 숫자는 숫자 칸(엑셀에서 합계 가능), 비었으면 빈 칸, 나머지는 전부 글자 칸 */
    private static function cell(string|int|float|null $value): Cell
    {
        return match (true) {
            is_int($value), is_float($value) => new NumericCell($value),
            $value === null, $value === ''   => new EmptyCell(null),
            default                          => new StringCell($value),
        };
    }
}
