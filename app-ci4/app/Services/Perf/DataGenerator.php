<?php

namespace App\Services\Perf;

use App\Services\AdminActivity;
use App\Services\Checkout;
use App\Services\Compatibility\CompatibilityChecker;
use App\Services\Compatibility\RuleRepository;
use App\Services\OrderCancellation;
use App\Services\OrderStatus;
use App\Services\PcBuilder;
use App\Services\PointLedger;
use App\Services\ProductSpecs;
use CodeIgniter\Database\BaseConnection;
use Random\Engine\Mt19937;
use Random\Randomizer;
use SplPriorityQueue;

/**
 * 성능 측정용 시뮬레이션 데이터 생성기 (6단계 Task 2, 설계 7·9.4).
 *
 * 무엇을: 상품·회원·주문(주문 상품·상태 이력·결제·취소)·적립금 원장·저장 견적·이벤트를 만든다.
 *         카테고리·스펙 항목·호환성 규칙은 기존 시더가 넣은 것을 그대로 쓴다 (호출하는 쪽이 먼저 실행).
 * 왜 이렇게:
 * - 같은 시드 = 같은 데이터: 난수는 시드를 고정한 Mt19937 하나에서만 뽑고, 뽑는 순서를 바꾸지 않는다.
 *   번호(id)도 직접 정한다 (빈 DB에서 1부터). 그래서 측정 결과에 시드만 적으면 누구나 같은 데이터를 다시 만든다.
 * - 빠르게: 줄을 표마다 모아 1,000줄씩 한 INSERT(쿼리 빌더 insertBatch, 값은 빌더가 이스케이프)로 넣는다.
 *   외래 키 때문에 한 표를 넣기 전에 부모 표에 남은 줄을 먼저 넣는다 (TABLES 순서).
 * - 규칙은 실제 서비스와 같게: 적립금은 구매확정 상품만 1%(PointLedger::earnAmountFor), 먼저 적립된 것부터 사용,
 *   1년 지나면 소멸 줄. 적립금 나누기는 Checkout::splitPoints. 견적 문제는 실제 CompatibilityChecker로 계산.
 * - 주문 상태 이력은 "지금 상태로 들어온 한 줄"만 (상태마다 넣으면 1,000만 줄을 넘는다. 계획서 확정 값)
 *
 * 만들지 않는 것: 리뷰, 장바구니, 재고 선점, 특가, 로그인 기록, 관리자·관리자 로그 (측정 대상이 쓰지 않음).
 * 상품 재고는 과거 주문으로 줄이지 않는다 (재고 표시는 측정 대상이 아님).
 * 모든 값은 시뮬레이션이다: 이메일은 @perf.buildmate.test, 주소는 "시뮬레이션 주소", 상품 설명에도 적는다.
 *
 * today(): 이미 만든 DB에 "오늘 0시 ~ 지금"의 주문·결제·이벤트를 더한다 (6단계 Task 8, spark perf:today).
 * run()은 어제까지만 만들어 대시보드의 "오늘"이 비기 때문. 배포 사이트(7단계)는 매일 초기화 뒤 이것을 함께 돌린다.
 */
final class DataGenerator
{
    private const BATCH = 1000;

    /** 넣는 순서 = 부모 → 자식 (외래 키). 한 표를 넣기 전에 앞 표들의 남은 줄을 먼저 넣는다 */
    private const TABLES = [
        'members', 'products', 'product_spec_options', 'product_spec_numbers', 'orders', 'order_items',
        'order_item_status_logs', 'payments', 'payment_cancels', 'point_entries', 'point_usages', 'builds', 'build_items', 'events',
    ];

    /** 번호를 직접 정하는 표 (다른 표가 그 번호를 가리킴) */
    private const ID_TABLES = ['members', 'products', 'orders', 'order_items', 'payments', 'point_entries', 'builds'];

    // 비율과 모양: 모두 시뮬레이션 값 (계획서 "생성 데이터 모양")
    private const FAIL_RATE        = 0.015;  // 결제 실패
    private const CANCEL_RATE      = 0.03;   // 승인 뒤 고객 부분 취소 (적립금을 쓰지 않은 주문만: 복구 계산을 생략하려고)
    private const POINT_USE_RATE   = 0.12;   // 잔액이 1,000원 이상인 회원이 적립금을 쓰는 비율
    private const CONFIRM_RATE     = 0.95;   // 배송 완료 뒤 구매확정 (나머지는 배송 완료로 남음)
    private const HOT_SHARE        = 0.10;   // 카테고리마다 인기 상품 비율
    private const HOT_PICK         = 0.5;    // 인기 상품이 받는 선택 비율 (상위 10%가 절반)
    private const VIEW_TO_CART     = 0.08;   // 퍼널: 조회 → 담기
    private const CART_TO_CHECKOUT = 0.40;   //       담기 → 주문서
    private const CHECKOUT_TO_PAY  = 0.70;   //       주문서 → 결제
    private const BUILD_ORDER_SHARE = 0.2;   // 저장 견적 중 그 부품으로 주문까지 간 비율
    private const MEMBER_VIEW_SHARE = 0.6;   // 조회 중 로그인 회원의 조회 (나머지는 비로그인 방문자)

    /** 시간대별 주문 가중치 (0~23시): 낮에 늘고 밤 9~10시가 가장 많음 */
    private const HOURS = [2, 1, 1, 1, 1, 1, 2, 3, 4, 5, 6, 6, 7, 6, 6, 6, 7, 8, 9, 10, 12, 13, 11, 7];

    /** 일반 주문에서 카테고리를 고르는 가중치 (견적 주문은 칸마다 하나씩) */
    private const CATEGORY_WEIGHTS = ['cpu' => 10, 'mainboard' => 10, 'memory' => 15, 'gpu' => 10, 'storage' => 15, 'psu' => 8, 'case' => 8, 'peripheral' => 6];   // 주변장치는 9단계 Task 1

