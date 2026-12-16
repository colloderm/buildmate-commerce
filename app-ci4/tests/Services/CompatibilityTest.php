<?php

namespace Tests\Services;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Repositories\RuleRepository;
use App\Services\Compatibility\CompatibilityChecker;
use App\Services\Compatibility\RuleCatalog;
use App\Services\ProductRejected;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 호환성 규칙과 검사 (5단계 Task 8). 구현보다 먼저 썼다. 관리자 화면은 Tests\Feature\Admin\AdminRulesTest.
 *
 * 샘플 상품(CatalogSeeder)·샘플 스펙(SpecSeeder)·첫 규칙 5개(RuleSeeder)를 그대로 써서, 실제 견적 화면이 볼 데이터로 확인한다.
 * - 규칙 5개 각각 통과·실패 (실패에는 실제 값 설명 detail)
 * - 여러 값 항목(케이스 지원 폼팩터)은 하나라도 겹치면 통과
 * - 칸이 비면 "확인 전"(pending), 스펙 값이 없으면 "확인할 수 없음"(unknown): 둘 다 실패가 아니다
 * - 파워 여유율 경계: 필요 W와 파워 W가 정확히 같으면 통과 (소수 계산 오차로 떨어지지 않게)
 * - 꺼진 규칙은 검사하지 않는다, 관리자가 값을 바꾸면 다음 검사부터 반영되고 작업 로그 1줄
 * - 종류에 맞지 않는 항목·같은 카테고리·겹치는 선택지 없음·범위 밖 값은 저장 거부, 아무것도 안 바뀜
 */
