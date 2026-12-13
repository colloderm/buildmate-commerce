<?php

namespace Tests\Services;

use App\Services\Perf\DemoDatabase;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * 외부 시연 전용 DB (7단계 Task 2, 리뷰 포인트 1·2). 구현보다 먼저 썼다.
 *
 * - 이름 검사: _demo로 끝나는 이름만. 개발·테스트·측정 DB는 절대 지우지 않는다
 * - 초기화 판단: 가장 최근 새벽 4시 뒤에 아직 초기화하지 않았으면 초기화 (PC가 꺼져 있던 날도 켜진 뒤 따라잡음)
 * - 바꿔 끼우기: _next에 다 만든 표를 RENAME TABLE 한 문장으로 옮긴다. 반쯤 만든 DB가 보이지 않고,
 *   표끼리의 외래 키도 새 자리에서 그대로 동작해야 한다
 *
 * 바꿔 끼우기 확인은 진짜 DB를 만들고 지운다. 이름은 buildmate_demo_phpunit(+_next, _old)만 쓴다
 * (docker/mysql/init/03-demo-db.sql의 buildmate\_demo% 권한 안. 진짜 시연 DB buildmate_demo와 겹치지 않음).
 */
final class DemoDatabaseTest extends CIUnitTestCase
{
    private const NAME = 'buildmate_demo_phpunit';