    private const SURNAMES = ['김', '이', '박', '최', '정', '강', '조', '윤', '장', '임', '한', '오', '서', '신', '권', '황', '안', '송', '류', '홍'];
    private const SYLLABLES = ['민', '서', '지', '현', '우', '준', '도', '윤', '하', '은', '수', '영', '진', '호', '연', '예', '주', '성', '태', '유'];
    private const TOKEN_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    private Randomizer $rng;
    private int $seed;
    private int $until;       // 이 시각 직전까지 만든다 (보통 오늘 0시)
    private int $start;       // 주문 시작 = until - days
    private int $windowStart; // 이벤트 시작 = until - event_days

    /** @var array<string, list<array>> 표 => 아직 넣지 않은 줄 */
    private array $buffers = [];
    /** @var array<string, int> 표 => 만든 줄 수 (돌려주는 값) */
    private array $written = [];
    /** @var array<string, int> 표 => 다음 번호 */
    private array $nextId = [];

    /** @var array<string, list<int>> 칸(카테고리 slug) => 판매 중 상품 번호 */
    private array $onSale = [];
    /** @var array<string, list<int>> 칸 => 인기 상품 번호 */
    private array $hot = [];
    /** @var array<int, array{0: string, 1: int}> 판매 중 상품 번호 => [이름, 가격] */
    private array $catalog = [];

    /** 회원: 같은 위치끼리 한 회원 (가입 시각 순으로 정렬되어 있음) */
    private array $memberIds = [];
    private array $memberTimes = [];
    private array $memberNames = [];
    private array $memberPhones = [];

    /** @var array<int, array{0: int, 1: int, 2: int}> 적립 건 번호 => [회원, 만료 시각, 남은 금액] (남은 것만 들고 있음) */
    private array $lots = [];
    /** @var array<int, list<int>> 회원 => 적립 건 번호 (적립 순 = 만료 순) */
    private array $memberLots = [];
    /** @var array<int, int> 적립 건 번호 => 최종 남은 금액 (넣은 뒤 바뀐 것만, 끝에 한 번에 UPDATE) */
    private array $dirty = [];
    /** 구매확정 시각이 아직 안 온 적립 (주문을 시간 순으로 만들면서, 그 시각이 지나면 적립 건으로 만든다) */
    private SplPriorityQueue $earns;
    private int $earnSeq = 0;

    /** @var list<array{0: int, 1: int, 2: array<string, int>}> 견적 계획 [시각, 회원, 칸 => 상품] */
    private array $plannedBuilds = [];
    private int $buildOrders = 0;
    /** @var array<int, list<array>> 이벤트 날(0부터) => 결제 승인 주문 [주문, 회원, 승인 시각, [상품 => 수량]] */
    private array $windowOrders = [];
    /** @var array<int, list<array>> 이벤트 날 => 견적 이벤트 줄 */
    private array $buildEvents = [];
    /** true면 만든 줄을 버린다 (today(): 이미 넣은 주문도 난수는 똑같이 뽑아야 뒤 주문이 같게 나와서) */
    private bool $dry = false;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param string $until  'Y-m-d H:i:s'. 모든 기록은 이 시각보다 앞
     * @param array{members: int, products: int, orders: int, builds: int, days: int, event_days: int} $counts
     * @return array<string, int> 표 => 만든 줄 수
     */
    public function run(int $seed, string $until, array $counts): array
    {
        $this->rng         = new Randomizer(new Mt19937($seed));
        $this->seed        = $seed;
        $this->until       = strtotime($until);
        $this->start       = $this->until - $counts['days'] * 86400;
        $this->windowStart = $this->until - $counts['event_days'] * 86400;
        $this->earns       = new SplPriorityQueue();
        foreach (self::ID_TABLES as $table) {   // 표 이름은 상수에서만 온다
            $this->nextId[$table] = (int) $this->db->query("SELECT COALESCE(MAX(id), 0) AS m FROM {$table}")->getRow()->m + 1;
        }

        $this->makeProducts($counts['products']);
        $this->makeMembers($counts['members']);
        $this->makeOrders($counts['orders'], $counts['days'], $counts['builds']);
        $this->finishPoints();
        $this->flush('events');                  // 견적 검사가 DB에서 상품 스펙을 읽으므로 먼저 다 넣는다
        $this->makeBuilds($counts['builds']);
        $this->makeEvents($counts['event_days']);
        $this->flush('events');
        $this->applyRemaining();

        return $this->written;
    }

    /**
     * 오늘 0시 ~ $now(그 시각은 빼고)의 시뮬레이션 주문·결제·이벤트를 더한다.
     *
     * 몇 번을 돌려도 중복이 없게:
     * - 그날의 주문 시각표는 시드 + 날짜로 정해진다 (주문 수 = 최근 7일 하루 평균, 시간대 가중치는 run()과 같음)
     * - 이미 들어간 오늘 생성 주문(주문번호 BM{오늘}-P…) 수만큼은 난수만 똑같이 뽑고 버린 뒤, 그다음 주문부터 지금 전까지 넣는다
     * - 이벤트는 주문마다 딸려 함께 넣는다 (결제 승인이면 조회→담기→주문서→결제 + 퍼널 비율만큼의 결제 안 한 방문을
     *   앞 주문과 이 주문 사이 시각에). 그래서 주문과 이벤트가 같은 실행에 같이 들어가고, 지금 뒤 시각은 없다
     *
     * 단순하게 둔 것: 적립금 사용 없음(잔액 계산 생략), 재고 줄이지 않음(run()과 같음), 저장 견적 없음,
     * 주문 상태는 넣는 순간 기준(그 뒤에 진행시키지 않음). 생성 회원이 없는 DB(개발 DB 등)는 거부한다.
     *
     * @return array<string, int> 표 => 넣은 줄 수
     */
    public function today(int $seed, int $now): array
    {
        $dayStart = strtotime('today', $now);
        $day      = date('Ymd', $dayStart);
        $this->loadMembers();
        $this->rng         = new Randomizer(new Mt19937(crc32("today:{$seed}:{$day}")));
        $this->seed        = $seed;
        $this->until       = $now;   // 승인·상태 시각은 지금을 넘지 않는다
        $this->start       = $dayStart;
        $this->windowStart = $dayStart;
        $this->earns       = new SplPriorityQueue();
        foreach (self::ID_TABLES as $table) {
            $this->nextId[$table] = (int) $this->db->query("SELECT COALESCE(MAX(id), 0) AS m FROM {$table}")->getRow()->m + 1;
        }
        $this->loadCatalog();

        $from  = date('Y-m-d H:i:s', $dayStart - 7 * 86400);
        $count = (int) round((int) $this->db->query('SELECT COUNT(*) AS n FROM orders WHERE created_at >= ? AND created_at < ?',
            [$from, date('Y-m-d H:i:s', $dayStart)])->getRow()->n / 7);
        $done  = (int) $this->db->query('SELECT COUNT(*) AS n FROM orders WHERE order_no LIKE ?', ["BM{$day}-P%"])->getRow()->n;
        $times = [];
        for ($i = 0; $i < $count; $i++) {
            $times[] = $this->randomTimeIn($dayStart);
        }
        sort($times);

        $this->db->transStart();   // 도중에 실패하면 이번 실행분을 모두 되돌린다 (이미 넣은 주문 수로 다음 실행이 이어지므로)
        $previous = $dayStart;
        foreach ($times as $i => $time) {
            if ($time >= $now) {
                break;
            }
            $this->dry = $i < $done;
            $ids       = $this->nextId;
            $this->orderEvents($this->makeOrder($time, $this->randomMember($time), false), $previous, $time);
            if ($this->dry) {
                $this->nextId = $ids;   // 버린 주문은 번호를 쓰지 않는다
            }
            $previous = $time;
        }
        $this->dry = false;
        $this->flush('events');
        $this->db->transComplete();

        return $this->written;
    }

