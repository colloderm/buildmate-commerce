<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Pagination;
use App\Services\DealCatalog;
use App\Services\ProductRejected;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\AdminPermissions;

/**
 * 관리자 특가 관리 화면 (4단계 Task 8).
 * 경로 필터: 목록·특가 화면 admin:products.view (viewer는 읽기 전용으로 그린다), 만들기 화면·모든 POST admin:products.manage
 * (계획서 권한 표에서 특가는 "상품 등록·수정·재고·엑셀 등록·특가" 한 줄이라 권한을 따로 만들지 않는다)
 *
 * 규칙(겹침·정가·상태별로 할 수 있는 일)은 DealCatalog에 있다. 여기서는 화면만:
 * 성공 → 303 + 결과 안내(세션 admin_result, 상품 화면과 같은 방식), 거부 → 422로 같은 화면에 칸별 이유와 입력값.
 * 상품 고르기는 드롭다운이 아니라 상품 번호(상품 수정 화면의 "특가 만들기" 링크, 목록의 "상품 번호로 만들기"):
 * 6단계에서 상품이 수천 개가 되면 드롭다운은 쓸 수 없다.
 */
class Deals extends BaseController
{
    private const PER_PAGE = 50;

    /** 폼 칸 (DealCatalog가 받는 것) */
    private const FIELDS = ['deal_price', 'starts_at', 'ends_at'];

    /** GET /admin/deals?state=active|upcoming|ended&product=번호&page=N (늦게 시작하는 것부터) */
    public function index(): string
    {
        $state     = self::text($this->request->getGet('state'));
        $state     = isset(DealCatalog::STATES[$state]) ? $state : '';
        $productId = max(0, (int) $this->request->getGet('product'));
        $page      = Pagination::page($this->request->getGet('page'));
        $now       = date('Y-m-d H:i:s');

        // 팔린 수 = 이 특가로 결제까지 끝난 선점 수 (SpecialDeals::purchasedBy와 같은 기준: consumed)
        $builder = db_connect()->table('special_deals d')
            ->select('d.id, d.product_id, d.deal_price, d.starts_at, d.ends_at, p.brand, p.name, p.price')
            ->select("(SELECT COUNT(*) FROM stock_reservations r WHERE r.deal_id = d.id AND r.status = 'consumed') AS sold", false)
            ->join('products p', 'p.id = d.product_id');
        match ($state) {   // 상태 경계는 DealCatalog::state·SpecialDeals::active와 같다 (시작 ≤ 지금 < 끝)
            'upcoming' => $builder->where('d.starts_at >', $now),
            'active'   => $builder->where('d.starts_at <=', $now)->where('d.ends_at >', $now),
            'ended'    => $builder->where('d.ends_at <=', $now),
            default    => null,
        };
        if ($productId > 0) {
            $builder->where('d.product_id', $productId);
        }

        $total = $builder->countAllResults(false);
        $deals = $builder->orderBy('d.starts_at', 'DESC')->orderBy('d.id', 'DESC')
            ->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)
            ->get()->getResultArray();
        foreach ($deals as &$deal) {
            $deal['state'] = DealCatalog::state($deal, $now);
        }
        unset($deal);

