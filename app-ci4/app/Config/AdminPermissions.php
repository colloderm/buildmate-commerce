<?php

namespace Config;

use InvalidArgumentException;

/**
 * 관리자 역할 → 할 수 있는 일 표 (4단계 Task 1, 계획서 "역할과 권한").
 *
 * 왜 코드에 고정하나: 역할을 화면에서 새로 만드는 범용 권한 관리는 만들지 않는다(설계 13-12와 같은 원칙).
 * 표가 코드에 있으면 바뀔 때마다 PR 리뷰와 테스트(AdminPermissionsTest)를 거친다.
 *
 * 쓰는 곳: 경로 필터 `admin:orders.view`(AdminFilter), 관리자 메뉴(Views/admin/layout.php)에서 보일 항목 고르기.
 * 메뉴 숨김은 보기 편하라는 것뿐이고 진짜 검사는 경로 필터가 한다.
 */
final class AdminPermissions
{
    /** 역할 => 화면에 보일 이름 */
    public const ROLES = [
        'owner'    => '대표',
        'operator' => '운영자',
        'viewer'   => '조회 전용',
    ];

    /** 권한 => 이 권한을 가진 역할들 */
    private const TABLE = [
        'dashboard.view'  => ['owner', 'operator', 'viewer'],
        'orders.view'     => ['owner', 'operator', 'viewer'],
        'products.view'   => ['owner', 'operator', 'viewer'],
        'members.view'    => ['owner', 'operator', 'viewer'],
        'reviews.view'    => ['owner', 'operator', 'viewer'],
        'rules.view'      => ['owner', 'operator', 'viewer'],   // 호환성 규칙 보기 (5단계 Task 8)
        'questions.view'  => ['owner', 'operator', 'viewer'],   // 상품 Q&A 보기 (8단계 Task 3)
        'orders.manage'   => ['owner', 'operator'],   // 주문 상태 변경·취소·환불
        'orders.export'   => ['owner', 'operator'],   // 개인정보가 든 주문 엑셀
        'products.manage' => ['owner', 'operator'],   // 상품 등록·수정·재고·엑셀 등록·특가
        'points.manage'   => ['owner', 'operator'],   // 적립금 수동 지급·회수
        'reviews.manage'  => ['owner', 'operator'],   // 리뷰 숨김·답변
        'rules.manage'    => ['owner', 'operator'],   // 호환성 규칙 추가·수정 (5단계 Task 8)
        'questions.manage' => ['owner', 'operator'],  // 상품 Q&A 답변 (8단계 Task 3)
        'admins.manage'   => ['owner'],               // 관리자 계정 관리
        'logs.view'       => ['owner'],               // 작업 로그 조회
    ];

    /**
     * 이 역할이 이 일을 할 수 있는가. 모르는 역할은 아무것도 못 한다(기본 거부).
     *
     * @throws InvalidArgumentException 표에 없는 권한 이름 (경로에 적은 이름의 오타를 조용히 넘기지 않으려고)
     */
    public static function allows(string $role, string $permission): bool
    {
        if (! isset(self::TABLE[$permission])) {
            throw new InvalidArgumentException("알 수 없는 관리자 권한: {$permission}");
        }

        return in_array($role, self::TABLE[$permission], true);
    }

    /** @return list<string> 모든 권한 이름 (경로 권한 검사 테스트가 씀) */
    public static function names(): array
    {
        return array_keys(self::TABLE);
    }
}
