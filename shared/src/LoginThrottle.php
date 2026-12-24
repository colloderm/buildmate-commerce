<?php

declare(strict_types=1);

namespace BuildMate\Shared;

use PDO;

/**
 * 로그인 실패 제한 (2단계 Task 8에서 SharedAuth 안에 만들고, 4단계 Task 1에서 고객·관리자가 함께 쓰도록 꺼냄).
 *
 * 규칙 두 가지. 둘 중 하나에 걸리면 잠근다.
 * - 이메일: 같은 이메일로 LOCK_WINDOW_SECONDS(10분) 안에 MAX_FAILURES(5)번 틀림
 * - 접속 주소(IP): 같은 IP에서 10분 안에 MAX_IP_FAILURES(20)번 틀림. 이메일을 바꿔 가며 시도하는 것을 막는다 (11단계 Task 1).
 *   회사·통신사처럼 여러 사람이 IP 하나를 함께 쓰기도 해서 이메일보다 넉넉하게 둔다
 * 비밀번호를 확인하기 전에 begin()으로 시도를 먼저 적고, 맞았으면 clear()로 지운다. 확인이 끝난 뒤에 적으면
 * 확인하는 0.2초 사이에 한꺼번에 들어온 요청이 모두 "아직 5번이 안 됨"으로 통과한다 (14단계, 15번 중 15번이 통과했음).
 *
 * 잠금은 따로 저장하지 않고 "최근 10분 실패 수"로 판단하므로, 가장 오래된 실패가 10분을 넘기면 저절로 풀린다.
 *
 * scope: 'member'(고객, SharedAuth) / 'admin'(관리자, CI4 AdminAuth). 규칙은 이 클래스 하나지만 기록은 scope별로
 * 따로 세어, 관리자 화면에서 틀린 횟수가 같은 이메일의 고객 계정을 잠그지 않는다(반대도 같음).
 *
 * IP는 개인정보라 판단에 필요한 10분만 둔다: 새 시도를 적을 때마다 지난 기록을 지운다.
 */
final class LoginThrottle
{
    public const MAX_FAILURES = 5;
    public const MAX_IP_FAILURES = 20;
    public const LOCK_WINDOW_SECONDS = 600;

    /** 같은 이메일·IP의 다른 시도가 적히기를 기다리는 시간(초). 보통 몇 ms면 끝난다 */
    private const WAIT_SECONDS = 5;

    /** 세는 단위로 바꾼 접속 주소. 모르면 null = IP 기준은 쓰지 않는다 */
    private readonly ?string $ip;

    /**
     * @param string|null $ip          접속 주소(REMOTE_ADDR). 방문자가 보낸 X-Forwarded-For를 그대로 넘기면 안 된다(바꿔 가며 제한을 피함):
     *                                 믿을 수 있는 터널이 준 값만 nginx 시연 문이 REMOTE_ADDR로 바꿔 준다
     * @param string|null $publicEmail 비밀번호를 공개한 체험 계정. 이메일로는 잠그지 않는다:
     *                                 지킬 비밀번호가 없는데 아무나 5번 틀려서 다른 방문자까지 막을 수 있다. IP 제한은 그대로 받는다
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $scope,
        ?string $ip = null,
        private readonly ?string $publicEmail = null,
    ) {
        $this->ip = self::ipKey($ip);
    }

    /** 지금 이 이메일로(또는 이 IP에서) 로그인할 수 없는지. 로그인 화면이 잠김 안내 문구를 고를 때도 쓴다 */
    public function isLocked(string $email): bool
    {
        if ($this->ip !== null && $this->recentFailures('ip', $this->ip) >= self::MAX_IP_FAILURES) {
            return true;
        }
        if ($this->publicEmail !== null && $this->emailHash($email) === $this->emailHash($this->publicEmail)) {
            return false;
        }

        return $this->recentFailures('email_hash', $this->emailHash($email)) >= self::MAX_FAILURES;
    }

