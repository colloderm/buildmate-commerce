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
     */
    private const DUMMY_HASH = '$2y$12$SNHU2N8hQVSKLq/rrz8lvuqM7ARJmMdLxdM7S7rWAWUHpLZ196YXW';

    /**
     * @param int $ttlSeconds 로그인 유지 시간(초). 기본 12시간, 사용해도 연장하지 않는 고정 만료
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $ttlSeconds = 43200,
    ) {
    }

    /**
     * 이메일·비밀번호를 확인하고, 맞으면 새 로그인 토큰을 발급한다.
     *
     * @return string|null 성공하면 쿠키에 넣을 원본 토큰(16진수 64자), 실패하면 null
     *                     (이메일이 없을 때와 비밀번호가 틀렸을 때를 구분하지 않는다)
     */
    public function attempt(string $email, string $password): ?string
    {
        $stmt = $this->pdo->prepare('SELECT id, password_hash FROM members WHERE email = :email');
        $stmt->execute(['email' => $email]);
        $member = $stmt->fetch();

        if ($member === false) {
            // 결과는 버리지만, 가입된 이메일일 때와 같은 시간이 걸리게 검사를 한 번 실행한다
            password_verify($password, self::DUMMY_HASH);

            return null;
        }

        if (! password_verify($password, $member['password_hash'])) {
            return null;
        }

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
}
