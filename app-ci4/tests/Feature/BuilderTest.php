<?php

namespace Tests\Feature;

use App\Database\Seeds\CatalogSeeder;
use App\Database\Seeds\RuleSeeder;
use App\Database\Seeds\SpecSeeder;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * PC 견적 화면 GET /builder 와 즉시 검사 API GET /api/builder/check (5단계 Task 9). 구현보다 먼저 썼다.
 * 견적 계산은 Tests\Services\PcBuilderTest. 여기서는 웹 경계를 본다:
 * - 로그인 없이 열림, 칸 7개와 "고르기"·"바꾸기"·"빼기" 주소
 * - 고르기 목록(6단계 Task 7): pick=칸 → 그 칸의 판매 중 상품 20개씩, 이름 검색·정렬·쪽, 품절은 고를 수 없음, 다른 칸은 그대로
 * - 문제·안내 문구·추천("이걸로 바꾸기" = 그 칸만 바뀐 /builder 주소), 빠진 부품 안내(숨김 상품 이름은 안 보임)
 * - 사람이 쓴 글(규칙 안내 문구)은 이스케이프
 * - API는 같은 결과를 JSON으로, 이상한 주소 값에도 200
 */
final class BuilderTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private BaseConnection $database;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        db_connect()->resetTransStatus();
        $this->seed(CatalogSeeder::class);
        $this->seed(SpecSeeder::class);
        $this->seed(RuleSeeder::class);
        $this->database = db_connect();

        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => 'builder@test.local', 'password_hash' => password_hash('pass1234!', PASSWORD_DEFAULT),
            'name' => '견적회원', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->memberId = (int) $this->database->insertID();
        // 공유 응답 객체가 이전 요청의 쿠키를 들고 있지 않게 (5단계 Task 7에서 알게 된 점)
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
    }

    protected function tearDown(): void
    {
        service('superglobals')->unsetCookie('bm_auth');
        service('superglobals')->unsetCookie('bm_build_cart');
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private int $memberId;

    private function login(): void
    {
        service('superglobals')->setCookie('bm_auth', service('sharedAuth')->attempt('builder@test.local', 'pass1234!'));
    }

    private function addBuild(array $parts): TestResponse
    {
        return $this->post('/builder/cart', $parts + ['csrf_test_name' => service('security')->getHash()]);
    }

    /** @return array<int, int> 상품 번호 => 장바구니 수량 */
    private function cart(): array
    {
        $rows = $this->database->table('cart_items')->where('member_id', $this->memberId)->get()->getResultArray();

        return array_map('intval', array_column($rows, 'quantity', 'product_id'));
    }

    private static function location(TestResponse $result): string
    {
        return $result->response()->getHeaderLine('Location');
    }

    private function product(string $name): int
    {
        return (int) $this->database->table('products')->select('id')->like('name', $name, 'after')->get()->getRow()->id;
    }

    /** 인텔 CPU + AM5 보드 + DDR4 → 문제 2건 */
    private function twoProblems(): array
    {
        return ['cpu' => $this->product('코어 i5-14400F'), 'mainboard' => $this->product('TUF GAMING B650-PLUS'), 'memory' => $this->product('DDR4-3200')];
    }

    private static function body(TestResponse $result): string
    {
        return html_entity_decode($result->getBody(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function test_empty_builder_shows_seven_slots(): void
    {
        $result = $this->get('/builder');

        $result->assertStatus(200);
        $body = self::body($result);
        $this->assertStringContainsString('PC 견적', $body);
        foreach (['cpu', 'mainboard', 'memory', 'gpu', 'storage', 'psu', 'case'] as $slot) {
            $this->assertStringContainsString('href="/builder?pick=' . $slot . '#slot-' . $slot . '"', $body);
        }
        // 고르기를 누르기 전에는 상품을 하나도 싣지 않는다 (상품 5만 개에서 화면이 7.4MB였던 이유)
        $this->assertStringNotContainsString('picker', $body);
        $this->assertStringNotContainsString('<option', $body);
        $this->assertStringContainsString('href="/builder" aria-current="page"', $body, '머리글 "PC 견적"이 지금 화면');
    }

    public function test_problems_and_alternatives_are_shown(): void
    {
        $parts  = $this->twoProblems();
        $result = $this->get('/builder?' . http_build_query($parts));

        $result->assertStatus(200);
        $body = self::body($result);
        // 고른 칸: 부품 이름, "바꾸기"(견적은 그대로 + pick), "빼기"(그 칸만 뺀 주소)
        $this->assertStringContainsString('href="/products/' . $parts['mainboard'] . '"', $body);
        $this->assertStringContainsString('href="/builder?' . http_build_query($parts + ['pick' => 'mainboard']) . '#slot-mainboard"', $body);
        $this->assertStringContainsString('href="/builder?' . http_build_query(['cpu' => $parts['cpu'], 'memory' => $parts['memory']]) . '"', $body);
        $this->assertStringContainsString('CPU와 메인보드의 소켓이 다릅니다', $body);
        $this->assertStringContainsString('CPU 소켓 LGA1700 · 메인보드 소켓 AM5', $body);
        $this->assertStringContainsString('문제 2건', $body);

        // 추천 링크 = 메인보드 칸만 바뀐 주소 (칸 순서 그대로)
        $swap = http_build_query(['cpu' => $parts['cpu'], 'mainboard' => $this->product('PRIME Z790-P D5'), 'memory' => $parts['memory']]);
        $this->assertStringContainsString('href="/builder?' . $swap . '"', $body);
        $this->assertStringContainsString('이걸로 바꾸기', $body);
    }

    // ----- 부품 고르기 (6단계 Task 7, 사용자 결정: 견적 화면 안에서 검색해 고르기) -----

    public function test_picker_lists_the_slot_products_and_keeps_the_other_parts(): void
    {
        $cpu  = $this->product('코어 i5-14400F');
        $case = $this->product('LANCOOL 216');   // 품절
        $open = $this->product('MasterBox Q300L');
        $body = self::body($this->get("/builder?cpu={$cpu}&pick=case"));

        // 고르는 주소 = 다른 칸 그대로 + 이 칸, pick은 빠진다 (공유 주소 모양이 예전과 같다)
        $this->assertStringContainsString('href="/builder?' . http_build_query(['cpu' => $cpu, 'case' => $open]) . '"', $body);
        $this->assertStringNotContainsString("case={$case}", $body, '품절은 보이지만 고를 수 없다');
        $this->assertStringContainsString('LANCOOL 216', $body);
        $this->assertStringNotContainsString('지포스 RTX', $body, '다른 칸의 상품은 없다');
        // 검색해도 고른 부품이 남는다
        $this->assertMatchesRegularExpression('/<input type="hidden" name="cpu" value="' . $cpu . '">/', $body);
        $this->assertMatchesRegularExpression('/<input type="hidden" name="pick" value="case">/', $body);

        $psu = self::body($this->get('/builder?pick=psu'));
        $this->assertStringContainsString('FOCUS GX-850', $psu);
        $this->assertStringNotContainsString('MAXWELL', $psu, '숨김 상품은 고를 수 없다');
    }

    public function test_picker_search_sort_and_pages(): void
    {
        $category = (int) $this->database->table('categories')->select('id')->where('slug', 'cpu')->get()->getRow()->id;
        $now      = date('Y-m-d H:i:s');
        foreach (range(1, 25) as $n) {
            $this->database->table('products')->insert([
                'category_id' => $category, 'brand' => '테스트', 'name' => sprintf('고르기 CPU %02d', $n), 'price' => 1000 * $n,
                'stock' => 5, 'status' => 'on_sale', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $gpu    = $this->product('지포스 RTX 4070 SUPER');
        $base   = ['gpu' => $gpu, 'pick' => 'cpu', 'q' => '고르기 CPU', 'sort' => 'price_desc'];
        $first  = self::body($this->get('/builder?' . http_build_query($base)));
        $second = self::body($this->get('/builder?' . http_build_query($base + ['page' => 2])));

        $this->assertStringContainsString('25개', $first);
        $this->assertStringContainsString('고르기 CPU 25', $first);
        $this->assertStringNotContainsString('고르기 CPU 05', $first);
        $this->assertStringContainsString('고르기 CPU 05', $second);
        $this->assertStringNotContainsString('고르기 CPU 06', $second);
        $this->assertStringNotContainsString('코어 i5', $first);
        // 쪽·정렬 링크는 견적과 검색어를 유지한다
        $this->assertStringContainsString('href="/builder?' . http_build_query($base + ['page' => 2]) . '#slot-cpu"', $first);
        $this->assertStringContainsString('href="/builder?' . http_build_query(array_replace($base, ['sort' => 'name'])) . '#slot-cpu"', $first);

        $none = self::body($this->get('/builder?pick=cpu&q=' . rawurlencode('<b>없는 부품')));
        $this->assertStringContainsString("에 맞는 CPU가 없습니다", $none);
    }

    public function test_picker_marks_the_chosen_part_and_escapes_the_search_word(): void
    {
        $cpu  = $this->product('코어 i5-14400F');
        $body = self::body($this->get("/builder?cpu={$cpu}&pick=cpu"));
        $this->assertStringContainsString('지금 고른 부품', $body);

        $raw = $this->get('/builder?pick=cpu&q=' . rawurlencode('"><script>alert(1)</script>'))->getBody();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $raw);
    }

    public function test_odd_picker_values_are_ignored(): void
    {
        foreach (['pick=cooler', 'pick[]=cpu', 'pick='] as $query) {
            $result = $this->get("/builder?{$query}");
            $result->assertStatus(200);
            $this->assertStringNotContainsString('picker', self::body($result), $query);
        }
        foreach (['q[]=a&sort[]=b&page[]=1', 'page=99999999999999999999', 'sort=nope&page=-1'] as $query) {
            $result = $this->get("/builder?pick=cpu&{$query}");
            $result->assertStatus(200);
            $this->assertStringContainsString('picker', self::body($result), $query);
        }
    }

    /** 7단계 Task 3: 저장 결과 값(save)이 배열이면 500이 아니라 안내 없이 보통 화면 */
    public function test_array_save_result_is_ignored(): void
    {
        $result = $this->get('/builder?save[]=limit&cart[]=done&skip=x');
        $result->assertStatus(200);
        $this->assertStringNotContainsString('저장하지 못했습니다', self::body($result));
    }

    public function test_removed_part_notice_hides_the_product_name(): void
    {
        $result = $this->get('/builder?psu=' . $this->product('MAXWELL PRO 600W') . '&cpu=abc&gpu[]=1');

        $result->assertStatus(200);
        $body = self::body($result);
        $this->assertStringContainsString('고른 파워는 지금 판매하지 않는 상품이라 뺐습니다', $body);
        $this->assertStringNotContainsString('MAXWELL', $body);
    }

    public function test_rule_message_is_escaped(): void
    {
        $this->database->table('compatibility_rules')->where('kind', 'option_match')->update(['message' => '<script>alert(1)</script> 소켓 확인']);

        $raw = $this->get('/builder?' . http_build_query($this->twoProblems()))->getBody();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $raw);
        $this->assertStringContainsString('소켓 확인', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_api_returns_the_same_review_as_json(): void
    {
        $parts  = $this->twoProblems();
        $result = $this->get('/api/builder/check?' . http_build_query($parts) . '&storage=abc');

        $result->assertStatus(200);
        $this->assertStringContainsString('application/json', $result->response()->getHeaderLine('Content-Type'));
        $json = json_decode($result->getJSON(), true);

        $this->assertSame($parts, $json['query']);
        $this->assertSame(['CPU 소켓 ↔ 메인보드 소켓', '메모리 규격 ↔ 메인보드 메모리 규격'], array_column($json['problems'], 'name'));
        $this->assertSame($parts['cpu'], $json['parts']['cpu']['id']);
        $this->assertNull($json['parts']['storage']);
        $this->assertSame('problem', $json['slots']['mainboard']['state']);
        $this->assertCount(3, $json['alternatives']['mainboard']);
        $this->assertSame(['파워', '케이스'], $json['missing']);
        $this->assertIsInt($json['total']);
        $this->assertArrayNotHasKey('candidates', $json, 'API는 고르기 목록을 싣지 않는다');
    }

    // ----- 견적 전체 장바구니 담기 (사용자 요청으로 Task 9에 더함: 설계 5.1 "한 번에 장바구니") -----

    public function test_cart_button_shows_how_many_parts_will_be_added(): void
    {
        $body = self::body($this->get('/builder?' . http_build_query($this->twoProblems())));

        $this->assertStringContainsString('action="/builder/cart"', $body);
        $this->assertStringContainsString('견적 부품 3개 장바구니에 담기', $body);
        $this->assertStringContainsString('로그인하면 바로 담깁니다', $body, '비로그인에게는 로그인 뒤 담긴다고 알린다');
        $this->assertStringNotContainsString('action="/builder/cart"', self::body($this->get('/builder')), '고른 부품이 없으면 버튼 없음');
    }

    public function test_member_adds_the_whole_build_to_the_cart(): void
    {
        $this->login();
        $parts  = $this->twoProblems();
        $result = $this->addBuild(array_map('strval', $parts));

        $result->assertStatus(303);
        $this->assertStringEndsWith('/builder?' . http_build_query($parts + ['cart' => 'done', 'added' => 3]), self::location($result));
        $this->assertEquals(array_fill_keys(array_values($parts), 1), $this->cart());   // 순서 무관

        $body = self::body($this->get('/builder?' . http_build_query($parts + ['cart' => 'done', 'added' => 3])));
        $this->assertStringContainsString('견적 부품 3개를 장바구니에 담았습니다.', $body);
        $this->assertStringContainsString('href="/cart.php"', $body);
    }

    public function test_refused_parts_are_listed_and_the_rest_stay_in_the_cart(): void
    {
        $this->login();
        // 품절 케이스는 견적에는 남지만(공유 링크 보존) 담기에서 거부된다
        $parts  = $this->twoProblems() + ['case' => $this->product('LANCOOL 216')];
        $result = $this->addBuild(array_map('strval', $parts));

        $done = http_build_query($parts + ['cart' => 'done', 'added' => 3, 'skip' => ['case' => 'sold_out']]);
        $this->assertStringEndsWith('/builder?' . $done, self::location($result));
        $this->assertCount(3, $this->cart());
        $this->assertArrayNotHasKey($parts['case'], $this->cart());

        $body = self::body($this->get('/builder?' . $done));
        $this->assertStringContainsString('견적 부품 3개를 장바구니에 담았습니다. 담지 못한 부품: 케이스(품절)', $body);
    }

    public function test_guest_logs_in_first_and_the_build_is_added_after_login(): void
    {
        $parts = $this->twoProblems();
        $query = http_build_query($parts);

        // 1) 비로그인 담기 → 로그인 화면 (돌아올 곳 = 같은 견적 + cart=resume), 담을 견적은 쿠키에
        $result = $this->addBuild(array_map('strval', $parts));
        $result->assertStatus(303);
        $this->assertStringEndsWith('/login.php?return=' . rawurlencode("/builder?{$query}&cart=resume") . '&reason=cart', self::location($result));
        $this->assertSame($query, $result->response()->getCookie('bm_build_cart')->getValue());
        $this->assertSame([], $this->cart());

        // 2) 로그인하고 돌아오면 담고, 결과 주소로 보낸 뒤 쿠키를 지운다
        Services::resetSingle('response');
        Services::resetSingle('redirectresponse');
        $this->login();
        service('superglobals')->setCookie('bm_build_cart', $query);
        $back = $this->get("/builder?{$query}&cart=resume");

        $back->assertStatus(303);
        $this->assertStringEndsWith('/builder?' . http_build_query($parts + ['cart' => 'done', 'added' => 3]), self::location($back));
        $this->assertEquals(array_fill_keys(array_values($parts), 1), $this->cart());   // 순서 무관
        $this->assertSame('', $back->response()->getCookie('bm_build_cart')->getValue(), '한 번 쓰면 지운다 (새로고침해도 두 번 담기지 않게)');
    }

    public function test_resume_link_alone_adds_nothing(): void
    {
        $this->login();
        $query = http_build_query($this->twoProblems());

        // 담기 버튼(POST + CSRF)을 거치지 않은 resume 주소: 남이 보낸 링크로 장바구니가 바뀌면 안 된다
        $this->get("/builder?{$query}&cart=resume")->assertStatus(200);
        $this->assertSame([], $this->cart());

        // 쿠키의 견적과 주소의 견적이 다르면 담지 않는다
        service('superglobals')->setCookie('bm_build_cart', 'cpu=' . $this->product('코어 i5-14400F'));
        $this->get("/builder?{$query}&cart=resume")->assertStatus(200);
        $this->assertSame([], $this->cart());
    }

    public function test_cart_post_needs_csrf(): void
    {
        $this->login();
        // 테스트 환경에서는 CSRF 거부가 예외로 올라온다 (개발·운영에서는 403 화면, check-builder.sh가 확인)
        $this->expectException(SecurityException::class);
        $this->post('/builder/cart', array_map('strval', $this->twoProblems()));
    }
}
