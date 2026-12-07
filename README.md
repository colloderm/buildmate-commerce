# buildmate-commerce
PHP 쇼핑몰 포트폴리오

## 실행 방법
1. `.env.example`을 복사해 `.env`를 만들고 비밀번호 두 개(`MYSQL_ROOT_PASSWORD`, `DB_PASSWORD`)를 채웁니다.
2. `docker compose up -d --build`
3. 브라우저에서 http://localhost:8080 접속
4. (처음 한 번) CI4 패키지 설치, DB 테이블, 샘플 상품·스펙(시뮬레이션)과 체험용 데모 회원 만들기.
   패키지(`vendor`)는 속도 때문에 저장소 폴더가 아니라 Docker 볼륨에 설치됩니다([결정 기록 004](docs/decisions/004-dev-volumes.md))
   ```bash
   docker compose exec -e COMPOSER_ALLOW_SUPERUSER=1 -w /var/www/app-ci4 php composer install
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark migrate
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed CatalogSeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed SpecSeeder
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
