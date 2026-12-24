<?php

namespace App\Services;

use BuildMate\Shared\LoginThrottle;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Database\BaseConnection;

/**
 * 관리자 로그인 (4단계 Task 1). 사용: service('adminAuth'). 계정 만들기·수정은 AdminAccounts (Task 2에서 옮김)
 *
 * 고객 로그인(SharedAuth: 토큰 테이블 + bm_auth 쿠키)과 완전히 분리한다(ADR 003).
 * 관리자 화면은 전부 CI4라서 레거시와 로그인을 나눌 필요가 없으므로 CI4 세션(쿠키 bm_admin, Path=/admin)을 쓴다.
 *
 * 세션에 두는 값: admin_id, admin_mark(로그인할 때의 비밀번호 표시), admin_login_at(로그인 시각), admin_seen_at(마지막 요청 시각). 역할·이름은 세션에 두지 않고
 * 요청마다 DB에서 다시 읽는다: 역할이 낮아지거나 계정이 꺼지면 다음 요청부터 바로 적용되게 하려고.
 * admin_mark도 그때 견준다: 비밀번호가 바뀌면 예전 비밀번호로 연 다른 기기의 로그인이 다음 요청에서 끊긴다 (14단계).
 *
 * 세션은 메서드 안에서 session()으로 꺼낸다(생성자에서 받지 않음). 이 객체는 공유 인스턴스라서, 세션을 미리 잡아 두면
 * 고객 화면에서도 세션이 시작되고 테스트마다 새로 넣는 MockSession도 못 본다.
 */
final class AdminAuth
{
    /** 이 시간(30분) 동안 요청이 없으면 로그아웃 */
    public const IDLE_SECONDS = 1800;
    /** 로그인한 지 이 시간(8시간)이 지나면 계속 쓰고 있어도 로그아웃 (하루 근무 한 번 로그인) */
    public const MAX_SESSION_SECONDS = 28800;

    private const SESSION_KEYS = ['admin_id', 'admin_mark', 'admin_login_at', 'admin_seen_at'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly LoginThrottle $throttle,
    ) {
    }

    /**
     * 이메일·비밀번호가 맞고 활성 계정이면 로그인한다.
     *
     * @return array{id: int, email: string, name: string, role: string}|null 실패 이유(없는 이메일·틀린 비밀번호·잠김·비활성)는
     *                                                                       구분하지 않는다. 잠김 안내는 화면이 isLocked()로 고른다
     */
    public function attempt(string $email, string $password): ?array
    {
        // 잠긴 동안은 비밀번호를 확인하지도, 실패로 세지도 않는다 (고객 로그인과 같은 규칙).
        // 시도는 확인하기 전에 먼저 적힌다: 틀리면 그대로 실패 기록이 되고, 맞으면 아래에서 지운다
        $attempt = $this->throttle->begin($email);
        if ($attempt === null) {
            return null;
        }

        $admin = $this->db->table('admins')->where('email', trim($email))->get()->getRowArray();

        if ($admin === null) {
            // 없는 이메일도 같은 시간이 걸리고 실패로 센다 (응답 시간·잠김 문구로 계정 여부가 드러나지 않게)
            password_verify($password, SharedAuth::DUMMY_HASH); // @phpstan-ignore function.resultUnused (시간만 쓰려고 일부러 버림)

            return null;
        }

        if (! password_verify($password, $admin['password_hash'])) {
            return null;
        }

        // 비활성: 비밀번호는 맞았으므로 실패로 세지 않지만 들여보내지 않는다. 문구는 같게 해서 "비밀번호는 맞음"을 알리지 않는다
        if ((int) $admin['is_active'] !== 1) {
            $this->throttle->forget($attempt);

            return null;
        }

        $this->throttle->clear($email);

        // 세션 고정 공격 방지: 로그인 전 세션 번호(남이 심어 둔 것일 수 있음)를 버리고 새 번호로 바꾼다
        $session = session();
        $session->regenerate(true);
        $now = time();
        $session->set(['admin_id' => (int) $admin['id'], 'admin_mark' => self::mark($admin), 'admin_login_at' => $now, 'admin_seen_at' => $now]);

        $this->db->table('admins')->where('id', $admin['id'])->update(['last_login_at' => date('Y-m-d H:i:s', $now)]);

        return self::publicFields($admin);
    }

    /** 이 이메일이 관리자 로그인에서 잠겨 있는지 (로그인 화면이 안내 문구를 고를 때) */
    public function isLocked(string $email): bool
    {
        return $this->throttle->isLocked($email);
    }

    /**
     * 지금 로그인한 관리자. 시간이 지났거나, 계정이 꺼졌거나, 비밀번호가 바뀌었으면 세션을 비우고 null (AdminFilter가 요청마다 부른다).
     *
     * @return array{id: int, email: string, name: string, role: string}|null
     */
    public function current(): ?array
    {
        $session = session();
        $id      = $session->get('admin_id');

        if ($id === null) {
            return null;
        }

        $now = time();
        if ($now - (int) $session->get('admin_seen_at') > self::IDLE_SECONDS
            || $now - (int) $session->get('admin_login_at') > self::MAX_SESSION_SECONDS) {
            $this->logout();

            return null;
        }

        $admin = $this->db->table('admins')->where(['id' => (int) $id, 'is_active' => 1])->get()->getRowArray();
        // 비밀번호가 바뀌었거나 표시가 없는 세션(이 규칙이 생기기 전 로그인)도 끊는다
        if ($admin === null || ! hash_equals(self::mark($admin), (string) $session->get('admin_mark'))) {
            $this->logout();

            return null;
        }

        $session->set('admin_seen_at', $now);

        return self::publicFields($admin);
    }

    /** 비밀번호를 바꾼 바로 그 기기의 로그인을 이어 준다 (Admin\Password). 세션 번호도 새로 받는다: 번호가 새어 나갔더라도 옛 번호는 못 쓴다 */
    public function keepAfterPasswordChange(int $adminId): void
    {
        $admin   = $this->db->table('admins')->where('id', $adminId)->get()->getRowArray();
        $session = session();
        $session->regenerate(true);
        $session->set('admin_mark', self::mark($admin));
    }

    /** 세션에서 관리자 정보를 지우고 세션 번호도 바꾼다 (이전 번호의 세션 파일은 지워진다) */
    public function logout(): void
    {
        $session = session();
        $session->remove(self::SESSION_KEYS);
        $session->regenerate(true);
    }

    /** 비밀번호 표시: 저장된 해시를 한 번 더 해시한 값. 비밀번호가 바뀌면 달라진다. 세션 파일에 비밀번호 해시를 그대로 두지 않는다 */
    private static function mark(array $admin): string
    {
        return hash('sha256', $admin['password_hash']);
    }

    /** 화면·필터에 넘길 값만 (비밀번호 해시는 밖으로 내보내지 않는다) */
    private static function publicFields(array $admin): array
    {
        return [
            'id'    => (int) $admin['id'],
            'email' => $admin['email'],
            'name'  => $admin['name'],
            'role'  => $admin['role'],
        ];
    }
}
