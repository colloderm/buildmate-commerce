<?php

namespace App\Services;

use BuildMate\Shared\LoginThrottle;
use BuildMate\Shared\SharedAuth;
use CodeIgniter\Database\BaseConnection;
use Config\AdminPermissions;
use InvalidArgumentException;

/**
 * 관리자 로그인 (4단계 Task 1). 사용: service('adminAuth')
 *
 * 고객 로그인(SharedAuth: 토큰 테이블 + bm_auth 쿠키)과 완전히 분리한다(ADR 003).
 * 관리자 화면은 전부 CI4라서 레거시와 로그인을 나눌 필요가 없으므로 CI4 세션(쿠키 bm_admin, Path=/admin)을 쓴다.
 *
 * 세션에 두는 값: admin_id, admin_login_at(로그인 시각), admin_seen_at(마지막 요청 시각). 역할·이름은 세션에 두지 않고
 * 요청마다 DB에서 다시 읽는다: 역할이 낮아지거나 계정이 꺼지면 다음 요청부터 바로 적용되게 하려고.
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
    /** 관리자 권한이 더 커서 고객(8자)보다 길게 */
    public const MIN_PASSWORD_LENGTH = 12;

    private const SESSION_KEYS = ['admin_id', 'admin_login_at', 'admin_seen_at'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly LoginThrottle $throttle,
    ) {
    }

    /**
     * 관리자 계정을 만든다 (spark admin:create, Task 2의 계정 관리 화면이 함께 씀).
     *
     * @throws InvalidArgumentException 화면·명령에 그대로 보여 줄 이유
     */
    public function create(string $email, string $name, string $role, string $password): int
    {
        $email = trim($email);
        $name  = trim($name);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            throw new InvalidArgumentException('이메일 형식이 맞지 않습니다.');
        }
        if ($name === '' || mb_strlen($name) > 50) {
            throw new InvalidArgumentException('이름은 1~50자로 적어 주세요.');
        }
        if (! isset(AdminPermissions::ROLES[$role])) {
            throw new InvalidArgumentException('역할은 ' . implode(', ', array_keys(AdminPermissions::ROLES)) . ' 중 하나입니다.');
        }
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new InvalidArgumentException('비밀번호는 ' . self::MIN_PASSWORD_LENGTH . '자 이상이어야 합니다.');
        }
        // 이메일 비교는 DB 정렬 규칙(대소문자 무시)을 따른다. 동시에 같은 이메일을 만들면 UNIQUE 키가 둘째를 막는다
        // shortcut: 그때 둘째는 이 문구 대신 DB 오류로 끝난다, 계정 만들기는 owner 한두 명만 하는 일이라 그대로 둔다
        if ($this->db->table('admins')->where('email', $email)->countAllResults() > 0) {
            throw new InvalidArgumentException('이미 등록된 이메일입니다.');
        }

        $now = date('Y-m-d H:i:s');
        $this->db->table('admins')->insert([
            'email'         => $email,
            'name'          => $name,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role'          => $role,
            'is_active'     => 1,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * 이메일·비밀번호가 맞고 활성 계정이면 로그인한다.
     *
     * @return array{id: int, email: string, name: string, role: string}|null 실패 이유(없는 이메일·틀린 비밀번호·잠김·비활성)는
     *                                                                       구분하지 않는다. 잠김 안내는 화면이 isLocked()로 고른다
     */
    public function attempt(string $email, string $password): ?array
    {
        // 잠긴 동안은 비밀번호를 확인하지도, 실패로 세지도 않는다 (고객 로그인과 같은 규칙)
        if ($this->throttle->isLocked($email)) {
            return null;
        }

        $admin = $this->db->table('admins')->where('email', trim($email))->get()->getRowArray();

        if ($admin === null) {
            // 없는 이메일도 같은 시간이 걸리고 실패로 센다 (응답 시간·잠김 문구로 계정 여부가 드러나지 않게)
            password_verify($password, SharedAuth::DUMMY_HASH);
            $this->throttle->recordFailure($email);

            return null;
        }

        if (! password_verify($password, $admin['password_hash'])) {
            $this->throttle->recordFailure($email);

            return null;
        }

        // 비활성: 비밀번호는 맞았으므로 실패로 세지 않지만 들여보내지 않는다. 문구는 같게 해서 "비밀번호는 맞음"을 알리지 않는다
        if ((int) $admin['is_active'] !== 1) {
            return null;
        }

        $this->throttle->clear($email);

        // 세션 고정 공격 방지: 로그인 전 세션 번호(남이 심어 둔 것일 수 있음)를 버리고 새 번호로 바꾼다
        $session = session();
        $session->regenerate(true);
        $now = time();
        $session->set(['admin_id' => (int) $admin['id'], 'admin_login_at' => $now, 'admin_seen_at' => $now]);

        $this->db->table('admins')->where('id', $admin['id'])->update(['last_login_at' => date('Y-m-d H:i:s', $now)]);

        return self::publicFields($admin);
    }

    /** 이 이메일이 관리자 로그인에서 잠겨 있는지 (로그인 화면이 안내 문구를 고를 때) */
    public function isLocked(string $email): bool
    {
        return $this->throttle->isLocked($email);
    }

    /**
     * 지금 로그인한 관리자. 시간이 지났거나 계정이 꺼졌으면 세션을 비우고 null (AdminFilter가 요청마다 부른다).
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
        if ($admin === null) {
            $this->logout();

            return null;
        }

        $session->set('admin_seen_at', $now);

        return self::publicFields($admin);
    }

    /** 세션에서 관리자 정보를 지우고 세션 번호도 바꾼다 (이전 번호의 세션 파일은 지워진다) */
    public function logout(): void
    {
        $session = session();
        $session->remove(self::SESSION_KEYS);
        $session->regenerate(true);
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
