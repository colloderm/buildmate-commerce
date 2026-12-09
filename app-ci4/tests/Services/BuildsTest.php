<?php

namespace Tests\Services;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Services\BuildRejected;
use App\Services\Builds;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 견적 저장·공유 (5단계 Task 10). 구현보다 먼저 썼다. 화면은 Tests\Feature\BuilderSavedTest.
 *
 * 여기서 보는 것:
 * - 저장은 주소 읽기와 같은 규칙으로 다시 읽은 부품만 (숨김·이상한 값은 빠짐), 부품이 하나도 없으면 거부
 * - 이름: 앞뒤 공백 정리, 비우면 "내 견적 12월 9일", 50자 넘으면 거부
 * - 회원당 50개 한도
 * - 공유 토큰: 22자 영문·숫자, 형식이 틀리거나 없는 토큰은 null (번호로는 찾지 않는다)
 * - 삭제는 내 견적만 (남의 견적은 false, 그대로 남음)
 */
final class BuildsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;
    private Builds $builds;
    private int $me;
    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);

        $this->database = db_connect();
        $this->builds   = Services::builds(false);
        $this->me       = $this->member('me@test.local');
        $this->other    = $this->member('other@test.local');
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    // ----- 도우미 -----

    private function member(string $email): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert(['email' => $email, 'password_hash' => 'x', 'name' => '회원', 'created_at' => $now, 'updated_at' => $now]);

        return (int) $this->database->insertID();
    }

    private function product(string $name): int
    {
        return (int) $this->database->table('products')->select('id')->like('name', $name, 'after')->get()->getRow()->id;
    }

    /** 폼에서 오는 모양(글자) */
    private function parts(): array
    {
        return ['cpu' => (string) $this->product('코어 i5-14400F'), 'mainboard' => (string) $this->product('PRIME Z790-P D5')];
    }

    private function rejected(callable $call): BuildRejected
    {
        try {
            $call();
        } catch (BuildRejected $e) {
            return $e;
        }
        $this->fail('BuildRejected가 나와야 함');
    }

    // ----- 저장 -----

    public function test_save_keeps_only_parts_the_builder_accepts(): void
    {
        $query = $this->parts() + ['psu' => (string) $this->product('MAXWELL PRO 600W'), 'gpu' => 'abc', 'foo' => '1'];
        $saved = $this->builds->save($this->me, '  게임용 견적  ', $query);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{22}$/', $saved['token']);
        $build = $this->builds->byToken($saved['token']);
        $this->assertSame('게임용 견적', $build['name']);
        $this->assertSame($this->me, $build['member_id']);
        $this->assertSame(array_map('intval', $this->parts()), $build['query'], '숨김 파워·글자·모르는 칸은 저장하지 않음, 칸 순서는 견적 칸 순서');
    }

    public function test_empty_name_gets_a_dated_default_and_long_name_is_rejected(): void
    {
        $saved = $this->builds->save($this->me, '', $this->parts());
        $this->assertSame('내 견적 ' . date('n월 j일'), $this->builds->byToken($saved['token'])['name']);

        $e = $this->rejected(fn () => $this->builds->save($this->me, str_repeat('가', 51), $this->parts()));
        $this->assertSame('name', $e->reason);
        $this->assertSame(50, mb_strlen($this->builds->save($this->me, str_repeat('가', 50), $this->parts())['name']));
    }

    public function test_build_without_parts_is_rejected(): void
    {
        $e = $this->rejected(fn () => $this->builds->save($this->me, '빈 견적', ['psu' => (string) $this->product('MAXWELL PRO 600W')]));

        $this->assertSame('parts', $e->reason);
        $this->assertSame(0, $this->database->table('builds')->countAllResults());
    }

    public function test_member_can_keep_fifty_builds(): void
    {
        for ($i = 1; $i < Builds::MAX_PER_MEMBER; $i++) {
            $this->builds->save($this->me, "견적 {$i}", $this->parts());
        }
        $this->builds->save($this->me, '50번째', $this->parts());

        $e = $this->rejected(fn () => $this->builds->save($this->me, '51번째', $this->parts()));
        $this->assertSame('limit', $e->reason);
        $this->assertSame(50, $this->database->table('builds')->where('member_id', $this->me)->countAllResults());
        $this->builds->save($this->other, '다른 회원은 따로 셈', $this->parts());
    }

    // ----- 찾기·목록·삭제 -----

    public function test_token_must_match_exactly(): void
    {
        $saved = $this->builds->save($this->me, '견적', $this->parts());

        $this->assertNull($this->builds->byToken(strtolower($saved['token']) === $saved['token'] ? strtoupper($saved['token']) : strtolower($saved['token'])));
        $this->assertNull($this->builds->byToken((string) $saved['id']), '번호로는 찾지 않는다');
        $this->assertNull($this->builds->byToken($saved['token'] . 'x'));
        $this->assertNull($this->builds->byToken(str_repeat('A', 22)));
        $this->assertNotSame($saved['token'], $this->builds->save($this->me, '견적 2', $this->parts())['token']);
    }

    public function test_list_shows_my_builds_newest_first(): void
    {
        $this->builds->save($this->me, '첫 견적', $this->parts());
        $this->builds->save($this->other, '남의 견적', $this->parts());
        $this->builds->save($this->me, '둘째 견적', $this->parts());

        $this->assertSame(['둘째 견적', '첫 견적'], array_column($this->builds->forMember($this->me), 'name'));
        $this->assertSame(array_map('intval', $this->parts()), $this->builds->forMember($this->me)[0]['query']);
        $this->assertSame(3, $this->builds->count());
    }

    public function test_only_the_owner_can_delete(): void
    {
        $mine   = $this->builds->save($this->me, '내 견적', $this->parts());
        $theirs = $this->builds->save($this->other, '남의 견적', $this->parts());

        $this->assertFalse($this->builds->delete($this->me, $theirs['id']));
        $this->assertNotNull($this->builds->byToken($theirs['token']));

        $this->assertTrue($this->builds->delete($this->me, $mine['id']));
        $this->assertNull($this->builds->byToken($mine['token']));
        $this->assertSame(0, $this->database->table('build_items')->where('build_id', $mine['id'])->countAllResults(), '부품 줄도 함께');
    }
}
