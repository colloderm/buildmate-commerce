# BuildMate Commerce
[![CI](https://github.com/colloderm/buildmate-commerce/actions/workflows/ci.yml/badge.svg)](https://github.com/colloderm/buildmate-commerce/actions/workflows/ci.yml)

PC 부품·IT·가전을 직접 판매하는 전문몰과 관리자 페이지입니다. 레거시 PHP 쇼핑몰을 서비스를 멈추지 않고 CodeIgniter 4로 옮겨 가는 과정을 함께 담은 PHP 백엔드 포트폴리오입니다.
상품·회원·주문·통계 데이터는 모두 **시뮬레이션**이고, 결제는 모의 결제라 실제 돈이 나가지 않습니다.

## 직접 써 보기

**시연 주소: https://buildmate.tail85461d.ts.net**  
운영 시간: 매일 오전 10시 ~ 오후 7시 (한국 시간). 매일 처음 상태로 돌아가니 가입·주문·리뷰를 마음껏 해 보셔도 됩니다.

| 체험 계정 | 이메일 / 비밀번호 | 할 수 있는 것 |
|---|---|---|
| 고객 | `demo@buildmate.local` / `demo1234!` | 견적 짜기, 장바구니, 모의 결제, 주문 취소, 리뷰 |
| 관리자 (조회 전용) | `trial-admin@buildmate.local` / `trial-admin-1234` ([관리자 로그인](https://buildmate.tail85461d.ts.net/admin/login)) | 대시보드와 모든 관리 화면 보기. 바꾸기·엑셀 다운로드는 막혀 있고 개인정보는 가려서 보입니다 |

먼저 볼 곳: [PC 견적](https://buildmate.tail85461d.ts.net/builder) · [그래픽카드 스펙 필터](https://buildmate.tail85461d.ts.net/products?category=gpu) · [특가 상품 상세](https://buildmate.tail85461d.ts.net/products/11)(가격 변동·스펙·Q&A) · 관리자 대시보드(`/admin`)

## 화면으로 보기

시연 주소는 제 PC가 켜져 있을 때만 열립니다. 닫혀 있을 때도 핵심 흐름을 볼 수 있게 화면을 이어 붙였습니다(모두 시뮬레이션 데이터).

**PC 견적 → 호환성 검사 → 바로 주문**: 소켓이 다른 메인보드를 고르면 문제를 짚고, 이 칸만 바꾸면 맞는 부품을 추천합니다. 저장하면 공유 주소가 생기고, 바로 주문하면 주문서에서 재고를 30분 잡아 둡니다.

![PC 견적에서 소켓 문제를 고치고 주문서까지 가는 흐름](docs/media/gif-builder.gif)

**스펙 필터 → 상품 비교**: 필터를 고를 때마다 다른 필터의 남는 상품 수가 바뀌고, 비교 화면은 값이 다른 줄에 "다름"을 표시합니다.

![그래픽카드 스펙 필터와 비교 화면](docs/media/gif-filter-compare.gif)

**관리자 대시보드**: 30일 일별 → 1년 월별 → 월 막대를 누르면 그 달 일별. 집계 표에서 읽어 1년도 0.1초 안팎입니다.

![관리자 대시보드에서 기간을 바꾸고 월별에서 일별로 들어가는 흐름](docs/media/gif-dashboard.gif)

**상품 상세: 가격 변동 → 스펙 → Q&A**: 최근 1년 실제 판매가(특가 포함)를 계단식 그래프와 지금·최저·최고로, 스펙은 주요(필터 항목)·상세 두 묶음으로, Q&A는 산 회원만 질문하고 비공개로 남길 수 있습니다.

![상품 상세의 가격 변동 그래프, 주요·상세 스펙, 상품 Q&A](docs/media/gif-product-detail.gif)

## 무엇이 다른가

1. **호환성을 검사하는 견적, 그대로 주문까지.** 부품 7칸을 고르면 규칙 5개(CPU 소켓, 메모리 규격, 파워 용량, 폼팩터, 그래픽카드 길이)로 바로 검사하고,
   맞지 않으면 그 칸에 넣을 수 있는 판매 중인 부품을 추천합니다. 견적은 저장·공유하고 한 번에 장바구니나 주문서로 보냅니다.
   규칙의 종류는 코드로 고정하고 값만 관리자 화면에서 고칩니다(범용 규칙 엔진을 만들지 않음).
2. **그 효과를 재는 대시보드.** 상품 조회 → 담기 → 주문서 → 결제 퍼널, 견적 → 주문 전환, 자주 나는 호환성 문제를 관리자 대시보드에서 봅니다(시뮬레이션 데이터, 1년·2년은 월별이고 막대를 누르면 그 달의 일별). 같은 숫자를 JSON으로 주는 `/admin/api/stats/*`도 있습니다.
   방문자는 쿠키 번호로만 구분하고 이 기록에 IP는 남기지 않습니다([결정 기록 007](docs/decisions/007-event-log.md)).
3. **주문이 몰려도 재고가 맞는 한정 특가.** 1인 1개, 주문서를 여는 순간 30분 재고 선점, 같은 사람이 두 탭에서 동시에 사도 한 번만 승인됩니다.
   실제 HTTP 요청 1,000개를 동시에 보내 확인했습니다(아래 숫자).
4. **서비스를 멈추지 않는 레거시 이관.** 상품 목록·상세·장바구니를 주소는 그대로 두고 레거시 PHP에서 CI4로 옮겼고, 옮기기 전후 화면 값을 비교해 차이 0줄을 확인했습니다. 이 비교는 PR마다 GitHub Actions가 다시 돌립니다.
   두 시스템은 세션 대신 공유 로그인 토큰 하나로 같은 회원을 알아봅니다([이관 기록](docs/migration.md), [결정 기록 001](docs/decisions/001-shared-login.md)·[006](docs/decisions/006-product-migration.md)).

그 밖에: 최근 30일 판매 수량으로 매긴 메인 베스트(하루 한 번 계산해 두어 주문이 늘어도 메인 속도가 같음), 찜하기(연타하거나 동시에 눌러도 한 줄), 스펙 필터와 조건마다 남는 상품 수(패싯 카운트, [결정 기록 005](docs/decisions/005-product-specs.md)), 같은 카테고리 4개까지 상품 비교(값이 다른 줄 표시), 주문 **상품** 단위 상태와 부분 취소, 원장 방식 적립금(먼저 적립된 것부터 사용, 취소 시 원래 만료일로 복구),
역할 3개(대표·운영·조회 전용)와 작업 로그가 있는 관리자, 상품 엑셀 일괄 등록과 주문 엑셀 다운로드, 사진 리뷰와 관리자 숨김·답변,
정가가 바뀔 때마다 같은 트랜잭션으로 남기는 가격 이력과 특가를 합친 상세 가격 그래프, 산 회원만 쓰는 상품 Q&A(비공개 가능, 관리자는 목록·검색 조건으로 보며 바로 답변), 카테고리마다 늘린 상세 스펙(주요·상세 두 묶음),
키보드·마우스를 담은 주변장치 카테고리(견적 칸은 없음), 회원 비밀번호 변경(바꾸면 다른 기기 로그인이 풀림), 이메일·접속 주소(IP) 두 기준의 로그인 시도 제한([결정 기록 003](docs/decisions/003-admin-auth.md)), 상세 리뷰·Q&A 쪽 번호, 마이페이지 내 질문과 처음 답변 때 안내 메일(시뮬레이션 파일 보관함).

## 숫자로 보기

**동시성** ([측정 기록](docs/results/2026-12-concurrency.md)): 재고 100개 특가에 회원 1,000명이 동시에 주문서를 열고 끝까지 결제(앞의 50명은 두 탭에서 동시에)
→ 3회 모두 재고를 잡은 사람 정확히 100명, 한 회원 최대 승인 1건, 남은 재고 + 잡는 중 + 팔림 = 100, **규칙 위반 0건**.

**성능** ([측정 기록](docs/results/2026-12-performance.md)): 주문 100만 건·이벤트 912만 건 시뮬레이션 측정 DB에서 느린 곳을 재고 고쳤습니다.

| 화면·API | 고치기 전 | 고친 뒤 | 무엇을 바꿨나 |
|---|---|---|---|
| 통계 API 퍼널 30일 | 47.07초 | **0.08초** | 인덱스 → 일별 집계 표 |
| 관리자 첫 화면(대시보드) | 1.23초 | **0.15초** | 상태·재고 인덱스, 같은 날 한 번만 읽기 |
| 관리자 주문 1년 + 상품명 검색 | 6.99초 | **0.64초** | 주문 상품 표에서 시작 + 인덱스 |
| PC 견적 빈 화면 | 0.73초 · 7,382KB | **0.09초 · 12KB** | 칸마다 4만 8천 개 선택 상자 → 검색해 고르는 목록 |
| 관리자 리뷰 10만 건 1,500쪽 | 0.69초 | **0.10초** | 번호 먼저 찾기 |

**검증**: 패키지 보안 권고 확인(composer audit), 정적 분석(PHPStan 5단계), phpunit 751개, 실제 HTTP로 흐름을 따라가는 검증 스크립트 6개, 이관 비교 3개를 PR마다 GitHub Actions가 빈 DB에서 돌립니다(6~8분).
재고·적립금·주문 상태·결제·호환성 검사는 테스트를 먼저 쓰고 만들었습니다.

## 구조

```mermaid
flowchart TD
    B["브라우저"] --> N{"nginx<br/>경로로 나눔"}
    N -- "/admin /checkout /orders<br/>/builder /compare /api<br/>/products /wishlist /cart.php" --> C["CodeIgniter 4<br/>새로 만든 기능 + 옮긴 화면"]
    N -- "그 밖의 주소<br/>메인·로그인·마이페이지·리뷰 쓰기" --> L["레거시 PHP<br/>절차형"]
    C --> S["shared/src<br/>로그인 토큰·장바구니 담기·가격 표시·특가"]
    L --> S
    C --> D[("MySQL 8.4")]
    L --> D
    S --> D
```

- 두 시스템은 같은 DB를 쓰고, 스키마는 CI4 마이그레이션에서만 바꿉니다. 양쪽이 같아야 하는 규칙(로그인, 담기, 가격)은 프레임워크에 기대지 않는 `shared/src` 클래스 하나를 같이 씁니다.
- 레거시는 일부러 절차형(include, 중복)으로 두었지만 보안 구멍은 만들지 않았습니다: SQL 바인딩, 출력 이스케이프, POST + CSRF, `password_hash`.
- 같은 코드에 nginx 문이 셋 있고 문마다 연결할 DB와 모드가 다릅니다: 80 개발(개발 DB), 8081 외부 시연(운영 모드, 매일 다시 만드는 시연 DB), 8082 성능 측정(측정 DB, PC 안에서만).
  배포는 내 PC + Tailscale Funnel 고정 주소입니다([결정 기록 008](docs/decisions/008-deployment.md), 켜는 방법은 [운영·측정 안내](docs/operations.md)).
- PHP 8.4-FPM, MySQL 8.4, nginx 1.27, CodeIgniter 4.7, Docker Compose, PHPUnit. 차트는 라이브러리 없이 SVG로 그립니다.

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
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed PriceHistorySeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed QuestionSeeder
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
  | `stats:rollup` | 매일 03:30 | 대시보드 일별 집계, 메인 베스트 순위 |
  | `demo:refresh` | 매시 정각 | 시연 DB: 새벽 4시 뒤 하루 한 번 처음 상태로 다시 만들기, 그 사이엔 오늘 데이터 더하기 ([운영·측정 안내](docs/operations.md)) |
  | `reservations:release` (시연 DB) | 5분마다 | 시연 방문자의 만료된 재고 선점 풀기 |

  실행 기록: `docker compose logs scheduler` (작업마다 시작·출력·`job succeeded`가 남습니다)
- MySQL 변경 기록(binlog)은 3일만 보관합니다(기본 30일, 복제를 쓰지 않음).

### 확인 명령
검증 스크립트는 통과하면 마지막 줄에 `ALL CHECKS PASSED`(이관 비교는 `차이 없음`)가 나옵니다. GitHub Actions도 PR마다 모두 돌립니다(이관 비교의 목록·상세는 새로 시드한 DB용 기준 `*-fresh.txt`를 씀, [`.github/workflows/ci.yml`](.github/workflows/ci.yml), 테스트 결과 화면 testdox.html은 실행 기록에 첨부).
```bash
docker compose exec -u www-data -w /var/www/app-ci4 php vendor/bin/phpstan analyse --memory-limit=1G   # 정적 분석: 없는 메서드·안 맞는 타입 ([OK] No errors)
docker compose exec -u www-data -w /var/www/app-ci4 php vendor/bin/phpunit
docker compose exec php bash /var/www/scripts/check-shared-login.sh   # 레거시 로그인 → CI4가 같은 회원을 알아봄
docker compose exec php bash /var/www/scripts/check-legacy-shop.sh    # 고객 쇼핑몰: 가입·로그인 제한·목록·상세·장바구니
docker compose exec php bash /var/www/scripts/check-checkout.sh       # 주문서·모의 결제·취소·적립금·리뷰
docker compose exec php bash /var/www/scripts/check-admin.sh          # 관리자 권한·작업 로그·주문·상품·특가·회원
docker compose exec php bash /var/www/scripts/check-builder.sh        # 스펙 필터·비교·견적·저장·동시 저장
docker compose exec -e PUBLIC_URL=http://nginx:8081 php bash /var/www/scripts/check-public.sh   # 공개 전 보안 점검
# 이관 전후 비교: 목록·상세 기준은 개발 DB의 재고·리뷰 값에 묶여 있고, 장바구니는 임시 데이터를 만들어 써서 어느 DB에서나 같음
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-products.txt list
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-product-detail.txt detail
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-cart.txt cart
```

## 남은 한계

알고 있지만 이번 범위에서 하지 않은 것과 그 이유입니다.

| 한계 | 이유 · 바꾸려면 |
|---|---|
| 시연 주소는 제 PC가 켜져 있을 때만 열림 | 비용 0원을 고른 결과(ADR 008). 닫혀 있을 때는 위 GIF로 보완. compose 파일 그대로 클라우드 서버 한 대로 옮길 수 있음 |
| 결제는 모의 결제, 메일은 파일 보관함 | 실제 PG·메일 발송은 범위 밖(설계 2.2). 결제는 `PaymentGateway`, 메일은 `Mailer` 인터페이스 뒤에 있어 구현만 바꾸면 됨 |
| 상품 검색은 `LIKE` | 측정 DB에서 목록·검색이 0.12~0.20초라 전문 검색(FULLTEXT·검색 엔진)은 미룸. 형태소 검색이 필요해지면 바꿀 곳 |
| 서버 한 대, 무중단 배포 없음 | 시연 규모에는 충분. 세션은 파일, 캐시는 로컬이라 서버를 늘리려면 둘 다 공유 저장소로 옮겨야 함 |
| CI4 화면이 레거시보다 느림 (약 0.1초 vs 0.02초) | 프레임워크 자체 비용. OPcache 파일 확인을 꺼도 10~13%만 줄어듦([이관 기록](docs/migration.md)) |
| 로그인 제한은 IP를 여러 개 쓰는 공격에 약함 | 그때는 이메일별 제한(5번)만 남음. 같은 IP를 쓰는 사람이 20번 틀리면 그곳의 다른 사람도 10분 동안 새로 로그인하지 못함. 더 막으려면 CAPTCHA나 2단계 인증 |
| 성능 숫자는 로컬 측정 DB(주문 100만) 기준 | 시연 DB는 주문 2만 건짜리 작은 데이터. 측정 DB는 측정이 끝나고 지움 |
| 시연 GIF 일부 장면은 글자가 조금 흐림 | 좁은 창에서 찍은 화면을 키워 맞춤 |

## 더 읽을 곳
- [설계 문서](docs/design.md) · [로드맵](docs/plans/2026-10-20-roadmap.md) · [단계별 상세 계획서](docs/plans/) (각 Task의 "실제로 달라진 점" 포함)
- 결정 기록: [001 로그인 공유](docs/decisions/001-shared-login.md) · [002 주문 경계](docs/decisions/002-checkout-boundary.md) · [003 관리자 로그인](docs/decisions/003-admin-auth.md) ·
  [004 개발 볼륨](docs/decisions/004-dev-volumes.md) · [005 상품 스펙](docs/decisions/005-product-specs.md) · [006 화면 이관](docs/decisions/006-product-migration.md) ·
  [007 이벤트 기록](docs/decisions/007-event-log.md) · [008 배포 방식](docs/decisions/008-deployment.md)
- 기록: [이관 기록](docs/migration.md) · [성능 측정](docs/results/2026-12-performance.md) · [동시성 측정](docs/results/2026-12-concurrency.md) · [스펙 필터 실행 계획](docs/results/2026-12-spec-filter-explain.md)
- [운영·측정 안내](docs/operations.md): 외부 시연 켜기, 시연 DB 초기화, 성능 측정용 대량 데이터 만들기
