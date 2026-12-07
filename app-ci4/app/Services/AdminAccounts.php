<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Config\AdminPermissions;
use Throwable;

/**
 * 관리자 계정 관리 (4단계 Task 2). 사용: service('adminAccounts')
 * 부르는 곳: /admin/admins (owner), /admin/password (모든 관리자), spark admin:create
 *
 * 모든 변경은 "검사 → 변경 → 작업 로그"를 한 트랜잭션에서 한다(AdminActivity 규칙). 거부되면 아무것도 바뀌지 않는다.
 * 지키는 규칙:
 * - 자기 계정은 끌 수 없다 (실수로 스스로 잠그지 않게)
 * - 사용 중인 대표(owner)가 최소 한 명 남아야 한다 (대표가 없으면 계정을 관리할 사람이 없다)
 * 계정은 지우지 않고 끈다: 작업 로그가 그 관리자를 가리키기 때문(admins 마이그레이션 설명).
 */
final class AdminAccounts
{
    /** 관리자 권한이 더 커서 고객(8자)보다 길게 */
    public const MIN_PASSWORD_LENGTH = 12;

    /**
     * 외부 시연용 체험 관리자 (조회 전용, DemoAdminSeeder가 만든다). 관리자 로그인 화면에 공개하는 계정이라 비밀번호를 코드에 둔다
     * (쇼핑몰 데모 회원과 같은 방식, 실제 관리자 아님). 누구나 쓰므로 비밀번호는 바꿀 수 없다 (changePassword).
     */
    public const TRIAL_EMAIL    = 'trial-admin@buildmate.local';
    public const TRIAL_PASSWORD = 'trial-admin-1234';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AdminActivity $activity,
    ) {
    }

    /**
     * 관리자 계정을 만든다.
     *
     * @param int|null $actorId 만든 관리자. null = 서버 명령
     *
     * @throws AdminActionRejected 화면·명령에 그대로 보여 줄 이유
     */
    public function create(?int $actorId, string $email, string $name, string $role, string $password): int
    {
        $email = trim($email);
        $name  = trim($name);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            throw new AdminActionRejected('이메일 형식이 맞지 않습니다.');
        }
        if ($name === '' || mb_strlen($name) > 50) {
            throw new AdminActionRejected('이름은 1~50자로 적어 주세요.');
        }
        self::assertRole($role);
        self::assertPassword($password);

        return $this->transaction(function () use ($actorId, $email, $name, $role, $password): int {
            // 이메일 비교는 DB 정렬 규칙(대소문자 무시)을 따른다. 동시에 같은 이메일을 만들면 UNIQUE 키가 둘째를 막는다
            // shortcut: 그때 둘째는 이 문구 대신 DB 오류(500)로 끝난다, 계정 만들기는 owner 한두 명만 하는 일이라 그대로 둔다
            if ($this->db->table('admins')->where('email', $email)->countAllResults() > 0) {
                throw new AdminActionRejected('이미 등록된 이메일입니다.');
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
            $id = (int) $this->db->insertID();

            $this->activity->record($actorId, 'admin.create', 'admin', $id, null, [
                'email' => $email, 'name' => $name, 'role' => $role, 'is_active' => 1,
            ]);

            return $id;
        });
    }

    /**
     * 역할과 사용 여부를 바꾼다. 바뀐 칸만 로그에 남기고, 바뀐 것이 없으면 로그도 없다.
     *
     * @throws AdminActionRejected
     */
    public function update(int $actorId, int $targetId, string $role, bool $active): void
    {
        self::assertRole($role);

        $this->transaction(function () use ($actorId, $targetId, $role, $active): void {
            // 대상 계정과 사용 중인 대표 전원을 잠근다: 두 대표가 동시에 서로를 낮추면 둘 다 "다른 대표가 남아 있다"고 보고
            // 대표가 0명이 될 수 있어서, 둘째 요청은 첫째가 끝날 때까지 기다렸다가 바뀐 상태로 다시 센다
            $rows = $this->db->query(
                "SELECT id, role, is_active FROM admins WHERE id = ? OR (role = 'owner' AND is_active = 1) ORDER BY id FOR UPDATE",
                [$targetId],
            )->getResultArray();

            $target       = null;
            $activeOwners = 0;
            foreach ($rows as $row) {
                if ((int) $row['id'] === $targetId) {
                    $target = $row;
                }
                if ($row['role'] === 'owner' && (int) $row['is_active'] === 1) {
                    $activeOwners++;
                }
            }

            if ($target === null) {
                throw new AdminActionRejected('없는 관리자 계정입니다.');
            }
            if ($targetId === $actorId && ! $active) {
                throw new AdminActionRejected('자기 계정은 끌 수 없습니다. 다른 대표에게 부탁하세요.');
            }
            $wasActiveOwner   = $target['role'] === 'owner' && (int) $target['is_active'] === 1;
            $staysActiveOwner = $role === 'owner' && $active;
            if ($wasActiveOwner && ! $staysActiveOwner && $activeOwners <= 1) {
                throw new AdminActionRejected('사용 중인 대표가 한 명은 있어야 합니다. 다른 계정을 대표로 먼저 바꾸세요.');
            }

            $before = [];
            $after  = [];
            if ($target['role'] !== $role) {
                $before['role'] = $target['role'];
                $after['role']  = $role;
            }
            if ((int) $target['is_active'] !== (int) $active) {
                $before['is_active'] = (int) $target['is_active'];
                $after['is_active']  = (int) $active;
            }
            if ($after === []) {
                return;
            }

            $this->db->table('admins')->where('id', $targetId)
                ->update($after + ['updated_at' => date('Y-m-d H:i:s')]);
            $this->activity->record($actorId, 'admin.update', 'admin', $targetId, $before, $after);
        });
    }

    /**
     * 자기 비밀번호를 바꾼다 (현재 비밀번호 확인). 로그에는 "바꿨다"만 남고 값은 없다.
     *
     * @throws AdminActionRejected
     */
    public function changePassword(int $adminId, string $current, string $new): void
    {
        $this->transaction(function () use ($adminId, $current, $new): void {
            $row = $this->db->query('SELECT email, password_hash FROM admins WHERE id = ? FOR UPDATE', [$adminId])->getRowArray();

            // 공개 체험 계정: 방문자 한 명이 바꾸면 다음 사람이 못 들어온다 (이메일 비교는 DB와 같게 대소문자 무시)
            if ($row !== null && strcasecmp($row['email'], self::TRIAL_EMAIL) === 0) {
                throw new AdminActionRejected('체험용 계정은 비밀번호를 바꿀 수 없습니다.');
            }
            if ($row === null || ! password_verify($current, $row['password_hash'])) {
                throw new AdminActionRejected('현재 비밀번호가 맞지 않습니다.');
            }
            self::assertPassword($new);

            $this->db->table('admins')->where('id', $adminId)->update([
                'password_hash' => password_hash($new, PASSWORD_DEFAULT),
                'updated_at'    => date('Y-m-d H:i:s'),
            ]);
            $this->activity->record($adminId, 'admin.password', 'admin', $adminId, null, null);
        });
    }

    private static function assertRole(string $role): void
    {
        if (! isset(AdminPermissions::ROLES[$role])) {
            throw new AdminActionRejected('역할은 ' . implode(', ', array_keys(AdminPermissions::ROLES)) . ' 중 하나입니다.');
        }
    }

    private static function assertPassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new AdminActionRejected('비밀번호는 ' . self::MIN_PASSWORD_LENGTH . '자 이상이어야 합니다.');
        }
    }

    /**
     * 한 트랜잭션으로 실행한다. 거부·오류면 전부 롤백하고 예외를 그대로 올린다.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        $this->db->transBegin();
        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }
}
