<?php

declare(strict_types=1);

namespace BuildMate\Shared;

use PDO;

/**
 * 로그인 실패 제한 (2단계 Task 8에서 SharedAuth 안에 만들고, 4단계 Task 1에서 고객·관리자가 함께 쓰도록 꺼냄).
 *
 * 규칙: 같은 이메일로 LOCK_WINDOW_SECONDS(10분) 안에 MAX_FAILURES(5)번 틀리면 잠근다.
 * 잠금은 따로 저장하지 않고 "최근 10분 실패 수"로 판단하므로, 가장 오래된 실패가 10분을 넘기면 저절로 풀린다.
 *
 * scope: 'member'(고객, SharedAuth) / 'admin'(관리자, CI4 AdminAuth). 규칙은 이 클래스 하나지만 기록은 scope별로
 * 따로 세어, 관리자 화면에서 틀린 횟수가 같은 이메일의 고객 계정을 잠그지 않는다(반대도 같음).
 * shortcut: IP 기준 제한은 없다 (여러 이메일을 돌려 가며 시도하는 공격은 못 막음), 배포 단계(7단계)에서 다시 본다.
 */
final class LoginThrottle
{
    public const MAX_FAILURES = 5;
    public const LOCK_WINDOW_SECONDS = 600;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $scope,
    ) {
    }

    /** 이 이메일이 지금 잠겨 있는지 (최근 10분 실패가 5번 이상). 로그인 화면이 잠김 안내 문구를 고를 때도 쓴다 */
    public function isLocked(string $email): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts
              WHERE scope = :scope AND email_hash = :email_hash AND attempted_at > :since',
        );
        $stmt->execute([
            'scope'      => $this->scope,
            'email_hash' => $this->emailHash($email),
            'since'      => date('Y-m-d H:i:s', time() - self::LOCK_WINDOW_SECONDS),
        ]);

        return (int) $stmt->fetchColumn() >= self::MAX_FAILURES;
    }

    /** 로그인 실패를 한 줄 남긴다 */
    public function recordFailure(string $email): void
    {
        $this->pdo->prepare(
            'INSERT INTO login_attempts (scope, email_hash, attempted_at) VALUES (:scope, :email_hash, :attempted_at)',
        )->execute([
            'scope'        => $this->scope,
            'email_hash'   => $this->emailHash($email),
            'attempted_at' => date('Y-m-d H:i:s'),
        ]);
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
     * 실패 기록의 열쇠. 앞뒤 공백을 빼고 소문자로 바꿔 해시한다.
     * 이메일은 대소문자를 구분하지 않고 비교되므로(A@x와 a@x가 같은 계정), 여기서도 같게 세야
     * 대소문자만 바꿔 가며 제한을 피할 수 없다. 원문 대신 해시만 저장한다(남이 잘못 친 이메일을 쌓지 않음).
     */
    private function emailHash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }
}
