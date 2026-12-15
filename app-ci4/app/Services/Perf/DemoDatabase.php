<?php

namespace App\Services\Perf;

use App\Commands\PerfGenerate;
use App\Database\Seeds\DealSeeder;
use App\Database\Seeds\DemoAdminSeeder;
use App\Database\Seeds\DemoMemberSeeder;
use App\Database\Seeds\PriceHistorySeeder;
use App\Database\Seeds\QuestionSeeder;
use App\Services\BestSellers;
use App\Services\Stats;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Seeder;
use Config\Database;
use DateTimeImmutable;
use RuntimeException;

/**
 * 외부 시연 전용 DB (7단계 Task 2). 시연 문(nginx 8081)만 이 DB를 쓴다. 개발 문(8080)은 개발 DB 그대로.
 *
 * 왜 따로 두나: 체험하는 사람이 주문·리뷰를 남기면 개발 DB가 바뀌어 검증 스크립트·이관 비교 기준이 흔들리고,
 * 한 번 바뀐 데이터는 돌아오지 않는다. 시연 DB는 매일 새벽 4시 기준으로 처음 상태로 다시 만든다.
 *
 * 다시 만드는 방법 (reset):
 * 1) {이름}_next를 새로 만든다: 마이그레이션 → 카탈로그·스펙·규칙·특가 시더 → 체험 계정 2개(데모 회원, 조회 전용 관리자)
 *    → 개발 DB의 활성 대표 관리자 계정 복사(copyOwners, 2026-12-13 사용자 요청)
 *    → 6단계 생성기로 지난 1년 시뮬레이션 주문·이벤트(작은 규모) → 일별 집계 → 오늘 0시~지금 데이터
 * 2) 다 만든 뒤에야 RENAME TABLE 한 문장으로 {이름}의 표와 바꿔 끼운다(swap). 한 문장이라 전부 바뀌거나 하나도 안 바뀐다
 *    → 방문자는 이전 DB 아니면 새 DB만 본다. 만드는 도중 실패하면 시연 DB는 그대로
 *
 * 언제 다시 만드나: 마지막으로 만든 시각(migrations 표의 time = 마이그레이션을 돌린 시각) < 가장 최근 새벽 4시.
 * 예약 실행이 매시 확인하므로, 새벽 4시에 PC가 꺼져 있었어도 켜진 뒤 처음 정각에 다시 만든다.
 */
final class DemoDatabase
{
    public const NAME = 'buildmate_demo';

    /** 생성기 시드. 날짜(until)가 매일 바뀌므로 데이터는 날마다 하루씩 밀리지만 모양은 같다 */
    public const SEED = 20261211;

    /** 매일 이 시각(시)이 지나면 다시 만든다. 방문이 가장 적은 새벽 */
    public const RESET_HOUR = 4;

    /**
     * 시연 규모 (시뮬레이션). 대시보드 차트가 그럴듯하게 보일 만큼, 다시 만드는 데 몇 분 안 걸리게.
     * 상품은 적게: 방문자가 보는 상품 목록에 생성 상품이 수천 개 깔리지 않게 (시더 샘플 39개 + 생성)
     */
    public const COUNTS = ['members' => 2000, 'products' => 200, 'orders' => 20000, 'builds' => 1000, 'days' => 365, 'event_days' => 30];

    /** demo:refresh가 받는 이름인지. 문제가 있으면 이유, 괜찮으면 null. 통과한 이름만 DROP/CREATE 문에 들어간다 */
    public static function nameError(string $name): ?string
    {
        if (preg_match('/^[a-z][a-z0-9_]*_demo$/', $name) !== 1) {
            return "시연 DB 이름은 영문 소문자로 시작하고 _demo로 끝나야 합니다: {$name}";
        }

        return self::protectedError($name);
    }

    /** 가장 최근 새벽 4시보다 앞에 만들었으면(또는 없으면) 다시 만든다 */
    public static function needsReset(?int $lastReset, int $now): bool
    {
        $boundary = strtotime(sprintf('today %02d:00', self::RESET_HOUR), $now);
        if ($now < $boundary) {
            $boundary = strtotime('-1 day', $boundary);   // 아직 오늘 4시 전 → 어제 4시가 기준
        }

        return $lastReset === null || $lastReset < $boundary;
    }

    /** 마지막으로 다시 만든 시각(유닉스 초). DB나 migrations 표가 없으면 null */
    public static function lastReset(BaseConnection $server, string $name): ?int
    {
        self::guard($name);
        $exists = $server->query('SELECT 1 FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
            [$name, 'migrations'])->getRow();
        if ($exists === null) {
            return null;
        }
        $time = $server->query("SELECT MAX(time) AS t FROM `{$name}`.migrations")->getRow()->t;

        return $time === null ? null : (int) $time;
    }

