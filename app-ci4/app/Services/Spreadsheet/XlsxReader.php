<?php

namespace App\Services\Spreadsheet;

use DateInterval;
use DateTimeInterface;
use Generator;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

/**
 * xlsx 파일 읽기 (4단계 Task 7 상품 엑셀 일괄 등록). OpenSpout 리더를 감싼 얇은 도구. 쓰기는 XlsxWriter.
 *
 * 왜 감쌌나:
 * - 칸 값을 전부 글자로 통일한다. 검사 규칙(ProductCatalog::check)이 폼 글자를 받으므로 엑셀 칸도 같은 모양으로 넘긴다.
 *   숫자 129000은 "129000", 1.5는 "1.5", 빈 칸은 "".
 * - 수식 칸은 계산하지 않고 수식 글자("=1+2") 그대로 돌려준다. 파일에 저장된 계산 결과를 믿지 않는다
 *   (만든 프로그램에 따라 결과가 없거나 다를 수 있고, 가격 같은 칸이 수식이면 숫자 검사에서 거부되는 편이 안전하다).
 * - 줄 번호는 엑셀 화면의 줄 번호 그대로. OpenSpout 기본값은 빈 줄을 건너뛰며 번호를 당겨서, "몇 번째 줄이 틀렸다"는 안내가 어긋난다.
 * - 열기 전에 실제로 풀어 보며 크기를 센다. xlsx는 zip이라 작은 파일이 풀면 수 GB가 될 수 있다(압축 폭탄).
 *   zip 목록에 적힌 크기는 파일을 만든 사람이 마음대로 적을 수 있어 믿지 않는다 (14단계).
 * - 엑셀에 없는 줄 번호는 거부한다. 줄 번호를 맞추려고 빈 줄도 하나씩 세므로, 줄 번호를 9억으로 적은 1.5KB 파일이
 *   요청 하나를 시간 제한(30초)까지 붙잡을 수 있다 (14단계).
 *
 * 첫 번째 시트만 읽는다. OpenSpout은 한 줄씩 읽어서 줄이 많아도 메모리를 거의 쓰지 않는다.
 * 쓰는 곳: ProductImport::inspect.
 */
final class XlsxReader
{
    /** 압축을 풀었을 때 모든 파일 크기 합의 한도. 1,000줄 상품 양식은 1MB 안팎이라 넉넉하다 */
    public const MAX_UNPACKED_BYTES = 50 * 1024 * 1024;

    /** 엑셀 시트의 마지막 줄 번호 (xlsx 형식의 한도). 정상 파일에는 이보다 큰 줄 번호가 없다 */
    public const MAX_ROW_NUMBER = 1_048_576;

    /**
     * 첫 시트의 줄을 하나씩 돌려준다. 키 = 엑셀 줄 번호(1부터), 값 = 칸 글자 목록. 모든 칸이 빈 줄은 건너뛴다.
     * 다 읽기 전에 멈춰도(줄 수 한도) 파일은 닫힌다 (finally).
     *
     * @return Generator<int, list<string>>
     *
     * @throws UnreadableSpreadsheet xlsx가 아니거나, 깨졌거나, 풀면 너무 크거나, 엑셀에 없는 줄 번호가 있음
     */
    public static function rows(string $path): Generator
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        try {
            self::checkUnpackedSize($path);
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $number => $row) {
                    if ($number > self::MAX_ROW_NUMBER) {
                        throw new UnreadableSpreadsheet('엑셀에 없는 줄 번호가 있어 읽을 수 없습니다.');
                    }
                    $cells = array_map(static fn ($cell): string => self::text($cell->getValue()), $row->cells);
                    if (implode('', array_map('trim', $cells)) !== '') {
                        yield $number => $cells;
                    }
                }

                break;   // 첫 시트만
            }
        } catch (UnreadableSpreadsheet $e) {
            throw $e;
        } catch (Throwable $e) {
            // 깨졌거나 조작한 파일은 OpenSpoutException 말고도 PHP 경고·assert로 멈춘다(예: 한 칸이 10MB를 넘음).
            // 여기서는 올린 파일을 읽기만 하므로 무엇이든 "읽을 수 없는 파일"이다
            throw new UnreadableSpreadsheet('xlsx 파일로 읽을 수 없습니다.', 0, $e);
        } finally {
            $reader->close();
        }
    }

    /** 64KB씩 풀어 크기만 세고 버린다. 한도를 넘는 순간 멈추므로 아무리 큰 파일도 50MB까지만 푼다 (약 0.2초) */
    private static function checkUnpackedSize(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableSpreadsheet('xlsx 파일로 읽을 수 없습니다.');
        }

        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stream = $zip->getStreamIndex($i);
            while ($stream !== false && ($chunk = fread($stream, 65536)) !== false && $chunk !== '') {
                $total += strlen($chunk);
                if ($total > self::MAX_UNPACKED_BYTES) {
                    throw new UnreadableSpreadsheet('압축을 풀면 너무 큽니다 (' . (int) (self::MAX_UNPACKED_BYTES / 1024 / 1024) . 'MB까지).');
                }
            }
        }
        $zip->close();
    }

    /** 칸 값 → 글자. 정수로 떨어지는 소수(129000.0)는 정수 글자로: 엑셀은 숫자를 소수로 저장하기도 한다 */
    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null                     => '',
            is_bool($value)                     => $value ? 'TRUE' : 'FALSE',
            is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof DateInterval      => $value->format('%h:%I:%S'),
            default                             => (string) $value,
        };
    }
}
