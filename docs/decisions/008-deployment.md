# 008. 배포 방식: 내 PC + Tailscale Funnel 고정 주소

- 상태: 채택 (7단계, 사용자 결정 2026-12-11)
- 관련 코드: `docker-compose.yml`(`tailscale` 서비스, `profiles: [demo]`, 모든 서비스 `restart: always`), `docker/tailscale/serve.json`,
  `docker/nginx/templates/default.conf.template`(시연 문 8081), `app-ci4/app/Services/Perf/DemoDatabase.php`(시연 DB 매일 초기화), `docker/scheduler/crontab`
- 검증: `scripts/check-public.sh`(공개 전 점검), `app-ci4/tests/Services/DemoDatabaseTest.php`, GitHub Actions(`.github/workflows/ci.yml`)

## 상황

설계 2.1은 "실제로 접속해 볼 수 있는 배포 URL"을 목표로 두었고, 설계 8의 "AWS + GitHub Actions"는 Claude 판단이었다(설계 13-8).
7단계에서 실제로 정할 때 사정이 달라져 있었다.

- AWS 무료 기간이 끝나 서버를 켜 두면 매달 비용이 생긴다(2026-12-07 확인).
- 5단계 외부 시연 작업에서 이미 **내 PC + Tailscale Funnel 고정 주소**(`https://buildmate.<tailnet>.ts.net`)가 동작하고 있었다.
  `docker compose up -d` 하나로 개발 환경과 시연이 함께 켜진다.
- 포트폴리오를 보는 사람에게 필요한 것은 "언제든 1초 만에 열리는 서버"보다 "직접 눌러 볼 수 있는 화면 + 동작을 증명하는 기록"이다.

## 검토한 방법

| 방법 | 비용 | 장점 | 단점 |
|---|---|---|---|
| **A. 내 PC + Tailscale Funnel** | 없음 | 이미 동작. HTTPS·고정 주소를 Tailscale이 줌. 공유기 포트를 열지 않음. 개발 환경과 같은 compose 파일 | PC와 Docker가 켜져 있을 때만 열림. 집 인터넷·PC 성능에 기댐 |
| B-1. AWS Lightsail 2GB | 약 월 $12 | 항상 열림. 이력서에 "AWS 배포"를 적을 수 있음 | 매달 비용. 서버 보안 갱신·백업을 따로 챙겨야 함 |
| B-2. Oracle Cloud 무료 등급 | 없음(가입 때 카드 필요) | 항상 열림, 비용 없음 | 지역에 따라 자원이 없어 만들 수 없을 때가 있음. 쉬는 서버를 회수하는 정책 |

## 결정

- **A를 쓴다.** 시연 문(nginx 8081, CI4 운영 모드)만 Tailscale Funnel로 밖에 연다. 개발 문(8080)·측정 문(8082)은 밖에서 열리지 않는다.
- Docker가 켜지면 컨테이너와 시연이 저절로 켜진다(`restart: always`, 7단계 Task 1).
- 시연은 **시연 전용 DB**를 쓰고 매일 새벽 4시 기준으로 처음 상태로 다시 만든다(7단계 Task 2). 방문자가 남긴 것이 개발 DB에 섞이지 않는다.
- 공개 전에 숨길 파일·오류 화면·보안 머리글·쿠키·조회 전용 권한을 점검하는 스크립트를 두었다(7단계 Task 3).
- README 첫 화면에 시연 운영 시간(오전 10시 ~ 오후 7시)을 적고, PC가 꺼져 있을 때도 흐름을 볼 수 있게 시연 GIF를 둔다(7단계 Task 6).
- 테스트가 실제로 돈다는 증거는 서버 대신 GitHub Actions가 맡는다: PR마다 빈 DB로 phpunit 전체와 검증 스크립트 6개(7단계 Task 4).

## 감수한 것

- **PC가 꺼져 있으면 시연 주소가 열리지 않는다.** 운영 시간 안내와 GIF로 보완한다.
- 집 인터넷과 PC 한 대라 동시 방문이 많으면 느릴 수 있다. 성능 수치는 시연 서버가 아니라 로컬 측정 DB(주문 100만 건)에서 잰 값이다([성능 측정 기록](../results/2026-12-performance.md)).
- 코드가 이미지 안이 아니라 E: 드라이브 연결에 있고, 개발과 시연이 같은 PHP를 쓴다. 그래서 OPcache의 파일 확인을 끌 수 없다.
  꺼서 재 보니 CI4 화면이 약 10~15% 빨라졌다([이관 기록](../migration.md) 응답 시간). B로 옮기면 얻을 수 있는 값이다.

## 나중에 바꾸려면

시연은 compose 파일 그대로 돌아가므로 B로 옮기는 일은 작다: 서버에 Docker를 깔고 저장소를 받아 `.env`를 채운 뒤
`docker compose up -d`, 공개 문은 Tailscale 대신 서버의 80/443을 시연 문(8081)에 연결한다. 코드를 이미지에 넣으면 OPcache 파일 확인도 끌 수 있다.
