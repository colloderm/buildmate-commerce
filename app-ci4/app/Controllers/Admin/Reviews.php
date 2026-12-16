<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Like;
use App\Libraries\Masking;
use App\Libraries\Pagination;
use App\Services\AdminActionRejected;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Config\AdminPermissions;

/**
 * 관리자 리뷰 관리 (4단계 Task 10). 규칙(사유·글자 수·잠금·로그)은 ReviewModeration에만 있다.
 *
 * GET  /admin/reviews                  목록 (admin:reviews.view, 모든 역할). ?state=shown|hidden&reply=none|done&rating=1~5&q=상품명, 새 리뷰부터 50건
 * GET  /admin/reviews/{id}             리뷰 화면: 전문·사진·주문, 숨김/다시 보이기·답변 폼
 * GET  /admin/reviews/photos/{id}      관리자용 사진: 숨긴 리뷰 사진도 보인다 (쇼핑몰 /review_photo.php는 숨긴 리뷰면 404)
 * POST /admin/reviews/{id}/hide|show|reply   (admin:reviews.manage = owner·operator)
 * 성공은 303 + 결과 안내(세션 admin_result), 거부는 422로 같은 화면의 그 폼에 이유와 입력값.
 *
 * 작성자 이름·이메일은 주문 화면과 같은 기준으로 가린다: 주문 엑셀 권한이 없는 역할(조회 전용 = 배포 사이트 체험 계정).
 */
class Reviews extends BaseController
{
    private const PER_PAGE = 50;

    /** 사진 파일이 있는 곳 = 레거시 REVIEW_PHOTO_DIR (legacy/inc/bootstrap.php). 같은 PHP 컨테이너라 그대로 읽는다 */
    private const PHOTO_DIR = ROOTPATH . '../legacy/storage/review-photos';

    /** 업로드 때 파일 내용으로 판별해 저장한 형식만 내려 준다 (레거시 REVIEW_PHOTO_TYPES와 같다) */
    private const PHOTO_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function index(): string
    {
        $get     = fn (string $key): string => trim(self::text($this->request->getGet($key)));
        $filters = [
            'state'  => in_array($get('state'), ['shown', 'hidden'], true) ? $get('state') : '',
            'reply'  => in_array($get('reply'), ['none', 'done'], true) ? $get('reply') : '',
            'rating' => in_array($get('rating'), ['1', '2', '3', '4', '5'], true) ? (int) $get('rating') : 0,
            'q'      => $get('q'),
        ];
        $page = Pagination::page($this->request->getGet('page'));
        $db   = db_connect();

        // 세기·건너뛰기는 리뷰 표만 보고 번호를 찾은 뒤, 보여 줄 50건만 상품·회원을 붙인다
        // (6단계 Task 7: 처음부터 붙이면 리뷰 10만 건에서 0.3~0.7초, docs/results/2026-12-performance.md)
        $find = $db->table('reviews r')->select('r.id');
        if ($filters['state'] !== '') {
            $find->where('r.is_hidden', $filters['state'] === 'hidden' ? 1 : 0);
        }
        if ($filters['reply'] === 'none') {
            $find->where('r.reply', null);   // CI4: null → IS NULL
        } elseif ($filters['reply'] === 'done') {
            $find->where('r.reply IS NOT NULL', null, false);
        }
        if ($filters['rating'] > 0) {
            $find->where('r.rating', $filters['rating']);
        }
        if ($filters['q'] !== '') {
            // 상품 이름·브랜드 어디에 있어도 (상품 목록과 같다). %·_는 글자 그대로 (Like::literal).
            // 맞는 상품 번호를 먼저 찾고(상품 인덱스만 읽음) 그 상품의 리뷰를 찾는다
            $literal = Like::literal($filters['q']);
            $find->whereIn('r.product_id', static fn (BaseBuilder $products): BaseBuilder => $products->select('p.id')->from('products p')
                ->like('p.name', $literal)->orLike('p.brand', $literal));
        }
        $total = $find->countAllResults(false);
        $ids   = array_column($find->orderBy('r.id', 'DESC')->limit(self::PER_PAGE, ($page - 1) * self::PER_PAGE)->get()->getResultArray(), 'id');

        $reviews = $ids === [] ? [] : $db->table('reviews r')
            ->select('r.id, r.rating, r.content, r.is_hidden, r.hidden_reason, r.reply, r.created_at, p.id AS product_id, p.brand, p.name AS product_name, m.name AS author')
            ->join('products p', 'p.id = r.product_id')
            ->join('members m', 'm.id = r.member_id')
            ->whereIn('r.id', $ids)->orderBy('r.id', 'DESC')->get()->getResultArray();

        $photos = $this->photosOf(array_column($reviews, 'id'));
        $masked = $this->masked();
        foreach ($reviews as &$review) {
            $review['photos'] = $photos[$review['id']] ?? [];
            $review['author'] = $masked ? Masking::name($review['author']) : $review['author'];
        }
        unset($review);

        return view('admin/reviews/index', [
            'pageTitle' => '리뷰',
            'admin'     => service('adminAuth')->current(),
            'reviews'   => $reviews,
            'filters'   => $filters,
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
        ]);
    }

    public function show(int $id): string
    {
        return $this->reviewPage($id);
    }

    public function hide(int $id): RedirectResponse|string
    {
        return $this->act($id, 'hide');
    }