    /** today(): 생성 회원을 가입 시각 순으로 읽는다. 없으면 생성 DB가 아니므로 거부 */
    private function loadMembers(): void
    {
        $rows = $this->db->query('SELECT id, name, phone, created_at FROM members WHERE email LIKE ? ORDER BY created_at, id',
            ['%@perf.buildmate.test'])->getResultArray();
        if ($rows === []) {
            throw new \RuntimeException('생성 회원(@perf.buildmate.test)이 없는 DB입니다. perf:generate로 만든 측정 DB에서만 오늘 데이터를 더합니다.');
        }
        foreach ($rows as $row) {
            $this->memberIds[]    = (int) $row['id'];
            $this->memberTimes[]  = strtotime($row['created_at']);
            $this->memberNames[]  = $row['name'];
            $this->memberPhones[] = $row['phone'];
        }
    }

    /**
     * today(): 주문 하나에 딸린 이벤트. 결제 승인 주문이면 그 회원의 조회→담기→주문서→결제와,
     * 퍼널 비율(makeEvents와 같은 상수)만큼 결제하지 않은 주문서·담기·조회를 $from ~ $to 사이 시각에 더한다.
     */
    private function orderEvents(?array $paid, int $from, int $to): void
    {
        if ($paid === null) {   // 결제 실패 주문은 run()처럼 이벤트를 남기지 않는다
            return;
        }
        [$orderId, $memberId, $time, $lines] = $paid;
        $visitor = $this->visitor('m', $memberId);
        foreach ($lines as $productId => $quantity) {
            $this->push('events', $this->event('product_view', $visitor, $memberId, $productId, null, null, $time - $this->rng->getInt(300, 3600)));
            $this->push('events', $this->event('cart_add', $visitor, $memberId, $productId, null, ['quantity' => $quantity], $time - $this->rng->getInt(120, 299)));
        }
        $this->push('events', $this->event('checkout_enter', $visitor, $memberId, null, null, null, $time - $this->rng->getInt(30, 110)));
        $this->push('events', $this->event('payment_approved', $visitor, $memberId, null, $orderId, null, $time));

        $checkouts = 1 + $this->roundRandom(1 / self::CHECKOUT_TO_PAY - 1);
        $cartOnly  = $this->roundRandom($checkouts / self::CART_TO_CHECKOUT - $checkouts);
        $carts     = count($lines) + $checkouts - 1 + $cartOnly;
        for ($i = 1; $i < $checkouts + $cartOnly; $i++) {   // 담기·주문서는 로그인해야 하므로 회원
            $at        = $this->rng->getInt($from, $to);
            $memberId  = $this->memberIds[$this->randomMember($at)];
            $visitor   = $this->visitor('m', $memberId);
            $productId = $this->pickProduct($this->pickCategory());
            $this->push('events', $this->event('product_view', $visitor, $memberId, $productId, null, null, $at - $this->rng->getInt(300, 3600)));
            $this->push('events', $this->event('cart_add', $visitor, $memberId, $productId, null, ['quantity' => 1], $at - $this->rng->getInt(120, 299)));
            if ($i < $checkouts) {
                $this->push('events', $this->event('checkout_enter', $visitor, $memberId, null, null, null, $at));
            }
        }

        $anonymous = max(10, count($this->memberIds) * 2);
        for ($i = max(0, $this->roundRandom($carts / self::VIEW_TO_CART) - $carts); $i > 0; $i--) {   // 담지 않은 조회
            $at = $this->rng->getInt($from, $to);
            if ($this->rng->nextFloat() < self::MEMBER_VIEW_SHARE) {
                $memberId = $this->memberIds[$this->randomMember($at)];
                $visitor  = $this->visitor('m', $memberId);
            } else {
                $memberId = null;
                $visitor  = $this->visitor('a', $this->rng->getInt(1, $anonymous));
            }
            $this->push('events', $this->event('product_view', $visitor, $memberId, $this->pickProduct($this->pickCategory()), null, null, $at));
        }
    }

    // ---------------------------------------------------------------- 상품

