<?php

namespace Tests\Services;

use CodeIgniter\Test\CIUnitTestCase;
use Config\AdminPermissions;
use InvalidArgumentException;

/**
 * 관리자 역할 → 권한 표 (4단계 Task 1).
 *
 * 계획서의 "역할과 권한" 표를 여기에 한 번 더 손으로 적어 두고, 코드의 표와 칸마다 비교한다.
 * 누가 코드의 표를 고치면(예: viewer에게 orders.manage를 실수로 줌) 이 테스트가 그 칸을 짚어 실패한다.
 */
final class AdminPermissionsTest extends CIUnitTestCase
{
    /** 계획서 표 그대로: 권한 => [owner, operator, viewer] */
    private const EXPECTED = [
        'dashboard.view'  => [true, true, true],
        'orders.view'     => [true, true, true],
        'products.view'   => [true, true, true],
        'members.view'    => [true, true, true],
        'reviews.view'    => [true, true, true],
        'rules.view'      => [true, true, true],    // 호환성 규칙 보기 (5단계 Task 8)
        'rules.manage'    => [true, true, false],   // 호환성 규칙 추가·수정 (5단계 Task 8)
        'questions.view'  => [true, true, true],    // 상품 Q&A 보기 (8단계 Task 3)
        'questions.manage' => [true, true, false],  // 상품 Q&A 답변 (8단계 Task 3)
        'orders.manage'   => [true, true, false],   // 상태 변경·취소·환불
        'orders.export'   => [true, true, false],   // 개인정보가 든 엑셀
        'products.manage' => [true, true, false],   // 등록·수정·재고·엑셀 등록·특가
        'points.manage'   => [true, true, false],   // 적립금 수동 지급·회수
        'reviews.manage'  => [true, true, false],   // 리뷰 숨김·답변
        'admins.manage'   => [true, false, false],  // 관리자 계정 관리
        'logs.view'       => [true, false, false],  // 작업 로그 조회
    ];

    private const ROLES = ['owner', 'operator', 'viewer'];

    public function test_every_role_and_permission_matches_the_plan_table(): void
    {
        foreach (self::EXPECTED as $permission => $allowed) {
            foreach (self::ROLES as $i => $role) {
                $this->assertSame(
                    $allowed[$i],
                    AdminPermissions::allows($role, $permission),
                    "{$role} × {$permission}",
                );
            }
        }
    }

    public function test_code_has_no_permission_missing_from_the_plan_table(): void
    {
        // 코드에만 있는 권한이 생기면 위 테스트가 그 칸을 확인하지 못하므로 목록 자체도 같아야 한다
        $this->assertEqualsCanonicalizing(array_keys(self::EXPECTED), AdminPermissions::names());
        $this->assertSame(self::ROLES, array_keys(AdminPermissions::ROLES));
    }

    public function test_unknown_role_is_allowed_nothing(): void
    {
        // DB에 이상한 역할 값이 들어가 있어도 아무 권한이 없다 (기본 거부)
        $this->assertFalse(AdminPermissions::allows('superuser', 'dashboard.view'));
    }

    public function test_unknown_permission_is_a_programming_error(): void
    {
        // 경로에 권한 이름을 잘못 적으면(오타) 조용히 거부하지 않고 바로 드러나게 한다
        $this->expectException(InvalidArgumentException::class);
        AdminPermissions::allows('owner', 'order.view');
    }
}