final class CompatibilityTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private CompatibilityChecker $checker;
    private RuleRepository $rules;   // 읽기
    private RuleCatalog $catalog;    // 검사·저장·로그
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();   // SpecSeederTest와 같은 이유: 앞 테스트의 실패 쿼리가 시더 트랜잭션을 말없이 롤백시키지 않게

        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);

        $this->database = db_connect();
        $this->checker  = Services::compatibilityChecker(false);
        $this->rules    = Services::ruleRepository(false);
        $this->catalog  = Services::ruleCatalog(false);
        $this->adminId  = Services::adminAccounts(false)->create(null, 'rules@test.local', '규칙 관리자', 'operator', 'admin-pass-1234');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    /** 샘플 상품 번호 (이름 앞부분으로 찾는다) */
    private function product(string $name): int
    {
        $row = $this->database->table('products')->select('id')->like('name', $name, 'after')->get()->getRow();
        $this->assertNotNull($row, "샘플 상품 없음: {$name}");

        return (int) $row->id;
    }

    /** 문제없는 기본 견적: AM5 CPU + AM5 ATX 보드 + DDR5 + RTX 4070 SUPER(242mm, 220W) + 850W + 큰 케이스 */
    private function build(array $override = []): array
    {
        return $override + [
            'cpu'       => $this->product('라이젠7 7800X3D'),
            'mainboard' => $this->product('TUF GAMING B650-PLUS'),
            'memory'    => $this->product('DDR5-5600 16GB'),
            'gpu'       => $this->product('지포스 RTX 4070 SUPER'),
            'psu'       => $this->product('FOCUS GX-850'),
            'case'      => $this->product('LANCOOL 216'),
        ];
    }

    /** 결과 목록(problems 등)에서 규칙 이름만 */
    private static function names(array $entries): array
    {
        return array_column($entries, 'name');
    }

    private function ruleId(string $kind, string $leftCode): int
    {
        foreach ($this->rules->all() as $rule) {
            if ($rule['kind'] === $kind && $rule['left']['code'] === $leftCode) {
                return $rule['id'];
            }
        }
        $this->fail("규칙 없음: {$kind} {$leftCode}");
    }

    private function attributeId(string $code): int
    {
        return (int) $this->database->table('spec_attributes')->select('id')->where('code', $code)->get()->getRow()->id;
    }

    /** 스펙 값이 하나도 없는 상품을 만든다 ("확인할 수 없음") */
    private function productWithoutSpecs(string $slug, string $name = ''): int
    {
        $categoryId = (int) $this->database->table('categories')->select('id')->where('slug', $slug)->get()->getRow()->id;
        $now        = date('Y-m-d H:i:s');
        $this->database->table('products')->insert([
            'category_id' => $categoryId, 'brand' => '테스트', 'name' => $name !== '' ? $name : "스펙 없는 {$slug}", 'price' => 10000,
            'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 정격 출력만 있는 파워를 만든다 (여유율 경계 확인) */
    private function psu(int $watt): int
    {
        $id = $this->productWithoutSpecs('psu', "테스트 파워 {$watt}W");
        $this->database->table('product_spec_numbers')->insert(['product_id' => $id, 'attribute_id' => $this->attributeId('psu.watt'), 'value' => $watt]);

        return $id;
    }

    private function logs(string $action): array
    {
        return $this->database->table('admin_action_logs')->where('action', $action)->get()->getResultArray();
    }

    // ----- 시더 -----

    public function test_seeder_makes_five_enabled_rules_and_running_twice_adds_nothing(): void
    {
        $this->seed(RuleSeeder::class);

        $rules = $this->rules->all();
        $this->assertCount(5, $rules);
        $this->assertSame(
            ['option_match', 'option_match', 'power_capacity', 'option_match', 'size_fit'],
            array_column($rules, 'kind'),
        );
        $this->assertSame([true, true, true, true, true], array_column($rules, 'enabled'));
    }

    // ----- 검사: 통과 -----

    public function test_a_compatible_build_passes_every_rule(): void
    {
        $result = $this->checker->check($this->build());

        $this->assertSame([], $result['problems']);
        $this->assertSame([], $result['unknown']);
        $this->assertSame([], $result['pending']);
        $this->assertCount(5, $result['passed']);
    }

    // ----- 검사: 규칙 5개 실패 -----

    public function test_cpu_and_mainboard_with_different_sockets_is_a_problem(): void
    {
        $result = $this->checker->check($this->build(['mainboard' => $this->product('PRO B760M-A WIFI DDR5')]));

        $this->assertCount(1, $result['problems']);
        $problem = $result['problems'][0];
        $this->assertSame('CPU 소켓 ↔ 메인보드 소켓', $problem['name']);
        $this->assertSame(['cpu', 'mainboard'], $problem['slots']);
        $this->assertSame('mainboard', $problem['suggest']);
        $this->assertSame('CPU 소켓 AM5 · 메인보드 소켓 LGA1700', $problem['detail']);
        $this->assertNotSame('', $problem['message']);
    }

    public function test_memory_type_not_supported_by_mainboard_is_a_problem(): void
    {
        $result = $this->checker->check($this->build(['memory' => $this->product('DDR4-3200')]));

        $this->assertSame(['메모리 규격 ↔ 메인보드 메모리 규격'], self::names($result['problems']));
        $this->assertSame('memory', $result['problems'][0]['suggest']);
        $this->assertSame('메모리 규격 DDR4 · 메인보드 메모리 규격 DDR5', $result['problems'][0]['detail']);
    }

    public function test_power_supply_below_need_is_a_problem_with_the_needed_watts(): void
    {
        // (7800X3D 120W + RTX 4070 Ti SUPER 285W + 기본 100W) × 1.3 = 656.5W → 600W 파워는 부족 (화면에는 올려서 657W)
        $result = $this->checker->check($this->build([
            'gpu' => $this->product('지포스 RTX 4070 Ti SUPER'),
            'psu' => $this->product('MAXWELL PRO 600W'),
        ]));

        $this->assertSame(['파워 정격 출력 ≥ 소비전력 합계'], self::names($result['problems']));
        $this->assertSame(['psu', 'cpu', 'gpu'], $result['problems'][0]['slots']);
        $this->assertSame('psu', $result['problems'][0]['suggest']);
        $this->assertSame('필요 657W = (CPU TDP 120W + 그래픽카드 소비전력 285W + 기본 100W) × 1.3 · 파워 정격 출력 600W', $result['problems'][0]['detail']);
    }

    public function test_mainboard_form_factor_not_supported_by_case_is_a_problem(): void
    {
        // Q300L은 Micro-ATX·Mini-ITX만 → ATX 보드는 안 들어간다. 그래픽카드 길이(242 ≤ 360)는 통과
        $result = $this->checker->check($this->build(['case' => $this->product('MasterBox Q300L')]));

        $this->assertSame(['메인보드 폼팩터 ↔ 케이스 지원 폼팩터'], self::names($result['problems']));
        $this->assertSame('case', $result['problems'][0]['suggest']);
        $this->assertSame('메인보드 폼팩터 ATX · 케이스 지원 폼팩터 Micro-ATX, Mini-ITX', $result['problems'][0]['detail']);
    }

    public function test_case_supporting_several_form_factors_passes_when_one_matches(): void
    {
        // Micro-ATX 보드 + Micro-ATX·Mini-ITX 케이스 = 겹치는 값 하나 → 통과
        $result = $this->checker->check($this->build([
            'cpu'       => $this->product('코어 i5-14400F'),
            'mainboard' => $this->product('PRO B760M-A WIFI DDR5'),
            'case'      => $this->product('MasterBox Q300L'),
        ]));

        $this->assertSame([], $result['problems']);
        $this->assertContains('메인보드 폼팩터 ↔ 케이스 지원 폼팩터', self::names($result['passed']));
    }

    public function test_graphics_card_longer_than_the_case_allows_is_a_problem(): void
    {
        // 4070 Ti SUPER 307mm > G30 300mm. 파워는 850W라 통과
        $result = $this->checker->check($this->build([
            'gpu'  => $this->product('지포스 RTX 4070 Ti SUPER'),
            'case' => $this->product('G30 트루포스'),
        ]));

        $this->assertSame(['그래픽카드 길이 ≤ 케이스 그래픽카드 최대 길이'], self::names($result['problems']));
        $this->assertSame('case', $result['problems'][0]['suggest']);
        $this->assertSame('그래픽카드 길이 307mm · 케이스 그래픽카드 최대 길이 300mm', $result['problems'][0]['detail']);
    }

    // ----- 검사: 확인 전·확인할 수 없음 -----

    public function test_empty_slots_leave_their_rules_pending_not_failed(): void
    {
        $result = $this->checker->check(['cpu' => $this->product('라이젠7 7800X3D')]);

        $this->assertSame([], $result['problems']);
        $this->assertSame([], $result['passed']);
        $this->assertCount(5, $result['pending'], 'CPU만 고르면 모든 규칙이 확인 전 (파워 규칙도 파워가 비어서)');
    }

    public function test_power_rule_counts_an_empty_graphics_card_as_zero(): void
    {
        // 그래픽카드를 안 고르면 (120 + 0 + 100) × 1.3 = 286W ≤ 600W → 통과. 그래픽카드 칸 규칙(길이)만 확인 전
        $build = $this->build(['psu' => $this->product('MAXWELL PRO 600W')]);
        unset($build['gpu']);

        $result = $this->checker->check($build);

        $this->assertSame([], $result['problems']);
        $this->assertContains('파워 정격 출력 ≥ 소비전력 합계', self::names($result['passed']));
        $this->assertSame(['그래픽카드 길이 ≤ 케이스 그래픽카드 최대 길이'], self::names($result['pending']));
    }

    public function test_a_part_without_spec_values_is_unknown_not_failed(): void
    {
        $result = $this->checker->check($this->build(['cpu' => $this->productWithoutSpecs('cpu')]));

        $this->assertSame([], $result['problems']);
        $this->assertSame(['CPU 소켓 ↔ 메인보드 소켓', '파워 정격 출력 ≥ 소비전력 합계'], self::names($result['unknown']));
        $this->assertSame('CPU 소켓 정보가 없습니다.', $result['unknown'][0]['detail']);
    }

    public function test_a_product_from_another_category_is_ignored_as_an_empty_slot(): void
    {
        // 주소를 고쳐 CPU 칸에 메인보드 번호를 넣어도 메인보드로 검사하지 않는다
        $build        = $this->build();
        $build['cpu'] = $build['mainboard'];

        $result = $this->checker->check($build);

        $this->assertSame(['CPU 소켓 ↔ 메인보드 소켓'], self::names($result['pending']));
        $this->assertContains('파워 정격 출력 ≥ 소비전력 합계', self::names($result['passed']), '소비 부품(그래픽카드)이 하나라도 있으면 검사한다');
    }

    // ----- 여유율 경계 -----

    public function test_power_exactly_equal_to_the_need_passes(): void
    {
        // (120 + 220 + 100) × 1.3 = 572W. 소수로 계산하면 572.0000000000001이 되어 떨어진다 → 정수로 계산해야 함
        $this->assertSame([], $this->checker->check($this->build(['psu' => $this->psu(572)]))['problems']);
        $this->assertSame(['파워 정격 출력 ≥ 소비전력 합계'], self::names($this->checker->check($this->build(['psu' => $this->psu(571)]))['problems']));
    }

    // ----- 관리자 수정 -----

    public function test_disabled_rule_is_not_checked(): void
    {
        $id = $this->ruleId('option_match', 'cpu.socket');
        $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($this->rules->find($id), ['enabled' => '']));

        $result = $this->checker->check($this->build(['mainboard' => $this->product('PRO B760M-A WIFI DDR5')]));

        $this->assertSame([], $result['problems']);
        $this->assertNotContains('CPU 소켓 ↔ 메인보드 소켓', self::names($result['passed']));
        $this->assertCount(4, $result['passed']);
    }

    public function test_changing_the_margin_applies_to_the_next_check_and_writes_one_log(): void
    {
        $id    = $this->ruleId('power_capacity', 'psu.watt');
        $build = $this->build(['psu' => $this->psu(600)]);
        $this->assertSame([], $this->checker->check($build)['problems'], '1.3이면 572W 필요 → 600W 통과');

        $changed = $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($this->rules->find($id), ['margin' => '1.5']));

        $this->assertTrue($changed);
        // (120 + 220 + 100) × 1.5 = 660W > 600W
        $this->assertSame(['파워 정격 출력 ≥ 소비전력 합계'], self::names($this->checker->check($build)['problems']));
        $logs = $this->logs('rule.update');
        $this->assertCount(1, $logs);
        $this->assertSame(['margin' => '1.3'], json_decode($logs[0]['before_data'], true));
        $this->assertSame(['margin' => '1.5'], json_decode($logs[0]['after_data'], true));
        $this->assertSame('rule', $logs[0]['target_type']);
    }

    public function test_saving_without_changes_writes_nothing(): void
    {
        $id = $this->ruleId('size_fit', 'gpu.length');

        $this->assertFalse($this->catalog->update($this->adminId, $id, RuleCatalog::formValues($this->rules->find($id))));
        $this->assertSame([], $this->logs('rule.update'));
    }

    public function test_base_watt_and_margin_boundaries_from_the_admin(): void
    {
        $id = $this->ruleId('power_capacity', 'psu.watt');
        // (120 + 220 + 60) × 1.5 = 600W = 파워 600W → 통과, 기본 61W면 601.5W → 실패
        $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($this->rules->find($id), ['margin' => '1.5', 'base_watt' => '60']));
        $build = $this->build(['psu' => $this->psu(600)]);
        $this->assertSame([], $this->checker->check($build)['problems']);

        $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($this->rules->find($id), ['base_watt' => '61']));
        $this->assertCount(1, $this->checker->check($build)['problems']);
    }

    public function test_admin_can_create_a_rule_and_it_is_checked(): void
    {
        // CPU 지원 메모리 ↔ 메모리 규격 (첫 규칙 5개에는 없음): 7800X3D는 DDR5만 → DDR4 메모리는 문제
        $id = $this->catalog->create($this->adminId, 'option_match', [
            'left'    => (string) $this->attributeId('cpu.memory'),
            'right'   => (string) $this->attributeId('memory.type'),
            'suggest' => 'right',
            'enabled' => '1',
            'message' => 'CPU가 지원하지 않는 메모리 규격입니다.',
        ]);

        $result = $this->checker->check($this->build(['memory' => $this->product('DDR4-3200')]));

        $this->assertContains('CPU 지원 메모리 ↔ 메모리 규격', self::names($result['problems']));
        $logs = $this->logs('rule.create');
        $this->assertCount(1, $logs);
        $this->assertSame($id, (int) $logs[0]['target_id']);
        $after = json_decode($logs[0]['after_data'], true);
        $this->assertSame('CPU 지원 메모리', $after['left']);
        $this->assertSame('메모리 규격', $after['right']);
        $this->assertSame('메모리', $after['suggest']);
    }

    // ----- 저장 거부 -----

    /** @return array<string, string> 거부된 칸 => 이유 (아무것도 안 바뀌고 로그도 없어야 한다) */
    private function rejected(callable $save): array
    {
        $before = $this->rules->all();
        try {
            $save();
        } catch (ProductRejected $e) {
            $this->assertSame($before, $this->rules->all(), '거부되면 아무것도 안 바뀐다');
            $this->assertSame([], $this->logs('rule.create'));
            $this->assertSame([], $this->logs('rule.update'));

            return $e->errors;
        }
        $this->fail('저장이 거부되어야 합니다.');
    }

    public function test_option_rule_rejects_number_attributes_and_same_category(): void
    {
        $errors = $this->rejected(fn () => $this->catalog->create($this->adminId, 'option_match', [
            'left' => (string) $this->attributeId('gpu.length'), 'right' => (string) $this->attributeId('case.form_factor'),
            'suggest' => 'right', 'enabled' => '1', 'message' => '안내',
        ]));
        $this->assertArrayHasKey('left', $errors, '선택지 규칙에 숫자 항목');

        $errors = $this->rejected(fn () => $this->catalog->create($this->adminId, 'option_match', [
            'left' => (string) $this->attributeId('cpu.socket'), 'right' => (string) $this->attributeId('cpu.memory'),
            'suggest' => 'right', 'enabled' => '1', 'message' => '안내',
        ]));
        $this->assertArrayHasKey('right', $errors, '같은 카테고리끼리');
    }

    public function test_option_rule_rejects_attributes_without_a_common_option_name(): void
    {
        // 소켓(AM5…)과 메모리 규격(DDR4…)은 같은 이름의 선택지가 없어 항상 실패하는 규칙이 된다
        $errors = $this->rejected(fn () => $this->catalog->create($this->adminId, 'option_match', [
            'left' => (string) $this->attributeId('cpu.socket'), 'right' => (string) $this->attributeId('memory.type'),
            'suggest' => 'right', 'enabled' => '1', 'message' => '안내',
        ]));

        $this->assertArrayHasKey('right', $errors);
    }

    public function test_size_rule_rejects_option_attributes(): void
    {
        $id     = $this->ruleId('size_fit', 'gpu.length');
        $errors = $this->rejected(fn () => $this->catalog->update($this->adminId, $id, RuleCatalog::formValues(
            $this->rules->find($id),
            ['right' => (string) $this->attributeId('case.form_factor')],
        )));

        $this->assertArrayHasKey('right', $errors);
    }

    public function test_power_rule_rejects_out_of_range_values_and_bad_consumers(): void
    {
        $id   = $this->ruleId('power_capacity', 'psu.watt');
        $rule = $this->rules->find($id);

        foreach (['0.9', '3.01', '1.333', 'abc', ''] as $margin) {
            $errors = $this->rejected(fn () => $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($rule, ['margin' => $margin])));
            $this->assertArrayHasKey('margin', $errors, "여유율 {$margin}");
        }
        foreach (['-1', '1001', '1.5', ''] as $base) {
            $errors = $this->rejected(fn () => $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($rule, ['base_watt' => $base])));
            $this->assertArrayHasKey('base_watt', $errors, "기본 W {$base}");
        }
        foreach ([
            '소비 항목 0개'            => [],
            '소비 항목에 선택지 항목'   => [(string) $this->attributeId('gpu.chipset')],
            '파워 자신을 소비 항목으로' => [(string) $this->attributeId('psu.watt')],
        ] as $label => $consumers) {
            $errors = $this->rejected(fn () => $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($rule, ['consumers' => $consumers])));
            $this->assertArrayHasKey('consumers', $errors, $label);
        }
    }

    public function test_message_is_required_and_limited(): void
    {
        $id   = $this->ruleId('size_fit', 'gpu.length');
        $rule = $this->rules->find($id);

        $this->assertArrayHasKey('message', $this->rejected(fn () => $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($rule, ['message' => '  ']))));
        $this->assertArrayHasKey('message', $this->rejected(fn () => $this->catalog->update($this->adminId, $id, RuleCatalog::formValues($rule, ['message' => str_repeat('가', 201)]))));
    }

    public function test_unknown_kind_is_rejected(): void
    {
        $this->assertArrayHasKey('kind', $this->rejected(fn () => $this->catalog->create($this->adminId, 'cooler_height', ['message' => '안내'])));
    }
}