    /** 상품: 같은 카테고리의 시더 샘플 상품 하나를 골라 브랜드·스펙을 그대로 쓰고 가격만 흔든다 (스펙 조합이 말이 되게) */
    private function makeProducts(int $count): void
    {
        $categories = $this->db->query('SELECT id, slug, name FROM categories ORDER BY id')->getResultArray();
        $samples    = $this->db->query("SELECT id, category_id, brand, price FROM products WHERE status = 'on_sale' ORDER BY id")->getResultArray();
        $options = $numbers = $byCategory = [];
        foreach ($this->db->query('SELECT product_id, attribute_id, option_id FROM product_spec_options ORDER BY product_id, attribute_id, option_id')->getResultArray() as $row) {
            $options[$row['product_id']][] = $row;
        }
        foreach ($this->db->query('SELECT product_id, attribute_id, value FROM product_spec_numbers ORDER BY product_id, attribute_id')->getResultArray() as $row) {
            $numbers[$row['product_id']][] = $row;
        }
        foreach ($samples as $sample) {
            $byCategory[$sample['category_id']][] = $sample;
        }
        $categories = array_values(array_filter($categories, static fn ($c) => isset($byCategory[$c['id']])));
        $created    = date('Y-m-d H:i:s', $this->start - 30 * 86400);

        for ($i = 1; $i <= $count; $i++) {
            $category = $categories[$this->rng->getInt(0, count($categories) - 1)];
            $source   = $byCategory[$category['id']][$this->rng->getInt(0, count($byCategory[$category['id']]) - 1)];
            $id       = $this->nextId['products']++;
            $roll     = $this->rng->nextFloat();
            $this->push('products', [
                'id' => $id, 'category_id' => (int) $category['id'],
                'name' => sprintf('%s 시뮬레이션 모델 %06d', $category['name'], $i), 'brand' => $source['brand'],
                'price' => max(1000, (int) round((int) $source['price'] * (0.6 + $this->rng->nextFloat()) / 1000) * 1000),
                'stock' => $roll < 0.05 ? 0 : ($roll < 0.15 ? $this->rng->getInt(1, 5) : $this->rng->getInt(6, 300)),
                'status' => $this->rng->nextFloat() < 0.03 ? 'hidden' : 'on_sale',
                'description' => '측정용 시뮬레이션 상품입니다. (시뮬레이션 데이터: 실제 판매 상품이 아닙니다)',
                'image_path' => null, 'created_at' => $created, 'updated_at' => $created,
            ]);
            foreach ($options[$source['id']] ?? [] as $row) {
                $this->push('product_spec_options', ['product_id' => $id, 'attribute_id' => (int) $row['attribute_id'], 'option_id' => (int) $row['option_id']]);
            }
            foreach ($numbers[$source['id']] ?? [] as $row) {
                $this->push('product_spec_numbers', ['product_id' => $id, 'attribute_id' => (int) $row['attribute_id'], 'value' => (int) $row['value']]);
            }
        }
        $this->flush('product_spec_numbers');
        $this->loadCatalog();
    }

    private function loadCatalog(): void
    {
        // 주문·견적에서 고를 목록: 판매 중 상품(샘플 포함), 카테고리마다 섞어서 앞 10%를 인기 상품으로
        $rows = $this->db->query("SELECT p.id, p.name, p.price, c.slug FROM products p JOIN categories c ON c.id = p.category_id
            WHERE p.status = 'on_sale' ORDER BY p.id")->getResultArray();
        foreach ($rows as $row) {
            $this->onSale[$row['slug']][] = (int) $row['id'];
            $this->catalog[(int) $row['id']] = [$row['name'], (int) $row['price']];
        }
        foreach ($this->onSale as $slug => $ids) {
            $this->hot[$slug] = array_slice($this->rng->shuffleArray($ids), 0, max(1, (int) ceil(count($ids) * self::HOT_SHARE)));
        }
    }

    private function pickProduct(string $slug): int
    {
        $list = $this->rng->nextFloat() < self::HOT_PICK ? $this->hot[$slug] : $this->onSale[$slug];

        return $list[$this->rng->getInt(0, count($list) - 1)];
    }

    private function pickCategory(): string
    {
        $roll = $this->rng->getInt(1, array_sum(self::CATEGORY_WEIGHTS));
        foreach (self::CATEGORY_WEIGHTS as $slug => $weight) {
            if (($roll -= $weight) <= 0 && isset($this->onSale[$slug])) {
                return $slug;
            }
        }

        return array_key_first($this->onSale);
    }

    // ---------------------------------------------------------------- 회원

    /** 회원: 주문 시작 180일 전 ~ 어제 사이에 가입. 비밀번호는 아무도 모르는 무작위 값의 해시 하나를 함께 써서 로그인할 수 없다 */
    private function makeMembers(int $count): void
    {
        // 해시 10만 번(1시간 넘게) 대신 하나. password_hash의 소금은 매번 달라 이 값만 시드와 상관없다
        $hash  = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        $times = [];
        for ($i = 0; $i < $count; $i++) {
            $times[] = $this->rng->getInt($this->start - 180 * 86400, $this->until - 86400);
        }
        sort($times);

        foreach ($times as $i => $time) {
            $id    = $this->nextId['members']++;
            $name  = self::SURNAMES[$this->rng->getInt(0, 19)] . self::SYLLABLES[$this->rng->getInt(0, 19)] . self::SYLLABLES[$this->rng->getInt(0, 19)];
            $phone = sprintf('010-%04d-%04d', $this->rng->getInt(0, 9999), $this->rng->getInt(0, 9999));
            $at    = date('Y-m-d H:i:s', $time);
            $this->push('members', [
                'id' => $id, 'email' => sprintf('perf-%06d@perf.buildmate.test', $i + 1), 'password_hash' => $hash,
                'name' => $name, 'phone' => $phone, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $this->memberIds[]    = $id;
            $this->memberTimes[]  = $time;
            $this->memberNames[]  = $name;
            $this->memberPhones[] = $phone;
        }
    }

    /** 이 시각까지 가입한 회원 수 (가입 시각 순이라 앞에서부터 이만큼) */
    private function membersBefore(int $time): int
    {
        $low  = 0;
        $high = count($this->memberTimes);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            $this->memberTimes[$mid] <= $time ? $low = $mid + 1 : $high = $mid;
        }

        return max(1, $low);
    }

    private function randomMember(int $time): int
    {
        return $this->rng->getInt(0, $this->membersBefore($time) - 1);
    }

    // ---------------------------------------------------------------- 주문

    /** 하루 주문 수: 2년 동안 0.7 → 1.3배로 늘고, 평일이 주말보다 많다. 합계가 정확히 $total이 되게 나눈다 */
    private function makeOrders(int $total, int $days, int $buildCount): void
    {
        $weights = [];
        for ($d = 0; $d < $days; $d++) {
            $weekday     = (int) date('N', $this->start + $d * 86400);
            $weights[$d] = (0.7 + 0.6 * $d / max(1, $days - 1)) * ($weekday <= 5 ? 1.08 : ($weekday === 6 ? 0.85 : 0.95));
        }
        $perDay = self::split($total, $weights);

        $buildOrderTarget = (int) round($buildCount * self::BUILD_ORDER_SHARE);
        $buildOrderChance = $total > 0 ? $buildOrderTarget / $total : 0;

        foreach ($perDay as $d => $count) {
            $times = [];
            for ($i = 0; $i < $count; $i++) {
                $times[] = $this->randomTimeIn($this->start + $d * 86400);
            }
            sort($times);
            foreach ($times as $time) {
                $this->drainEarns($time);
                $isBuild = $this->buildOrders < $buildOrderTarget && $this->rng->nextFloat() < $buildOrderChance;
                $this->makeOrder($time, $this->randomMember($time), $isBuild);
            }
        }
    }

    /** 합계를 가중치 비율로 나눈 정수들 (큰 나머지 순으로 1씩 더해 합을 맞춤, 같으면 앞 날짜) */
    private static function split(int $total, array $weights): array
    {
        $sum    = array_sum($weights);
        $exact  = array_map(static fn ($w) => $total * $w / $sum, $weights);
        $counts = array_map('intval', array_map('floor', $exact));
        $rest   = array_map(static fn ($e, $c) => $e - $c, $exact, $counts);
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $total - array_sum($counts)) as $d) {
            $counts[$d]++;
        }

        return $counts;
    }

