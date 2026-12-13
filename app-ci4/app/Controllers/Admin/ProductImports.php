<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\ImportRejected;
use App\Services\ProductCatalog;
use App\Services\ProductImport;
use App\Services\Spreadsheet\XlsxWriter;
use CodeIgniter\HTTP\DownloadResponse;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * 관리자 상품 엑셀 일괄 등록 화면 (4단계 Task 7). 경로 필터: 전부 admin:products.manage (조회 전용은 403).
 * Products.php가 이미 길어 따로 뒀다. 검사·등록 규칙은 ProductImport에 있고, 여기서는 파일과 화면만 다룬다.
 *
 * 흐름: GET 업로드 화면 → GET 양식(xlsx) → POST 업로드(검사, 통과하면 미리보기) → POST 확인(등록 또는 취소)
 *
 * 업로드 파일 다루는 규칙 (리뷰 사진과 같은 원칙):
 * - 2MB 이하, 확장자 .xlsx + 내용으로 판별한 종류(finfo)가 xlsx·zip + 실제로 엑셀로 열려야 통과
 * - 검사는 PHP 임시 파일에서 한다. 통과한 파일만 웹 루트 밖(ProductImport::UPLOAD_DIR)에 무작위 이름으로 옮겨
 *   확인을 기다린다. 원래 파일 이름은 화면·로그에 보여 주기만 하고 경로로 쓰지 않는다
 * - 어떤 파일을 기다리는지는 그 관리자의 세션(product_import)에만 적는다: 다른 관리자는 그 파일로 등록할 수 없다.
 *   미리보기 화면의 토큰이 세션 것과 같아야 확인된다(다른 창에서 다시 올렸다면 옛 미리보기로 등록하지 않게)
 * - 등록·취소·재검사 실패 뒤에는 파일을 바로 지우고, 1시간 넘게 남은 파일은 다음 업로드 때 지운다
 */
class ProductImports extends BaseController
{
    private const MAX_BYTES   = 2 * 1024 * 1024;
    private const PENDING_TTL = 3600;   // 미리보기 뒤 이 시간 안에 확인해야 한다 (초)

    /** 내용으로 판별했을 때 받을 종류. 엑셀이 만든 xlsx는 앞의 것, 다른 프로그램이 만든 것은 zip으로 나오기도 한다 */
    private const MIME_TYPES = ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'];

    private const SESSION_KEY = 'product_import';

    /** GET /admin/products/import: 업로드 화면 */
    public function form(): string
    {
        return $this->uploadPage();
    }

    /** GET /admin/products/import/template: 첫 줄(칸 이름)만 있는 양식 */
    public function template(): DownloadResponse
    {
        $path   = tempnam(sys_get_temp_dir(), 'product-template-');
        $writer = new XlsxWriter($path);
        register_shutdown_function($writer->discard(...));   // 응답을 보낸 뒤 지운다. 쓰다가 멈춰도 개인정보 파일·조각이 남지 않게
        $writer->addRow(ProductImport::COLUMNS);
        $writer->close();

        return $this->response->download($path, null)
            ->setFileName('buildmate-product-template.xlsx')
            ->setContentType('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', '');
    }

