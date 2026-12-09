<?php

namespace Tests\Feature\Admin;

use BuildMate\Shared\Db;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\ResetTables;

/**
 * 통계 JSON API (6단계 Task 3): GET /admin/api/stats/{sales,funnel,orders,builds,deals,points}
 *
 * - 관리자 로그인이 없으면 로그인 화면으로 보내지 않고 401 JSON (API를 부르는 쪽은 화면이 아니라 JS)
 * - 개인정보가 없는 합계라 조회 전용(viewer)도 본다 (dashboard.view)
 * - 기간이 틀리면 422 JSON + 이유. 숫자의 정의는 Tests\Services\StatsTest
 */
final class AdminStatsApiTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    protected function setUp(): void
    {
        parent::setUp();
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function loginAs(string $role): void
    {
        $id = Services::adminAccounts(false)->create(null, "{$role}@test.local", "{$role} 관리자", $role, 'admin-pass-1234');
        $this->withSession(['admin_id' => $id, 'admin_login_at' => time(), 'admin_seen_at' => time()]);
    }

    private function json(TestResponse $result): array
    {
        return json_decode($result->response()->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_without_login_answers_401_json_not_redirect(): void
    {
        $result = $this->get('/admin/api/stats/sales');

        $result->assertStatus(401);
        $this->assertStringContainsString('application/json', $result->response()->getHeaderLine('Content-Type'));
        $this->assertArrayHasKey('error', $this->json($result));
    }

    public function test_viewer_can_read_every_endpoint(): void
    {
        $this->loginAs('viewer');
        $keys = [
            'sales'  => ['sales', 'today'],
            'funnel' => ['funnel'],
            'orders' => ['orders'],
            'builds' => ['conversion', 'problems'],
            'deals'  => ['deals'],
            'points' => ['points'],
        ];

        foreach ($keys as $name => $expected) {
            $result = $this->get("/admin/api/stats/{$name}?from=2026-12-01&to=2026-12-07&unit=day");
            $result->assertStatus(200);
            $body = $this->json($result);
            $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-07', 'unit' => 'day'], $body['period'], $name);
            $this->assertArrayHasKey('rolled_at', $body, $name);   // 집계 기준 시각 (집계 전이면 null)
            foreach ($expected as $key) {
                $this->assertArrayHasKey($key, $body, $name);
            }
        }
        $this->assertCount(7, $this->json($this->get('/admin/api/stats/sales?from=2026-12-01&to=2026-12-07'))['sales']['series']);
    }

    public function test_bad_period_answers_422_with_reason(): void
    {
        $this->loginAs('viewer');

        $result = $this->get('/admin/api/stats/sales?from=2026-12-05&to=2026-12-01');

        $result->assertStatus(422);
        $this->assertNotSame('', $this->json($result)['error']);
    }

    public function test_unknown_stat_is_404(): void
    {
        $this->loginAs('owner');

        $this->expectException(PageNotFoundException::class);
        $this->get('/admin/api/stats/secrets');
    }
}
