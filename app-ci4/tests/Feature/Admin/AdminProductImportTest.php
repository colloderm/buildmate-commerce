<?php

namespace Tests\Feature\Admin;

use App\Services\ProductImport;
use App\Services\Spreadsheet\XlsxReader;
use App\Services\Spreadsheet\XlsxWriter;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 상품 엑셀 일괄 등록 화면 (4단계 Task 7). 구현보다 먼저 썼다.
 * 검사 규칙은 서비스 테스트(ProductImportTest)가 보고, 여기서는 화면 경계를 본다:
 * - 조회 전용(viewer)은 "엑셀로 등록" 링크가 없고, 업로드 화면·양식·업로드·확인 모두 403
 * - 양식은 첫 줄(칸 이름)만 있는 xlsx
 * - 확인: 세션에 기록된 "검사를 통과한 파일"만 등록한다. 토큰이 다르면 아무것도 안 함, 취소·등록·재검사 실패 뒤에는 파일을 지운다
 * - 작업 로그 화면에 "상품 엑셀 등록", 대상 "엑셀 파일", 파일 이름
 *
 * 실제 파일 업로드(브라우저가 보낸 파일)는 PHP가 "진짜 업로드된 파일"인지(is_uploaded_file) 확인해서 이 테스트 환경으로는 흉내 낼 수 없다.
 * 그 부분(형식·크기 거부, 오류 목록, 미리보기)은 scripts/check-admin.sh가 실제 HTTP로 확인한다.
 */