    /** POST /admin/products/import: 파일을 검사한다. 틀리면 422 + 고칠 곳 목록, 통과하면 미리보기 */
    public function upload(): string
    {
        $file = $this->request->getFile('file');
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $this->reject('xlsx 파일을 골라 주세요.');
        }
        $fileName = mb_substr($file->getClientName(), 0, 100);   // 보여 주기·로그용. 경로로 쓰지 않는다
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file->getSize() > self::MAX_BYTES) {
            return $this->reject('파일이 2MB보다 큽니다. 줄을 나눠 두 파일로 올려 주세요.', $fileName);
        }
        if (! $file->isValid()) {
            return $this->reject('파일을 받지 못했습니다. 다시 올려 주세요.', $fileName);
        }
        if (strtolower($file->getClientExtension()) !== 'xlsx' || ! in_array($file->getMimeType(), self::MIME_TYPES, true)) {
            return $this->reject('xlsx 파일만 올릴 수 있습니다. 엑셀에서 "Excel 통합 문서(*.xlsx)"로 저장해 주세요.', $fileName);
        }

        try {
            $rows = service('productImport')->inspect($file->getTempName());
        } catch (ImportRejected $e) {
            $this->response->setStatusCode(422);

            return $this->uploadPage($e->errors, $fileName);
        }

        // 통과: 전에 기다리던 파일은 버리고(새로 올렸으니), 오래된 파일을 치운 뒤 이 파일을 확인 대기로 옮긴다
        $this->forgetPending();
        $this->sweepOldFiles();
        if (! is_dir(ProductImport::UPLOAD_DIR)) {
            mkdir(ProductImport::UPLOAD_DIR, 0750, true);
        }
        $stored = bin2hex(random_bytes(16)) . '.xlsx';
        $file->move(ProductImport::UPLOAD_DIR, $stored);
        $pending = ['token' => bin2hex(random_bytes(16)), 'file' => $stored, 'name' => $fileName, 'rows' => count($rows), 'at' => time()];
        session()->set(self::SESSION_KEY, $pending);

        return view('admin/products/import_preview', [
            'pageTitle'  => '상품 엑셀 등록',
            'admin'      => service('adminAuth')->current(),
            'rows'       => $rows,
            'pending'    => $pending,
            'categories' => $this->categories(),
            'statuses'   => ProductCatalog::STATUSES,
        ]);
    }

    /** POST /admin/products/import/confirm: 미리보기에서 등록(token) 또는 취소(token + cancel) */
    public function confirm(): RedirectResponse|string
    {
        $pending = session(self::SESSION_KEY);
        $token   = self::text($this->request->getPost('token'));
        $usable  = is_array($pending) && time() - (int) $pending['at'] <= self::PENDING_TTL
            && is_file(ProductImport::UPLOAD_DIR . basename($pending['file']));
        if (! $usable || ! hash_equals($pending['token'], $token)) {
            if (is_array($pending) && ! $usable) {
                $this->forgetPending();   // 오래된 것만 치운다. 토큰만 다르면 다른 창의 새 미리보기일 수 있어 그대로 둔다
            }

            return $this->reject('확인할 파일이 없습니다. 미리보기가 1시간 넘게 지났거나 다른 창에서 새로 올렸습니다. 파일을 다시 올려 주세요.');
        }

        if ($this->request->getPost('cancel') !== null) {
            $this->forgetPending();
            session()->setFlashdata('admin_result', ['message' => '등록을 취소했습니다. 올린 파일은 지웠습니다.', 'details' => []]);

            return redirect()->to('/admin/products/import', 303);
        }

        try {
            $ids = service('productImport')->import($this->adminId(), ProductImport::UPLOAD_DIR . basename($pending['file']), $pending['name']);
        } catch (ImportRejected $e) {
            $this->forgetPending();   // 같은 파일로 다시 해도 같은 결과라 지운다. 고쳐서 새로 올린다
            $this->response->setStatusCode(422);

            return $this->uploadPage($e->errors, $pending['name']);
        }
        $this->forgetPending();
        session()->setFlashdata('admin_result', [
            'message' => number_format(count($ids)) . "개 상품을 등록했습니다 ({$pending['name']}). 작업 로그에 남았습니다.",
            'details' => [],
        ]);

        return redirect()->to('/admin/products', 303);
    }

    // ----- 도우미 -----

    /** 파일 단위 거절: 422 + 업로드 화면 */
    private function reject(string $reason, ?string $fileName = null): string
    {
        $this->response->setStatusCode(422);

        return $this->uploadPage([['row' => null, 'column' => null, 'reason' => $reason]], $fileName);
    }

    /**
     * 업로드 화면. $errors가 있으면 맨 위에 고칠 곳 표.
     *
     * @param list<array{row: ?int, column: ?string, reason: string}> $errors
     */
    private function uploadPage(array $errors = [], ?string $fileName = null): string
    {
        return view('admin/products/import', [
            'pageTitle' => '상품 엑셀 등록',
            'admin'     => service('adminAuth')->current(),
            'errors'    => $errors,
            'fileName'  => $fileName,
            'result'    => session('admin_result'),
            'slugs'     => array_column(
                db_connect()->table('categories')->select('slug, name')->orderBy('sort_order')->orderBy('id')->get()->getResultArray(),
                'name',
                'slug',
            ),
            'maxRows'   => ProductImport::MAX_ROWS,
            'maxStock'  => ProductImport::MAX_STOCK,
            'maxPrice'  => ProductCatalog::MAX_PRICE,
        ]);
    }

    /** 세션이 기다리던 파일을 지우고 세션 기록도 지운다 */
    private function forgetPending(): void
    {
        $pending = session(self::SESSION_KEY);
        if (is_array($pending) && isset($pending['file'])) {
            @unlink(ProductImport::UPLOAD_DIR . basename($pending['file']));   // basename: 세션 값이라도 폴더 밖을 가리키지 못하게
        }
        session()->remove(self::SESSION_KEY);
    }

    /** 확인하지 않고 떠난 업로드(창을 닫음 등)를 치운다. 크론이 없어 업로드할 때 같이 한다 */
    private function sweepOldFiles(): void
    {
        foreach (glob(ProductImport::UPLOAD_DIR . '*.xlsx') ?: [] as $path) {
            if (filemtime($path) < time() - self::PENDING_TTL) {
                @unlink($path);
            }
        }
    }

    /** @return array<int, string> 카테고리 번호 → 이름 (미리보기 표에 이름으로 보여 준다) */
    private function categories(): array
    {
        return array_column(db_connect()->table('categories')->select('id, name')->get()->getResultArray(), 'name', 'id');
    }

    /** 지금 로그인한 관리자 번호. 경로 필터(AdminFilter)가 로그인을 이미 확인했다 */
    private function adminId(): int
    {
        return service('adminAuth')->current()['id'];
    }
}
