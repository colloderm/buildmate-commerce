-- MySQL 컨테이너가 데이터 폴더가 비어 있을 때(최초 1회)만 실행합니다.
-- init 스크립트는 환경 변수를 못 읽으므로 사용자 이름을 직접 적습니다 (.env의 DB_USER와 같아야 함).
CREATE DATABASE IF NOT EXISTS buildmate_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;

GRANT ALL PRIVILEGES ON buildmate_test.* TO 'buildmate'@'%';
