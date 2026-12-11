<?php

namespace App\Services\Spreadsheet;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * xlsx 파일 쓰기 (4단계 Task 3). OpenSpout을 감싼 얇은 도구.
 *
 * 왜 감쌌나: OpenSpout의 기본 변환(Cell::fromValue)은 "="로 시작하는 글자를 수식 칸으로 만든다.
 * 주문 엑셀에는 고객이 입력한 글자(받는 사람 이름, 주소)가 들어가므로, 그대로 두면 엑셀을 연 관리자 PC에서
 * 고객이 적은 수식이 실행될 수 있다(수식 주입). 여기서는 글자를 항상 글자 칸으로만 쓴다. 수식은 쓰지 않는다.
 *
 * OpenSpout은 줄을 한 줄씩 파일에 흘려 써서, 줄이 많아도 메모리를 거의 쓰지 않는다.
 * 쓰는 곳: Admin\Orders::export, Admin\ProductImports::template.
 * 사용: new → register_shutdown_function($writer->discard(...)) → addRow(값 목록) 여러 번 → close() → 내려주기.
 *
 * 조각 폴더 (6단계 Task 8): OpenSpout은 쓰는 동안 xlsx 조각을 작업 폴더에 두고 close() 때만 지운다.
 * 기본 작업 폴더(/tmp)를 쓰면 도중에 멈췄을 때 어느 조각이 이 파일 것인지 알 수 없어, 파일마다 "{파일}.parts" 폴더를 준다.
 * 그래서 discard() 하나로 결과 파일과 조각을 함께 지운다 (실제로 측정 중 멈춘 내려받기의 빈 파일·조각 폴더가 /tmp에 남았음).
 */
final class XlsxWriter
{
    private Writer $writer;
    private string $parts;

    public function __construct(private readonly string $path)
    {
        $this->parts = $path . '.parts';
        if (! is_dir($this->parts)) {
            mkdir($this->parts, 0700);
        }
        $this->writer = new Writer(new Options(tempFolder: $this->parts));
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
        @rmdir($this->parts);   // OpenSpout이 자기 조각을 지워 비어 있다. discard()를 걸지 않은 쪽(테스트 등)에도 남지 않게
    }

    /**
     * 결과 파일과 조각 폴더를 지운다. 만들자마자 register_shutdown_function으로 걸어 둔다:
     * 응답을 다 보낸 뒤에도, 쓰다가 예외·시간 초과로 멈춘 뒤에도 PHP가 끝날 때 불린다.
     */
    public function discard(): void
    {
        @unlink($this->path);
        if (! is_dir($this->parts)) {
            return;
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->parts, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->parts);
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
