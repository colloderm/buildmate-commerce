<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\HTTP\IncomingRequest;
use LogicException;

/**
 * 관리자 작업 로그 쓰기 (4단계 Task 2). 사용: service('adminActivity')
 *
 * 규칙: 반드시 변경과 같은 트랜잭션 안에서 부른다. 트랜잭션 밖에서 부르면 예외를 던진다.
 * 이유: 로그를 따로 쓰면 "바뀌었는데 로그가 없음"(로그 쓰기 실패)이나 "로그는 있는데 안 바뀜"(변경 롤백)이 생길 수 있다.
 * 같은 트랜잭션이면 둘이 함께 커밋되거나 함께 취소된다.
 *
 * before/after에는 바뀐 칸만 넣는다. 비밀번호·해시 같은 비밀 값은 부르는 쪽에서 넣지 않는다(이 클래스가 걸러 주지 않음).
 */
final class AdminActivity
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param int|null $adminId 한 관리자. null = 서버 명령(spark)
     * @param string   $action  admin.create, admin.update, admin.password …
     */
    public function record(?int $adminId, string $action, string $targetType, ?int $targetId, ?array $before, ?array $after): void
    {
        if ($this->db->transDepth === 0) {
            throw new LogicException('작업 로그는 변경과 같은 트랜잭션 안에서만 씁니다.');
        }

        $request = service('request');

        $this->db->table('admin_action_logs')->insert([
            'admin_id'    => $adminId,
            'action'      => $action,
            'target_type' => $targetType,
            'target_id'   => $targetId,
            'before_data' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'after_data'  => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            // 서버 명령(CLI)에는 접속 주소가 없다
            'ip'         => $request instanceof IncomingRequest ? $request->getIPAddress() : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 다른 변경 없이 로그만 남길 때 (엑셀 내려받기처럼 읽기만 한 일). 스스로 트랜잭션을 열고 record()를 부른다.
     * 변경이 함께 있으면 쓰지 않는다: 그때는 그 변경의 트랜잭션 안에서 record()를 불러야 둘이 어긋나지 않는다
     */
    public function recordAlone(?int $adminId, string $action, string $targetType, ?int $targetId, ?array $before, ?array $after): void
    {
        $this->db->transStart();
        $this->record($adminId, $action, $targetType, $targetId, $before, $after);
        $this->db->transComplete();
    }
}