    /** 그날 안의 한 시각 (시간대 가중치) */
    private function randomTimeIn(int $dayStart): int
    {
        $roll = $this->rng->getInt(1, array_sum(self::HOURS));
        foreach (self::HOURS as $hour => $weight) {
            if (($roll -= $weight) <= 0) {
                break;
            }
        }

        return $dayStart + $hour * 3600 + $this->rng->getInt(0, 3599);
    }

    /** 견적 부품: 필수 칸은 모두, 선택 칸(그래픽카드·저장장치)은 확률로 */
    private function buildParts(float $optional): array
    {
        $parts = [];
        foreach (PcBuilder::SLOTS as $slot => [, $required]) {
            if (isset($this->onSale[$slot]) && ($required || $this->rng->nextFloat() < $optional)) {
                $parts[$slot] = $this->pickProduct($slot);
            }
        }

        return $parts;
    }

    /** @return array|null 결제 승인이면 [주문, 회원, 승인 시각, 상품 => 수량] (today()의 이벤트용), 실패면 null */
    private function makeOrder(int $time, int $member, bool $isBuild): ?array
    {
        $memberId = $this->memberIds[$member];
        $lines    = [];   // 상품 => 수량
        $parts    = [];
        if ($isBuild) {
            $parts = $this->buildParts(0.7);
            foreach ($parts as $productId) {
                $lines[$productId] = 1;
            }
        } else {
            $roll = $this->rng->nextFloat();
            $want = $roll < 0.55 ? 1 : ($roll < 0.85 ? 2 : 3);
            for ($try = 0; count($lines) < $want && $try < 10; $try++) {
                $productId = $this->pickProduct($this->pickCategory());
                if (! isset($lines[$productId])) {
                    $qty               = $this->rng->nextFloat();
                    $lines[$productId] = $qty < 0.85 ? 1 : ($qty < 0.97 ? 2 : 3);
                }
            }
        }

        $lineTotals = [];
        foreach ($lines as $productId => $quantity) {
            $lineTotals[] = $this->catalog[$productId][1] * $quantity;
        }
        $total  = array_sum($lineTotals);
        $failed = $this->rng->nextFloat() < self::FAIL_RATE;
        $points = 0;
        if (! $failed && $this->rng->nextFloat() < self::POINT_USE_RATE) {
            $balance = $this->balance($memberId, $time);
            if ($balance >= 1000) {   // 100원 단위, 잔액·주문 금액(1,000원은 결제하게)을 넘지 않게
                $points = max(0, intdiv(min($balance, $this->rng->getInt(1, 10) * 1000, $total - 1000), 100) * 100);
            }
        }
        $shares  = $points > 0 ? Checkout::splitPoints($points, $lineTotals) : array_fill(0, count($lines), 0);
        $orderId = $this->nextId['orders']++;
        $created = date('Y-m-d H:i:s', $time);

        $this->push('orders', [
            'id' => $orderId,
            // 실제 주문번호는 BM+날짜+무작위 16진수 6자. 여기선 겹치지 않게 번호를 36진수로 + 생성 표시 P
            'order_no' => 'BM' . date('Ymd', $time) . '-P' . str_pad(strtoupper(base_convert((string) $orderId, 10, 36)), 5, '0', STR_PAD_LEFT),
            'member_id' => $memberId, 'order_key' => hash('sha256', "perf:{$this->seed}:{$orderId}"),
            'items_total' => $total, 'points_used' => $points, 'paid_total' => $total - $points,
            'receiver_name' => $this->memberNames[$member], 'receiver_phone' => $this->memberPhones[$member],
            'address' => sprintf('시뮬레이션시 측정구 데이터로 %d (시뮬레이션 주소)', $this->rng->getInt(1, 999)),
            'created_at' => $created, 'updated_at' => $created,
        ]);
        $paymentId = $this->nextId['payments']++;
        $payment   = ['id' => $paymentId, 'order_id' => $orderId, 'provider' => 'mock', 'tid' => 'PERF-' . $orderId,
            'amount' => $total - $points, 'created_at' => $created];

        if ($failed) {   // 결제 실패: 결제 실패 + 주문 상품 전부 취소 (Checkout::failPayment와 같은 결과)
            $at = date('Y-m-d H:i:s', min($time + $this->rng->getInt(20, 120), $this->until - 1));
            $this->push('payments', $payment + ['status' => 'failed', 'fail_reason' => '시뮬레이션 결제 실패', 'approved_at' => null, 'updated_at' => $at]);
            foreach (array_keys($lines) as $i => $productId) {
                $itemId = $this->orderItem($orderId, $productId, $lines[$productId], $lineTotals[$i], 0, OrderStatus::CANCELLED, $created, $at);
                $this->statusLog($itemId, OrderStatus::PENDING_PAYMENT, OrderStatus::CANCELLED, 'system', null, $at);
            }

            return null;
        }

        $approvedTime = min($time + $this->rng->getInt(5, 60), $this->until - 1);
        $approved     = date('Y-m-d H:i:s', $approvedTime);
        $this->push('payments', $payment + ['status' => 'approved', 'fail_reason' => null, 'approved_at' => $approved, 'updated_at' => $approved]);
        if ($points > 0) {
            $this->usePoints($memberId, $points, $orderId, $approved);
        }

        // 배송 진행 시각 (주문 상품 모두 같이 움직인다고 단순화). 기준 시각을 넘은 단계는 아직 일어나지 않은 것
        $prepare  = $approvedTime + $this->rng->getInt(6 * 3600, 30 * 3600);
        $ship     = $prepare + $this->rng->getInt(12 * 3600, 36 * 3600);
        $deliver  = $ship + $this->rng->getInt(24 * 3600, 72 * 3600);
        $confirm  = $this->rng->nextFloat() < self::CONFIRM_RATE ? $deliver + $this->rng->getInt(86400, 10 * 86400) : PHP_INT_MAX;
        $cancel   = $points === 0 && $this->rng->nextFloat() < self::CANCEL_RATE ? $this->rng->getInt(0, count($lines) - 1) : -1;
        $cancelAt = $approvedTime + $this->rng->getInt(600, $prepare - $approvedTime);

        foreach (array_keys($lines) as $i => $productId) {
            $paid = $lineTotals[$i] - $shares[$i];
            if ($i === $cancel && $cancelAt < $this->until) {   // 상품 준비 전 고객 부분 취소
                $at     = date('Y-m-d H:i:s', $cancelAt);
                $itemId = $this->orderItem($orderId, $productId, $lines[$productId], $lineTotals[$i], $shares[$i], OrderStatus::CANCELLED, $created, $at);
                $this->statusLog($itemId, OrderStatus::PAID, OrderStatus::CANCELLED, 'member', $memberId, $at);
                $this->push('payment_cancels', ['payment_id' => $paymentId, 'order_item_id' => $itemId, 'amount' => $paid,
                    'points_restored' => 0, 'points_forfeited' => 0, 'reason' => OrderCancellation::CUSTOMER_REASON, 'created_at' => $at]);

                continue;
            }

            [$status, $from, $at, $actor] = match (true) {
                $confirm < $this->until => [OrderStatus::CONFIRMED, OrderStatus::DELIVERED, $confirm, 'member'],
                $deliver < $this->until => [OrderStatus::DELIVERED, OrderStatus::SHIPPING, $deliver, 'system'],
                $ship < $this->until    => [OrderStatus::SHIPPING, OrderStatus::PREPARING, $ship, 'system'],
                $prepare < $this->until => [OrderStatus::PREPARING, OrderStatus::PAID, $prepare, 'system'],
                default                 => [OrderStatus::PAID, OrderStatus::PENDING_PAYMENT, $approvedTime, 'system'],
            };
            $stamp  = date('Y-m-d H:i:s', $at);
            $itemId = $this->orderItem($orderId, $productId, $lines[$productId], $lineTotals[$i], $shares[$i], $status, $created, $stamp);
            $this->statusLog($itemId, $from, $status, $actor, $actor === 'member' ? $memberId : null, $stamp);

            $earn = PointLedger::earnAmountFor($paid);
            if ($status === OrderStatus::CONFIRMED && $earn > 0) {   // 구매확정 시각이 되면 적립 건이 생긴다 (drainEarns)
                $this->earns->insert([$memberId, $earn, $itemId, $confirm], [-$confirm, -(++$this->earnSeq)]);
            }
        }

        if ($approvedTime >= $this->windowStart) {
            $this->windowOrders[intdiv($approvedTime - $this->windowStart, 86400)][] = [$orderId, $memberId, $approvedTime, $lines];
        }
        if ($isBuild) {   // 이 주문으로 이어진 견적: 주문 1시간~6일 전에 저장 (가입·시작 전으로는 안 감)
            $this->buildOrders++;
            $this->plannedBuilds[] = [max($this->memberTimes[$member], $this->start, $time - $this->rng->getInt(3600, 6 * 86400)), $memberId, $parts];
        }

        return [$orderId, $memberId, $approvedTime, $lines];
    }

