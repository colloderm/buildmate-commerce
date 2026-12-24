<?php

namespace Tests\Support;

/**
 * 관리자로 로그인한 세션 값 (14단계). 관리자 화면 테스트의 withSession()에 넣는다.
 *
 * 왜 필요한가: 화면 테스트는 로그인 화면을 거치지 않고 세션을 바로 채운다. 세션에 비밀번호 표시(admin_mark)가 더해지면서
 * 14개 테스트가 같은 값을 알아야 해서, 세션 모양을 여기 한 곳에만 적는다.
 */
final class AdminLogin
{
    /** @return array<string, int|string> AdminAuth::attempt()가 로그인에 성공했을 때 채우는 값과 같다 */
    public static function session(int $adminId): array
    {
        $hash = db_connect()->table('admins')->select('password_hash')->where('id', $adminId)->get()->getRow()->password_hash;

        return ['admin_id' => $adminId, 'admin_mark' => hash('sha256', $hash), 'admin_login_at' => time(), 'admin_seen_at' => time()];
    }
}
