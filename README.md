# buildmate-commerce
[![CI](https://github.com/colloderm/buildmate-commerce/actions/workflows/ci.yml/badge.svg)](https://github.com/colloderm/buildmate-commerce/actions/workflows/ci.yml)

PHP 쇼핑몰 포트폴리오

PR과 `main` 푸시마다 GitHub Actions가 로컬과 같은 Docker 환경을 빈 DB로 띄워 phpunit 전체와 검증 스크립트 6개를 돌립니다(약 6분, [`.github/workflows/ci.yml`](.github/workflows/ci.yml)). 테스트 결과 화면(testdox.html)은 실행 기록의 첨부 파일에 있습니다.

## 실행 방법
1. `.env.example`을 복사해 `.env`를 만들고 비밀번호 두 개(`MYSQL_ROOT_PASSWORD`, `DB_PASSWORD`)를 채웁니다.
2. `docker compose up -d --build`
3. 브라우저에서 http://localhost:8080 접속
4. (처음 한 번) CI4 패키지 설치, DB 테이블, 샘플 상품·스펙·호환성 규칙(시뮬레이션)과 체험용 데모 회원 만들기.
   패키지(`vendor`)는 속도 때문에 저장소 폴더가 아니라 Docker 볼륨에 설치됩니다([결정 기록 004](docs/decisions/004-dev-volumes.md))
   ```bash
   docker compose exec -e COMPOSER_ALLOW_SUPERUSER=1 -w /var/www/app-ci4 php composer install
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark migrate
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed CatalogSeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed SpecSeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed RuleSeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed DemoMemberSeeder
   ```
   체험용 계정: `demo@buildmate.local` / `demo1234!`
5. (선택) 체험용 관리자(조회 전용) 만들기: `docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed DemoAdminSeeder`
   → http://localhost:8080/admin/login 에서 `trial-admin@buildmate.local` / `trial-admin-1234`.
   보기만 되고 바꾸기·엑셀 다운로드·비밀번호 변경은 막혀 있으며, 개인정보는 가려서 보입니다.

### 켜고 끄기와 정기 작업
- 한 번 `docker compose up -d` 한 뒤로는 **Docker Desktop이 켜지면(running) 컨테이너가 저절로 켜집니다**(`restart: always`).
  `docker compose stop`으로 멈춰 두었어도 Docker를 다시 켜면 다시 켜집니다. PC를 켤 때 Docker를 자동으로 실행할지는 Docker Desktop 설정에서 정합니다.
- 계속 꺼 두려면 `docker compose down` (컨테이너만 지우고 DB·볼륨은 그대로, 다시 켤 때 `docker compose up -d`)
- `scheduler` 컨테이너가 [`docker/scheduler/crontab`](docker/scheduler/crontab) 시각표대로 정기 작업을 돌립니다(Asia/Seoul, [supercronic](https://github.com/aptible/supercronic)).

  | 작업 | 언제 | 하는 일 |
  |---|---|---|
  | `reservations:release` | 5분마다 | 만료된 재고 선점(30분)을 풀어 재고를 되돌림 |
  | `points:expire` | 매일 03:10 | 유효기간(1년)이 지난 적립금 소멸 |
  | `points:notify-expiring` | 매일 03:20 | 소멸 30일 전 안내 메일(`app-ci4/writable/mail/` 보관함, 시뮬레이션) |
  | `stats:rollup` | 매일 03:30 | 대시보드 일별 집계 |
  | `demo:refresh` | 매시 정각 | 시연 DB: 새벽 4시 뒤 하루 한 번 처음 상태로 다시 만들기, 그 사이엔 오늘 데이터 더하기 (아래 "외부 시연") |
  | `reservations:release` (시연 DB) | 5분마다 | 시연 방문자의 만료된 재고 선점 풀기 |

  실행 기록: `docker compose logs scheduler` (작업마다 시작·출력·`job succeeded`가 남습니다)
- MySQL 변경 기록(binlog)은 3일만 보관합니다(기본 30일, 복제를 쓰지 않음).

## 외부 시연 (내 PC + Tailscale Funnel, 무료)
PC와 Docker가 켜져 있는 동안 고정 주소 `https://buildmate.<내 tailnet>.ts.net`으로 밖에서 볼 수 있게 엽니다.
설정해 두면 `docker compose up -d`로 개발 환경을 켤 때 시연도 함께 켜집니다.

nginx에 문이 셋 있습니다(`docker/nginx/templates/default.conf.template`). 같은 PHP 코드를 쓰지만 들어온 문에 따라 연결할 DB와 모드가 다릅니다.
| 문 | 누가 | CI4 모드 | DB | 이동 주소 | 에러 화면 |
|---|---|---|---|---|---|
| 80 (`localhost:8080`) | 나(개발) | development (디버그 툴바) | 개발 DB `buildmate` | `APP_URL` | 표시 |
| 8081 (PC 밖으로 안 열림) | Tailscale Funnel → 외부 방문자 | production | **시연 DB** `buildmate_demo` (매일 다시 만듦) | `DEMO_URL` | 숨김 |
| 8082 (`127.0.0.1:8082`, 이 PC 안에서만) | 나(성능 측정) | production | **측정 DB** `buildmate_perf` | `http://127.0.0.1:8082` | 숨김 |

1. (처음 한 번) [Tailscale](https://tailscale.com) 가입 → 관리 화면에서
   - DNS: MagicDNS와 HTTPS Certificates 켜기, tailnet 이름(`xxxx.ts.net`) 확인
   - Access controls(JSON editor): `"nodeAttrs": [{ "target": ["autogroup:member"], "attr": ["funnel"] }]` 추가 (Funnel 허용)
   - Settings > Keys: 인증 키(auth key) 만들기
   - `.env`에 `COMPOSE_PROFILES=demo`, `TS_AUTHKEY=`(인증 키), `DEMO_URL=https://buildmate.<tailnet 이름>`을 적기 (커밋하지 않음)
2. (처음 한 번) 시연 DB 권한과 시연 DB 만들기. 새 MySQL 볼륨이면 권한은 `docker/mysql/init/03-demo-db.sql`이 자동으로 합니다.
   ```bash
   docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' < docker/mysql/init/03-demo-db.sql
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark demo:refresh
   ```
   만들지 않아도 `scheduler`가 다음 정각에 만듭니다(그 전까지 시연 주소는 오류 화면).
3. 켜기: `docker compose up -d` (개발 환경과 함께)
4. 시연만 잠깐 끄기: `docker compose stop tailscale`(Docker를 다시 켜면 다시 켜짐) / 계속 끄려면 `.env`의 `COMPOSE_PROFILES`를 비우고 `docker compose up -d --remove-orphans`

알아 둘 점
- 시연이 켜져 있어도 `localhost:8080`은 개발 모드 그대로라 확인 스크립트·테스트를 돌릴 수 있습니다.
- 시연은 **시연 전용 DB**를 씁니다(7단계 Task 2). 누구나 가입·모의 주문·리뷰(사진 포함)를 할 수 있지만 개발 DB에는 남지 않고, **매일 새벽 4시 기준으로 처음 상태로 돌아갑니다.**
  - 처음 상태: 샘플 상품·스펙·호환성 규칙·특가, 체험 계정 2개(데모 회원, 조회 전용 관리자), 개발 DB의 활성 대표 관리자 계정(비밀번호 해시 그대로 복사 → 개발 화면과 같은 비밀번호), 지난 1년 시뮬레이션 주문 약 2만·회원 2천·생성 상품 200·이벤트 최근 30일 → 관리자 대시보드 차트가 채워져 보입니다
  - 매시 정각 `spark demo:refresh`: 오늘 아직 다시 만들지 않았으면 다시 만들고(약 20초), 아니면 오늘 0시~지금의 시뮬레이션 주문만 더합니다 → 대시보드 "오늘"이 하루 내내 늘어납니다. 새벽 4시에 PC가 꺼져 있었어도 켜진 뒤 처음 정각에 다시 만듭니다
  - 새 DB(`buildmate_demo_next`)를 다 만든 뒤 `RENAME TABLE` 한 문장으로 바꿔 끼우므로, 방문자에게 반쯤 만든 DB가 보이지 않습니다. 다시 만들면 시연 방문자는 로그아웃되고 장바구니가 비워집니다
  - 지금 바로 다시 만들기: `docker compose exec -u www-data -w /var/www/app-ci4 php php spark demo:refresh --reset`
- 데이터는 모두 시뮬레이션입니다.
- 공개 전 보안 점검(7단계 Task 3): 숨길 파일 404, 오류 화면에 내부 정보 없음, 보안 머리글, 쿠키 Secure·HttpOnly, 조회 전용 관리자의 관리자 POST 전부 403을 한 번에 확인합니다.
  ```bash
  docker compose exec -e PUBLIC_URL=https://buildmate.<tailnet 이름> php bash /var/www/scripts/check-public.sh
  ```
  시연 주소는 검색 엔진에 올라가지 않게 `X-Robots-Tag: noindex`를 보냅니다.
- Tailscale 기기 키는 기본 180일마다 만료됩니다. 관리 화면 Machines에서 `buildmate`의 "Disable key expiry"를 켜 두면 다시 로그인하지 않아도 됩니다.
- 체험 계정은 비밀번호를 5번 틀리면 10분 잠깁니다(로그인 보호 규칙).

## 성능 측정 데이터 (6단계, 시뮬레이션)
데이터가 많을 때의 속도를 재려고 **측정 전용 DB `buildmate_perf`**에 대량 시뮬레이션 데이터를 만듭니다.
코드는 같고 연결하는 DB만 다릅니다(nginx 측정 문 8082가 `DB_NAME`만 바꿔 보냄). 개발 DB·테스트 DB·외부 시연은 그대로입니다.

1. (처음 한 번, 이미 만든 MySQL 볼륨이면) 측정 DB와 권한 만들기. 새 볼륨이면 `docker/mysql/init/02-perf-db.sql`이 자동으로 합니다.
   ```bash
   docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"' < docker/mysql/init/02-perf-db.sql
   ```
2. 만들기 (측정 DB를 **지우고** 처음부터, 같은 옵션이면 같은 데이터). 옵션은 `--orders 10000`처럼 띄어 씁니다.
   ```bash
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark perf:generate --seed 20261209 --until 2026-12-09
   ```
3. 보기: http://127.0.0.1:8082 (`localhost`가 아니라 `127.0.0.1`: 개발 화면의 로그인 쿠키와 섞이지 않게).
   관리자 화면을 보려면 측정 DB에 관리자를 만듭니다: `docker compose exec -e DB_NAME=buildmate_perf -u www-data -w /var/www/app-ci4 php php spark admin:create --email <이메일> --name <이름> --role owner`
4. 운영 통계 일별 집계 (Task 3): 지난 날의 매출·퍼널 숫자를 `stats_daily`에 미리 계산해 둡니다. 처음엔 2년 치(측정 DB 약 47초), 그다음부터는 하루 한 번(약 4초).
   안 돌려도 숫자는 같고 느리기만 합니다. 개발 DB는 `-e DB_NAME=…` 없이 같은 명령.
   ```bash
   docker compose exec -e DB_NAME=buildmate_perf -u www-data -w /var/www/app-ci4 php php spark stats:rollup
   ```
5. 오늘 데이터 더하기 (Task 8): 생성은 어제까지만 하므로, 대시보드의 "오늘"을 보려면 오늘 0시 ~ 지금의 주문·이벤트를 더합니다.
   여러 번 돌려도 중복되지 않고(그날 시각표가 시드 + 날짜로 고정), 생성 회원이 없는 DB(개발 DB 등)에는 아무것도 넣지 않습니다.
   ```bash
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark perf:today
   ```
6. 응답 시간 재기: `scripts/measure-perf.sh <주소…>` (주소마다 5번 중앙값, 관리자 주소면 `PERF_ADMIN_EMAIL`·`PERF_ADMIN_PASSWORD` 환경 변수로 로그인). 결과는 `docs/results/2026-12-performance.md`

**지금은 지워져 있습니다** (2026-12-11, 측정이 끝나 디스크를 비움). 위 1·2번으로 다시 만들 수 있습니다. 측정 결과는 `docs/results/2026-12-performance.md`에 있습니다.

기본 규모와 실제 결과 (시드 20261209, 2026-12-09 0시 직전까지, Ryzen 5 5600X·메모리 32GB·MySQL 버퍼 풀 기본 128MB)
| 표 | 줄 수 | 크기 |
|---|---|---|
| 주문 / 주문 상품 / 결제 | 1,000,000 / 1,648,168 / 1,000,000 (2년) | 411 / 321 / 152 MB |
| 이벤트 | 9,121,173 (최근 90일: 조회 809만, 담기 65만, 주문서 22만, 결제 15만, 견적 저장·문제 1.2만) | 1,629 MB |
| 적립금 원장 / 사용 내역 | 2,098,333 / 255,497 | 491 / 30 MB |
| 회원 / 상품 / 저장 견적 | 100,000 / 50,039 / 50,000 | 21 / 22 / 11 MB |
| **전체** | | **약 3.3 GB**, 만드는 데 약 2시간 |

- 모든 값은 시뮬레이션입니다: 회원 이메일 `perf-…@perf.buildmate.test`(로그인 불가), 주소 "시뮬레이션 주소", 주문번호 `BM날짜-P…`.
- 모양: 2년 동안 0.7→1.3배 성장, 평일·밤 9~10시에 많음, 인기 상품 10%가 절반, 결제 실패 1.5%, 고객 부분 취소 3%, 구매확정 95%.
  퍼널 비율 조회→담기 8%, 담기→주문서 40%, 주문서→결제 70%. 적립금은 실제 규칙(구매확정 1%, 먼저 적립된 것부터 사용, 1년 뒤 소멸).
- 만들지 않는 것: 리뷰, 장바구니, 재고 선점, 특가, 관리자.

## 1단계: 레거시와 CI4의 로그인 공유
레거시 PHP 화면(로그인, 메인)과 CodeIgniter 4(`/api`, `/admin` 등)가 같은 주소에서 함께 동작합니다.
두 시스템은 세션을 공유하지 않고, 로그인할 때 발급한 토큰을 `auth_tokens` 테이블과 `bm_auth` 쿠키(HttpOnly, SameSite=Lax)로 공유합니다.
로그인 판단은 프레임워크에 의존하지 않는 클래스 하나(`shared/src/SharedAuth.php`)를 양쪽이 같이 씁니다.
그래서 레거시 화면에서 로그인하면 CI4의 `/api/me`도 같은 회원을 알아봅니다.
이렇게 정한 이유와 감수한 단점은 [결정 기록 001](docs/decisions/001-shared-login.md)에 있습니다.

끝-끝 검증(로그인 → CI4 인식 → 로그아웃 → 예전 쿠키 거부 등 13단계):
```bash
docker compose exec php bash /var/www/scripts/check-shared-login.sh
```
마지막 줄에 `ALL CHECKS PASSED`가 나오면 통과입니다.

## 5단계: 상품 탐색과 PC 견적
부품을 찾고, 비교하고, 서로 맞는 조합으로 묶어 주문하는 흐름입니다. 상품 데이터와 스펙은 모두 시뮬레이션입니다.
- **스펙 필터** (`/products?category=gpu`): 칩셋·메모리·길이 같은 스펙으로 거르고, 조건마다 남는 상품 수(패싯 카운트)를 보여 줍니다
  스펙 저장 방식은 [결정 기록 005](docs/decisions/005-product-specs.md).
- **상품 비교** (`/compare`): 같은 카테고리 상품 4개까지 스펙을 나란히 놓고, 값이 다른 줄을 표시합니다.
- **PC 견적** (`/builder`): 부품 7칸을 고르면 호환성 규칙 5개(CPU 소켓, 메모리 규격, 파워 용량, 폼팩터, 그래픽카드 길이)로 바로 검사하고,
  맞지 않으면 그 칸에 넣을 수 있는 판매 중인 부품을 추천합니다. 규칙의 값은 관리자 화면(`/admin/rules`)에서 고칩니다.
- **견적 저장·공유·바로 주문**: 이름을 붙여 저장하면 추측할 수 없는 공유 주소(`/builder/s/…`)가 생기고, 로그인 없이 열 수 있습니다.
  견적 전체를 장바구니에 담거나 바로 주문서로 갈 수 있습니다.
- **레거시 이관**: 상품 목록·상세를 주소는 그대로 두고 레거시 PHP에서 CI4로 옮겼습니다. 옮기기 전후 화면 값을 비교해 차이 0줄을 확인했습니다
  ([이관 기록](docs/migration.md), [결정 기록 006](docs/decisions/006-product-migration.md)).

확인 명령(통과하면 마지막 줄 `ALL CHECKS PASSED` / `차이 없음`):
```bash
docker compose exec php bash /var/www/scripts/check-builder.sh
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-products.txt list
```

## 6단계: 운영 대시보드와 성능
쇼핑몰을 운영하는 쪽에서 보는 숫자와, 데이터가 많아졌을 때의 속도를 다룹니다. 대시보드의 숫자는 시뮬레이션입니다.
- **이벤트 기록**: 상품 조회·담기·주문서·결제·견적 저장·견적 문제를 `events`에 남깁니다. 방문자는 쿠키 번호로만 구분하고 IP는 저장하지 않습니다.
  기록이 실패해도 주문은 그대로 성공하고, 결제 이벤트는 결제가 확정(커밋)된 뒤에만 남깁니다 ([결정 기록 007](docs/decisions/007-event-log.md)).
- **관리자 대시보드** (`/admin`): 기간 매출(1년·2년은 월별, 막대를 누르면 그 달의 일별), 오늘 매출, 주문 상태, 퍼널(조회→담기→주문서→결제),
  견적 전환과 자주 나는 호환성 문제, 특가, 적립금. 차트는 라이브러리 없이 SVG로 그립니다. 같은 숫자를 JSON으로 주는 `/admin/api/stats/*`도 있습니다.
- **성능**: 주문 100만 건 측정 DB(위 "성능 측정 데이터")에서 느린 곳을 재고 고쳤습니다. 퍼널 47초 → 0.08초(일별 집계 표),
  관리자 주문 1년 + 상품명 7.0초 → 0.64초, PC 견적 화면 0.73초·7.4MB → 0.09초·12KB 등. 전후 시간·실행 계획·결과 비교는
  [성능 측정 기록](docs/results/2026-12-performance.md)에 있습니다.

확인 명령: 위 단계들의 검증 스크립트와 `vendor/bin/phpunit` (대시보드·통계는 `AdminDashboardTest`·`StatsTest`·`AdminStatsApiTest`).
