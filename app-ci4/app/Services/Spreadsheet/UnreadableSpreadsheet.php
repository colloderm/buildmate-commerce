<?php

namespace App\Services\Spreadsheet;

use RuntimeException;

/**
 * 올린 파일을 xlsx로 읽을 수 없다 (4단계 Task 7): zip이 아님, 엑셀 시트가 없음, 압축을 풀면 너무 큼.
 * 메시지는 관리자 화면에 그대로 보여 줄 수 있는 말로 쓴다. 쓰는 곳: XlsxReader → ProductImport가 받아 "파일" 오류로 바꾼다.
 */
final class UnreadableSpreadsheet extends RuntimeException
{
}
