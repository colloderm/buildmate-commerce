# 운영·측정 안내

README에서 옮겨 온 자세한 안내입니다(7단계 Task 5). 외부 시연을 직접 켜는 방법과, 성능 측정용 대량 데이터를 만드는 방법을 담고 있습니다.
배포 방식을 이렇게 정한 이유는 [결정 기록 008](decisions/008-deployment.md)에 있습니다.

## 외부 시연 (내 PC + Tailscale Funnel, 무료)
PC와 Docker가 켜져 있는 동안 고정 주소 `https://buildmate.<내 tailnet>.ts.net`으로 밖에서 볼 수 있게 엽니다.
설정해 두면 `docker compose up -d`로 개발 환경을 켤 때 시연도 함께 켜집니다.

nginx에 문이 셋 있습니다(`docker/nginx/templates/default.conf.template`). 같은 PHP 코드를 쓰지만 들어온 문에 따라 연결할 DB와 모드가 다릅니다.
| 문 | 누가 | CI4 모드 | DB | 이동 주소 | 에러 화면 |
|---|---|---|---|---|---|
| 80 (`localhost:8080`, 이 PC 안에서만) | 나(개발) | development (디버그 툴바) | 개발 DB `buildmate` | `APP_URL` | 표시 |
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
- 로그인 보호: 같은 이메일 5번, 같은 접속 주소 20번(10분 안)을 틀리면 10분 막힙니다. 체험 계정은 이메일 기준으로는 잠기지 않습니다([결정 기록 003](decisions/003-admin-auth.md)).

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
6. 응답 시간 재기: `scripts/measure-perf.sh <주소…>` (주소마다 5번 중앙값, 관리자 주소면 `PERF_ADMIN_EMAIL`·`PERF_ADMIN_PASSWORD` 환경 변수로 로그인). 결과는 [`docs/results/2026-12-performance.md`](results/2026-12-performance.md)

**지금은 지워져 있습니다** (2026-12-11, 측정이 끝나 디스크를 비움). 위 1·2번으로 다시 만들 수 있습니다. 측정 결과는 [`docs/results/2026-12-performance.md`](results/2026-12-performance.md)에 있습니다.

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
