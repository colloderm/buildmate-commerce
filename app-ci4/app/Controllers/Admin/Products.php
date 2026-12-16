<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Like;
use App\Libraries\Pagination;
use App\Services\ProductCatalog;
use App\Services\ProductRejected;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\AdminPermissions;

/**
 * 관리자 상품 목록·등록·수정 (4단계 Task 5).
 * 경로 필터: 목록·수정 화면 admin:products.view (viewer는 읽기 전용으로 그린다), 등록 화면·저장 admin:products.manage
 *
 * 검사 규칙·중복 방지·작업 로그는 ProductCatalog에 있다. 여기서는 화면만:
 * 성공 → 303으로 그 상품 화면 + 결과 안내(세션 admin_result, 주문 처리와 같은 방식),
 * 틀린 입력 → 422로 같은 폼을 칸별 이유·입력값과 함께 다시 그린다. POST는 전역 CSRF 필터가 먼저 검사한다.
 * 재고는 상품 폼으로 바꾸지 않는다. 재고 칸 옆의 작은 폼으로 변화량만 보낸다(stock, Task 6: StockAdjustment).
 * 스펙(5단계 Task 2)도 따로 저장한다(specs): 한 폼에서 카테고리를 바꾸면 화면의 스펙 칸은 아직 이전 카테고리 칸이라
 * 맞지 않는 값이 섞인다. 카테고리를 저장한 뒤 새 카테고리의 칸이 나오고, 이전 스펙은 ProductCatalog::update가 지운다.
 */
class Products extends BaseController
{
    private const PER_PAGE = 50;

    /** 폼 칸 (ProductCatalog::check가 받는 것과 같다) */
    private const FIELDS = ['category_id', 'name', 'brand', 'price', 'status', 'description'];

    /** GET /admin/products?category=번호&status=on_sale|hidden&q=이름·브랜드&stock=low&page=N */
    public function index(): string
    {
        $category = (int) $this->request->getGet('category');
        $status   = self::text($this->request->getGet('status'));
        $filters  = [
            'category' => $category > 0 ? (string) $category : '',
            'status'   => isset(ProductCatalog::STATUSES[$status]) ? $status : '',
            'q'        => trim(self::text($this->request->getGet('q'))),
            'stock'    => $this->request->getGet('stock') === 'low' ? 'low' : '',
        ];
        $page = Pagination::page($this->request->getGet('page'));

        $builder = db_connect()->table('products p')
            ->select('p.id, p.name, p.brand, p.price, p.stock, p.status, c.name AS category_name')
            ->join('categories c', 'c.id = p.category_id');
        if ($filters['category'] !== '') {
            $builder->where('p.category_id', $category);
        }
        if ($filters['status'] !== '') {
            $builder->where('p.status', $filters['status']);
        }
        if ($filters['q'] !== '') {
            // 이름이나 브랜드에 들어 있으면. 검색어의 %·_는 글자 그대로 (Like::literal, 테스트로 확인)
            // shortcut: 앞뒤 %라 인덱스를 못 탄다, 6단계 대용량 측정에서 느리면 전문 검색(FULLTEXT)으로 바꾼다
            $literal = Like::literal($filters['q']);
            $builder->groupStart()->like('p.name', $literal)->orLike('p.brand', $literal)->groupEnd();
        }
        if ($filters['stock'] === 'low') {
            // 첫 화면 "재고 5개 이하 상품" 숫자와 같은 조건 (판매 중인 것만: 숨긴 상품은 다시 들여올 대상이 아님)
            $builder->where('p.status', 'on_sale')->where('p.stock <=', Home::LOW_STOCK);
        }

        $total    = $builder->countAllResults(false);   // false: 조건을 지우지 않고 아래 목록 조회에 그대로 쓴다
        $products = $builder->orderBy('p.id', 'DESC')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)
            ->get()->getResultArray();