    private BaseConnection $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = db_connect();
        $this->dropAll();
    }

    protected function tearDown(): void
    {
        $this->dropAll();
        parent::tearDown();
    }

    private function dropAll(): void
    {
        foreach (['', '_next', '_old'] as $suffix) {
            $this->server->query('DROP DATABASE IF EXISTS `' . self::NAME . $suffix . '`');
        }
    }

    /** 시각 하나 (Asia/Seoul) */
    private function at(string $time): int
    {
        return strtotime($time);
    }

    /** $database에 부모·자식 표(외래 키)와 migrations 표를 만들고 부모 줄을 넣는다 */
    private function makeDatabase(string $database, array $parentIds, bool $withMigrations = true): void
    {
        $this->server->query("CREATE DATABASE `{$database}`");
        $this->server->query("CREATE TABLE `{$database}`.parents (id INT PRIMARY KEY)");
        $this->server->query("CREATE TABLE `{$database}`.children (id INT PRIMARY KEY, parent_id INT NOT NULL,
            FOREIGN KEY (parent_id) REFERENCES parents (id))");
        if ($withMigrations) {
            $this->server->query("CREATE TABLE `{$database}`.migrations (id INT PRIMARY KEY, time INT NOT NULL)");
            $this->server->query("INSERT INTO `{$database}`.migrations VALUES (1, ?)", [$this->at('2026-12-11 04:05:00')]);
        }
        foreach ($parentIds as $id) {
            $this->server->query("INSERT INTO `{$database}`.parents VALUES (?)", [$id]);
        }
    }

    private function tables(string $database): array
    {
        return array_column($this->server->query('SELECT table_name AS t FROM information_schema.tables
            WHERE table_schema = ? ORDER BY table_name', [$database])->getResultArray(), 't');
    }

    private function databaseExists(string $database): bool
    {
        return $this->server->query('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?', [$database])->getRow() !== null;
    }

    public function test_only_demo_database_names_are_allowed(): void
    {
        $this->assertNull(DemoDatabase::nameError('buildmate_demo'));
        $this->assertNull(DemoDatabase::nameError(self::NAME . '_demo'));

        foreach (['buildmate', 'buildmate_test', 'buildmate_perf', getenv('DB_NAME'), getenv('DB_TEST_NAME'), '', '_demo',
            'buildmate_demo_next', 'buildmate_demo_old', 'Buildmate_demo', 'buildmate_demo; DROP DATABASE buildmate', 'buildmate-demo'] as $name) {
            $this->assertNotNull(DemoDatabase::nameError((string) $name), "거부해야 함: {$name}");
        }
    }

    public function test_reset_is_needed_once_after_each_4am(): void
    {
        // 한 번도 안 만듦 → 바로
        $this->assertTrue(DemoDatabase::needsReset(null, $this->at('2026-12-11 15:00:00')));

        // 오늘 4시 뒤에 이미 함 → 오늘은 더 안 함
        $this->assertFalse(DemoDatabase::needsReset($this->at('2026-12-11 04:00:00'), $this->at('2026-12-11 23:59:59')));
        // 어제 4시 뒤에 함, 지금 오늘 새벽 3시 59분 → 아직 4시 전이라 안 함
        $this->assertFalse(DemoDatabase::needsReset($this->at('2026-12-10 04:30:00'), $this->at('2026-12-11 03:59:59')));
        // 어제 4시 뒤에 함, 지금 오늘 4시 → 함
        $this->assertTrue(DemoDatabase::needsReset($this->at('2026-12-10 04:30:00'), $this->at('2026-12-11 04:00:00')));
        // 오늘 새벽 3시에 손으로 했어도 4시가 지나면 한 번 더 (매일 4시 기준)
        $this->assertTrue(DemoDatabase::needsReset($this->at('2026-12-11 03:00:00'), $this->at('2026-12-11 05:00:00')));
        // PC가 이틀 꺼져 있었음, 켠 시각이 새벽 2시 → 어제 4시보다 앞이라 함
        $this->assertTrue(DemoDatabase::needsReset($this->at('2026-12-09 05:00:00'), $this->at('2026-12-11 02:00:00')));
    }

    public function test_last_reset_is_read_from_migrations_or_null(): void
    {
        $this->assertNull(DemoDatabase::lastReset($this->server, self::NAME));   // DB 없음

        $this->server->query('CREATE DATABASE `' . self::NAME . '`');
        $this->assertNull(DemoDatabase::lastReset($this->server, self::NAME));   // 표 없음

        $this->server->query('DROP DATABASE `' . self::NAME . '`');
        $this->makeDatabase(self::NAME, [1]);
        $this->assertSame($this->at('2026-12-11 04:05:00'), DemoDatabase::lastReset($this->server, self::NAME));
    }

    public function test_swap_replaces_all_tables_at_once_and_keeps_foreign_keys(): void
    {
        $this->makeDatabase(self::NAME, [1, 2]);
        $this->server->query('CREATE TABLE `' . self::NAME . '`.stale (id INT)');   // 새 DB에는 없는 표 → 사라져야 함
        $this->makeDatabase(self::NAME . '_next', [10, 20, 30]);

        DemoDatabase::swap($this->server, self::NAME);

        $this->assertSame(['children', 'migrations', 'parents'], $this->tables(self::NAME));
        $this->assertSame(['10', '20', '30'], array_column($this->server->query('SELECT id FROM `' . self::NAME . '`.parents ORDER BY id')->getResultArray(), 'id'));
        $this->assertFalse($this->databaseExists(self::NAME . '_next'));
        $this->assertFalse($this->databaseExists(self::NAME . '_old'));

        // 외래 키가 새 자리의 부모 표를 가리키고 실제로 막는다
        $fk = $this->server->query('SELECT unique_constraint_schema AS s, referenced_table_name AS t
            FROM information_schema.referential_constraints WHERE constraint_schema = ?', [self::NAME])->getRowArray();
        $this->assertSame(['s' => self::NAME, 't' => 'parents'], $fk);
        $this->server->query('INSERT INTO `' . self::NAME . '`.children VALUES (1, 10)');
        $this->expectException(\Throwable::class);
        $this->server->query('INSERT INTO `' . self::NAME . '`.children VALUES (2, 1)');   // 옛 부모 번호 → 거부
    }

    public function test_swap_works_when_there_is_no_demo_database_yet(): void
    {
        $this->makeDatabase(self::NAME . '_next', [5]);

        DemoDatabase::swap($this->server, self::NAME);

        $this->assertSame(['children', 'migrations', 'parents'], $this->tables(self::NAME));
        $this->assertFalse($this->databaseExists(self::NAME . '_next'));
    }

    /**
     * 사용자 요청(2026-12-13): 시연 주소에서도 대표 계정으로 로그인할 수 있게, 다시 만들 때 개발 DB의 활성 대표 계정을 복사한다.
     * 비밀번호 해시는 그대로(같은 비밀번호), 꺼진 대표·다른 역할은 복사하지 않고, 이미 있는 이메일은 건너뛴다.
     * 여기서는 _old를 "개발 DB" 자리로 쓴다(권한 buildmate\_demo% 안)
     */
    public function test_copy_owners_brings_active_owner_accounts_with_same_password_hash(): void
    {
        $from = self::NAME . '_old';
        foreach ([$from, self::NAME] as $database) {
            $this->server->query("CREATE DATABASE `{$database}`");
            $this->server->query("CREATE TABLE `{$database}`.admins (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE, name VARCHAR(50) NOT NULL, password_hash VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1, last_login_at DATETIME NULL,
                created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)");
        }
        $insert = "INSERT INTO `%s`.admins (email, name, password_hash, role, is_active, last_login_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, '2026-12-12 10:00:00', '2026-12-01 00:00:00', '2026-12-01 00:00:00')";
        foreach ([['owner@x.test', '대표', 'hash-owner', 'owner', 1], ['off@x.test', '꺼진 대표', 'hash-off', 'owner', 0],
            ['op@x.test', '운영자', 'hash-op', 'operator', 1], ['trial@x.test', '개발 쪽 체험', 'hash-dev', 'owner', 1]] as $row) {
            $this->server->query(sprintf($insert, $from), $row);
        }
        $this->server->query(sprintf($insert, self::NAME), ['trial@x.test', '체험', 'hash-demo', 'viewer', 1]);

        $this->assertSame(1, DemoDatabase::copyOwners($this->server, $from, self::NAME));

        $rows = $this->server->query('SELECT email, password_hash, role, is_active, last_login_at FROM `' . self::NAME . '`.admins ORDER BY email')->getResultArray();
        $this->assertSame([
            ['email' => 'owner@x.test', 'password_hash' => 'hash-owner', 'role' => 'owner', 'is_active' => '1', 'last_login_at' => null],
            ['email' => 'trial@x.test', 'password_hash' => 'hash-demo', 'role' => 'viewer', 'is_active' => '1', 'last_login_at' => '2026-12-12 10:00:00'],
        ], $rows);
    }

    /** 복사할 곳이 개발·테스트 DB면 거부한다 (거꾸로 넣는 실수 방지) */
    public function test_copy_owners_refuses_protected_target(): void
    {
        $this->expectException(RuntimeException::class);
        DemoDatabase::copyOwners($this->server, self::NAME, (string) getenv('DB_NAME'));
    }

    /** 만들다 만 _next(마이그레이션 표 없음)는 바꿔 끼우지 않는다. 지금 시연 DB는 그대로 */
    public function test_swap_refuses_unfinished_next_database(): void
    {
        $this->makeDatabase(self::NAME, [1]);
        $this->makeDatabase(self::NAME . '_next', [10], false);

        try {
            DemoDatabase::swap($this->server, self::NAME);
            $this->fail('반쯤 만든 DB를 바꿔 끼움');
        } catch (RuntimeException) {
        }

        $this->assertSame(['1'], array_column($this->server->query('SELECT id FROM `' . self::NAME . '`.parents')->getResultArray(), 'id'));
    }
}
