-- 외부 시연 전용 DB 권한 (7단계 Task 2). MySQL 데이터 폴더가 비어 있을 때(최초 1회)만 실행된다.
-- 이미 만든 볼륨에는 README "외부 시연"의 한 줄 명령으로 같은 일을 한다.
--
-- 시연 DB는 php spark demo:refresh가 만든다: buildmate_demo_next에 새로 다 만든 뒤
-- RENAME TABLE 한 문장으로 buildmate_demo와 바꿔 끼우고, 옛 표는 buildmate_demo_old로 옮겨 지운다.
-- 그래서 세 DB를 만들고 지울 권한이 필요하다. 이름 패턴의 \_는 글자 그대로의 밑줄, %는 "뒤에 무엇이든"
-- (buildmate_demo, buildmate_demo_next, buildmate_demo_old, 테스트가 쓰는 buildmate_demo_phpunit…).
-- 개발(buildmate)·테스트(buildmate_test)·측정(buildmate_perf) DB는 이 패턴에 들어가지 않는다.
GRANT ALL PRIVILEGES ON `buildmate\_demo%`.* TO 'buildmate'@'%';
