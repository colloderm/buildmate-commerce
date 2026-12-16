<?php

namespace Tests\Feature\Admin;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Services\Compatibility\RuleCatalog;
use BuildMate\Shared\Db;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 관리자 호환성 규칙 화면 (5단계 Task 8). 구현보다 먼저 썼다.
 * 검사·값 검사 규칙은 서비스 테스트(Tests\Services\CompatibilityTest)가 보고, 여기서는 화면 경계를 본다:
 * - 목록: 규칙 5개, 이름·값. 메뉴 "호환성 규칙"
 * - 추가: 종류를 먼저 고르면 그 종류 칸만. 모르는 종류면 종류 고르기부터
 * - 수정: 성공 303 + 결과 안내, 틀린 값 422 + 칸 아래 이유 + 입력값 유지
 * - viewer: 읽기만(잠긴 칸, 저장 버튼 없음), POST 403
 * - 관리자가 쓴 안내 문구는 이스케이프해 보여 준다
 * - 작업 로그 화면에 "호환성 규칙 수정", 대상 "규칙 #번호 · 이름", "여유율: 1.3 → 1.5"
 */
final class AdminRulesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function loginAs(string $role): void
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()]);
    }

    private function send(string $path, array $data): TestResponse
    {
        return $this->post($path, $data + ['csrf_test_name' => service('security')->getHash()]);
    }

    private function body(TestResponse $result): string
    {
        return html_entity_decode((string) $result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function powerRule(): array
    {
        foreach (Services::ruleRepository(false)->all() as $rule) {
            if ($rule['kind'] === 'power_capacity') {
                return $rule;
            }
        }
        $this->fail('파워 규칙 없음');
    }

    private function attributeId(string $code): int
    {
        return (int) db_connect()->table('spec_attributes')->select('id')->where('code', $code)->get()->getRow()->id;
    }

    // ----- 목록 -----

    public function test_list_shows_the_five_rules_and_the_menu(): void
    {
        $this->loginAs('viewer');

        $body = $this->body($this->get('/admin/rules'));

        $this->assertStringContainsString('href="/admin/rules"', $body, '메뉴');
        foreach ([
            'CPU 소켓 ↔ 메인보드 소켓',
            '메모리 규격 ↔ 메인보드 메모리 규격',
            '파워 정격 출력 ≥ 소비전력 합계',
            '메인보드 폼팩터 ↔ 케이스 지원 폼팩터',
            '그래픽카드 길이 ≤ 케이스 그래픽카드 최대 길이',
        ] as $name) {
            $this->assertStringContainsString($name, $body);
        }
        $this->assertStringContainsString('여유율 1.3', $body);
        $this->assertStringNotContainsString('href="/admin/rules/new', $body, 'viewer에게는 추가 링크가 없다');
    }

    public function test_list_shows_how_often_saved_builds_hit_each_rule(): void
    {
        // 저장 견적 둘: 인텔 CPU + AM5 보드(소켓 문제), 인텔 CPU + Z790 보드(문제 없음) (5단계 Task 10)
        $now = date('Y-m-d H:i:s');
        db_connect()->table('members')->insert(['email' => 'saver@test.local', 'password_hash' => 'x', 'name' => '회원', 'created_at' => $now, 'updated_at' => $now]);
        $member  = (int) db_connect()->insertID();
        $product = static fn (string $name): string => (string) db_connect()->table('products')->select('id')->like('name', $name, 'after')->get()->getRow()->id;
        service('builds')->save($member, '소켓 안 맞음', ['cpu' => $product('코어 i5-14400F'), 'mainboard' => $product('TUF GAMING B650')]);
        service('builds')->save($member, '맞음', ['cpu' => $product('코어 i5-14400F'), 'mainboard' => $product('PRIME Z790-P D5')]);
        $this->loginAs('viewer');

        $body = $this->body($this->get('/admin/rules'));

        $this->assertStringContainsString('저장된 견적 2개', $body);
        $socket = array_values(array_filter(Services::ruleRepository(false)->all(), static fn (array $rule): bool => $rule['kind'] === 'option_match' && str_starts_with($rule['name'], 'CPU 소켓')))[0];
        $this->assertSame(1, preg_match('#<tr data-rule="' . $socket['id'] . '"[^>]*>(.*?)</tr>#s', $body, $row));
        $this->assertStringContainsString('<td class="num rule-hits">1건</td>', $row[1]);
        $this->assertSame(1, preg_match('#<tr data-rule="' . $this->powerRule()['id'] . '"[^>]*>(.*?)</tr>#s', $body, $row));
        $this->assertStringContainsString('<td class="num rule-hits">0건</td>', $row[1]);
    }

    // ----- 수정 -----

    public function test_operator_changes_the_margin_and_sees_the_result(): void
    {
        $this->loginAs('operator');
        $rule = $this->powerRule();

        $result = $this->send("/admin/rules/{$rule['id']}", RuleCatalog::formValues($rule, ['margin' => '1.5']));

        $result->assertStatus(303);
        $this->assertSame("/admin/rules/{$rule['id']}", parse_url($result->getRedirectUrl(), PHP_URL_PATH));
        $this->assertSame(150, $this->powerRule()['margin_percent']);
    }

    public function test_wrong_value_shows_the_reason_and_keeps_the_input(): void
    {
        $this->loginAs('operator');
        $rule = $this->powerRule();

        $result = $this->send("/admin/rules/{$rule['id']}", RuleCatalog::formValues($rule, ['margin' => '9']));

        $result->assertStatus(422);
        $body = $this->body($result);
        $this->assertStringContainsString('여유율은 1.0 ~ 3.0', $body);
        $this->assertStringContainsString('name="margin" value="9"', $body);
        $this->assertSame(130, $this->powerRule()['margin_percent']);
    }

    public function test_viewer_reads_the_rule_but_cannot_save(): void
    {
        $this->loginAs('viewer');
        $rule = $this->powerRule();

        $body = $this->body($this->get("/admin/rules/{$rule['id']}"));
        $this->assertStringContainsString('<fieldset disabled', $body);
        $this->assertStringNotContainsString('>저장</button>', $body);

        $this->send("/admin/rules/{$rule['id']}", RuleCatalog::formValues($rule, ['margin' => '1.5']))->assertStatus(403);
        $this->assertSame(130, $this->powerRule()['margin_percent']);
    }

    public function test_unknown_rule_is_404(): void
    {
        $this->loginAs('viewer');
        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/rules/999999');
    }

    // ----- 추가 -----

    public function test_new_form_shows_only_the_fields_of_the_chosen_kind(): void
    {
        $this->loginAs('operator');

        $size = $this->body($this->get('/admin/rules/new?kind=size_fit'));
        $this->assertStringContainsString('name="kind" value="size_fit"', $size);
        $this->assertStringContainsString('name="right"', $size);
        $this->assertStringNotContainsString('name="margin"', $size);

        $power = $this->body($this->get('/admin/rules/new?kind=power_capacity'));
        $this->assertStringContainsString('name="margin"', $power);
        $this->assertStringContainsString('name="consumers[]"', $power);
        $this->assertStringNotContainsString('name="right"', $power);
    }

    public function test_new_form_without_a_known_kind_shows_the_kind_choice(): void
    {
        $this->loginAs('operator');

        $body = $this->body($this->get('/admin/rules/new?kind=cooler'));

        foreach (['option_match', 'size_fit', 'power_capacity'] as $kind) {
            $this->assertStringContainsString("/admin/rules/new?kind={$kind}", $body);
        }
    }

    public function test_operator_creates_a_rule_and_the_message_is_escaped(): void
    {
        $this->loginAs('operator');

        $result = $this->send('/admin/rules', [
            'kind'    => 'option_match',
            'left'    => (string) $this->attributeId('cpu.memory'),
            'right'   => (string) $this->attributeId('memory.type'),
            'suggest' => 'right',
            'enabled' => '1',
            'message' => '<script>alert(1)</script> 지원하지 않는 메모리',
        ]);

        $result->assertStatus(303);
        $raw = (string) $this->get('/admin/rules')->getBody();
        $this->assertStringContainsString('CPU 지원 메모리', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->assertStringNotContainsString('<script>alert(1)</script>', $raw);
    }

    public function test_viewer_cannot_open_the_new_form_or_create(): void
    {
        $this->loginAs('viewer');

        $this->get('/admin/rules/new?kind=size_fit')->assertStatus(403);
        $this->send('/admin/rules', ['kind' => 'size_fit', 'message' => '안내'])->assertStatus(403);
    }

    // ----- 작업 로그 -----

    public function test_log_page_shows_the_rule_change(): void
    {
        $this->loginAs('owner');
        $rule = $this->powerRule();
        $this->send("/admin/rules/{$rule['id']}", RuleCatalog::formValues($rule, ['margin' => '1.5']));

        $body = $this->body($this->get('/admin/logs'));

        $this->assertStringContainsString('호환성 규칙 수정', $body);
        $this->assertStringContainsString("규칙 #{$rule['id']} · 파워 정격 출력 ≥ 소비전력 합계", $body);
        $this->assertStringContainsString('여유율: 1.3 → 1.5', $body);
    }

    /** 규칙 이름은 한 번에 읽는다: 로그 줄마다 읽으면 한 쪽 50줄에 조회가 150번까지 는다 (13단계 Task 4) */
    public function test_log_page_reads_rule_names_once_however_many_rows(): void
    {
        $this->loginAs('owner');
        $rule  = $this->powerRule();
        $count = function (): int {
            $queries = 0;
            $listen  = static function () use (&$queries): void {
                $queries++;
            };
            Events::on('DBQuery', $listen);
            try {
                $this->get('/admin/logs')->assertOK();
            } finally {
                Events::removeListener('DBQuery', $listen);
            }

            return $queries;
        };

        $this->send("/admin/rules/{$rule['id']}", RuleCatalog::formValues($rule, ['margin' => '1.5']));
        $one = $count();
        foreach (['1.6', '1.7', '1.8'] as $margin) {
            $this->send("/admin/rules/{$rule['id']}", RuleCatalog::formValues($rule, ['margin' => $margin]));
        }

        $this->assertSame($one, $count());
        $this->assertSame(4, substr_count($this->body($this->get('/admin/logs')), "규칙 #{$rule['id']} · 파워 정격 출력 ≥ 소비전력 합계"));
    }
}
