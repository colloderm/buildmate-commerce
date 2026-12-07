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
