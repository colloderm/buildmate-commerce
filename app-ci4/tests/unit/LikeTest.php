<?php

use App\Libraries\Like;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * LIKE 검색어의 %·_·!를 글자 그대로 찾게 바꾸기 (13단계 Task 1)
 *
 * @internal
 */
final class LikeTest extends CIUnitTestCase
{
    public function test_wildcards_and_the_escape_character_become_plain_characters(): void
    {
        $this->assertSame('50!%!_!!', Like::literal('50%_!'));
        $this->assertSame('RTX 4060 Ti 그래픽카드', Like::literal('RTX 4060 Ti 그래픽카드'));
        $this->assertSame('', Like::literal(''));
    }
}