        return view('admin/deals/index', [
            'pageTitle' => '특가',
            'admin'     => service('adminAuth')->current(),
            'deals'     => $deals,
            'filters'   => ['state' => $state, 'product' => $productId > 0 ? (string) $productId : ''],
            'states'    => DealCatalog::STATES,
            'product'   => $productId > 0 ? $this->findProduct($productId, false) : null,
            'canManage' => $this->canManage(),
            'result'    => session('admin_result'),
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    /** GET /admin/deals/new?product=번호: 빈 만들기 폼 (시작 칸이 비어 있으면 저장하는 순간 시작) */
    public function new(): string
    {
        $product = $this->findProduct((int) $this->request->getGet('product'));

        return $this->formPage(null, $product, ['deal_price' => '', 'starts_at' => '', 'ends_at' => '']);
    }

    /** POST /admin/deals: 만들기 (상품 번호는 폼의 숨은 칸) */
    public function create(): RedirectResponse|string
    {
        $product = $this->findProduct((int) $this->request->getPost('product_id'));
        $values  = array_map('strval', $this->posted());

        try {
            $id = service('dealCatalog')->create($this->adminId(), $product['id'], $values);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage(null, $product, $values, $e->errors);
        }

        $deal = $this->findDeal($id);

        return $this->done("/admin/deals/{$id}", sprintf(
            '특가를 만들었습니다: %s %s원 (%s ~ %s).',
            $product['label'],
            number_format((int) $deal['deal_price']),
            substr($deal['starts_at'], 0, 16),
            substr($deal['ends_at'], 0, 16),
        ));
    }

    /** GET /admin/deals/{id}: 보기·수정 (상태와 역할에 따라 고칠 수 있는 칸이 다르다) */
    public function show(int $id): string
    {
        $deal = $this->findDeal($id);

        return $this->formPage($deal, $this->findProduct((int) $deal['product_id']), self::formValues($deal));
    }

    /** POST /admin/deals/{id}: 저장. 진행 중 화면은 끝 칸만 보낸다 (잠긴 칸은 브라우저가 보내지 않는다) */
    public function update(int $id): RedirectResponse|string
    {
        $deal   = $this->findDeal($id);
        $values = array_filter($this->posted(), static fn (?string $value): bool => $value !== null);

        try {
            $changed = service('dealCatalog')->update($this->adminId(), $id, $values);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage($deal, $this->findProduct((int) $deal['product_id']), $values + self::formValues($deal), $e->errors);
        }

        return $this->done("/admin/deals/{$id}", $changed ? '저장했습니다.' : '바뀐 내용이 없습니다.');
    }

    /** POST /admin/deals/{id}/end: 진행 중 특가를 지금 끝낸다 */
    public function end(int $id): RedirectResponse|string
    {
        return $this->act($id, fn () => service('dealCatalog')->end($this->adminId(), $id), "/admin/deals/{$id}", '특가를 끝냈습니다. 쇼핑몰은 지금부터 정가입니다.');
    }

    /** POST /admin/deals/{id}/cancel: 시작 전 특가를 취소(삭제)하고 목록으로 */
    public function cancel(int $id): RedirectResponse|string
    {
        $product = $this->findProduct((int) $this->findDeal($id)['product_id']);

        return $this->act($id, fn () => service('dealCatalog')->cancel($this->adminId(), $id), '/admin/deals', "특가를 취소했습니다: {$product['label']}.");
    }

    // ----- 화면 -----

    /**
     * 만들기·보기·수정 폼. $deal이 null이면 만들기.
     *
     * @param array<string, string> $values 칸에 채울 값 (거부됐으면 입력한 그대로)
     * @param array<string, string> $errors 칸 → 이유 ('deal' = 특가 전체에 대한 이유: 끝난 특가, 끝내기·취소 거부)
     */
    private function formPage(?array $deal, array $product, array $values, array $errors = []): string
    {
        $now = date('Y-m-d H:i:s');

        // 이 상품의 다른 특가 (진행 중·예정만): 기간을 겹치지 않게 고르도록 옆에 보여 준다
        $others = db_connect()->table('special_deals')->select('id, deal_price, starts_at, ends_at')
            ->where('product_id', $product['id'])->where('ends_at >', $now)
            ->where('id !=', $deal['id'] ?? 0)->orderBy('starts_at')->get()->getResultArray();

        return view('admin/deals/form', [
            'pageTitle' => $deal === null ? '특가 만들기' : '특가',
            'admin'     => service('adminAuth')->current(),
            'deal'      => $deal,
            'state'     => $deal === null ? null : DealCatalog::state($deal, $now),
            'product'   => $product,
            'values'    => array_map('strval', $values + array_fill_keys(self::FIELDS, '')),
            'errors'    => $errors,
            'others'    => $others,
            'now'       => $now,
            'canManage' => $this->canManage(),
            'result'    => session('admin_result'),
        ]);
    }

    /** 지금 끝내기·취소 공통: 성공이면 303 + 안내, 거부면 422로 특가 화면에 이유 */
    private function act(int $id, callable $work, string $to, string $message): RedirectResponse|string
    {
        $deal = $this->findDeal($id);

        try {
            $work();
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage($deal, $this->findProduct((int) $deal['product_id']), self::formValues($deal), $e->errors);
        }

        return $this->done($to, $message);
    }

    /** 성공: 결과 안내를 세션에 담고 303 (새로고침해도 다시 저장되지 않게) */
    private function done(string $to, string $message): RedirectResponse
    {
        session()->setFlashdata('admin_result', ['message' => $message, 'details' => []]);

        return redirect()->to($to, 303);
    }

    /** @return array<string, string|null> 폼 칸 값 (보내지 않은 칸은 null: 진행 중 화면의 잠긴 칸) */
    private function posted(): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $value          = $this->request->getPost($field);
            $values[$field] = $value === null ? null : (string) $value;
        }

        return $values;
    }

    /** DB 줄 → 폼 칸 (datetime-local은 "2026-12-10T12:00") */
    private static function formValues(array $deal): array
    {
        return [
            'deal_price' => (string) $deal['deal_price'],
            'starts_at'  => str_replace(' ', 'T', substr($deal['starts_at'], 0, 16)),
            'ends_at'    => str_replace(' ', 'T', substr($deal['ends_at'], 0, 16)),
        ];
    }

    private function findDeal(int $id): array
    {
        $row = db_connect()->table('special_deals')->select('id, product_id, deal_price, starts_at, ends_at, created_at')
            ->where('id', $id)->get()->getRowArray();
        if ($row === null) {
            throw PageNotFoundException::forPageNotFound('없는 특가입니다.');
        }

        return $row;
    }

    /** @return array{id: int, label: string, price: int, status: string}|null 없으면 404 ($orFail=false면 null) */
    private function findProduct(int $id, bool $orFail = true): ?array
    {
        $row = $id > 0 ? db_connect()->table('products')->select('id, brand, name, price, status')->where('id', $id)->get()->getRowArray() : null;
        if ($row === null) {
            if ($orFail) {
                throw PageNotFoundException::forPageNotFound('없는 상품입니다. 상품 번호를 확인하세요.');
            }

            return null;
        }

        return ['id' => (int) $row['id'], 'label' => $row['brand'] . ' ' . $row['name'], 'price' => (int) $row['price'], 'status' => $row['status']];
    }

    /** 만들기 링크·저장 버튼을 그릴지 (진짜 검사는 경로 필터가 한다) */
    private function canManage(): bool
    {
        return AdminPermissions::allows(service('adminAuth')->current()['role'], 'products.manage');
    }

    private function adminId(): int
    {
        return service('adminAuth')->current()['id'];
    }
}
