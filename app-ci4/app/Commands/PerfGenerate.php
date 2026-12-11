<?php

namespace App\Commands;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use App\Services\Perf\DataGenerator;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Database\Seeder;
use Config\Database;

/**
 * 성능 측정 전용 DB에 시뮬레이션 데이터를 만든다 (6단계 Task 2, 설계 9.4).
 *
 * 실행: php spark perf:generate [--db buildmate_perf] [--seed 20261209] [--orders 1000000] [--until 2026-12-10]
 *       (CI4 옵션은 띄어 쓴다. --orders=10000처럼 붙여 쓰면 옵션으로 읽히지 않아 기본값이 쓰인다)
 *       (같은 db·seed·orders·until이면 같은 데이터. until을 비우면 오늘 0시 = 어제까지의 데이터)
 *
 * 하는 일: 그 DB를 지우고 새로 만든다 → 마이그레이션 → 카테고리·스펙·규칙 시더 → DataGenerator → 표별 건수·크기·걸린 시간.
 * 규모: 주문 N건, 회원 N/10, 상품 N/20(+ 시더 샘플 39), 저장 견적 N/20, 주문 2년, 이벤트 최근 90일.
 *
 * 안전: DB를 통째로 지우므로 이름이 _perf로 끝나야 하고, 개발·테스트 DB 이름(.env의 DB_NAME·DB_TEST_NAME)이면 거부한다.
 * 측정 DB는 nginx 측정 문(http://127.0.0.1:8082)이 쓴다. 개발(8080)·시연(8081)·테스트 DB는 그대로.
 */
class PerfGenerate extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'perf:generate';
    protected $description = '성능 측정 전용 DB를 지우고 시뮬레이션 대량 데이터를 만듭니다.';
    protected $options     = [
        '--db'     => '측정 DB 이름 (_perf로 끝나야 함, 기본 buildmate_perf)',
        '--seed'   => '난수 시드 (기본 20261209)',
        '--orders' => '주문 수 (기본 1000000)',
        '--until'  => '이 날 0시 직전까지 만든다 (Y-m-d, 기본 오늘)',
    ];

    /**
     * 지워도 되는 측정 DB 이름인지. 문제가 있으면 이유, 괜찮으면 null.
     * 이 검사를 통과한 이름만 DROP/CREATE DATABASE 문에 들어간다 (DB 이름은 바인딩할 수 없어서 글자를 이 규칙으로 제한)
     */
    public static function databaseError(string $name): ?string
    {
        if (preg_match('/^[a-z][a-z0-9_]*_perf$/', $name) !== 1) {
            return "측정 DB 이름은 영문 소문자로 시작하고 _perf로 끝나야 합니다: {$name}";
        }
        if (in_array($name, [getenv('DB_NAME'), getenv('DB_TEST_NAME')], true)) {
            return "개발·테스트 DB는 지울 수 없습니다: {$name}";
        }

        return null;
    }

    /**
     * --orders=10000처럼 붙여 쓴 옵션은 CI4가 이름 "orders=10000"으로 읽어 무시하고 기본값(100만 건, 2시간)으로 돈다.
     * 그런 옵션이 있으면 이유, 없으면 null (6단계 Task 2에서 1만 건 시험이 100만 건으로 돈 일)
     */
    public static function optionError(array $options): ?string
    {
        foreach (array_keys($options) as $option) {
            if (str_contains((string) $option, '=')) {
                return "옵션은 띄어 써 주세요: --{$option} → --" . str_replace('=', ' ', (string) $option);
            }
        }

        return null;
    }

    /**
     * 빈 DB를 새로 만든다: 지우고 → 만들고 → 마이그레이션 → 카테고리·스펙·규칙 시더. 그 DB에 붙은 연결을 돌려준다.
     * 측정 DB(perf:generate)와 시연 DB(demo:refresh, 7단계 Task 2)가 같이 쓴다.
     *
     * $name은 부르는 쪽이 이름 검사(databaseError·DemoDatabase::nameError)를 통과시킨 것만 넘긴다
     * (DB 이름은 바인딩할 수 없어 문장에 그대로 들어가고, 이 DB를 통째로 지우므로).
     * $server의 DB 사용자에게 그 DB 권한이 있어야 한다 (docker/mysql/init).
     */
    public static function prepare(BaseConnection $server, string $name): BaseConnection
    {
        $server->query("DROP DATABASE IF EXISTS `{$name}`");
        $server->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
        $db = Database::connect(['database' => $name] + config(Database::class)->default, false);

        (new MigrationRunner(config('Migrations'), $db))->setNamespace('App')->latest();
        $seeder = new Seeder(config(Database::class), $db);
        $seeder->setSilent(true);
        foreach ([CatalogSeeder::class, SpecSeeder::class, RuleSeeder::class] as $class) {
            $seeder->call($class);
        }

        return $db;
    }

    public function run(array $params)
    {
        $name   = (string) (CLI::getOption('db') ?? 'buildmate_perf');
        $seed   = (int) (CLI::getOption('seed') ?? 20261209);
        $orders = (int) (CLI::getOption('orders') ?? 1_000_000);
        $until  = (string) (CLI::getOption('until') ?? date('Y-m-d'));

        $error = self::optionError(CLI::getOptions())
            ?? self::databaseError($name)
            ?? ($orders < 100 ? "주문 수는 100 이상이어야 합니다: {$orders}" : null)
            ?? (date_create_immutable_from_format('!Y-m-d', $until) === false ? "--until은 Y-m-d 형식이어야 합니다: {$until}" : null);
        if ($error !== null) {
            CLI::error($error);

            return EXIT_ERROR;
        }

        // 회원별 적립금 묶음·이벤트 기간 주문을 메모리에 들고 다닌다 (주문 100만 건에서 수백 MB). 이 명령에서만 올린다
        ini_set('memory_limit', '2G');
        $started = microtime(true);

        $perf = self::prepare(db_connect(), $name);   // 개발 DB 연결로 측정 DB를 지우고 만든다
        CLI::write(sprintf('준비 끝 (%.1f초): %s 새로 만듦, 마이그레이션·시더 실행', microtime(true) - $started, $name));

        $written = (new DataGenerator($perf))->run($seed, "{$until} 00:00:00", [
            'members' => intdiv($orders, 10), 'products' => intdiv($orders, 20), 'orders' => $orders,
            'builds' => intdiv($orders, 20), 'days' => 730, 'event_days' => 90,
        ]);

        $sizes = [];
        foreach ($perf->query('SELECT table_name AS t, ROUND((data_length + index_length) / 1048576) AS mb
            FROM information_schema.tables WHERE table_schema = ?', [$name])->getResultArray() as $row) {
            $sizes[$row['t']] = (int) $row['mb'];
        }
        $rows = [];
        foreach ($written as $table => $count) {
            $rows[] = [$table, number_format($count), ($sizes[$table] ?? 0) . ' MB'];
        }
        CLI::table($rows, ['표', '만든 줄', '크기(추정)']);
        CLI::write(sprintf('시드 %d · 주문 %s건 · %s 0시 직전까지 · DB 전체 %s MB · 걸린 시간 %.1f분',
            $seed, number_format($orders), $until, number_format(array_sum($sizes)), (microtime(true) - $started) / 60));

        return EXIT_SUCCESS;
    }
}
