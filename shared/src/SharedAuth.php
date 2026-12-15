<?php

declare(strict_types=1);

namespace BuildMate\Shared;

use PDO;

/**
 * 레거시와 CI4가 함께 쓰는 로그인 판단 클래스 (1단계 Task 3).
 *
 * 왜 세션 공유가 아니라 토큰 테이블인가: CI4 세션은 저장 형식이 순수 PHP 세션과 달라서 직접 공유하면
 * 버전이 바뀔 때 깨지기 쉽다. "로그인한 회원이 누구인가"만 공유하면 되므로, 로그인할 때 토큰을 발급해
 * auth_tokens 테이블에 두고 양쪽이 bm_auth 쿠키 값으로 이 클래스에 물어본다.
 *
 * 프레임워크에 의존하지 않도록 PDO만 받는다. 시간은 모두 PHP에서 계산해 쿼리에 넘긴다 (NOW() 미사용).
 */
final class SharedAuth
{
    /** 로그인 토큰을 담는 쿠키 이름. 레거시(로그인 시 설정)와 CI4(요청 시 읽기)가 같은 값을 쓴다. */
    public const COOKIE_NAME = 'bm_auth';

    /**
     * 가입되지 않은 이메일일 때 비교용으로 쓰는 가짜 비밀번호 해시 (bcrypt, 실제 회원 해시와 같은 cost 12).
     *
     * 왜 필요한가: 없는 이메일이라고 바로 null을 돌려주면, 비밀번호 검사(수십 ms)를 건너뛴 만큼 응답이 빨라서
     * 응답 시간으로 "이 이메일은 가입되어 있다"가 드러난다. 없는 이메일에도 같은 검사를 한 번 해서 시간을 맞춘다.
     * 관리자 로그인(CI4 AdminAuth)도 같은 이유로 이 값을 쓴다 (4단계 Task 1).
     */
    public const DUMMY_HASH = '$2y$12$SNHU2N8hQVSKLq/rrz8lvuqM7ARJmMdLxdM7S7rWAWUHpLZ196YXW';

    /**
     * 시연 사이트에 공개한 데모 회원 (README·로그인 화면 안내). 비밀번호를 바꾸면 다음 새벽 초기화까지
     * 다른 방문자가 못 들어오므로 변경을 막는다 (9단계 Task 2, 체험 관리자 계정과 같은 이유).
     */
    public const DEMO_EMAIL = 'demo@buildmate.local';

    /** 로그인 실패 제한 (10분 안에 같은 이메일 5번 또는 같은 IP 20번 → 잠금). 규칙은 LoginThrottle에 있고, 고객 기록은 scope 'member'로 센다 */
    private readonly LoginThrottle $throttle;

    /**
     * @param int $ttlSeconds 로그인 유지 시간(초). 기본 12시간, 사용해도 연장하지 않는 고정 만료
     * @param string|null $ip     접속 주소(REMOTE_ADDR). 같은 곳에서 이메일을 바꿔 가며 틀리는 것을 세는 데 쓴다 (11단계 Task 1)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $ttlSeconds = 43200,
        ?string $ip = null,
    ) {
        $this->throttle = new LoginThrottle($pdo, 'member', $ip, self::DEMO_EMAIL);
    }

    /**
     * 이메일·비밀번호를 확인하고, 맞으면 새 로그인 토큰을 발급한다.
     *
     * @return string|null 성공하면 쿠키에 넣을 원본 토큰(16진수 64자), 실패하면 null
     *                     (이메일이 없을 때와 비밀번호가 틀렸을 때를 구분하지 않는다)
     */
    public function attempt(string $email, string $password): ?string
    {
        // 잠긴 이메일은 비밀번호를 확인하지 않는다 (맞는 비밀번호여도 실패). 잠긴 동안의 시도는 기록하지 않으므로
        // 계속 두드려도 잠금이 늘어나지 않고, 첫 실패 후 10분이 지나면 풀린다.
        if ($this->isLocked($email)) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT id, password_hash FROM members WHERE email = :email');
        $stmt->execute(['email' => $email]);
        $member = $stmt->fetch();

        if ($member === false) {
            // 결과는 버리지만, 가입된 이메일일 때와 같은 시간이 걸리게 검사를 한 번 실행한다
            password_verify($password, self::DUMMY_HASH); // @phpstan-ignore function.resultUnused (시간만 쓰려고 일부러 버림)
            // 없는 이메일도 실패로 센다. 가입된 이메일만 잠기면 "잠김 문구가 나온다 = 가입됨"이 드러난다
            $this->throttle->recordFailure($email);

            return null;
        }

        if (! password_verify($password, $member['password_hash'])) {
            $this->throttle->recordFailure($email);

            return null;
        }

        // 성공: 이 이메일의 실패 기록을 지운다 (본인이 몇 번 틀렸다가 맞혔으면 다시 처음부터 센다)
        $this->throttle->clear($email);
        // 쌓인 만료 토큰·오래된 실패 기록 정리. 정기 작업을 따로 두지 않고 로그인 성공 때 같이 한다
        // shortcut: 로그인이 뜸하면 만료 토큰이 그동안 남는다(이미 못 쓰는 줄), 표가 커져 문제가 되면 정기 작업으로 옮긴다
        $this->purgeExpired();

        // 추측할 수 없는 무작위 32바이트 → 16진수 64자. 이 원본은 쿠키에만 두고 DB에는 해시만 저장한다.
        $token = bin2hex(random_bytes(32));
        $now   = time();

        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_tokens (member_id, token_hash, expires_at, created_at)
             VALUES (:member_id, :token_hash, :expires_at, :created_at)',
        );
        $stmt->execute([
            'member_id'  => $member['id'],
            'token_hash' => hash('sha256', $token),
            'expires_at' => date('Y-m-d H:i:s', $now + $this->ttlSeconds),
            'created_at' => date('Y-m-d H:i:s', $now),
        ]);

