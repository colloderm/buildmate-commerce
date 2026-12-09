-- 성능 측정 전용 DB (6단계 Task 2). MySQL 데이터 폴더가 비어 있을 때(최초 1회)만 실행된다.
-- 이미 만든 볼륨에는 README "성능 측정 데이터"의 한 줄 명령으로 같은 일을 한다.
-- 내용은 php spark perf:generate가 채운다 (이 DB를 지우고 다시 만들므로 DB 단위 권한이 필요).
CREATE DATABASE IF NOT EXISTS buildmate_perf
    CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;

GRANT ALL PRIVILEGES ON buildmate_perf.* TO 'buildmate'@'%';