        return view('admin/products/index', [
            'pageTitle'  => '상품',
            'admin'      => service('adminAuth')->current(),
            'products'   => $products,
            'filters'    => $filters,
            'categories' => $this->categories(),
            'statuses'   => ProductCatalog::STATUSES,
            'lowStock'   => Home::LOW_STOCK,
            'canManage'  => $this->canManage(),
            'result'     => session('admin_result'),   // 엑셀 등록(Task 7)이 끝나고 이 목록으로 돌아온다
            'total'      => $total,
            'page'       => $page,
            'pages'      => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /** GET /admin/products/new: 빈 등록 폼 (판매 상태 기본값: 판매중) */
    public function new(): string
    {
        return $this->formPage(null, ['status' => 'on_sale']);
    }

    /** POST /admin/products: 등록 */
    public function create(): RedirectResponse|string
    {
        $values = $this->posted();

        try {
            $id = service('productCatalog')->create($this->adminId(), $values);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage(null, $values, $e->errors);
        }

        return $this->done($id, '상품을 등록했습니다: ' . trim($values['brand']) . ' ' . trim($values['name']) . '. 재고 0개로 시작합니다. 스펙은 아래 스펙 칸에서 입력하세요.');
    }

    /** GET /admin/products/{id}: 수정 화면 (viewer는 같은 화면을 읽기만) */
    public function edit(int $id): string
    {
        $product = $this->findOr404($id);

        return $this->formPage($product, $product);
    }

    /** POST /admin/products/{id}: 저장. 재고는 받지 않는다 */
    public function update(int $id): RedirectResponse|string
    {
        $product = $this->findOr404($id);
        $values  = $this->posted();

        try {
            $changed = service('productCatalog')->update($this->adminId(), $id, $values);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage($product, $values, $e->errors);
        }

        return $this->done($id, $changed ? '저장했습니다.' : '바뀐 내용이 없습니다.');
    }

    /**
     * POST /admin/products/{id}/stock: 재고 증감 (Task 6). 변화량(+5, -3)과 사유만 받는다.
     * 성공 → 303 + "재고를 바꿨습니다: 4개 → 9개 (+5)", 거부 → 422로 같은 화면, 재고 칸 아래 이유와 입력한 값.
     */
    public function stock(int $id): RedirectResponse|string
    {
        $this->findOr404($id);
        $delta  = self::text($this->request->getPost('delta'));
        $reason = self::text($this->request->getPost('reason'));

        try {
            $after = service('stockAdjustment')->adjust($this->adminId(), $id, $delta, $reason);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);
            $product = $this->findOr404($id);   // 거부 이유가 "지금 재고"를 말하므로 화면의 재고 숫자도 지금 값으로

            return $this->formPage($product, $product, [], ['delta' => $delta, 'reason' => $reason, 'errors' => $e->errors]);
        }

        $amount = (int) trim($delta);   // 서비스 검사를 통과한 값이라 그대로 정수

        return $this->done($id, sprintf('재고를 바꿨습니다: %s개 → %s개 (%+d)', number_format($after - $amount), number_format($after), $amount));
    }

    /**
     * POST /admin/products/{id}/specs: 스펙 저장 (5단계 Task 2). 폼 칸 이름 spec[항목 코드], 여러 값은 spec[코드][].
     * 성공 → 303 + "스펙을 저장했습니다", 틀린 값 → 422로 같은 화면, 스펙 칸 아래 이유와 입력한 값.
     */
    public function specs(int $id): RedirectResponse|string
    {
        $product = $this->findOr404($id);
        $posted  = $this->request->getPost('spec');
        $posted  = is_array($posted) ? $posted : [];

        // 지금 카테고리의 항목을 모두 채운다: 꺼진 체크 상자는 브라우저가 아예 보내지 않으므로 "빈 값(지움)"으로 본다.
        // 지금 카테고리에 없는 코드는 받지 않는다(다른 탭에서 카테고리를 바꾼 뒤 옛 화면으로 저장해도 섞이지 않게)
        $input = [];
        foreach (service('productSpecs')->definitions((int) $product['category_id']) as $definition) {
            $input[$definition['code']] = $posted[$definition['code']] ?? ($definition['multiple'] ? [] : '');
        }

        try {
            $changed = service('productCatalog')->updateSpecs($this->adminId(), $id, $input);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage($product, $product, [], [], ['values' => $input, 'errors' => $e->errors]);
        }

        return $this->done($id, $changed ? '스펙을 저장했습니다.' : '바뀐 스펙이 없습니다.');
    }

    // ----- 화면 -----

    /**
     * 등록·수정 폼. $product가 null이면 등록.
     *
     * @param array<string, mixed>  $values 칸에 채울 값 (거부됐으면 입력한 그대로: 틀린 칸도 고칠 수 있게)
     * @param array<string, string> $errors 칸 → 이유
     * @param array{delta?: string, reason?: string, errors?: array<string, string>} $stockForm 재고 증감 폼이 거부됐을 때 입력값·이유 (Task 6)
     * @param array{values?: array<string, mixed>, errors?: array<string, string>} $specForm 스펙 폼이 거부됐을 때 입력값·이유 (5단계 Task 2)
     */
    private function formPage(?array $product, array $values, array $errors = [], array $stockForm = [], array $specForm = []): string
    {
        $filled = [];
        foreach (self::FIELDS as $field) {
            $filled[$field] = (string) ($values[$field] ?? '');
        }

        return view('admin/products/form', [
            'pageTitle'  => $product === null ? '상품 등록' : '상품 수정',
            'admin'      => service('adminAuth')->current(),
            'product'    => $product,
            'values'     => $filled,
            'errors'     => $errors,
            'categories' => $this->categories(),
            'statuses'   => ProductCatalog::STATUSES,
            'lowStock'   => Home::LOW_STOCK,
            'canManage'  => $this->canManage(),
            'result'     => session('admin_result'),
            'stockForm'  => $stockForm + ['delta' => '', 'reason' => '', 'errors' => []],
            'specs'      => $product === null ? null : $this->specForm($product, $specForm),
        ]);
    }

    /**
     * 스펙 칸 (5단계 Task 2): 상품의 저장된 카테고리 항목, 칸에 채울 값(거부됐으면 입력한 그대로, 아니면 저장된 값), 칸별 이유.
     * 등록 화면에는 없다: 카테고리가 정해지고 상품 번호가 생긴 뒤 수정 화면에서 입력한다.
     */
    private function specForm(array $product, array $specForm): array
    {
        $specs = service('productSpecs');

        return [
            'definitions' => $specs->definitions((int) $product['category_id']),
            'values'      => $specForm['values'] ?? ($specs->of([(int) $product['id']])[(int) $product['id']] ?? []),
            'errors'      => $specForm['errors'] ?? [],
        ];
    }

    /** 성공: 결과 안내를 세션에 담고 그 상품 화면으로 303 (새로고침해도 다시 저장되지 않게) */
    private function done(int $id, string $message): RedirectResponse
    {
        session()->setFlashdata('admin_result', ['message' => $message, 'details' => []]);

        return redirect()->to('/admin/products/' . $id, 303);
    }

    /** @return array<string, string> 폼 칸 값 (없는 칸은 빈 글자) */
    private function posted(): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = self::text($this->request->getPost($field));
        }

        return $values;
    }

    private function findOr404(int $id): array
    {
        $row = db_connect()->table('products')
            ->select('id, category_id, name, brand, price, stock, status, description, created_at, updated_at')
            ->where('id', $id)->get()->getRowArray();

        if ($row === null) {
            throw PageNotFoundException::forPageNotFound('없는 상품입니다.');
        }

        return $row;
    }

    /** @return array<int, string> 카테고리 번호 → 이름 (쇼핑몰 메뉴 순서) */
    private function categories(): array
    {
        return array_column(
            db_connect()->table('categories')->select('id, name')->orderBy('sort_order')->orderBy('id')->get()->getResultArray(),
            'name',
            'id',
        );
    }

    /** 등록 링크·저장 버튼을 그릴지 (진짜 검사는 경로 필터가 한다. 이것은 보기 편하라는 것) */
    private function canManage(): bool
    {
        return AdminPermissions::allows(service('adminAuth')->current()['role'], 'products.manage');
    }

    /** 지금 로그인한 관리자 번호. 경로 필터(AdminFilter)가 로그인을 이미 확인했다 */
    private function adminId(): int
    {
        return service('adminAuth')->current()['id'];
    }
}
