<?php

namespace Tests\Services;

use App\Services\Mail\FileMailer;
use App\Services\Mail\Mailer;
use App\Services\PointExpiryNotice;
use BuildMate\Shared\Db;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\ResetTables;

/**
 * 적립금 소멸 예정 안내 메일 (3단계 Task 7 추가, 2026-12-03 사용자 요청).
 *
 * 정책: 적립금은 받은 날부터 1년 동안 쓸 수 있다. 소멸 30일 전에 회원에게 안내 메일을 한 번 보낸다.
 * 각 테스트가 잡는 고장:
 * - 30일 밖이거나 이미 지났거나 다 쓴 적립금까지 안내함
 * - 같은 적립 건을 매일 실행할 때마다 다시 안내함 (스팸)
 * - 한 회원의 여러 적립 건을 메일 여러 통으로 보냄
 * - 메일 발송이 실패했는데 "보냄"으로 표시되어 영영 안내되지 않음
 * 시각을 인자로 넘겨 날짜 경계를 고정한다.
 */
final class PointExpiryNoticeTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;

    private const NOW = '2026-12-02 12:00:00';

    private BaseConnection $database;
    private int $memberId;

    /** 보낸 메일을 기록만 하는 모의 메일 발송기 */
    private Mailer $mailer;

    protected function setUp(): void
    {
        parent::setUp();

        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        $this->database = db_connect();
        $this->memberId = $this->member('saver@test.local');
        $this->mailer   = new class () implements Mailer {
            /** @var list<array{to: string, subject: string, body: string}> */
            public array $sent = [];

            public function send(string $to, string $subject, string $body): void
            {
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            }
        };
    }

    protected function tearDown(): void
    {
        ResetTables::clear(Db::connect(getenv('DB_TEST_NAME')));
        parent::tearDown();
    }

    private function member(string $email): int
    {
        $now = date('Y-m-d H:i:s');
        $this->database->table('members')->insert([
            'email' => $email, 'password_hash' => 'x', 'name' => '적립회원', 'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->database->insertID();
    }

    /** 적립 건 하나 (만료 = NOW 기준 상대 시각) */
    private function lot(int $remaining, string $expiresIn, ?int $memberId = null): int
    {
        $this->database->table('point_entries')->insert([
            'member_id' => $memberId ?? $this->memberId, 'type' => 'earn', 'amount' => max($remaining, 1000), 'remaining' => $remaining,
            'expires_at' => date('Y-m-d H:i:s', strtotime($expiresIn, strtotime(self::NOW))), 'created_at' => '2026-01-01 00:00:00',
        ]);

        return (int) $this->database->insertID();
    }

    private function notifiedAt(int $lotId): ?string
    {
        return $this->database->table('point_entries')->select('expiry_notified_at')->where('id', $lotId)->get()->getRow()->expiry_notified_at;
    }

    private function notice(?Mailer $mailer = null): PointExpiryNotice
    {
        return new PointExpiryNotice($this->database, $mailer ?? $this->mailer);
    }

    /** 30일 안에 소멸하는 적립 건들을 회원당 메일 한 통으로 안내하고, 보낸 건에 안내 시각을 남긴다 (30일째 당일 포함) */
    public function test_mails_member_once_for_points_expiring_within_30_days(): void
    {
        $soon = $this->lot(3000, '+20 days');   // 2026-12-22 소멸
        $edge = $this->lot(2000, '+30 days');   // 2027-01-01 소멸 (경계: 포함)

        $result = $this->notice()->send(self::NOW);

        $this->assertSame(['members' => 1, 'lots' => 2], $result);
        $this->assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        $this->assertSame('saver@test.local', $mail['to']);
        $this->assertStringContainsString('5,000원', $mail['subject']);
        foreach (['3,000원', '2026.12.22', '2,000원', '2027.01.01', '/points.php'] as $text) {
            $this->assertStringContainsString($text, $mail['body']);
        }
        $this->assertSame([self::NOW, self::NOW], [$this->notifiedAt($soon), $this->notifiedAt($edge)]);
    }

    /** 매일 실행해도 같은 적립 건은 한 번만 안내한다 */
    public function test_second_run_sends_nothing(): void
    {
        $this->lot(3000, '+20 days');
        $this->notice()->send(self::NOW);

        $result = $this->notice()->send(date('Y-m-d H:i:s', strtotime('+1 day', strtotime(self::NOW))));

        $this->assertSame(['members' => 0, 'lots' => 0], $result);
        $this->assertCount(1, $this->mailer->sent);
    }

    /** 30일보다 남았거나, 이미 소멸일이 지났거나, 다 쓴 적립 건은 안내하지 않는다 */
    public function test_skips_lots_outside_window_or_used_up(): void
    {
        $later   = $this->lot(3000, '+31 days');
        $expired = $this->lot(3000, '-1 day');
        $usedUp  = $this->lot(0, '+10 days');

        $result = $this->notice()->send(self::NOW);

        $this->assertSame(['members' => 0, 'lots' => 0], $result);
        $this->assertSame([], $this->mailer->sent);
        $this->assertSame([null, null, null], [$this->notifiedAt($later), $this->notifiedAt($expired), $this->notifiedAt($usedUp)]);
    }

    /** 회원마다 자기 메일 주소로 자기 적립금만 */
    public function test_each_member_gets_own_mail(): void
    {
        $otherId = $this->member('other@test.local');
        $this->lot(3000, '+20 days');
        $this->lot(7000, '+25 days', $otherId);

        $this->notice()->send(self::NOW);

        $byAddress = array_column($this->mailer->sent, null, 'to');
        $this->assertEqualsCanonicalizing(['saver@test.local', 'other@test.local'], array_keys($byAddress));
        $this->assertStringContainsString('3,000원', $byAddress['saver@test.local']['subject']);
        $this->assertStringContainsString('7,000원', $byAddress['other@test.local']['subject']);
        $this->assertStringNotContainsString('7,000원', $byAddress['saver@test.local']['body']);
    }

    /** 메일 발송이 실패하면 안내 표시를 남기지 않는다: 다음 실행에서 다시 보낸다 */
    public function test_failed_mail_is_retried_next_run(): void
    {
        $lotId   = $this->lot(3000, '+20 days');
        $failing = new class () implements Mailer {
            public function send(string $to, string $subject, string $body): void
            {
                throw new RuntimeException('메일 서버 응답 없음');
            }
        };

        $first = $this->notice($failing)->send(self::NOW);

        $this->assertSame(['members' => 0, 'lots' => 0], $first);
        $this->assertNull($this->notifiedAt($lotId));
        $this->assertSame(['members' => 1, 'lots' => 1], $this->notice()->send(self::NOW));
    }

    /** 파일 발송기(개발용): 실제 메일 대신 받는 사람·제목·본문을 보관함 폴더에 파일로 남긴다 */
    public function test_file_mailer_writes_message_to_outbox(): void
    {
        $dir = sys_get_temp_dir() . '/bm-outbox-' . bin2hex(random_bytes(4));

        (new FileMailer($dir))->send('saver@test.local', '[BuildMate] 안내', "본문 첫 줄\n둘째 줄");

        $files = glob($dir . '/*.txt');
        $this->assertCount(1, $files);
        $content = file_get_contents($files[0]);
        foreach (['To: saver@test.local', 'Subject: [BuildMate] 안내', "본문 첫 줄\n둘째 줄"] as $text) {
            $this->assertStringContainsString($text, $content);
        }
        array_map('unlink', $files);
        rmdir($dir);
    }
}