final class AdminProductImportTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $now            = date('Y-m-d H:i:s');
        $this->database->table('categories')->insert(['slug' => 'gpu', 'name' => '그래픽카드', 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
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

    private function loginAs(string $role, array $extraSession = []): int
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()] + $extraSession);

        return $id;
    }

    private function send(string $path, array $fields = []): TestResponse
    {
        return $this->post($path, $fields + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * 업로드 검사를 통과해 확인을 기다리는 파일을 업로드 폴더에 만들고, 세션에 넣을 기록을 돌려준다
     * (컨트롤러가 업로드 때 하는 일과 같은 모양)
     */
    private function pending(array $names = ['테스트 RTX 5070', '테스트 RTX 5080']): array
    {
        $dir = ProductImport::UPLOAD_DIR;
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file   = bin2hex(random_bytes(16)) . '.xlsx';
        $writer = new XlsxWriter($this->paths[] = $dir . $file);
        $writer->addRow(ProductImport::COLUMNS);
        foreach ($names as $name) {
            $writer->addRow(['gpu', $name, '테스트전자', 829000, 3, '판매중', '']);
        }
        $writer->close();

        return ['token' => bin2hex(random_bytes(16)), 'file' => $file, 'name' => '신상품.xlsx', 'rows' => count($names), 'at' => time()];
    }

    private function productCount(): int
    {
        return $this->database->table('products')->countAllResults();
    }

    // ----- 권한 -----

    public function test_viewer_has_no_link_and_every_import_route_is_forbidden(): void
    {
        $this->loginAs('viewer');

        $this->assertStringNotContainsString('/admin/products/import', $this->body($this->get('/admin/products')));
        $this->get('/admin/products/import')->assertStatus(403);
        $this->get('/admin/products/import/template')->assertStatus(403);
        $this->send('/admin/products/import')->assertStatus(403);
        $this->send('/admin/products/import/confirm', ['token' => 'x'])->assertStatus(403);
    }

    public function test_operator_sees_the_link_and_an_upload_page_with_the_rules_and_category_codes(): void
    {
        $this->loginAs('operator');

        $this->assertStringContainsString('href="/admin/products/import"', $this->body($this->get('/admin/products')));

        $page = $this->get('/admin/products/import');
        $page->assertStatus(200);
        $body = $this->body($page);
        $this->assertStringContainsString('enctype="multipart/form-data"', $body);
        $this->assertStringContainsString('/admin/products/import/template', $body);
        $this->assertStringContainsString('gpu', $body);
        $this->assertStringContainsString('그래픽카드', $body);
    }

    // ----- 양식 -----

    public function test_template_is_an_xlsx_with_only_the_header_row(): void
    {
        $this->loginAs('operator');

        $result = $this->get('/admin/products/import/template');
        $result->assertStatus(200);
        $result->response()->buildHeaders();
        $this->assertStringContainsString('.xlsx', $result->response()->getHeaderLine('Content-Disposition'));

        ob_start();
        $result->response()->sendBody();
        $path = $this->paths[] = tempnam(sys_get_temp_dir(), 'template-test-');
        file_put_contents($path, (string) ob_get_clean());

        $this->assertSame([1 => ProductImport::COLUMNS], iterator_to_array(XlsxReader::rows($path)));
    }

    // ----- 업로드 (파일 없이 보낸 경우만: 진짜 업로드는 check-admin.sh) -----

    public function test_upload_without_a_file_is_rejected_with_a_reason(): void
    {
        $this->loginAs('operator');

        $result = $this->send('/admin/products/import');

        $result->assertStatus(422);
        $this->assertStringContainsString('xlsx 파일을 골라 주세요', $this->body($result));
    }

    // ----- 확인 -----

    public function test_confirm_registers_the_checked_file_then_forgets_it_and_logs_it(): void
    {
        $pending = $this->pending();
        $this->loginAs('operator', ['product_import' => $pending]);

        $result = $this->send('/admin/products/import/confirm', ['token' => $pending['token']]);

        $result->assertStatus(303);
        $result->assertRedirectTo('/admin/products');
        $this->assertSame(2, $this->productCount());
        $this->assertFileDoesNotExist(ProductImport::UPLOAD_DIR . $pending['file']);
        $this->assertNull(session('product_import'));
        $this->assertStringContainsString('2개 상품을 등록했습니다', session('admin_result')['message']);

        $this->loginAs('owner');
        $logs = $this->body($this->get('/admin/logs'));
        $this->assertStringContainsString('상품 엑셀 등록', $logs);
        $this->assertStringContainsString('엑셀 파일', $logs);
        $this->assertStringContainsString('파일: 신상품.xlsx', $logs);
        $this->assertStringContainsString('줄 수: 2', $logs);
    }

    public function test_confirm_with_another_token_registers_nothing(): void
    {
        $pending = $this->pending();
        $this->loginAs('operator', ['product_import' => $pending]);

        $result = $this->send('/admin/products/import/confirm', ['token' => 'old-preview-token']);

        $result->assertStatus(422);
        $this->assertStringContainsString('다시 올려 주세요', $this->body($result));
        $this->assertSame(0, $this->productCount());
    }

    public function test_confirm_without_a_pending_file_registers_nothing(): void
    {
        $this->loginAs('operator');

        $this->send('/admin/products/import/confirm', ['token' => 'anything'])->assertStatus(422);
        $this->assertSame(0, $this->productCount());
    }

    public function test_cancel_deletes_the_pending_file_without_registering(): void
    {
        $pending = $this->pending();
        $this->loginAs('operator', ['product_import' => $pending]);

        $result = $this->send('/admin/products/import/confirm', ['token' => $pending['token'], 'cancel' => '1']);

        $result->assertStatus(303);
        $result->assertRedirectTo('/admin/products/import');
        $this->assertSame(0, $this->productCount());
        $this->assertFileDoesNotExist(ProductImport::UPLOAD_DIR . $pending['file']);
        $this->assertNull(session('product_import'));
    }

    public function test_confirm_that_fails_the_second_check_shows_reasons_and_deletes_the_file(): void
    {
        $pending = $this->pending();
        $adminId = $this->loginAs('operator', ['product_import' => $pending]);
        // 미리보기 뒤 다른 관리자가 같은 상품을 등록함
        Services::productCatalog(false)->create($adminId, [
            'category_id' => (string) $this->database->table('categories')->get()->getRow()->id, 'name' => '테스트 RTX 5080',
            'brand' => '테스트전자', 'price' => '829000', 'status' => 'on_sale', 'description' => '',
        ]);

        $result = $this->send('/admin/products/import/confirm', ['token' => $pending['token']]);

        $result->assertStatus(422);
        $this->assertStringContainsString('이미 등록', $this->body($result));
        $this->assertSame(1, $this->productCount(), '파일의 상품은 하나도 안 들어감');
        $this->assertFileDoesNotExist(ProductImport::UPLOAD_DIR . $pending['file']);
    }
}
