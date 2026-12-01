<?php

declare(strict_types=1);

namespace BuildMate\Shared;

use PDO;

/**
 * 레거시와 CI4가 함께 쓰는 MySQL 연결 도우미 (1단계 Task 3).
 *
 * 왜 PDO인가: 레거시는 프레임워크 없이 순수 PHP로 DB를 쓴다. 공유 클래스(SharedAuth)도
 * 프레임워크에 묶이지 않아야 양쪽에서 같은 코드를 쓸 수 있으므로, PHP 기본 기능인 PDO를 쓴다.
 */
final class Db
{
    /**
     * 환경 변수(루트 .env → docker-compose)로 접속해 PDO를 만든다.
     *
     * @param string $database 접속할 DB 이름. 개발은 getenv('DB_NAME'), 테스트는 getenv('DB_TEST_NAME')
     */
    public static function connect(string $database): PDO
    {
        // charset=utf8mb4: 한글·이모지까지 깨지지 않게 연결 문자셋을 테이블과 맞춘다
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), $database);

        return new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'), [
            // SQL 에러를 조용히 넘기지 않고 예외로 던진다 (실패를 놓치지 않게)
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            // 결과를 ['컬럼명' => 값] 형태로 받는다
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // PHP가 SQL에 값을 끼워 넣는 흉내 방식 대신 MySQL의 진짜 prepared statement를 쓴다.
            // SQL과 값이 따로 전달되어 SQL 인젝션이 원천적으로 막히고, 숫자 컬럼은 int로 돌아온다.
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