    private function orderItem(int $orderId, int $productId, int $quantity, int $lineTotal, int $points, string $status, string $created, string $updated): int
    {
        $id = $this->nextId['order_items']++;
        $this->push('order_items', [
            'id' => $id, 'order_id' => $orderId, 'product_id' => $productId, 'product_name' => $this->catalog[$productId][0],
            'unit_price' => $this->catalog[$productId][1], 'quantity' => $quantity, 'line_total' => $lineTotal,
            'points_used' => $points, 'paid_amount' => $lineTotal - $points, 'status' => $status,
            'created_at' => $created, 'updated_at' => $updated,
        ]);

        return $id;
    }

    private function statusLog(int $itemId, string $from, string $to, string $actor, ?int $actorId, string $at): void
    {
        $this->push('order_item_status_logs', ['order_item_id' => $itemId, 'from_status' => $from, 'to_status' => $to,
            'actor_type' => $actor, 'actor_id' => $actorId, 'created_at' => $at]);
    }

    // ---------------------------------------------------------------- 적립금 (PointLedger와 같은 규칙)

    /** 이 시각까지 구매확정된 적립을 적립 건으로 만든다 (만료 = 적립 + 1년) */
    private function drainEarns(int $time): void
    {
        while (! $this->earns->isEmpty() && $this->earns->top()[3] <= $time) {
            [$memberId, $amount, $itemId, $at] = $this->earns->extract();
            $id      = $this->nextId['point_entries']++;
            $expires = strtotime('+1 year', $at);
            $this->pointRow($id, $memberId, 'earn', $amount, $amount, date('Y-m-d H:i:s', $expires), null, $itemId, null, date('Y-m-d H:i:s', $at));
            $this->lots[$id]               = [$memberId, $expires, $amount];
            $this->memberLots[$memberId][] = $id;
        }
    }

