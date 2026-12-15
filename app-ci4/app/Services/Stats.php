<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 운영 통계 (6단계 Task 3, 설계 5.4·6.2). 대시보드 화면(Task 4)과 JSON API(/admin/api/stats/*)가 같이 쓴다.
 * 숫자의 정의를 이 한 곳에 두고 Tests\Services\StatsTest로 고정한다.
 *
 * 정의
 * - 매출: 결제 승인된 주문 상품 금액(line_total, 적립금 사용분 포함 = 판매가 기준) − 취소·환불된 상품 금액.
 *         날짜는 결제 승인 시각(Asia/Seoul로 저장됨) 기준. 대기·실패 결제는 들어가지 않는다
 * - 퍼널: 단계마다 날마다 그 행동을 한 방문자(bm_vid) 수의 합(같은 날 같은 방문자는 1명, 이틀 오면 2). 비율 = 이 단계 ÷ 앞 단계.
 *         단계를 건너뛴 방문자(주문서를 바로 연 경우)도 그 단계에 센다 → 비율이 1을 넘을 수 있다
 * - 견적 전환: 날마다 견적을 저장한 방문자 중, 저장 뒤 7일 안에 그 견적 부품이 하나라도 든 주문을 결제한 방문자. 기간은 그 합의 비율
 *
 * 성능 (사용자 지시 "성능 최우선", 사용자 결정 2026-12-09 "일별 집계 표"): 원본(결제 100만·이벤트 900만)에서 매번 세면
 * 퍼널 30일 9초·매출 2년 4초라, 지난 날의 숫자는 rollup()(spark stats:rollup, 하루 한 번)이 stats_daily에 미리 두고
 * 화면은 그 표 + 집계 안 된 날(오늘)만 원본에서 바로 계산해 더한다. 그래서 퍼널을 "기간 중 순 방문자"가 아니라 "날마다의 합"으로 센다.
 * 원본 쿼리는 모두 인덱스 칸에 범위로 건다(마이그레이션 AddStatsIndexes). 측정은 docs/results/2026-12-performance.md
 */
final class Stats
{
    public const UNITS        = ['day', 'week', 'month'];
    public const MAX_DAYS     = 731;   // 2년 (윤년 하루 포함)
    public const DEFAULT_DAYS = 30;
    public const FUNNEL       = ['product_view', 'cart_add', 'checkout_enter', 'payment_approved'];
    public const BUILD_WINDOW_DAYS = 7;
    /** 관리자가 지금 처리할 상태 (첫 화면 "할 일"과 같은 줄) */
    public const WORK_STATUSES = [OrderStatus::PAID, OrderStatus::PREPARING, OrderStatus::SHIPPING, OrderStatus::DELIVERED];
    /** 매출에서 빠지는 상품 상태 */
    private const NOT_SOLD = [OrderStatus::CANCELLED, OrderStatus::REFUNDED];
    /** 아무 일도 없던 날의 지표 (revenue·orders 줄이 있으면 "집계된 날") */
    private const EMPTY_DAY = ['revenue' => 0, 'orders' => 0];

    /**
     * 이 객체가 이미 읽은 날 (날짜 => [지표 => 값]). 대시보드 한 화면이 매출·상태·퍼널·견적·오늘을 모두 부르는데,
     * 그때마다 같은 날(특히 원본에서 계산하는 오늘)을 다시 읽지 않게 한다. 그래서 컨트롤러는 요청마다 새 객체(single_service)를 쓰고, rollup()은 비우고 시작한다.
     *
     * @var array<string, array<string, int>>
     */
    private array $loaded = [];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * 주소 값(from, to: Y-m-d, unit) → 확인된 기간. 비우면 오늘까지 30일, 단위는 day.
     *
     * @return array{from: string, to: string, unit: string}
     *
     * @throws InvalidArgumentException 사람이 읽을 이유 (API는 422로 보여 줌)
     */
    public static function period(array $query, DateTimeImmutable $today): array
    {
        $unit = $query['unit'] ?? 'day';
        if (! is_string($unit) || ! in_array($unit, self::UNITS, true)) {
            throw new InvalidArgumentException('단위(unit)는 day·week·month 중 하나여야 합니다.');
        }
        $to   = isset($query['to']) ? self::date($query['to'], 'to') : $today->setTime(0, 0);
        $from = isset($query['from']) ? self::date($query['from'], 'from') : $to->modify('-' . (self::DEFAULT_DAYS - 1) . ' days');
        if ($from > $to) {
            throw new InvalidArgumentException('시작일(from)이 끝일(to)보다 늦습니다.');
        }
        if ($from->diff($to)->days + 1 > self::MAX_DAYS) {
            throw new InvalidArgumentException('기간은 최대 2년(731일)까지 볼 수 있습니다.');
        }

        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'unit' => $unit];
    }

    /**
     * 기간 매출 (from~to 날짜 포함). 빈 날도 0으로 채운다. 주 묶음 이름은 그 주 월요일, 월 묶음은 1일.
     *
     * @return array{series: list<array{date: string, revenue: int, orders: int}>, total: array{revenue: int, orders: int}}
     */
    public function sales(string $from, string $to, string $unit): array
    {
        $buckets = [];
        foreach ($this->daily($from, $to) as $day => $metrics) {
            $key = self::bucketOf($day, $unit);
            $buckets[$key]['revenue'] = ($buckets[$key]['revenue'] ?? 0) + $metrics['revenue'];
            $buckets[$key]['orders']  = ($buckets[$key]['orders'] ?? 0) + $metrics['orders'];
        }
        $series = [];
        foreach ($buckets as $date => $value) {
            $series[] = ['date' => $date, 'revenue' => $value['revenue'], 'orders' => $value['orders']];
        }

        return [
            'series' => $series,
            'total'  => ['revenue' => array_sum(array_column($series, 'revenue')), 'orders' => array_sum(array_column($series, 'orders'))],
        ];
    }

    /** @return array{today: array{revenue: int, orders: int}, yesterday: array{revenue: int, orders: int}} 오늘(지금까지)과 어제 */
    public function today(DateTimeImmutable $now): array
    {
        $series = $this->sales($now->modify('-1 day')->format('Y-m-d'), $now->format('Y-m-d'), 'day')['series'];

        return [
            'today'     => ['revenue' => $series[1]['revenue'], 'orders' => $series[1]['orders']],
            'yesterday' => ['revenue' => $series[0]['revenue'], 'orders' => $series[0]['orders']],
        ];
    }

    /**
     * 주문 상태 현황.
     * - current: 지금 처리할 상태별 주문 상품 수 (기간과 상관없음, 원본에서 order_items (status) 인덱스로 바로)
     * - period: 기간 안에 결제 승인된 주문 상품의 상태별 수 (지난 날은 마지막 집계 때의 상태)
     *
     * @return array{current: array<string, int>, period: array<string, int>}
     */
    public function orderStatus(string $from, string $to): array
    {
        $current = array_fill_keys(self::WORK_STATUSES, 0);
        $rows    = $this->db->table('order_items')->select('status, COUNT(*) AS n')
            ->whereIn('status', self::WORK_STATUSES)->groupBy('status')->get()->getResultArray();
        foreach ($rows as $row) {
            $current[$row['status']] = (int) $row['n'];
        }

        $period = [];
        foreach ($this->daily($from, $to) as $metrics) {
            foreach ($metrics as $metric => $value) {
                if (str_starts_with($metric, 'item:')) {
                    $period[substr($metric, 5)] = ($period[substr($metric, 5)] ?? 0) + $value;
                }
            }
        }
        ksort($period);

        return ['current' => $current, 'period' => $period];
    }

    /** @return array{steps: list<array{type: string, visitors: int, rate: ?float}>} 퍼널 (정의는 클래스 주석) */
    public function funnel(string $from, string $to): array
    {
        $daily    = $this->daily($from, $to);
        $steps    = [];
        $previous = null;
        foreach (self::FUNNEL as $type) {
            $visitors = array_sum(array_column($daily, 'funnel:' . $type));
            $steps[]  = ['type' => $type, 'visitors' => $visitors, 'rate' => self::rate($visitors, $previous)];
            $previous = $visitors;
        }

        return ['steps' => $steps];
    }

    /** @return array{saved: int, converted: int, rate: ?float, window_days: int} 견적→주문 전환 (정의는 클래스 주석) */
    public function buildConversion(string $from, string $to): array
    {
        $daily     = $this->daily($from, $to);
        $saved     = array_sum(array_column($daily, 'build_saved'));
        $converted = array_sum(array_column($daily, 'build_converted'));

        return ['saved' => $saved, 'converted' => $converted, 'rate' => self::rate($converted, $saved), 'window_days' => self::BUILD_WINDOW_DAYS];
    }

    /**
     * 일별 집계 (spark stats:rollup). 원본에서 날마다의 숫자를 계산해 stats_daily에 넣는다(그날 줄은 통째로 바꿈).
     *
     * 범위를 주면 그 날들만. 안 주면 (어제까지 2년 안에서)
     * ① 집계가 없는 날(처음엔 전부) ② 최근 8일(견적 전환 7일 창이 아직 열린 날) ③ 그날을 집계한 뒤 상태가 바뀐 주문의 결제일.
     * 오늘은 범위에 있어도 집계하지 않는다: 집계된 날은 원본을 다시 보지 않아, 남은 오늘의 주문이 화면에서 빠진다.
     *
     * @return int 다시 계산한 날 수
     */
    public function rollup(DateTimeImmutable $now, ?string $from = null, ?string $to = null): int
    {
        $this->loaded = [];
        $yesterday    = $now->modify('-1 day')->format('Y-m-d');
        if ($from !== null && $to !== null) {
            $days = self::days($from, min($to, $yesterday));
        } else {
            $start     = (new DateTimeImmutable($yesterday))->modify('-' . (self::MAX_DAYS - 1) . ' days')->format('Y-m-d');
            $present   = array_flip(array_column($this->db->table('stats_daily')->select('day')
                ->where('metric', 'orders')->where('day >=', $start)->where('day <=', $yesterday)->get()->getResultArray(), 'day'));
            $days = array_filter(self::days($start, $yesterday), static fn (string $day): bool => ! isset($present[$day]));
            $days = array_merge($days, self::days((new DateTimeImmutable($yesterday))->modify('-' . self::BUILD_WINDOW_DAYS . ' days')->format('Y-m-d'), $yesterday));
            $days = array_merge($days, array_filter($this->changedDays(), static fn (string $day): bool => $day >= $start && $day <= $yesterday));
            $days = array_values(array_unique($days));
            sort($days);
        }

        // 이어진 날을 7일씩 묶어 원본을 한 번에 읽는다(날마다 따로 읽으면 쿼리가 2년에 3천 번)
        $computedAt = $now->format('Y-m-d H:i:s');
        foreach (self::runs($days, 7) as [$runFrom, $runTo]) {
            $rows = [];
            foreach ($this->raw($runFrom, $runTo) as $day => $metrics) {
                foreach ($metrics as $metric => $value) {
                    $rows[] = ['day' => $day, 'metric' => $metric, 'value' => $value, 'computed_at' => $computedAt];
                }
            }
            $this->db->transStart();
            $this->db->table('stats_daily')->where('day >=', $runFrom)->where('day <=', $runTo)->delete();
            $this->db->table('stats_daily')->insertBatch($rows);
            $this->db->transComplete();
        }

        return count($days);
    }

    /** @return ?string 마지막 일별 집계 시각 (집계한 적 없으면 null). 화면에 "어제까지 숫자는 이 시각 기준"으로 보여 준다 */
    public function rolledAt(): ?string
    {
        return $this->db->table('stats_daily')->selectMax('computed_at')->get()->getRow()->computed_at;
    }

    /**
     * 호환성 문제가 자주 보인 조합 상위 N (견적 화면에 문제가 보인 순간 = build_problem, 같은 방문자·같은 조합은 하루 1번만 기록됨).
     *
     * @return list<array{rule_id: int, message: ?string, products: list<array{0: int, 1: ?string}>, count: int}>
     */
    public function problemCombos(string $from, string $to, int $limit = 5): array
    {
        $rows = $this->db->query(
            "SELECT CAST(data->>'$.rule' AS UNSIGNED) AS rule_id, CAST(data->'$.products' AS CHAR) AS products, COUNT(*) AS n
               FROM events
              WHERE type = 'build_problem' AND created_at >= ? AND created_at < ?
              GROUP BY rule_id, products
              ORDER BY n DESC, rule_id, products
              LIMIT ?",
            [...self::range($from, $to), $limit],
        )->getResultArray();
        if ($rows === []) {
            return [];
        }

        $combos = array_map(static fn (array $row): array => [
            'rule_id'  => (int) $row['rule_id'],
            'products' => array_map('intval', json_decode($row['products'], true) ?: []),
            'count'    => (int) $row['n'],
        ], $rows);
        // 규칙 안내·상품 이름은 상위 N개 것만 한 번에 읽는다
        $messages = array_column($this->db->table('compatibility_rules')->select('id, message')
            ->whereIn('id', array_unique(array_column($combos, 'rule_id')))->get()->getResultArray(), 'message', 'id');
        $names = [];
        foreach ($this->db->table('products')->select('id, brand, name')
            ->whereIn('id', array_unique(array_merge(...array_column($combos, 'products'))))->get()->getResultArray() as $product) {
            $names[(int) $product['id']] = $product['brand'] . ' ' . $product['name'];
        }

        return array_map(static fn (array $combo): array => [
            'rule_id'  => $combo['rule_id'],
            'message'  => $messages[$combo['rule_id']] ?? null,
            'products' => array_map(static fn (int $id): array => [$id, $names[$id] ?? null], $combo['products']),
            'count'    => $combo['count'],
        ], $combos);
    }

    /**
     * 기간과 겹치는 특가의 판매 수와 소진 시간. 판매 = 그 특가로 결제까지 끝난 선점(consumed, 관리자 특가 목록의 "팔린 수"와 같은 기준).
     * 소진 = 지금 재고가 0이고 하나 이상 팔림 → 소진 시간 = 시작부터 마지막 판매까지(분).
     * shortcut: 재고는 지금 값이라 특가가 끝난 뒤 재고를 다시 채우면 "소진"이 풀린다. 재고 이력이 필요해지면 특가 종료 시 재고를 기록
     *
     * @return list<array{deal_id: int, product: string, deal_price: int, starts_at: string, ends_at: string, sold: int, sold_out: bool, sellout_minutes: ?int}>
     */
    public function deals(string $from, string $to): array
    {
        [$start, $end] = self::range($from, $to);
        $rows = $this->db->query(
            "SELECT d.id, d.deal_price, d.starts_at, d.ends_at, p.brand, p.name, p.stock,
                    COUNT(r.id) AS sold, MAX(r.updated_at) AS last_sale
               FROM special_deals d
               JOIN products p ON p.id = d.product_id
               LEFT JOIN stock_reservations r ON r.deal_id = d.id AND r.status = 'consumed'
              WHERE d.starts_at < ? AND d.ends_at > ?
              GROUP BY d.id, p.id
              ORDER BY d.starts_at, d.id",
            [$end, $start],
        )->getResultArray();

        return array_map(static function (array $row): array {
            $sold    = (int) $row['sold'];
            $soldOut = $sold > 0 && (int) $row['stock'] === 0;

            return [
                'deal_id'         => (int) $row['id'],
                'product'         => $row['brand'] . ' ' . $row['name'],
                'deal_price'      => (int) $row['deal_price'],
                'starts_at'       => $row['starts_at'],
                'ends_at'         => $row['ends_at'],
                'sold'            => $sold,
                'sold_out'        => $soldOut,
                'sellout_minutes' => $soldOut ? intdiv(strtotime($row['last_sale']) - strtotime($row['starts_at']), 60) : null,
            ];
        }, $rows);
    }

    /**
     * points()를 10분 저장해 둔 값 (대시보드 화면과 API가 같이 씀): 기간과 무관하게 유효한 적립 줄 전부(측정 DB 87만 줄, 0.3초)를 더하므로.
     * 캐시는 개발(80)·시연(8081)·측정(8082) 문이 같이 쓰므로 키에 DB 이름을 넣는다.
     * shortcut: 10분 안 지급·사용은 늦게 보임, 실시간이 필요하면 잔액 합계를 따로 관리
     *
     * @return array{unused: int, expiring_30d: int}
     */
    public function cachedPoints(DateTimeImmutable $now): array
    {
        return cache()->remember('stats_points_' . $this->db->getDatabase(), 600, fn (): array => $this->points($now));
    }

    /** @return array{unused: int, expiring_30d: int} 아직 쓸 수 있는 적립금 총액과 30일 안에 소멸될 몫 (PointLedger와 같은 "유효" 기준: expires_at > 지금) */
    public function points(DateTimeImmutable $now): array
    {
        $row = $this->db->query(
            "SELECT COALESCE(SUM(remaining), 0) AS unused, COALESCE(SUM(CASE WHEN expires_at <= ? THEN remaining ELSE 0 END), 0) AS soon
               FROM point_entries
              WHERE type = 'earn' AND expires_at > ? AND remaining > 0",
            [$now->modify('+30 days')->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')],
        )->getRowArray();

        return ['unused' => (int) $row['unused'], 'expiring_30d' => (int) $row['soon']];
    }

    // ----- 내부 -----

    /** @return array{0: string, 1: string} [from 0시, to 다음 날 0시) 반열린 구간: 밤 11시 59분 59초까지 들어가고 다음 날 0시는 빠짐 */
    private static function range(string $from, string $to): array
    {
        return [$from . ' 00:00:00', date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];
    }

    /**
     * 날마다의 지표 (from~to 모든 날, 없는 지표는 0). 집계된 날은 stats_daily에서, 없는 날(오늘 등)만 원본에서 바로 계산한다.
     * shortcut: 집계를 한 번도 안 돌린 DB는 전 기간을 원본에서 계산해 느리다(개발 DB는 작아서 괜찮음), 운영은 stats:rollup을 정기 실행
     *
     * @return array<string, array<string, int>> 날짜 => [지표 => 값]
     */
    private function daily(string $from, string $to): array
    {
        $days = array_flip(self::days($from, $to));
        $need = array_keys(array_diff_key($days, $this->loaded));
        if ($need !== []) {
            $this->loaded = $this->load($need[0], $need[count($need) - 1]) + $this->loaded;
        }

        return array_replace($days, array_intersect_key($this->loaded, $days));   // 날짜 순서는 $days 그대로
    }

    /** @return array<string, array<string, int>> daily()가 아직 안 읽은 날을 DB에서 */
    private function load(string $from, string $to): array
    {
        $daily = array_fill_keys(self::days($from, $to), self::EMPTY_DAY);
        $rows  = $this->db->table('stats_daily')->select('day, metric, value')
            ->where('day >=', $from)->where('day <=', $to)->get()->getResultArray();
        $rolled = [];
        foreach ($rows as $row) {
            $daily[$row['day']][$row['metric']] = (int) $row['value'];
            $rolled[$row['day']] = true;
        }
        $missing = array_keys(array_diff_key($daily, $rolled));
        if ($missing !== []) {
            foreach ($this->raw($missing[0], $missing[count($missing) - 1]) as $day => $metrics) {
                if (! isset($rolled[$day])) {
                    $daily[$day] = $metrics;
                }
            }
        }

        return $daily;
    }

    /**
     * 원본에서 날마다의 지표를 계산한다 (집계와 "오늘"이 같이 씀 = 정의가 한 곳).
     * 모든 기간 조건은 인덱스 칸에 범위로 건다(마이그레이션 AddStatsIndexes의 덮는 인덱스).
     *
     * @return array<string, array<string, int>> 날짜 => [지표 => 값] (from~to 모든 날, revenue·orders는 0이어도 있음 = 집계됨 표시)
     */
    private function raw(string $from, string $to): array
    {
        $range = self::range($from, $to);
        $daily = array_fill_keys(self::days($from, $to), self::EMPTY_DAY);

        // 매출·주문 수: payments (status, approved_at, order_id) → order_items (order_id, status, line_total)
        foreach ($this->db->query(
            "SELECT DATE(p.approved_at) AS day, COUNT(DISTINCT p.order_id) AS orders,
                    SUM(CASE WHEN i.status IN ? THEN 0 ELSE i.line_total END) AS revenue
               FROM payments p JOIN order_items i ON i.order_id = p.order_id
              WHERE p.status = 'approved' AND p.approved_at >= ? AND p.approved_at < ?
              GROUP BY day",
            [self::NOT_SOLD, ...$range],
        )->getResultArray() as $row) {
            $daily[$row['day']]['revenue'] = (int) $row['revenue'];
            $daily[$row['day']]['orders']  = (int) $row['orders'];
        }
        // 결제일별 주문 상품의 지금 상태
        foreach ($this->db->query(
            "SELECT DATE(p.approved_at) AS day, i.status, COUNT(*) AS n
               FROM payments p JOIN order_items i ON i.order_id = p.order_id
              WHERE p.status = 'approved' AND p.approved_at >= ? AND p.approved_at < ?
              GROUP BY day, i.status",
            $range,
        )->getResultArray() as $row) {
            $daily[$row['day']]['item:' . $row['status']] = (int) $row['n'];
        }
        // 퍼널: 날마다 단계별 방문자 수, events (type, created_at, visitor_id)
        foreach ($this->db->query(
            'SELECT DATE(created_at) AS day, type, COUNT(DISTINCT visitor_id) AS n FROM events
              WHERE type IN ? AND created_at >= ? AND created_at < ?
              GROUP BY day, type',
            [self::FUNNEL, ...$range],
        )->getResultArray() as $row) {
            $daily[$row['day']]['funnel:' . $row['type']] = (int) $row['n'];
        }
        // 견적 전환: 그날 저장한 방문자, 그중 저장 뒤 7일 안에 그 견적 부품이 든 주문을 결제한 방문자.
        // 견적 부품은 저장 순간의 이벤트 값(data.products)으로 본다(견적을 나중에 지워도 셀 수 있게).
        // 방문자의 결제는 events (visitor_id, type, created_at)로 7일만 본다
        foreach ($this->db->query(
            "SELECT DATE(s.created_at) AS day, COUNT(DISTINCT s.visitor_id) AS saved,
                    COUNT(DISTINCT CASE WHEN EXISTS (
                        SELECT 1 FROM events p JOIN order_items i ON i.order_id = p.order_id
                         WHERE p.visitor_id = s.visitor_id AND p.type = 'payment_approved'
                           AND p.created_at >= s.created_at AND p.created_at <= s.created_at + INTERVAL ? DAY
                           AND i.product_id MEMBER OF (s.data->'$.products')
                    ) THEN s.visitor_id END) AS converted
               FROM events s
              WHERE s.type = 'build_save' AND s.created_at >= ? AND s.created_at < ?
              GROUP BY day",
            [self::BUILD_WINDOW_DAYS, ...$range],
        )->getResultArray() as $row) {
            $daily[$row['day']]['build_saved']     = (int) $row['saved'];
            $daily[$row['day']]['build_converted'] = (int) $row['converted'];
        }

        return $daily;
    }

    /**
     * 그날을 집계한 뒤 상태가 바뀐 주문 상품(updated_at, OrderStatus가 바꿀 때마다 갱신)의 결제일.
     * 날마다 자기 집계 시각과 비교한다: "마지막 집계 시각" 하나로 보면 일부 날만 다시 집계했을 때(--from --to) 그 전에 다른 날에 생긴 취소를 놓친다.
     * shortcut: order_items.updated_at 인덱스가 없어 표를 다 읽는다(측정 DB 165만 줄, 하루 한 번 집계라 괜찮음). 집계를 자주 돌리게 되면 인덱스 추가
     *
     * @return list<string>
     */
    private function changedDays(): array
    {
        // 가장 오래된 집계보다 앞서 바뀐 줄은 어느 날과 비교해도 해당이 없으므로 먼저 거른다
        $oldest = $this->db->table('stats_daily')->selectMin('computed_at')->get()->getRow()->computed_at;
        if ($oldest === null) {
            return [];
        }

        return array_column($this->db->query(
            "SELECT DISTINCT s.day
               FROM order_items i
               JOIN payments p ON p.order_id = i.order_id AND p.status = 'approved'
               JOIN stats_daily s ON s.day = DATE(p.approved_at) AND s.metric = 'orders'
              WHERE i.updated_at >= ? AND i.updated_at >= s.computed_at",
            [$oldest],
        )->getResultArray(), 'day');
    }

    /**
     * 날짜가 속한 묶음 이름 (주 = 그 주 월요일, 월 = 1일)
     *
     * @param value-of<self::UNITS> $unit
     */
    private static function bucketOf(string $day, string $unit): string
    {
        return match ($unit) {
            'day'   => $day,
            'week'  => (new DateTimeImmutable($day))->modify('-' . ((int) date('N', strtotime($day)) - 1) . ' days')->format('Y-m-d'),
            'month' => substr($day, 0, 8) . '01',
        };
    }

    /** @return list<string> from~to 모든 날짜 */
    private static function days(string $from, string $to): array
    {
        $out = [];
        for ($day = new DateTimeImmutable($from), $end = new DateTimeImmutable($to); $day <= $end; $day = $day->modify('+1 day')) {
            $out[] = $day->format('Y-m-d');
        }

        return $out;
    }

    /**
     * @param list<string> $days 정렬된 날짜
     *
     * @return list<array{0: string, 1: string}> 이어진 날끼리 최대 $max일씩 묶은 [처음, 끝]
     */
    private static function runs(array $days, int $max): array
    {
        $runs = [];
        foreach ($days as $day) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last][1] === date('Y-m-d', strtotime($day . ' -1 day'))
                && count(self::days($runs[$last][0], $day)) <= $max) {
                $runs[$last][1] = $day;
            } else {
                $runs[] = [$day, $day];
            }
        }

        return $runs;
    }

    private static function date(mixed $value, string $field): DateTimeImmutable
    {
        $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("날짜({$field})는 2026-12-01 같은 모양이어야 합니다.");
        }

        return $date;
    }

    /** 비율: 소수 넷째 자리까지, 앞 단계가 0이거나 없으면 null */
    private static function rate(int $count, ?int $base): ?float
    {
        return $base === null || $base === 0 ? null : round($count / $base, 4);
    }
}