    /**
     * {이름}_next의 표를 {이름}으로 한꺼번에 옮긴다. 원래 있던 표는 {이름}_old로 옮겨 DB째 지운다.
     * RENAME TABLE은 여러 표를 한 문장에서 옮기면 전부 되거나 하나도 안 된다. 외래 키는 같이 옮긴 표를 따라간다.
     * _next에 migrations 표가 없으면(만들다 멈춤) 아무것도 바꾸지 않고 거부한다.
     */
    public static function swap(BaseConnection $server, string $name): void
    {
        self::guard($name);
        $next = "{$name}_next";
        $old  = "{$name}_old";
        $nextTables = self::tables($server, $next);
        if (! in_array('migrations', $nextTables, true)) {
            throw new RuntimeException("{$next}가 다 만들어지지 않아 바꿔 끼우지 않았습니다 (migrations 표 없음).");
        }

        $server->query("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
        $server->query("DROP DATABASE IF EXISTS `{$old}`");
        $server->query("CREATE DATABASE `{$old}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
        $moves = [];
        foreach (self::tables($server, $name) as $table) {
            $moves[] = "`{$name}`.`{$table}` TO `{$old}`.`{$table}`";
        }
        foreach ($nextTables as $table) {
            $moves[] = "`{$next}`.`{$table}` TO `{$name}`.`{$table}`";
        }
        $server->query('RENAME TABLE ' . implode(', ', $moves));
        $server->query("DROP DATABASE `{$old}`");
        $server->query("DROP DATABASE `{$next}`");
    }

    /**
     * 시연 DB를 처음부터 다시 만든다 (위 클래스 설명 1·2). 돌려주는 값: 표 => 생성기가 만든 줄 수.
     * 실패하면 만들던 {이름}_next를 지우고 예외를 그대로 올린다 (시연 DB는 그대로).
     */
    public static function reset(BaseConnection $server, string $name, int $now): array
    {
        $error = self::nameError($name);
        if ($error !== null) {
            throw new RuntimeException($error);
        }
        $next = "{$name}_next";
        try {
            $db     = PerfGenerate::prepare($server, $next);
            $seeder = new Seeder(config(Database::class), $db);
            $seeder->setSilent(true);
            foreach ([DealSeeder::class, DemoMemberSeeder::class, DemoAdminSeeder::class] as $class) {
                $seeder->call($class);
            }
            self::copyOwners($server, (string) getenv('DB_NAME'), $next);
            $written = (new DataGenerator($db))->run(self::SEED, date('Y-m-d 00:00:00', $now), self::COUNTS);
            $seeder->call(PriceHistorySeeder::class);   // 8단계 Task 2: 생성 상품까지 시뮬레이션 가격 이력 (상세 가격 그래프)
            $seeder->call(QuestionSeeder::class);       // 8단계 Task 3: 생성 주문의 구매자 이름으로 시뮬레이션 상품 Q&A (답변자 = 위에서 복사한 대표)
            // 집계는 어제까지, 오늘은 원본에서 읽는다(6단계 Task 3). 오늘 데이터는 집계 뒤에 더한다
            (new Stats($db))->rollup(new DateTimeImmutable(date('Y-m-d H:i:s', $now)));
            (new BestSellers($db))->refresh(new DateTimeImmutable(date('Y-m-d H:i:s', $now)));   // 12단계 Task 1: 메인 베스트 순위
            foreach ((new DataGenerator($db))->today(self::SEED, $now) as $table => $count) {
                $written[$table] = ($written[$table] ?? 0) + $count;
            }
            $db->close();
            self::swap($server, $name);
        } catch (\Throwable $e) {
            $server->query("DROP DATABASE IF EXISTS `{$next}`");
            throw $e;
        }
        // 대시보드 미사용 적립금은 10분 캐시(키에 DB 이름, Stats::pointsCached). 옛 DB 숫자가 남지 않게 지운다
        cache()->delete('stats_points_' . $name);

        return $written;
    }

    /**
     * $from(개발 DB)의 활성 대표(owner) 계정을 $to에 복사한다. 돌려주는 값: 복사한 수.
     * 사용자 요청(2026-12-13): 시연 주소에서도 개발 화면과 같은 대표 계정·비밀번호로 로그인하게. 비밀번호는 해시만 옮긴다.
     * 이미 있는 이메일(체험 계정 등)은 건너뛴다. 마지막 로그인 시각은 시연 DB의 기록이 아니므로 비운다.
     * 공개 주소에 대표 권한이 생기지만, 바뀌는 것은 시연 DB뿐이고 매일 다시 만든다.
     */
    public static function copyOwners(BaseConnection $server, string $from, string $to): int
    {
        self::guard($to);
        if (preg_match('/^[a-z][a-z0-9_]*$/', $from) !== 1 || $from === $to) {
            throw new RuntimeException("복사해 올 DB 이름이 맞지 않습니다: {$from}");
        }
        $server->query("INSERT IGNORE INTO `{$to}`.admins (email, name, password_hash, role, is_active, created_at, updated_at)
            SELECT email, name, password_hash, role, is_active, created_at, updated_at FROM `{$from}`.admins
            WHERE role = 'owner' AND is_active = 1 ORDER BY id");

        return $server->affectedRows();
    }

    /** $name 안의 표 이름 (information_schema에서 읽은 글자도 문장에 들어가므로 모양을 확인한다) */
    private static function tables(BaseConnection $server, string $name): array
    {
        $tables = array_column($server->query("SELECT table_name AS t FROM information_schema.tables
            WHERE table_schema = ? AND table_type = 'BASE TABLE'", [$name])->getResultArray(), 't');
        foreach ($tables as $table) {
            if (preg_match('/^[a-z0-9_]+$/', $table) !== 1) {
                throw new RuntimeException("예상하지 못한 표 이름: {$name}.{$table}");
            }
        }

        return $tables;
    }

    /** 문장에 그대로 들어갈 DB 이름의 최소 조건 (swap·lastReset은 테스트용 이름도 받으므로 _demo 규칙과 따로 둔다) */
    private static function guard(string $name): void
    {
        $error = preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1 ? "DB 이름 모양이 아닙니다: {$name}" : self::protectedError($name);
        if ($error !== null) {
            throw new RuntimeException($error);
        }
    }

    /** 개발·테스트 DB는 어떤 경우에도 지우거나 바꿔 끼우지 않는다 */
    private static function protectedError(string $name): ?string
    {
        foreach (['', '_next', '_old'] as $suffix) {
            if (in_array($name . $suffix, [getenv('DB_NAME'), getenv('DB_TEST_NAME')], true)) {
                return "개발·테스트 DB는 지울 수 없습니다: {$name}";
            }
        }

        return null;
    }
}
