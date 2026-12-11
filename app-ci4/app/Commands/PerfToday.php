<?php

namespace App\Commands;

use App\Services\Perf\DataGenerator;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;
use RuntimeException;

/**
 * 측정 DB에 "오늘 0시 ~ 지금"의 시뮬레이션 주문·결제·이벤트를 더한다 (6단계 Task 8).
 *
 * 실행: php spark perf:today [--db buildmate_perf] [--seed 20261209]   (옵션은 띄어 쓴다)
 * 왜: perf:generate는 어제까지만 만들어 대시보드의 "오늘 매출·퍼널"이 비어 보인다.
 *     배포 사이트(7단계)는 매일 초기화 뒤, 그리고 낮 동안 몇 번 이 명령을 돌린다.
 * 여러 번 돌려도 안전: 그날 시각표는 시드 + 날짜로 고정이고 이미 넣은 주문 뒤의 것만 넣는다 (DataGenerator::today).
 * 안전: _perf 이름만 받고(PerfGenerate와 같은 검사), 생성 회원이 없는 DB면 아무것도 넣지 않는다.
 */
class PerfToday extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'perf:today';
    protected $description = '측정 DB에 오늘 0시부터 지금까지의 시뮬레이션 주문·이벤트를 더합니다.';
    protected $options     = [
        '--db'   => '측정 DB 이름 (_perf로 끝나야 함, 기본 buildmate_perf)',
        '--seed' => '난수 시드 (기본 20261209)',
    ];

    public function run(array $params)
    {
        $name  = (string) (CLI::getOption('db') ?? 'buildmate_perf');
        $seed  = (int) (CLI::getOption('seed') ?? 20261209);
        $error = PerfGenerate::optionError(CLI::getOptions()) ?? PerfGenerate::databaseError($name);
        if ($error !== null) {
            CLI::error($error);

            return EXIT_ERROR;
        }

        $started = microtime(true);
        $perf    = Database::connect(['database' => $name] + config(Database::class)->default, false);
        try {
            $written = (new DataGenerator($perf))->today($seed, time());
        } catch (RuntimeException $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }

        $rows = [];
        foreach ($written as $table => $count) {
            $rows[] = [$table, number_format($count)];
        }
        $rows === [] ? CLI::write('더할 주문이 없습니다 (지금까지의 오늘 주문은 이미 들어가 있음).')
            : CLI::table($rows, ['표', '더한 줄']);
        CLI::write(sprintf('%s · 오늘 0시 ~ %s · %.1f초', $name, date('H:i:s'), microtime(true) - $started));

        return EXIT_SUCCESS;
    }
}
