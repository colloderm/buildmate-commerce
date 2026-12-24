<?php

namespace App\Services;

use App\Services\Spreadsheet\UnreadableSpreadsheet;
use App\Services\Spreadsheet\XlsxReader;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Throwable;

/**
 * 상품 엑셀 일괄 등록 (4단계 Task 7, 설계 6.2). 새 상품만 등록한다(수정은 상품 화면에서).
 *
 * 규칙:
 * - 모든 줄을 먼저 검사한다(inspect). 한 줄이라도 틀리면 고칠 곳을 전부 모아 ImportRejected로 알려 주고 아무것도 넣지 않는다.
 *   절반만 들어간 상태가 생기면 관리자가 어디까지 들어갔는지 찾아 지워야 해서다.
 * - 상품명·브랜드·가격·설명 검사는 화면 등록과 같은 코드(ProductCatalog::check)를 쓴다. 규칙을 두 곳에 두지 않는다.
 *   엑셀에서만 다른 것: 카테고리는 코드(categories.slug, 사람이 적기 쉬움), 판매 상태는 "판매중"/"숨김", 처음 재고를 적을 수 있음.
 * - 등록(import)은 다시 검사한 뒤 한 트랜잭션으로 넣는다. 미리보기를 보는 사이 다른 관리자가 같은 상품을 등록했을 수 있어서다.
 *   그래도 빠듯하게 겹치면 UNIQUE(brand, name)가 막고(1062) 전부 롤백한다.
 * - 작업 로그는 업로드 1번에 1줄(product.import): 파일 이름, 줄 수, 등록한 상품 번호. 1,000줄이면 로그도 1,000줄이 되는 것을 피한다.
 *
 * 쓰는 곳: Controllers\Admin\ProductImports (업로드 → inspect로 미리보기, 확인 → import). 사용: service('productImport')
 */
final class ProductImport
{
    /** 양식 첫 줄(칸 이름). 순서도 이대로여야 한다 */
    public const COLUMNS = ['카테고리 코드', '상품명', '브랜드', '가격', '재고', '판매 상태', '설명'];

    public const MAX_ROWS  = 1_000;
    public const MAX_STOCK = 10_000;   // 재고 증감 한 번의 한도(StockAdjustment::MAX_DELTA)와 같은 크기

    /** 엑셀에 적는 판매 상태 → 저장 값 */
    public const STATUS_LABELS = ['판매중' => 'on_sale', '숨김' => 'hidden'];

    /** 확인을 기다리는 업로드 파일을 두는 곳: 웹 루트 밖(writable). 무작위 이름으로 저장하고 등록·취소 뒤 지운다 */
    public const UPLOAD_DIR = WRITEPATH . 'uploads/product-imports/';

    /** ProductCatalog::check의 칸 이름 → 엑셀 칸 이름 */
    private const CHECK_COLUMNS = [
        'category_id' => '카테고리 코드', 'name' => '상품명', 'brand' => '브랜드',
        'price' => '가격', 'status' => '판매 상태', 'description' => '설명',
    ];

