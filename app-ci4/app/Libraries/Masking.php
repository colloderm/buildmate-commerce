<?php

namespace App\Libraries;

/**
 * 개인정보 가리기 (4단계 Task 3). 주문 엑셀 권한(orders.export)이 없는 관리자(조회 전용)에게 보일 값을 만든다.
 *
 * 화면에서만 가린다: DB 값은 그대로다. 조회 전용 역할은 배포 사이트 체험 계정으로도 쓰여서(설계: 체험 관리자는 조회 전용),
 * 누가 들어와도 고객 연락처·주소 전체가 보이지 않게 한다. 주문을 찾는 데 필요한 만큼(이메일 첫 글자·도메인,
 * 전화 끝 4자리, 성, 시·구)만 남긴다.
 */
final class Masking
{
    /** buyer@test.local → b***@test.local */
    public static function email(string $email): string
    {
        $at = strpos($email, '@');

        return $at === false ? '***' : mb_substr($email, 0, 1) . '***' . substr($email, $at);
    }

    /** 010-1234-5678 → 010-****-5678 (숫자만 보고 자르므로 하이픈 유무와 관계없다) */
    public static function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        return strlen($digits) < 8 ? '***' : substr($digits, 0, 3) . '-****-' . substr($digits, -4);
    }

    /** 김철수 → 김** */
    public static function name(string $name): string
    {
        return mb_substr($name, 0, 1) . '**';
    }

    /** 서울시 강남구 테헤란로 1 101호 → 서울시 강남구 *** (앞 두 단어만) */
    public static function address(string $address): string
    {
        $words = preg_split('/\s+/', trim($address));

        return implode(' ', array_slice($words, 0, 2)) . ' ***';
    }
}
