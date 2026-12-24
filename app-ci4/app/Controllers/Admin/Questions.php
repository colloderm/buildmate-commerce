<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Masking;
use App\Libraries\Pagination;
use App\Services\AdminActionRejected;
use CodeIgniter\HTTP\RedirectResponse;
use Config\AdminPermissions;

/**
 * 관리자 상품 Q&A (8단계 Task 3, 사용자 요청 2026-12-13: "목록이나 검색 조건으로 보면서 답변"). 답변 규칙·로그는 ProductQuestions에만 있다.
 *
 * GET  /admin/questions                  목록 (admin:questions.view, 모든 역할). 새 질문부터 50건
 *      ?state=waiting(기본)|done|all &visibility=public|private &days=7|30(기본)|90|365|0(전체) &q=상품 이름·브랜드, 질문 내용, 회원 이메일 앞부분
 * POST /admin/questions/{id}/answer      목록에서 바로 답변 (admin:questions.manage = owner·operator). answer, return(돌아갈 목록 주소)
 *      성공 303 + 결과 안내(세션 admin_result)로 같은 조건의 목록, 틀린 입력 422로 그 목록을 다시 그려 그 줄에 이유와 입력값
 *
 * 질문마다 따로 들어가는 화면은 없다: 질문이 짧아 목록에 전문과 답변 칸을 함께 두는 편이 차례로 답하기 빠르다.
 * 관리자는 비공개 질문 내용도 본다. 회원 이름은 리뷰·주문 화면과 같은 기준으로 가린다(주문 엑셀 권한이 없는 역할 = 체험 계정).
 */
class Questions extends BaseController
{
    private const PER_PAGE = 50;

    /** 기간 선택지 (일). 0 = 전체 */
    public const DAYS = [7 => '7일', 30 => '30일', 90 => '90일', 365 => '1년', 0 => '전체'];

    private const DEFAULT_DAYS = 30;

    public function index(): string
    {
        return $this->listPage((array) $this->request->getGet());
    }

    public function answer(int $id): RedirectResponse|string
    {
        $answer = self::text($this->request->getPost('answer'));
        $return = self::returnUrl($this->request->getPost('return'));

        try {
            $changed = service('productQuestions')->answer(service('adminAuth')->current()['id'], $id, $answer);
        } catch (AdminActionRejected $e) {
            // 돌아갈 목록의 조건으로 다시 그리고 그 줄에만 이유와 쓴 글을 보여 준다 (리디렉트하면 긴 답변이 사라진다)
            $this->response->setStatusCode(422);
            parse_str((string) parse_url($return, PHP_URL_QUERY), $input);

            return $this->listPage($input, ['id' => $id, 'value' => $answer, 'error' => $e->getMessage()], $return);
        }

        session()->setFlashdata('admin_result', [
            'message' => $changed ? '답변을 저장했습니다. 상품 상세에 "BuildMate 답변"으로 보입니다.' : '답변 내용이 같아서 바꾸지 않았습니다.',
            'details' => [],
        ]);

        return redirect()->to($return, 303);
    }

    /**
     * 목록 화면. $input = 거르기 값(주소의 GET, 또는 거부 때 돌아갈 주소의 값), $form = 거부된 답변(그 줄에만), $return = 폼이 돌아갈 주소
     *
     * @param array<string, mixed>                                 $input
     * @param array{id: int, value: string, error: string}|null $form
     */
    private function listPage(array $input, ?array $form = null, ?string $return = null): string
    {
        $get     = static fn (string $key): string => trim(self::text($input[$key] ?? null));
        $days    = $get('days');
        $filters = [
            'state'      => in_array($get('state'), ['done', 'all'], true) ? $get('state') : 'waiting',
            'visibility' => in_array($get('visibility'), ['public', 'private'], true) ? $get('visibility') : '',
            'days'       => ctype_digit($days) && array_key_exists((int) $days, self::DAYS) ? (int) $days : self::DEFAULT_DAYS,
            'q'          => $get('q'),
        ];
        $page   = Pagination::page($input['page'] ?? null);
        $role   = service('adminAuth')->current()['role'];
        $masked = ! AdminPermissions::allows($role, 'orders.export');
        // 회원을 가려서 보는 역할은 이메일 전체로만 찾는다: 앞부분 검색으로 이메일을 알아낼 수 없게 (14단계)
        $filters['whole_email'] = $masked;

        ['total' => $total, 'rows' => $questions] = service('questionRepository')->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        if ($masked) {
            foreach ($questions as &$question) {
                $question['author'] = Masking::name($question['author']);
            }
            unset($question);
        }

        // 지금 목록 주소 (기본값은 빼서 짧게): 답변 폼이 저장 뒤 여기로 돌아온다
        $query = array_filter([
            'state'      => $filters['state'] === 'waiting' ? '' : $filters['state'],
            'visibility' => $filters['visibility'],
            'days'       => $filters['days'] === self::DEFAULT_DAYS ? '' : (string) $filters['days'],
            'q'          => $filters['q'],
        ], static fn (string $v): bool => $v !== '');

        return view('admin/questions/index', [
            'pageTitle' => '상품 Q&A',
            'admin'     => service('adminAuth')->current(),
            'questions' => $questions,
            'filters'   => $filters,
            'total'     => $total,
            'page'      => $page,
            'pages'     => max(1, (int) ceil($total / self::PER_PAGE)),
            'pageUrl'   => static fn (int $n): string => '/admin/questions' . (($q = http_build_query($query + ($n > 1 ? ['page' => $n] : []))) === '' ? '' : "?{$q}"),
            'return'    => $return ?? '/admin/questions' . ($query === [] && $page === 1 ? '' : '?' . http_build_query($query + ($page > 1 ? ['page' => $page] : []))),
            'form'      => $form,
            'canManage' => AdminPermissions::allows($role, 'questions.manage'),
            'result'    => session('admin_result'),
        ]);
    }

    /** 돌아갈 주소는 Q&A 목록만 (다른 곳·바깥 주소로 보내는 열린 리디렉트를 막는다) */
    private static function returnUrl(mixed $value): string
    {
        $url = self::text($value);

        return preg_match('#^/admin/questions(\?[^\s\#]*)?$#', $url) === 1 ? $url : '/admin/questions';
    }
}