    private const DUPLICATE_KEY = 1062;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ProductCatalog $catalog,
        private readonly AdminActivity $activity,
        private readonly PriceHistory $prices,
    ) {
    }

    /**
     * 파일 전체를 검사하고 등록할 모양으로 돌려준다 (미리보기용). 아무것도 쓰지 않는다.
     *
     * @return list<array{row: int, category_id: int, name: string, brand: string, price: int, stock: int, status: string, description: ?string}>
     *
     * @throws ImportRejected
     */
    public function inspect(string $path): array
    {
        [$header, $lines] = $this->read($path);

        if ($header === null || array_map('trim', self::trimEnd($header['cells'])) !== self::COLUMNS) {
            throw new ImportRejected([[
                'row' => $header['row'] ?? 1, 'column' => null,
                'reason' => '첫 줄의 칸 이름이 양식과 다릅니다. 양식을 내려받아 첫 줄은 그대로 두고 그 아래에 채워 주세요.',
            ]]);
        }
        if ($lines === []) {
            throw new ImportRejected([['row' => null, 'column' => null, 'reason' => '등록할 상품이 없습니다. 첫 줄 아래에 상품을 적어 주세요.']]);
        }

        $slugs  = array_column($this->db->table('categories')->select('id, slug')->orderBy('sort_order')->orderBy('id')->get()->getResultArray(), 'id', 'slug');
        $rows   = [];
        $errors = [];
        foreach ($lines as $number => $cells) {
            [$row, $rowErrors] = $this->checkLine($number, $cells, $slugs);
            if ($rowErrors === []) {
                $rows[] = $row;
            }
            array_push($errors, ...$rowErrors);
        }
        // 겹침 검사는 칸 검사를 통과한 줄끼리만 (이름이 빈 줄끼리 "겹친다"고 하지 않게)
        $errors = array_merge($errors, $this->duplicates($rows));

        if ($errors !== []) {
            // 엑셀에서 위에서 아래로, 왼쪽에서 오른쪽으로 고쳐 나가기 좋게 줄 → 칸 순서로
            usort($errors, static fn (array $a, array $b): int => [$a['row'], array_search($a['column'], self::COLUMNS, true)]
                <=> [$b['row'], array_search($b['column'], self::COLUMNS, true)]);

            throw new ImportRejected($errors);
        }

        return $rows;
    }

    /**
     * 다시 검사하고 한 트랜잭션으로 모두 등록한다.
     *
     * @return list<int> 등록한 상품 번호 (파일의 줄 순서)
     *
     * @throws ImportRejected
     */
    public function import(int $adminId, string $path, string $fileName): array
    {
        $rows = $this->inspect($path);
        $now  = date('Y-m-d H:i:s');
        $ids  = [];

        $this->db->transBegin();
        try {
            foreach ($rows as $row) {
                unset($row['row']);
                // 한 줄씩 넣고 번호를 모은다: 여러 줄 INSERT는 번호가 연속이라는 보장에 기대야 해서 피한다 (1,000줄도 1초 안쪽)
                $this->db->table('products')->insert($row + ['created_at' => $now, 'updated_at' => $now]);
                $ids[] = (int) $this->db->insertID();
                $this->prices->record(end($ids), $row['price'], $now);   // 첫 정가 (8단계 Task 1)
            }
            $this->activity->record($adminId, 'product.import', 'product', null, null, [
                'file' => $fileName, 'rows' => count($ids), 'product_ids' => $ids,
            ]);
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();
            if ($e instanceof DatabaseException && $e->getCode() === self::DUPLICATE_KEY) {
                throw new ImportRejected([['row' => null, 'column' => null,
                    'reason' => '등록하는 사이 같은 브랜드·상품명이 먼저 등록되었습니다. 아무것도 등록하지 않았으니 파일을 다시 올려 주세요.']]);
            }
            throw $e;
        }

        return $ids;
    }

    /**
     * 파일을 읽어 첫 줄과 상품 줄로 나눈다. 상품 줄이 한도를 넘으면 더 읽지 않고 거부한다.
     *
     * @return array{0: ?array{row: int, cells: list<string>}, 1: array<int, list<string>>}
     */
    private function read(string $path): array
    {
        $header = null;
        $lines  = [];
        try {
            foreach (XlsxReader::rows($path) as $number => $cells) {
                if ($header === null) {
                    $header = ['row' => $number, 'cells' => $cells];

                    continue;
                }
                if (count($lines) === self::MAX_ROWS) {
                    throw new ImportRejected([['row' => null, 'column' => null,
                        'reason' => '한 번에 ' . number_format(self::MAX_ROWS) . '줄까지 올릴 수 있습니다. 파일을 나눠 올려 주세요.']]);
                }
                // 양식의 칸만 남긴다. 한 줄에 16,384칸까지 올 수 있어, 다 들고 있으면 1,000줄에 메모리 한도를 넘는다 (14단계)
                $lines[$number] = array_slice($cells, 0, count(self::COLUMNS));
            }
        } catch (UnreadableSpreadsheet $e) {
            throw new ImportRejected([['row' => null, 'column' => null,
                'reason' => $e->getMessage() . ' 엑셀에서 "Excel 통합 문서(*.xlsx)"로 저장한 파일을 올려 주세요.']]);
        }

        return [$header, $lines];
    }

    /**
     * 한 줄 검사. 화면 등록과 같은 검사(ProductCatalog::check)에 엑셀 칸을 폼 모양으로 바꿔 넘긴다.
     *
     * @param list<string>       $cells
     * @param array<string, int> $slugs 카테고리 코드 → 번호
     * @return array{0: ?array, 1: list<array{row: int, column: string, reason: string}>}
     */
    private function checkLine(int $number, array $cells, array $slugs): array
    {
        [$code, $name, $brand, $price, $stock, $status, $description] = array_map(static fn (int $i): string => trim($cells[$i] ?? ''), range(0, 6));
        $categoryId = $slugs[$code] ?? null;
        $problems   = [];

        try {
            $data = $this->catalog->check([
                'category_id' => (string) ($categoryId ?? ''), 'name' => $name, 'brand' => $brand, 'price' => $price,
                'status' => self::STATUS_LABELS[$status] ?? $status, 'description' => $description,
            ]);
        } catch (ProductRejected $e) {
            $data = null;
            foreach ($e->errors as $field => $reason) {
                $problems[self::CHECK_COLUMNS[$field]] = $reason;
            }
        }
        // 폼은 "고르세요"라고 하지만 엑셀은 코드를 적으므로, 적을 수 있는 코드를 알려 준다
        if ($categoryId === null) {
            $problems['카테고리 코드'] = '카테고리 코드는 ' . implode(', ', array_keys($slugs)) . ' 중 하나입니다.';
        }
        // 처음 재고: 0~10,000. 쉼표·소수·부호 없이 (가격과 같은 이유: "1,000"을 1로 읽지 않게)
        if (preg_match('/^(0|[1-9][0-9]{0,4})$/', $stock) !== 1 || (int) $stock > self::MAX_STOCK) {
            $problems['재고'] = '재고는 0부터 ' . number_format(self::MAX_STOCK) . '까지 쉼표 없이 숫자로만 적어 주세요.';
        }

        if ($problems !== []) {
            return [null, array_map(
                static fn (string $column, string $reason): array => ['row' => $number, 'column' => $column, 'reason' => $reason],
                array_keys($problems),
                $problems,
            )];
        }

        return [[
            'row' => $number, 'category_id' => $data['category_id'], 'name' => $data['name'], 'brand' => $data['brand'],
            'price' => $data['price'], 'stock' => (int) $stock, 'status' => $data['status'], 'description' => $data['description'],
        ], []];
    }

    /**
     * 파일 안에서 겹치는 줄, 이미 등록된 상품. 기준은 DB의 UNIQUE(brand, name)과 같다.
     * 대소문자는 구별하지 않는다(DB 비교 규칙이 대소문자를 구별하지 않아서, "RTX"와 "rtx"는 같은 상품으로 막힌다).
     *
     * @param list<array{row: int, name: string, brand: string}> $rows
     * @return list<array{row: int, column: string, reason: string}>
     */
    private function duplicates(array $rows): array
    {
        $key      = static fn (string $brand, string $name): string => mb_strtolower($brand) . "\0" . mb_strtolower($name);
        $existing = [];
        if ($rows !== []) {
            // 이름으로 후보만 한 번에 읽고, 브랜드까지 맞는지는 PHP에서 본다 (1,000줄이어도 쿼리 1번)
            $found = $this->db->table('products')->select('brand, name')->whereIn('name', array_column($rows, 'name'))->get()->getResultArray();
            foreach ($found as $product) {
                $existing[$key($product['brand'], $product['name'])] = true;
            }
        }

        $errors = [];
        $seen   = [];
        foreach ($rows as $row) {
            $k = $key($row['brand'], $row['name']);
            if (isset($seen[$k])) {
                $errors[] = ['row' => $row['row'], 'column' => '상품명', 'reason' => "{$seen[$k]}번째 줄과 브랜드·상품명이 같습니다."];
            } elseif (isset($existing[$k])) {
                $errors[] = ['row' => $row['row'], 'column' => '상품명', 'reason' => '이미 등록된 상품입니다(같은 브랜드·상품명). 고칠 내용은 상품 화면에서 바꿔 주세요.'];
            }
            $seen[$k] ??= $row['row'];
        }

        return $errors;
    }

    /**
     * @param list<string> $cells 뒤쪽 빈 칸을 뗀다 (엑셀은 서식만 있는 빈 칸도 칸으로 저장한다)
     * @return list<string>
     */
    private static function trimEnd(array $cells): array
    {
        while ($cells !== [] && trim((string) end($cells)) === '') {
            array_pop($cells);
        }

        return $cells;
    }
}
