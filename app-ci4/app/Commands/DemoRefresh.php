<?php

namespace App\Commands;

use App\Services\Perf\DataGenerator;
use App\Services\Perf\DemoDatabase;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;

/**
 * 외부 시연 DB를 최신으로 (7단계 Task 2). 예약 실행이 매시 정각에 부른다 (docker/scheduler/crontab).
 *
 * 실행: php spark demo:refresh [--db buildmate_demo] [--reset]   (옵션은 띄어 쓴다)
 * - 가장 최근 새벽 4시 뒤에 아직 다시 만들지 않았으면(또는 --reset) 시연 DB를 처음부터 다시 만든다 (DemoDatabase::reset)
 * - 아니면 오늘 0시~지금의 시뮬레이션 주문·이벤트만 더한다 (perf:today와 같은 생성기, 몇 번 돌려도 중복 없음)
 *
 * 겹쳐 돌지 않게: MySQL 이름 잠금(GET_LOCK)을 잡는다. 예약 실행과 손으로 돌린 명령이 겹치면 뒤의 것은 그냥 끝난다
 * (supercronic은 같은 예약 작업끼리만 막아 준다).
 */
class DemoRefresh extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'demo:refresh';
    protected $description = '외부 시연 DB를 매일 처음 상태로 다시 만들고, 그 사이에는 오늘 시뮬레이션 데이터를 더합니다.';
    protected $usage       = 'demo:refresh [--db buildmate_demo] [--reset]';
    protected $options     = [
        '--db'    => '시연 DB 이름 (_demo로 끝나야 함, 기본 buildmate_demo)',
        '--reset' => '시각과 상관없이 지금 다시 만들기',
    ];

    public function run(array $params)
    {
        $options = CLI::getOptions();
        $name    = (string) (CLI::getOption('db') ?? DemoDatabase::NAME);
        $error   = PerfGenerate::optionError($options) ?? DemoDatabase::nameError($name);
        if ($error !== null) {
            CLI::error($error);

            return EXIT_ERROR;
        }

        $server = db_connect();
        if ((int) $server->query('SELECT GET_LOCK(?, 0) AS ok', ["demo_refresh_{$name}"])->getRow()->ok !== 1) {
            CLI::write("{$name}: 다른 demo:refresh가 돌고 있어 이번에는 건너뜁니다.");

            return EXIT_SUCCESS;
        }

        $started = microtime(true);
        $now     = time();
        try {
            if (array_key_exists('reset', $options) || DemoDatabase::needsReset(DemoDatabase::lastReset($server, $name), $now)) {
                $written = DemoDatabase::reset($server, $name, $now);
                $action  = '다시 만듦';
            } else {
                $db      = Database::connect(['database' => $name] + config(Database::class)->default, false);
                $written = (new DataGenerator($db))->today(DemoDatabase::SEED, $now);
                $action  = '오늘 데이터 더함';
            }
        } catch (\Throwable $e) {
            CLI::error("{$name}: " . $e->getMessage());

            return EXIT_ERROR;
        } finally {
            $server->query('SELECT RELEASE_LOCK(?)', ["demo_refresh_{$name}"]);
        }

        $rows = [];
        foreach ($written as $table => $count) {
            $rows[] = [$table, number_format($count)];
        }
        if ($rows !== []) {
            CLI::table($rows, ['표', '넣은 줄']);
        }
        CLI::write(sprintf('%s: %s · %.1f초', $name, $action, microtime(true) - $started));

        return EXIT_SUCCESS;
    }
}