    /** 쓸 수 있는 잔액. 그사이 만료된 적립 건은 그 만료 시각으로 소멸 줄을 남기고 목록에서 뺀다 */
    private function balance(int $memberId, int $time): int
    {
        $sum = 0;
        foreach ($this->memberLots[$memberId] ?? [] as $k => $lotId) {
            [, $expires, $remaining] = $this->lots[$lotId];
            if ($expires <= $time) {
                $this->expireLot($lotId);
                unset($this->memberLots[$memberId][$k]);
            } else {
                $sum += $remaining;
            }
        }

        return $sum;
    }

    /** 만료가 가까운(= 먼저 적립된) 건부터 뺀다. 호출 전에 balance()가 만료 건을 치웠다 */
    private function usePoints(int $memberId, int $amount, int $orderId, string $at): void
    {
        $left = $amount;
        foreach ($this->memberLots[$memberId] as $k => $lotId) {
            $take = min($left, $this->lots[$lotId][2]);
            $this->push('point_usages', ['order_id' => $orderId, 'earn_entry_id' => $lotId, 'amount' => $take, 'returned' => 0,
                'created_at' => $at, 'updated_at' => $at]);
            $this->lots[$lotId][2] -= $take;
            $this->dirty[$lotId]    = $this->lots[$lotId][2];
            if ($this->lots[$lotId][2] === 0) {
                unset($this->lots[$lotId], $this->memberLots[$memberId][$k]);
            }
            if (($left -= $take) === 0) {
                break;
            }
        }
        $this->pointRow($this->nextId['point_entries']++, $memberId, 'use', $amount, null, null, $orderId, null, null, $at);
    }

    private function expireLot(int $lotId): void
    {
        [$memberId, $expires, $remaining] = $this->lots[$lotId];
        $this->pointRow($this->nextId['point_entries']++, $memberId, 'expire', $remaining, null, null, null, null, $lotId,
            date('Y-m-d H:i:s', min($expires, $this->until - 1)));
        $this->dirty[$lotId] = 0;
        unset($this->lots[$lotId]);
    }

    /** 끝: 남은 구매확정 적립을 넣고, 기준 시각에 이미 만료된 건은 소멸 처리 (PointLedger::expire와 같은 결과, 날짜는 만료 시각) */
    private function finishPoints(): void
    {
        $this->drainEarns($this->until - 1);
        foreach ($this->lots as $lotId => [, $expires]) {
            if ($expires <= $this->until) {
                $this->expireLot($lotId);
            }
        }
    }

    /** point_entries 줄은 종류마다 칸이 달라 모든 칸을 채워 넣는다 (insertBatch는 줄마다 칸이 같아야 함) */
    private function pointRow(int $id, int $memberId, string $type, int $amount, ?int $remaining, ?string $expires,
        ?int $orderId, ?int $itemId, ?int $earnId, string $at): void
    {
        $this->push('point_entries', ['id' => $id, 'member_id' => $memberId, 'type' => $type, 'amount' => $amount,
            'remaining' => $remaining, 'expires_at' => $expires, 'order_id' => $orderId, 'order_item_id' => $itemId,
            'earn_entry_id' => $earnId, 'created_at' => $at]);
    }