    /** @param 'ip'|'email_hash' $column 코드가 정한 칸 이름만 (입력값이 아님) */
    private function recentFailures(string $column, string $value): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM login_attempts
              WHERE scope = :scope AND {$column} = :value AND attempted_at > :since",
        );
        $stmt->execute([
            'scope' => $this->scope,
            'value' => $value,
            'since' => date('Y-m-d H:i:s', time() - self::LOCK_WINDOW_SECONDS),
        ]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * 비밀번호를 확인해도 되는지 묻고, 되면 시도를 한 줄 적는다 (10분이 지난 기록도 이때 지운다).
     * 비밀번호가 틀리면 이 줄이 그대로 실패 기록이 된다. 맞으면 clear(), 실패로 세지 않으려면 forget()을 부른다.
     *
     * "세기 → 적기"를 MySQL 이름 잠금(GET_LOCK) 안에서 해서, 같은 이메일·같은 IP의 시도는 한 줄로 선다.
     * 비밀번호 확인은 잠금 밖이라 다른 사람의 로그인을 기다리게 하지 않는다.
     * 잠금은 늘 이메일 → IP 순서로 잡는다: 순서가 같으면 서로 상대를 기다리며 멈추는 일(교착)이 없다.
     *
     * @return int|null 적은 줄의 번호. 잠겨 있으면 null (적지 않으므로 계속 두드려도 잠금이 늘어나지 않는다)
     */
    public function begin(string $email): ?int
    {
        $names = ["bm_login_{$this->scope}_" . substr($this->emailHash($email), 0, 40)];   // 잠금 이름은 64자까지
        if ($this->ip !== null) {
            $names[] = "bm_login_{$this->scope}_{$this->ip}";
        }

        $held = [];
        try {
            foreach ($names as $name) {
                if (! $this->namedLock('SELECT GET_LOCK(?, ' . self::WAIT_SECONDS . ')', $name)) {
                    return null;   // 5초 안에 차례가 안 옴 = 같은 곳에서 몰아치는 중. 확인 없이 통과시키지 않는다
                }
                $held[] = $name;
            }
            if ($this->isLocked($email)) {
                return null;
            }

            $this->purgeExpired();
            $this->pdo->prepare(
                'INSERT INTO login_attempts (scope, email_hash, ip, attempted_at) VALUES (:scope, :email_hash, :ip, :attempted_at)',
            )->execute([
                'scope'        => $this->scope,
                'email_hash'   => $this->emailHash($email),
                'ip'           => $this->ip,
                'attempted_at' => date('Y-m-d H:i:s'),
            ]);

            return (int) $this->pdo->lastInsertId();
        } finally {
            foreach ($held as $name) {
                $this->namedLock('SELECT RELEASE_LOCK(?)', $name);
            }
        }
    }

    /** begin()으로 적은 시도 하나를 없던 일로 한다 (비밀번호는 맞았지만 꺼진 관리자처럼 실패로 세지 않을 때) */
    public function forget(int $attemptId): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE id = :id')->execute(['id' => $attemptId]);
    }

    private function namedLock(string $sql, string $name): bool
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$name]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /** 로그인 성공: 이 이메일의 실패 기록을 지운다 (몇 번 틀렸다가 맞혔으면 다시 처음부터 센다) */
    public function clear(string $email): void
    {
        $this->pdo->prepare('DELETE FROM login_attempts WHERE scope = :scope AND email_hash = :email_hash')
            ->execute(['scope' => $this->scope, 'email_hash' => $this->emailHash($email)]);
    }

    /**
     * 10분이 지난 실패 기록을 지운다 (모든 scope). 더는 잠금 판단에 쓰이지 않고 테이블만 키운다.
     *
     * @return int 지운 줄 수
     */
    public function purgeExpired(): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE attempted_at <= :since');
        $stmt->execute(['since' => date('Y-m-d H:i:s', time() - self::LOCK_WINDOW_SECONDS)]);

        return $stmt->rowCount();
    }

    /**
     * 접속 주소를 세는 단위로 바꾼다.
     * - IPv4: 그대로. IPv6 모양으로 적은 IPv4(::ffff:1.2.3.4)도 IPv4로
     * - IPv6: 앞 64비트만. 한 집이 보통 그 단위로 주소를 받아, 주소 하나씩 세면 바꿔 가며 피할 수 있다
     *
     * @return string|null 주소가 아니면 null
     */
    private static function ipKey(?string $ip): ?string
    {
        $binary = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($binary === false) {
            return null;
        }
        if (strlen($binary) === 4) {
            return inet_ntop($binary);
        }

        return str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")
            ? inet_ntop(substr($binary, 12))
            : inet_ntop(substr($binary, 0, 8) . str_repeat("\0", 8));
    }

    /**
     * 실패 기록의 열쇠. 앞뒤 공백을 빼고 소문자로 바꿔 해시한다.
     * 이메일은 대소문자를 구분하지 않고 비교되므로(A@x와 a@x가 같은 계정), 여기서도 같게 세야
     * 대소문자만 바꿔 가며 제한을 피할 수 없다. 원문 대신 해시만 저장한다(남이 잘못 친 이메일을 쌓지 않음).
     */
    private function emailHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }
}