    /** POST …/show (다시 보이기). 메서드 이름 show는 GET 리뷰 화면이 쓰고 있어 unhide */
    public function unhide(int $id): RedirectResponse|string
    {
        return $this->act($id, 'show');
    }

    public function reply(int $id): RedirectResponse|string
    {
        return $this->act($id, 'reply');
    }

    /** 숨긴 리뷰 사진도 내려 준다. 내려 주는 방식은 레거시 review_photo.php와 같다 (형식 고정 + nosniff + CSP) */
    public function photo(int $id): ResponseInterface
    {
        $photo = db_connect()->table('review_photos')->select('file_name, mime')->where('id', $id)->get()->getRowArray();
        $path  = $photo === null ? null : self::PHOTO_DIR . '/' . basename($photo['file_name']);
        if ($path === null || ! in_array($photo['mime'], self::PHOTO_TYPES, true) || ! is_file($path)) {
            throw PageNotFoundException::forPageNotFound('사진을 찾을 수 없습니다.');
        }

        return $this->response
            ->setHeader('Content-Type', $photo['mime'])
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->setHeader('Cache-Control', 'private, max-age=600')   // 관리자 화면 전용: 공용 캐시에 남기지 않는다
            ->setBody((string) file_get_contents($path));
    }

    /** 숨김·다시 보이기·답변 공통: 성공이면 303 + 안내, 거부면 422로 그 폼에 이유 */
    private function act(int $id, string $action): RedirectResponse|string
    {
        $value   = self::text($this->request->getPost($action === 'reply' ? 'reply' : 'reason'));
        $adminId = service('adminAuth')->current()['id'];
        $reviews = service('reviewModeration');

        try {
            switch ($action) {
                case 'hide':
                    $reviews->hide($adminId, $id, $value);
                    $message = '리뷰를 숨겼습니다. 쇼핑몰 상품 상세의 목록·평균 별점·사진에서 빠졌습니다.';
                    break;
                case 'show':
                    $reviews->show($adminId, $id);
                    $message = '리뷰를 다시 보이게 했습니다. 쇼핑몰 상품 상세에 다시 나옵니다.';
                    break;
                default:
                    $message = $reviews->reply($adminId, $id, $value)
                        ? '답변을 저장했습니다. 상품 상세에 "BuildMate 답변"으로 보입니다.'
                        : '답변 내용이 같아서 바꾸지 않았습니다.';
            }
        } catch (AdminActionRejected $e) {
            $this->response->setStatusCode(422);

            return $this->reviewPage($id, ['action' => $action, 'value' => $value, 'error' => $e->getMessage()]);
        }

        session()->setFlashdata('admin_result', ['message' => $message, 'details' => []]);

        return redirect()->to("/admin/reviews/{$id}", 303);
    }

    /**
     * 리뷰 화면. $form = 거부된 폼의 입력값과 이유 (그 폼에만 보여 준다)
     *
     * @param array{action: string|null, value: string, error: string|null} $form
     */
    private function reviewPage(int $id, array $form = ['action' => null, 'value' => '', 'error' => null]): string
    {
        $review = db_connect()->table('reviews r')
            ->select('r.*, p.brand, p.name AS product_name, m.name AS author, m.email AS author_email, o.order_no, a.name AS replier')
            ->join('products p', 'p.id = r.product_id')
            ->join('members m', 'm.id = r.member_id')
            ->join('order_items oi', 'oi.id = r.order_item_id')
            ->join('orders o', 'o.id = oi.order_id')
            ->join('admins a', 'a.id = r.replied_by', 'left')
            ->where('r.id', $id)->get()->getRowArray();
        if ($review === null) {
            throw PageNotFoundException::forPageNotFound('없는 리뷰입니다.');
        }
        if ($this->masked()) {
            $review['author']       = Masking::name($review['author']);
            $review['author_email'] = Masking::email($review['author_email']);
        }
        $role = service('adminAuth')->current()['role'];

        return view('admin/reviews/show', [
            'pageTitle' => '리뷰',
            'admin'     => service('adminAuth')->current(),
            'review'    => $review,
            'photos'    => $this->photosOf([$id])[$id] ?? [],
            'form'      => $form,
            'canManage' => AdminPermissions::allows($role, 'reviews.manage'),
            'result'    => session('admin_result'),
        ]);
    }

    /**
     * 리뷰 번호들 → 사진 번호 목록 (올린 순서). 한 번에 읽는다
     *
     * @param list<int|string> $reviewIds
     * @return array<int, list<int>>
     */
    private function photosOf(array $reviewIds): array
    {
        if ($reviewIds === []) {
            return [];
        }
        $photos = [];
        foreach (db_connect()->table('review_photos')->select('id, review_id')->whereIn('review_id', $reviewIds)
            ->orderBy('review_id')->orderBy('sort_order')->get()->getResultArray() as $photo) {
            $photos[(int) $photo['review_id']][] = (int) $photo['id'];
        }

        return $photos;
    }

    /** 개인정보를 가릴지: 주문·회원 화면과 같은 기준 (주문 엑셀 권한 = 고객 연락처를 볼 수 있는 역할) */
    private function masked(): bool
    {
        return ! AdminPermissions::allows(service('adminAuth')->current()['role'], 'orders.export');
    }
}