        return $token;
    }

    /**
     * 쿠키에 든 토큰으로 로그인한 회원을 찾는다. 레거시·CI4 모든 요청에서 호출된다.
     *
     * @return array{id: int, email: string, name: string}|null 없음·만료·위조·형식 오류는 모두 null (에러를 내지 않음)
     */
    public function memberFromToken(?string $rawToken): ?array
    {
        // 우리가 발급하는 토큰은 항상 소문자 16진수 64자다. 다른 모양이면 DB를 조회할 필요도 없다.
        // \A·\z: 문자열 처음과 끝. '$'는 끝의 줄바꿈 한 개를 허용하므로 쓰지 않는다.
        if ($rawToken === null || preg_match('/\A[0-9a-f]{64}\z/', $rawToken) !== 1) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT m.id, m.email, m.name
               FROM auth_tokens t
               JOIN members m ON m.id = t.member_id
              WHERE t.token_hash = :token_hash
                AND t.expires_at > :now',
        );
        $stmt->execute([
            'token_hash' => hash('sha256', $rawToken),
            'now'        => date('Y-m-d H:i:s'),
        ]);
        $row = $stmt->fetch();

        if ($row === false) {
            return null;
        }

        return ['id' => (int) $row['id'], 'email' => $row['email'], 'name' => $row['name']];
    }

    /**
     * 토큰을 DB에서 지운다. 지운 뒤에는 같은 쿠키 값을 다시 보내도 로그인되지 않는다.
     * (쿠키 삭제는 브라우저 쪽 일이라 호출한 쪽(레거시 logout.php)에서 따로 한다)
     */
    public function logout(string $rawToken): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM auth_tokens WHERE token_hash = :token_hash');
        $stmt->execute(['token_hash' => hash('sha256', $rawToken)]);
    }

    /**
     * 비밀번호를 바꾼다 (9단계 Task 2, 레거시 password.php). 새 비밀번호 규칙 검사는 부르는 쪽(가입과 같은 규칙)에서 한다.
     *
     * - 지금 비밀번호가 맞아야 한다. 틀리면 로그인과 같은 실패 제한(10분 5번)에 센다: 로그인된 화면을 남이 쓰더라도 맞혀 볼 수 없게
     * - 성공하면 새 해시 저장과 "지금 토큰만 남기고 그 회원의 다른 토큰 삭제"를 한 트랜잭션으로 한다.
     *   비밀번호를 바꾸는 흔한 이유가 "누가 내 계정을 쓰는 것 같아서"라 다른 기기(레거시·CI4 모두)의 로그인을 끊는다
     *
     * @param string $keepRawToken 지금 요청의 쿠키 토큰 (이 기기는 로그인 유지)
     * @return 'changed'|'wrong'|'locked'|'demo'
     */
    public function changePassword(int $memberId, string $keepRawToken, string $currentPassword, string $newPassword): string
    {
        $stmt = $this->pdo->prepare('SELECT email, password_hash FROM members WHERE id = :id');
        $stmt->execute(['id' => $memberId]);
        $member = $stmt->fetch();
        if ($member === false) {
            return 'wrong';
        }
        if (strcasecmp($member['email'], self::DEMO_EMAIL) === 0) {
            return 'demo';
        }
        if ($this->isLocked($member['email'])) {
            return 'locked';
        }
        if (! password_verify($currentPassword, $member['password_hash'])) {
            $this->throttle->recordFailure($member['email']);

            return 'wrong';
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE members SET password_hash = :hash, updated_at = :now WHERE id = :id')
                ->execute(['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'now' => date('Y-m-d H:i:s'), 'id' => $memberId]);
            $this->pdo->prepare('DELETE FROM auth_tokens WHERE member_id = :id AND token_hash <> :keep')
                ->execute(['id' => $memberId, 'keep' => hash('sha256', $keepRawToken)]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
        $this->throttle->clear($member['email']);

        return 'changed';
    }

    /**
     * 지금 이 이메일로(또는 이 IP에서) 로그인할 수 없는지 (LoginThrottle). 로그인 화면이 잠김 안내 문구를 고를 때도 쓴다.
     */
    public function isLocked(string $email): bool
    {
        return $this->throttle->isLocked($email);
    }

    /**
     * 만료된 로그인 토큰과 10분이 지난 실패 기록을 지운다. 둘 다 더는 쓰이지 않는 줄이라 테이블만 키운다.
     *
     * @return int 지운 줄 수 (토큰 + 실패 기록)
     */
    public function purgeExpired(): int
    {
        $tokens = $this->pdo->prepare('DELETE FROM auth_tokens WHERE expires_at <= :now');
        $tokens->execute(['now' => date('Y-m-d H:i:s')]);

        // 실패 기록은 고객·관리자 모두 같은 10분 기준이라 scope 구분 없이 함께 지운다
        return $tokens->rowCount() + $this->throttle->purgeExpired();
    }
}
