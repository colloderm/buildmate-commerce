# buildmate-commerce
PHP 쇼핑몰 포트폴리오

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

## 외부 시연 (내 PC + Tailscale Funnel, 무료)
PC가 켜져 있는 동안 고정 주소 `https://buildmate.<내 tailnet>.ts.net`으로 밖에서 볼 수 있게 엽니다.
설정해 두면 `docker compose up -d`로 개발 환경을 켤 때 시연도 함께 켜집니다.

nginx에 문이 둘 있습니다(`docker/nginx/templates/default.conf.template`). 같은 PHP·DB를 쓰지만 들어온 문에 따라 다르게 처리합니다.
| 문 | 누가 | CI4 모드 | 이동 주소 | 에러 화면 |
|---|---|---|---|---|
| 80 (`localhost:8080`) | 나(개발) | development (디버그 툴바) | `APP_URL` | 표시 |
| 8081 (PC 밖으로 안 열림) | Tailscale Funnel → 외부 방문자 | production | `DEMO_URL` | 숨김 |

1. (처음 한 번) [Tailscale](https://tailscale.com) 가입 → 관리 화면에서
   - DNS: MagicDNS와 HTTPS Certificates 켜기, tailnet 이름(`xxxx.ts.net`) 확인
   - Access controls(JSON editor): `"nodeAttrs": [{ "target": ["autogroup:member"], "attr": ["funnel"] }]` 추가 (Funnel 허용)
   - Settings > Keys: 인증 키(auth key) 만들기
   - `.env`에 `COMPOSE_PROFILES=demo`, `TS_AUTHKEY=`(인증 키), `DEMO_URL=https://buildmate.<tailnet 이름>`을 적기 (커밋하지 않음)
2. 켜기: `docker compose up -d` (개발 환경과 함께)
3. 시연만 끄기: `docker compose stop tailscale` / 계속 끄려면 `.env`의 `COMPOSE_PROFILES`를 비우고 `docker compose up -d --remove-orphans`

알아 둘 점
- 시연이 켜져 있어도 `localhost:8080`은 개발 모드 그대로라 확인 스크립트·테스트를 돌릴 수 있습니다.
- 누구나 가입·모의 주문·리뷰(사진 포함)를 할 수 있고 데이터는 이 PC의 개발 DB에 쌓입니다. 데이터는 모두 시뮬레이션입니다.
- Tailscale 기기 키는 기본 180일마다 만료됩니다. 관리 화면 Machines에서 `buildmate`의 "Disable key expiry"를 켜 두면 다시 로그인하지 않아도 됩니다.
- 체험 계정은 비밀번호를 5번 틀리면 10분 잠깁니다(로그인 보호 규칙).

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