    /** 사용·소멸로 바뀐 적립 건의 남은 금액을 한 번에 고친다 (적립 줄은 처음 금액으로 이미 들어가 있음) */
    private function applyRemaining(): void
    {
        $rows = [];
        foreach ($this->dirty as $id => $remaining) {
            $rows[] = ['id' => $id, 'remaining' => $remaining];
        }
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $this->db->table('point_entries')->updateBatch($chunk, 'id', self::BATCH);
        }
    }

    // ---------------------------------------------------------------- 저장 견적

    /**
     * 견적: 주문으로 이어진 것(주문을 만들 때 계획) + 나머지는 아무 때나 저장만 한 것. 시각 순으로 번호를 매긴다.
     * 이벤트 기간 안 견적은 저장 이벤트와, 실제 호환성 검사로 나온 문제마다 문제 이벤트를 남긴다 (저장 1~10분 전에 본 것으로).
     */
    private function makeBuilds(int $count): void
    {
        for ($i = count($this->plannedBuilds); $i < $count; $i++) {
            $time   = $this->rng->getInt($this->start, $this->until - 1);
            $member = $this->randomMember($time);
            $this->plannedBuilds[] = [max($time, $this->memberTimes[$member]), $this->memberIds[$member], $this->buildParts(0.5)];
        }
        usort($this->plannedBuilds, static fn ($a, $b) => $a[0] <=> $b[0]);

        $checker = new CompatibilityChecker($this->db, new ProductSpecs($this->db), new RuleRepository($this->db, new AdminActivity($this->db)));
        foreach ($this->plannedBuilds as [$time, $memberId, $parts]) {
            $id = $this->nextId['builds']++;
            $at = date('Y-m-d H:i:s', $time);
            $this->push('builds', ['id' => $id, 'member_id' => $memberId, 'name' => "시뮬레이션 견적 {$id}",
                'share_token' => $this->rng->getBytesFromString(self::TOKEN_CHARS, 22), 'created_at' => $at, 'updated_at' => $at]);
            foreach ($parts as $slot => $productId) {
                $this->push('build_items', ['build_id' => $id, 'slot' => $slot, 'product_id' => $productId]);
            }
            if ($time < $this->windowStart) {
                continue;
            }

            $day     = intdiv($time - $this->windowStart, 86400);
            $visitor = $this->visitor('m', $memberId);
            $this->buildEvents[$day][] = $this->event('build_save', $visitor, $memberId, null, null,
                ['build_id' => $id, 'products' => array_values($parts)], $time);
            foreach ($checker->check($parts)['problems'] as $problem) {
                $products = [];
                foreach ($problem['slots'] as $slot) {
                    if (isset($parts[$slot])) {
                        $products[] = $parts[$slot];
                    }
                }
                $this->buildEvents[$day][] = $this->event('build_problem', $visitor, $memberId, null, null,
                    ['rule' => (int) $problem['rule'], 'products' => $products], $time - $this->rng->getInt(60, 600));
            }
        }
    }

    // ---------------------------------------------------------------- 이벤트

    /**
     * 날마다: 결제 승인 주문은 조회 → 담기 → 주문서 → 결제를 그 회원의 방문자 번호로 남기고,
     * 결제하지 않은 주문서·담기·조회를 퍼널 비율(조회→담기 8%, 담기→주문서 40%, 주문서→결제 70%)에 맞게 더한다.
     * 하루치를 시각 순으로 정렬해 넣는다 (번호 순 ≈ 시각 순, 실제 기록과 같게).
     *
     * shortcut: 비율은 "이벤트 수" 기준이고, 30분 안 같은 상품 다시 조회(실제로는 기록 안 됨)를 거르지 않는다.
     *           퍼널을 방문자 단위로 정확히 맞춰야 하면 Task 3에서 세는 방식에 맞춰 바꾼다.
     */
    private function makeEvents(int $eventDays): void
    {
        $anonymous = max(10, count($this->memberIds) * 2);   // 비로그인 방문자 수

        for ($d = 0; $d < $eventDays; $d++) {
            $dayStart = $this->windowStart + $d * 86400;
            $events   = $this->buildEvents[$d] ?? [];
            $views    = $carts = 0;

            $paid = $this->windowOrders[$d] ?? [];
            foreach ($paid as [$orderId, $memberId, $time, $lines]) {
                $visitor = $this->visitor('m', $memberId);
                foreach ($lines as $productId => $quantity) {
                    $events[] = $this->event('product_view', $visitor, $memberId, $productId, null, null, $time - $this->rng->getInt(300, 3600));
                    $events[] = $this->event('cart_add', $visitor, $memberId, $productId, null, ['quantity' => $quantity], $time - $this->rng->getInt(120, 299));
                    $views++;
                    $carts++;
                }
                $events[] = $this->event('checkout_enter', $visitor, $memberId, null, null, null, $time - $this->rng->getInt(30, 110));
                $events[] = $this->event('payment_approved', $visitor, $memberId, null, $orderId, null, $time);
            }

            $members   = $this->membersBefore($dayStart);
            $checkouts = count($paid) + $this->roundRandom(count($paid) / self::CHECKOUT_TO_PAY - count($paid));
            $cartOnly  = $this->roundRandom($checkouts / self::CART_TO_CHECKOUT - $checkouts);
            // 결제 안 한 주문서 (담기·조회 뒤) + 주문서까지 안 간 담기 (조회 뒤): 담기·주문서는 로그인해야 하므로 회원
            for ($i = count($paid); $i < $checkouts + $cartOnly; $i++) {
                $memberId  = $this->memberIds[$this->rng->getInt(0, $members - 1)];
                $visitor   = $this->visitor('m', $memberId);
                $time      = $this->randomTimeIn($dayStart);
                $productId = $this->pickProduct($this->pickCategory());
                $events[]  = $this->event('product_view', $visitor, $memberId, $productId, null, null, $time - $this->rng->getInt(300, 3600));
                $events[]  = $this->event('cart_add', $visitor, $memberId, $productId, null, ['quantity' => 1], $time - $this->rng->getInt(120, 299));
                $views++;
                $carts++;
                if ($i < $checkouts) {
                    $events[] = $this->event('checkout_enter', $visitor, $memberId, null, null, null, $time);
                }
            }

            // 담지 않은 조회: 일부는 로그인 회원, 나머지는 비로그인 방문자
            $extraViews = max(0, $this->roundRandom($carts / self::VIEW_TO_CART) - $views);
            for ($i = 0; $i < $extraViews; $i++) {
                if ($this->rng->nextFloat() < self::MEMBER_VIEW_SHARE) {
                    $memberId = $this->memberIds[$this->rng->getInt(0, $members - 1)];
                    $visitor  = $this->visitor('m', $memberId);
                } else {
                    $memberId = null;
                    $visitor  = $this->visitor('a', $this->rng->getInt(1, $anonymous));
                }
                $events[] = $this->event('product_view', $visitor, $memberId, $this->pickProduct($this->pickCategory()), null, null, $this->randomTimeIn($dayStart));
            }

            usort($events, static fn ($a, $b) => $a['created_at'] <=> $b['created_at']);
            foreach ($events as $event) {
                $this->push('events', $event);
            }
        }
    }

    /** 이벤트 한 줄 (모든 칸을 채움). 기간 시작보다 앞선 시각(첫날 주문의 앞 단계)은 시작 시각으로 */
    private function event(string $type, string $visitor, ?int $memberId, ?int $productId, ?int $orderId, ?array $data, int $time): array
    {
        return ['type' => $type, 'visitor_id' => $visitor, 'member_id' => $memberId, 'product_id' => $productId, 'order_id' => $orderId,
            'data' => $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s', max($this->windowStart, $time))];
    }

    /** 방문자 번호(22자, bm_vid와 같은 글자): 회원마다·비로그인 방문자마다 하나로 고정 (시드에서 계산) */
    private function visitor(string $kind, int $number): string
    {
        return substr(strtr(base64_encode(hash('sha256', "perf:{$this->seed}:{$kind}:{$number}", true)), '+/', '-_'), 0, 22);
    }

    /** 소수를 확률로 반올림 (2.3 → 30% 확률로 3), 작은 규모에서도 평균이 비율과 같게 */
    private function roundRandom(float $value): int
    {
        $floor = (int) floor($value);

        return $floor + ($this->rng->nextFloat() < $value - $floor ? 1 : 0);
    }

    // ---------------------------------------------------------------- 넣기

    private function push(string $table, array $row): void
    {
        if ($this->dry) {
            return;
        }
        $this->buffers[$table][] = $row;
        $this->written[$table]   = ($this->written[$table] ?? 0) + 1;
        if (count($this->buffers[$table]) >= self::BATCH) {
            $this->flush($table);
        }
    }

    /** 이 표와 그 앞(부모) 표들에 모인 줄을 넣는다 */
    private function flush(string $table): void
    {
        foreach (self::TABLES as $name) {
            if (($this->buffers[$name] ?? []) !== []) {
                $this->db->table($name)->insertBatch($this->buffers[$name], null, self::BATCH);
                $this->buffers[$name] = [];
            }
            if ($name === $table) {
                return;
            }
        }
    }
}
