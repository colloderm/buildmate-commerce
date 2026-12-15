<?php

namespace App\Commands;

use App\Services\BestSellers;
use App\Services\Stats;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 운영 통계 일별 집계 (6단계 Task 3, 사용자 결정 2026-12-09 "일별 집계 표"). 정의는 Services\Stats::rollup.
 *
 * 실행: php spark stats:rollup                       (빠진 날 + 최근 8일 + 상태가 바뀐 주문의 날, 어제까지)
 *       php spark stats:rollup --from 2026-11-01 --to 2026-11-30   (그 날들만 다시 계산. 옵션은 띄어 쓴다)
 *
 * 12단계 Task 1: 메인 "베스트" 순위(best_sellers)도 여기서 다시 계산한다. 둘 다 "지난 주문을 하루 한 번 세어 두는 일"이라 예약을 따로 두지 않는다
 *
 * 하루 한 번(새벽) 돌리는 것이 전제다(정기 실행 등록은 7단계 배포). 안 돌려도 숫자는 맞다:
 * 집계가 없는 날은 화면이 원본에서 바로 계산한다(대신 느림). 측정 DB: DB_NAME=buildmate_perf를 붙여 실행
 */
class StatsRollup extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'stats:rollup';
    protected $description = '운영 통계의 지난 날 숫자(stats_daily)와 메인 베스트 순위(best_sellers)를 미리 계산해 둡니다.';
    protected $usage       = 'stats:rollup [--from Y-m-d --to Y-m-d]';
    protected $options     = [
        '--from' => '다시 계산할 첫날 (--to와 함께)',
        '--to'   => '다시 계산할 끝날 (--from과 함께)',
    ];

    public function run(array $params)
    {
        // --from=… 처럼 붙여 쓰면 CI4가 값 없는 옵션으로 읽어 범위 없이 돌게 되므로 거부 (perf:generate와 같은 규칙)
        $error = PerfGenerate::optionError(CLI::getOptions());
        $from  = CLI::getOption('from');
        $to    = CLI::getOption('to');
        if ($error === null && ($from === null) !== ($to === null)) {
            $error = '--from과 --to는 함께 줍니다 (띄어 쓰기: --from 2026-11-01 --to 2026-11-30).';
        }
        $now = new DateTimeImmutable('now');
        if ($error === null && $from !== null) {
            try {
                // 날짜 모양·순서·최대 2년 확인은 API와 같은 규칙
                ['from' => $from, 'to' => $to] = Stats::period(['from' => $from, 'to' => $to], $now);
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        if ($error !== null) {
            CLI::error($error);

            return EXIT_USER_INPUT;
        }

        $started = microtime(true);
        $days    = service('stats')->rollup($now, $from, $to);
        $best    = (new BestSellers(db_connect()))->refresh($now);

        CLI::write(sprintf('집계한 날: %d일, 베스트 순위: %d개 (%.1f초)', $days, $best, microtime(true) - $started));

        return EXIT_SUCCESS;
    }
}
