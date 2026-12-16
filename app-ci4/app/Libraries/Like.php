<?php

namespace App\Libraries;

/**
 * LIKE 검색어 다듬기 (4단계 Task 5에서 만들고, 13단계 Task 1에서 컨트롤러 밖으로 옮겨 모든 검색이 같이 쓴다)
 */
final class Like
{
    /**
     * 검색어를 LIKE에 글자 그대로 넣을 수 있게 바꾼다.
     * CI4 like()는 값을 바인딩하고 "ESCAPE '!'"만 붙일 뿐 입력의 %·_를 그대로 둔다 → "%"를 찾으면 전체가, "a_b"를 찾으면 "axb"도 나온다.
     * 그래서 CI4가 쓰는 이스케이프 문자 !로 직접 막는다 (한 번에 바꾸므로 !가 두 번 바뀌지 않는다).
     */
    public static function literal(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
