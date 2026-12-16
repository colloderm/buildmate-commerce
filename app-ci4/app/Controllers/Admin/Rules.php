<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Repositories\RuleRepository;
use App\Services\Compatibility\RuleCatalog;
use App\Services\ProductRejected;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\AdminPermissions;

/**
 * 관리자 호환성 규칙 화면 (5단계 Task 8).
 * 경로 필터: 목록·규칙 화면 admin:rules.view (viewer는 읽기 전용으로 그린다), 추가 화면·모든 POST admin:rules.manage
 *
 * 규칙(종류별 칸 검사, 로그)은 RuleCatalog에 있다. 여기서는 화면만:
 * 성공 → 303 + 결과 안내(세션 admin_result, 특가 화면과 같은 방식), 거부 → 422로 같은 화면에 칸별 이유와 입력값.
 * 추가는 종류를 먼저 고른다(/admin/rules/new?kind=…): 종류마다 받는 칸이 달라, 한 폼에 다 그리고 숨기는 것보다 단순하고 JS가 필요 없다.
 * 규칙은 지우지 않는다(끄기만): 작업 로그가 가리키는 규칙이 사라지지 않게.
 */
class Rules extends BaseController
{
    /** 폼 칸 (RuleCatalog가 받는 것). consumers만 배열 */
    private const FIELDS = ['left', 'right', 'base_watt', 'margin', 'suggest', 'enabled', 'message'];

    /** 규칙별 걸린 횟수를 셀 최근 저장 견적 수 (Task 10) */
    private const BUILD_SAMPLE = 200;

    /** GET /admin/rules */
    public function index(): string
    {
        // 저장 견적 통계 (5단계 Task 10): 최근 저장 견적을 지금 규칙으로 다시 검사해 규칙마다 걸린 견적 수를 센다.
        // 200개를 한 번에 읽고 검사한다 (6단계 Task 7). 저장해 둔 집계가 아니라서 규칙을 고치면 바로 바뀐 수가 보인다
        $checked = service('builds')->recentQueries(self::BUILD_SAMPLE);
        $hits    = [];
        foreach (service('pcBuilder')->reviewMany(array_map(static fn (array $query): array => array_map('strval', $query), $checked)) as $review) {
            foreach ($review['problems'] as $problem) {
                $hits[$problem['rule']] = ($hits[$problem['rule']] ?? 0) + 1;
            }
        }

        return view('admin/rules/index', [
            'builds'    => ['total' => service('builds')->count(), 'checked' => count($checked), 'hits' => $hits],
            'pageTitle' => '호환성 규칙',
            'admin'     => service('adminAuth')->current(),
            'rules'     => service('ruleRepository')->all(),
            'kinds'     => RuleRepository::KINDS,
            'canManage' => $this->canManage(),
            'result'    => session('admin_result'),
        ]);
    }

    /** GET /admin/rules/new?kind=…: 종류를 모르면 종류 고르기부터 */
    public function new(): string
    {
        $kind = self::text($this->request->getGet('kind'));
        if (! isset(RuleRepository::KINDS[$kind])) {
            return view('admin/rules/kinds', [
                'pageTitle' => '호환성 규칙 추가',
                'admin'     => service('adminAuth')->current(),
                'kinds'     => RuleRepository::KINDS,
            ]);
        }

        return $this->formPage(null, $kind, [
            'left' => '', 'right' => '', 'consumers' => [], 'base_watt' => '100', 'margin' => '1.3',
            'suggest' => 'right', 'enabled' => '1', 'message' => '',
        ]);
    }

    /** POST /admin/rules: 추가 (종류는 폼의 숨은 칸) */
    public function create(): RedirectResponse|string
    {
        $kind   = self::text($this->request->getPost('kind'));
        $values = $this->posted();

        try {
            $id = service('ruleCatalog')->create($this->adminId(), $kind, $values);
        } catch (ProductRejected $e) {
            if (! isset(RuleRepository::KINDS[$kind])) {
                throw PageNotFoundException::forPageNotFound('없는 규칙 종류입니다.');
            }
            $this->response->setStatusCode(422);

            return $this->formPage(null, $kind, $values, $e->errors);
        }

        return $this->done("/admin/rules/{$id}", '규칙을 추가했습니다. 다음 견적 검사부터 적용됩니다.');
    }

    /** GET /admin/rules/{id}: 보기·수정 */
    public function show(int $id): string
    {
        $rule = $this->findRule($id);

        return $this->formPage($rule, $rule['kind'], RuleCatalog::formValues($rule));
    }

    /** POST /admin/rules/{id}: 저장 */
    public function update(int $id): RedirectResponse|string
    {
        $rule   = $this->findRule($id);
        $values = $this->posted();

        try {
            $changed = service('ruleCatalog')->update($this->adminId(), $id, $values);
        } catch (ProductRejected $e) {
            $this->response->setStatusCode(422);

            return $this->formPage($rule, $rule['kind'], $values, $e->errors);
        }

        return $this->done("/admin/rules/{$id}", $changed ? '저장했습니다. 다음 견적 검사부터 적용됩니다.' : '바뀐 내용이 없습니다.');
    }

    // ----- 화면 -----

    /**
     * 추가·보기·수정 폼. $rule이 null이면 추가.
     *
     * @param array<string, mixed>  $values 칸에 채울 값 (거부됐으면 입력한 그대로)
     * @param array<string, string> $errors 칸 → 이유
     */
    private function formPage(?array $rule, string $kind, array $values, array $errors = []): string
    {
        return view('admin/rules/form', [
            'pageTitle'  => $rule === null ? '호환성 규칙 추가' : '호환성 규칙',
            'admin'      => service('adminAuth')->current(),
            'rule'       => $rule,
            'kind'       => $kind,
            'kinds'      => RuleRepository::KINDS,
            'attributes' => service('ruleRepository')->attributes(),
            'values'     => $values,
            'errors'     => $errors,
            'canManage'  => $this->canManage(),
            'result'     => session('admin_result'),
        ]);
    }

    /** 성공: 결과 안내를 세션에 담고 303 (새로고침해도 다시 저장되지 않게) */
    private function done(string $to, string $message): RedirectResponse
    {
        session()->setFlashdata('admin_result', ['message' => $message, 'details' => []]);

        return redirect()->to($to, 303);
    }

    /** @return array<string, string|list<string>> 폼 칸 값. 배열 같은 이상한 모양은 빈 값으로 (서비스가 거부) */
    private function posted(): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $value          = $this->request->getPost($field);
            $values[$field] = is_string($value) ? $value : '';
        }
        $consumers           = $this->request->getPost('consumers');
        $values['consumers'] = is_array($consumers) ? array_values(array_filter($consumers, 'is_string')) : [];

        return $values;
    }

    private function findRule(int $id): array
    {
        return service('ruleRepository')->find($id) ?? throw PageNotFoundException::forPageNotFound('없는 규칙입니다.');
    }

    /** 추가 링크·저장 버튼을 그릴지 (진짜 검사는 경로 필터가 한다) */
    private function canManage(): bool
    {
        return AdminPermissions::allows(service('adminAuth')->current()['role'], 'rules.manage');
    }

    private function adminId(): int
    {
        return service('adminAuth')->current()['id'];
    }
}
