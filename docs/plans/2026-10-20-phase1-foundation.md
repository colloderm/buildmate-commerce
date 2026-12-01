# 1단계: 기반 (개발 환경 + 로그인 공유) 상세 계획서

> **진행 방식:** 이 계획서는 본인이 직접 따라 하며 코드를 작성하는 가이드입니다. 각 Task를 시작할 때 Claude에게 "Task N 설명해줘"라고 하면 단계별로 자세히 설명합니다. 체크박스(`- [ ]`)로 진행 상황을 표시하세요.

**목표:** `docker compose up` 한 번으로 레거시 PHP와 CodeIgniter 4가 같은 주소(`http://localhost:8080`)에서 함께 동작하고, 레거시에서 로그인하면 CI4도 같은 회원을 알아보는 상태를 만듭니다.

**구조:** nginx가 경로 앞부분(`/admin`, `/checkout`, `/orders`, `/builder`, `/compare`, `/api`)을 보고 CI4로 보내고, 나머지는 레거시로 보냅니다. 로그인 공유는 **프레임워크 세션을 공유하지 않고**, 두 시스템이 함께 쓰는 `auth_tokens` 테이블과 `bm_auth` 쿠키로 처리합니다. 이 로직은 프레임워크에 의존하지 않는 클래스 하나(`shared/src/SharedAuth.php`)로 만들어서 양쪽이 같은 코드를 씁니다.

**왜 세션 공유가 아니라 토큰 테이블인가:** CI4 세션은 파일 이름과 저장 형식이 순수 PHP 세션과 달라서, 직접 공유하려면 CI4 내부 형식에 맞춰야 하고 버전이 바뀌면 깨질 수 있어요. "로그인한 회원이 누구인가"만 공유하면 충분하므로 그 부분만 따로 떼어냅니다. 이 결정은 Task 5에서 결정 기록(ADR) 문서로 남깁니다.

**기술 스택:** Docker Compose, nginx 1.27, PHP 8.4-FPM, MySQL 8.4, CodeIgniter 4.7(appstarter), PHPUnit(CI4 포함)

**설계 문서:** `docs/design.md` (4.2 공존 조건, 8 기술 스택, 9.1 보안, 11 진행 순서)

## 사전 준비

- Docker Desktop 설치 (Windows는 WSL 2 기반 엔진 사용)
- Git Bash (Git 설치 시 함께 설치됨). 검증 스크립트 실행용
- E 드라이브 폴더를 Docker에 연결하면 파일 읽기가 조금 느릴 수 있어요. 1단계에서는 문제 되지 않습니다.

## 전체 규칙 (모든 Task에 적용)

- PHP 8.4, MySQL 8.4, 문자셋 `utf8mb4`, 시간대 `Asia/Seoul` (PHP와 MySQL 모두)
- DB 스키마는 **CI4 마이그레이션에서만** 만들고 바꿉니다. 레거시는 테이블을 만들지 않고 사용만 합니다.
- DB 접속 정보는 **루트 `.env` 한 곳**에만 두고, Docker Compose가 환경 변수(`DB_HOST`, `DB_NAME`, `DB_TEST_NAME`, `DB_USER`, `DB_PASSWORD`)로 전달합니다. 레거시, 공유 클래스, CI4 모두 `getenv()`로 읽습니다.
- DB 접근은 전부 바인딩 방식(PDO prepared statement, CI4 쿼리 빌더)으로 처리합니다. 화면 출력은 전부 `htmlspecialchars` 또는 CI4 `esc()`로 이스케이프합니다.
- 각 Task는 `phase1/<짧은-이름>` 브랜치에서 작업하고, GitHub에서 PR을 만들어 `main`에 머지합니다. PR 본문에는 "무엇을, 왜"를 2~3줄로 적습니다.
- 커밋 메시지는 `feat:`, `fix:`, `docs:`, `chore:`, `test:` 접두사를 붙입니다.

## 확정된 값

| 항목 | 값 |
|---|---|
| 로그인 쿠키 이름 | `bm_auth` |
| 로그인 유지 시간 | 12시간 (43200초), 고정 만료 (사용해도 연장 안 됨) |
| 토큰 | `bin2hex(random_bytes(32))` (64자), DB에는 `hash('sha256', 토큰)`만 저장 |
| 쿠키 속성 | `HttpOnly`, `SameSite=Lax`, `Path=/`, 배포 시 `Secure` (`COOKIE_SECURE=1`) |
| CI4로 가는 경로 | `/admin`, `/checkout`, `/orders`, `/builder`, `/compare`, `/api` |
| 포트 | 웹 `8080`, MySQL `3307` (PC에 설치된 MySQL과 충돌 방지) |
| DB 이름 | 개발 `buildmate`, 테스트 `buildmate_test` |
| 데모 회원 | `demo@buildmate.local` / `demo1234!` / 이름 `데모회원` |
| 로그인 실패 메시지 | `이메일 또는 비밀번호가 올바르지 않습니다.` (이메일이 없는 경우와 비밀번호가 틀린 경우 모두 동일) |
| 장바구니 | 로그인한 회원만 사용 (비회원 장바구니 없음, 2단계 적용) |

## 리뷰 포인트 (테스트가 놓치기 쉬운 상황)

1. **만료되었거나 위조된 `bm_auth` 쿠키**가 오면 에러 없이 "비로그인"으로 처리되어야 합니다. → Task 3 테스트
2. **로그아웃한 뒤 예전 쿠키 값을 다시 보내면** 로그인되면 안 됩니다. → Task 5 검증 스크립트
3. **이메일이 없을 때와 비밀번호가 틀렸을 때** 응답이 같아야 합니다(가입 여부 노출 방지). → Task 3 테스트 + Task 5 검증 스크립트
4. **레거시 내부 파일(`legacy/inc/`)**은 웹에서 직접 열리면 안 됩니다. → Task 5 검증 스크립트 (404)
5. **로그인 쿠키에 `HttpOnly`와 `SameSite=Lax`**가 실제로 붙어 있어야 합니다. → Task 5 검증 스크립트

---

## 최종 폴더 구조 (1단계 끝)

```
buildmate-commerce/
├─ docker-compose.yml
├─ .env.example            # 루트 .env 예시 (실제 .env는 커밋 금지)
├─ docker/
│  ├─ php/Dockerfile        # PHP 8.4-FPM + intl, pdo_mysql, mysqli + composer
│  ├─ php/php.ini           # date.timezone 등
│  ├─ nginx/default.conf    # 경로별 레거시/CI4 분기
│  └─ mysql/init/01-test-db.sql  # 테스트 DB 생성·권한
├─ shared/src/              # 레거시와 CI4가 함께 쓰는 순수 PHP 클래스
│  ├─ Db.php
│  └─ SharedAuth.php
├─ legacy/
│  ├─ inc/                  # 웹에서 접근 불가 (public 밖)
│  │  ├─ bootstrap.php
│  │  └─ csrf.php
│  └─ public/               # 레거시 웹 루트
│     ├─ index.php
│     ├─ login.php
│     └─ logout.php
├─ app-ci4/                 # CodeIgniter 4 appstarter
│  ├─ app/Config/{Database,App,Services,Routes}.php  (수정)
│  ├─ app/Controllers/Api/Me.php
│  ├─ app/Database/Migrations/…CreateMembers.php, …CreateAuthTokens.php
│  ├─ app/Database/Seeds/DemoMemberSeeder.php
│  └─ tests/{Shared/SharedAuthTest.php, Feature/ApiMeTest.php}
├─ scripts/check-shared-login.sh
└─ docs/
   ├─ design.md, screens-v5.html
   ├─ plans/
   └─ decisions/001-shared-login.md
```

---

### Task 1: Docker 개발 환경과 저장소 기본 설정

**왜:** 공고 ③의 "Docker 개발 환경 구성"에 대응하고, 면접관이 `docker compose up`만으로 실행해 볼 수 있게 합니다.

**Files:**
- Modify: `.gitignore` (아래 내용 추가)
- Create: `.env.example`, `docker-compose.yml`, `docker/php/Dockerfile`, `docker/php/php.ini`, `docker/nginx/default.conf`, `docker/mysql/init/01-test-db.sql`, `legacy/public/index.php`
- Modify: `README.md` (실행 방법 3줄)

**Interfaces:**
- Produces: 서비스 이름 `nginx`, `php`, `mysql`. 컨테이너 안 코드 경로 `/var/www` (저장소 루트). PHP 컨테이너 환경 변수 `DB_HOST=mysql`, `DB_NAME`, `DB_TEST_NAME`, `DB_USER`, `DB_PASSWORD`, `COOKIE_SECURE`, `APP_URL`

- [ ] **Step 1: `.gitignore`에 비밀 정보 제외 규칙 추가**

```gitignore
.env
.env.*
!.env.example
.idea/
.vscode/
Thumbs.db
.DS_Store
```

- [ ] **Step 2: `.env.example` 작성** — 키: `MYSQL_ROOT_PASSWORD`, `DB_NAME=buildmate`, `DB_TEST_NAME=buildmate_test`, `DB_USER=buildmate`, `DB_PASSWORD`, `COOKIE_SECURE=0`, `APP_URL=http://localhost:8080`. 비밀번호 값은 비워 둡니다. 이 파일을 복사해서 실제 `.env`를 만들고 값을 채웁니다.

- [ ] **Step 3: `docker/php/Dockerfile` 작성** — 베이스 `php:8.4-fpm`. `libicu-dev`를 설치하고 `docker-php-ext-install intl pdo_mysql mysqli`. `COPY --from=composer:2 /usr/bin/composer /usr/bin/composer`. `php.ini`를 `/usr/local/etc/php/conf.d/`에 복사. `php.ini`에는 `date.timezone = Asia/Seoul`, `session.cookie_httponly = 1`, `expose_php = Off`.

- [ ] **Step 4: `docker-compose.yml` 작성** — `mysql`(이미지 `mysql:8.4`, 환경 변수 `TZ=Asia/Seoul`, `MYSQL_DATABASE=${DB_NAME}`, `MYSQL_USER`, `MYSQL_PASSWORD`, 포트 `3307:3306`, 이름 있는 볼륨 `mysql-data`, `./docker/mysql/init`을 `/docker-entrypoint-initdb.d`에 연결), `php`(Step 3 빌드, `.:/var/www`, 위 Interfaces의 환경 변수), `nginx`(`nginx:1.27-alpine`, 포트 `8080:80`, `.:/var/www`, 설정 파일 연결).

- [ ] **Step 5: `docker/mysql/init/01-test-db.sql` 작성** — `buildmate_test` DB를 `utf8mb4`로 만들고, `.env`의 `DB_USER`에게 이 DB의 모든 권한을 줍니다. (init 스크립트는 환경 변수를 못 읽으므로 사용자 이름 `buildmate`를 직접 적습니다.)

- [ ] **Step 6: `docker/nginx/default.conf` 작성** — 이 설정은 흔히 실수하는 부분이 있어서 구조를 그대로 제시합니다. CI4 경로에서 `try_files ... /index.php`를 쓰면 다시 레거시의 `.php` 규칙으로 빠지기 때문에, **CI4의 `index.php`를 직접 지정**합니다. 정규식 `location`은 위에서부터 검사하므로 **CI4 규칙이 `\.php$` 규칙보다 위에** 있어야 해요.

```nginx
server {
    listen 80;
    root /var/www/legacy/public;
    index index.php;

    # CI4로 보내는 경로 (단계별 이관 시 여기에 경로를 추가)
    location ~ ^/(admin|checkout|orders|builder|compare|api)(/|$) {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /var/www/app-ci4/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_pass php:9000;
    }

    # CI4 정적 파일 (CSS/JS)
    location /ci4-assets/ { alias /var/www/app-ci4/public/assets/; }

    # 레거시
    location / { try_files $uri $uri/ =404; }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass php:9000;
    }
}
```

- [ ] **Step 7: 임시 `legacy/public/index.php` 작성** — `BuildMate legacy OK`를 출력합니다. (Task 5에서 바뀝니다.)

- [ ] **Step 8: 실행해서 확인**

Run: `docker compose up -d --build`
Run: `docker compose exec php php -v` → Expected: `PHP 8.4.`로 시작
Run: `docker compose exec php php -m` → Expected: 목록에 `intl`, `mbstring`, `mysqli`, `pdo_mysql`
Run: `curl -s http://localhost:8080/` → Expected: `BuildMate legacy OK`
Run: `docker compose exec mysql mysql -ubuildmate -p -e "SHOW DATABASES;"` → Expected: `buildmate`, `buildmate_test`

- [ ] **Step 9: README에 실행 방법 추가 후 커밋, PR**

```bash
git checkout -b phase1/docker
git add .gitignore .env.example docker-compose.yml docker legacy README.md docs
git commit -m "chore: Docker 개발 환경 구성 및 설계 문서 추가"
git push -u origin phase1/docker
```
GitHub에서 PR 생성 → `main`에 머지

---

### Task 2: CodeIgniter 4 설치, DB 연결, 경로 분기 확인

**왜:** 관리자, 주문, PC 견적 등 신규 기능이 들어갈 CI4를 레거시와 같은 주소에서 띄웁니다. DB 설정을 루트 `.env` 하나로 모아서 설정이 두 곳에 흩어지지 않게 합니다.

**Files:**
- Create: `app-ci4/` (composer로 생성)
- Modify: `app-ci4/app/Config/Database.php` (생성자), `app-ci4/app/Config/App.php` (생성자, `$indexPage`), `app-ci4/app/Config/Routes.php`
- Create: `app-ci4/app/Controllers/Api/Ping.php` (임시, Task 4에서 삭제)

**Interfaces:**
- Consumes: Task 1의 환경 변수
- Produces: CI4 DB 그룹 `default`(`DB_NAME`)와 `tests`(`DB_TEST_NAME`), 둘 다 MySQLi·`utf8mb4`. 테스트 실행 시 `ENVIRONMENT === 'testing'`이면 `tests` 그룹 사용 (appstarter 기본 동작)

- [ ] **Step 1: CI4 설치**

Run: `docker compose exec php composer create-project codeigniter4/appstarter app-ci4`
Expected: `app-ci4/` 생성, `app-ci4/vendor/codeigniter4/framework` 존재

- [ ] **Step 2: `Config/Database.php` 생성자에서 환경 변수 읽기** — `default`와 `tests` 그룹 모두 `DBDriver='MySQLi'`, `hostname=getenv('DB_HOST')`, `username`, `password`, `charset='utf8mb4'`, `DBCollat='utf8mb4_0900_ai_ci'`로 설정합니다. `database`는 각각 `DB_NAME`, `DB_TEST_NAME`. (appstarter의 `tests` 기본값은 SQLite인데, 3단계의 재고 잠금 같은 MySQL 기능을 테스트해야 하므로 MySQL로 바꿉니다.)

- [ ] **Step 3: `Config/App.php`** — 생성자에서 `$this->baseURL = rtrim(getenv('APP_URL'), '/') . '/'`, `$indexPage = ''`, `$appTimezone = 'Asia/Seoul'`. docker-compose의 php 서비스에 `CI_ENVIRONMENT=development` 추가.

- [ ] **Step 4: 임시 경로 `GET api/ping` → `Api\Ping::index`** — JSON `{"app":"ci4"}` 반환

- [ ] **Step 5: 경로 분기 확인**

Run: `curl -s http://localhost:8080/api/ping` → Expected: `{"app":"ci4"}`
Run: `curl -s http://localhost:8080/` → Expected: `BuildMate legacy OK`
Run: `curl -s -o /dev/null -w "%{http_code}" http://localhost:8080/apiary.php` → Expected: `404` (`/api`로 시작하지만 CI4로 가면 안 되는 경로)
Run: `docker compose exec php php app-ci4/spark db:table --show` → Expected: 에러 없이 실행 (DB 연결 확인)

- [ ] **Step 6: CI4 기본 테스트 실행**

Run: `docker compose exec -w /var/www/app-ci4 php vendor/bin/phpunit`
Expected: appstarter 기본 테스트 통과 (OK)

- [ ] **Step 7: 커밋, PR** — 브랜치 `phase1/ci4`, 메시지 `feat: CodeIgniter 4 설치 및 경로 분기`. `app-ci4/vendor/`와 `app-ci4/writable/`의 내용이 커밋에 들어가지 않았는지 확인합니다(appstarter의 `.gitignore`가 처리).

---

### Task 3: 회원·로그인 토큰 테이블과 공유 인증 클래스

**왜:** 레거시와 CI4가 **같은 코드**로 로그인 여부를 판단하게 합니다. 돈은 아니지만 보안이 걸린 로직이라 테스트부터 작성합니다.

**Files:**
- Create: `app-ci4/app/Database/Migrations/<날짜>_CreateMembers.php`, `<날짜>_CreateAuthTokens.php` (`php spark make:migration`으로 생성)
- Create: `app-ci4/app/Database/Seeds/DemoMemberSeeder.php`
- Create: `shared/src/Db.php`, `shared/src/SharedAuth.php`
- Modify: `app-ci4/composer.json` (autoload 추가)
- Test: `app-ci4/tests/Shared/SharedAuthTest.php`

**테이블:**

| 테이블 | 컬럼 |
|---|---|
| `members` | `id` BIGINT UNSIGNED PK AI, `email` VARCHAR(190) UNIQUE, `password_hash` VARCHAR(255), `name` VARCHAR(50), `phone` VARCHAR(20) NULL, `created_at`, `updated_at` DATETIME |
| `auth_tokens` | `id` BIGINT UNSIGNED PK AI, `member_id` BIGINT UNSIGNED FK→members.id ON DELETE CASCADE, `token_hash` CHAR(64) UNIQUE, `expires_at` DATETIME (인덱스), `created_at` DATETIME |

**Interfaces:**
- Produces:
  - `BuildMate\Shared\Db::connect(string $database): \PDO` — `DB_HOST`, `DB_USER`, `DB_PASSWORD`를 읽고 `charset=utf8mb4`, `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES=false`
  - `BuildMate\Shared\SharedAuth`
    - `const COOKIE_NAME = 'bm_auth'`
    - `__construct(\PDO $pdo, int $ttlSeconds = 43200)`
    - `attempt(string $email, string $password): ?string` — 성공하면 원본 토큰(64자), 실패하면 `null`
    - `memberFromToken(?string $rawToken): ?array` — `['id' => int, 'email' => string, 'name' => string]` 또는 `null`
    - `logout(string $rawToken): void`
  - 현재 시각은 항상 **PHP에서 계산해 쿼리에 넘깁니다**(`NOW()` 사용 안 함). 시계를 PHP 하나로 통일해서 시간대 차이 버그를 막기 위해서예요.

- [ ] **Step 1: 마이그레이션 2개와 시더 작성** — 위 표대로. 시더는 데모 회원을 `password_hash($pw, PASSWORD_DEFAULT)`로 넣습니다.

Run: `docker compose exec -w /var/www/app-ci4 php php spark migrate`
Run: `docker compose exec -w /var/www/app-ci4 php php spark db:seed DemoMemberSeeder`
Expected: `php spark db:table members`에 데모회원 1건

- [ ] **Step 2: `app-ci4/composer.json`의 `autoload.psr-4`에 `"BuildMate\\Shared\\": "../shared/src/"` 추가**

Run: `docker compose exec -w /var/www/app-ci4 php composer dump-autoload`

- [ ] **Step 3: 실패하는 테스트 작성** — `SharedAuthTest extends CIUnitTestCase`, `use DatabaseTestTrait` (`$migrate = true`, `$namespace = 'App'`). `setUp()`에서 `Db::connect(getenv('DB_TEST_NAME'))`로 PDO를 만들고 `auth_tokens`, `members` 순서로 비운 뒤 테스트 회원(`a@test.local` / `pass1234!` / `테스터`)을 넣습니다.

```php
public function test_attempt_returns_64char_token_for_valid_credentials(): void
{   $token = $this->auth->attempt('a@test.local', 'pass1234!');
    $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token); }

public function test_attempt_returns_null_for_wrong_password_and_unknown_email(): void
{   $this->assertNull($this->auth->attempt('a@test.local', 'wrong'));
    $this->assertNull($this->auth->attempt('nobody@test.local', 'pass1234!')); }

public function test_token_is_stored_as_sha256_hash_only(): void
{   $token = $this->auth->attempt('a@test.local', 'pass1234!');
    $row = $this->pdo->query('SELECT token_hash FROM auth_tokens')->fetch();
    $this->assertSame(hash('sha256', $token), $row['token_hash']);
    $this->assertNotSame($token, $row['token_hash']); }

public function test_memberFromToken_returns_member_for_valid_token(): void
{   $token = $this->auth->attempt('a@test.local', 'pass1234!');
    $this->assertSame('테스터', $this->auth->memberFromToken($token)['name']); }

public function test_memberFromToken_returns_null_for_expired_token(): void
{   $token = $this->auth->attempt('a@test.local', 'pass1234!');
    $this->pdo->exec("UPDATE auth_tokens SET expires_at = '2000-01-01 00:00:00'");
    $this->assertNull($this->auth->memberFromToken($token)); }

public function test_memberFromToken_returns_null_for_null_empty_or_forged_token(): void
{   $this->assertNull($this->auth->memberFromToken(null));
    $this->assertNull($this->auth->memberFromToken(''));
    $this->assertNull($this->auth->memberFromToken(str_repeat('a', 64)));
    $this->assertNull($this->auth->memberFromToken("' OR 1=1 --")); }

public function test_logout_invalidates_token(): void
{   $token = $this->auth->attempt('a@test.local', 'pass1234!');
    $this->auth->logout($token);
    $this->assertNull($this->auth->memberFromToken($token)); }
```

- [ ] **Step 4: 테스트 실행 → 실패 확인**

Run: `docker compose exec -w /var/www/app-ci4 php vendor/bin/phpunit tests/Shared`
Expected: FAIL (`Class "BuildMate\Shared\SharedAuth" not found`)

- [ ] **Step 5: `Db::connect`와 `SharedAuth` 구현** — `attempt`는 이메일로 회원을 찾고 `password_verify`로 확인합니다. 회원이 없을 때도 `password_verify`를 한 번 실행해서 응답 시간 차이로 가입 여부가 드러나지 않게 합니다(더미 해시 사용). `memberFromToken`은 `token_hash`와 `expires_at > :now`로 조회합니다.

- [ ] **Step 6: 테스트 실행 → 통과 확인**

Run: `docker compose exec -w /var/www/app-ci4 php vendor/bin/phpunit tests/Shared`
Expected: `OK (7 tests, …)`

- [ ] **Step 7: 커밋, PR** — 브랜치 `phase1/shared-auth`, 메시지 `feat: 레거시·CI4 공유 인증 클래스와 회원 테이블`

---

### Task 4: CI4에서 로그인 회원 확인 API (`GET /api/me`)

**왜:** CI4 쪽에서 공유 로그인이 동작한다는 증거입니다. 이후 주문서 등 CI4 화면이 같은 방식으로 회원을 확인하고, 화면의 JavaScript도 이 API를 쓸 수 있어요.

**Files:**
- Modify: `app-ci4/app/Config/Services.php`, `app-ci4/app/Config/Routes.php`
- Create: `app-ci4/app/Controllers/Api/Me.php`
- Delete: `app-ci4/app/Controllers/Api/Ping.php`와 해당 경로
- Test: `app-ci4/tests/Feature/ApiMeTest.php`

**Interfaces:**
- Consumes: `SharedAuth::memberFromToken`, `SharedAuth::COOKIE_NAME`, `Db::connect`
- Produces:
  - `Config\Services::sharedAuth(bool $getShared = true): SharedAuth` — `ENVIRONMENT === 'testing'`이면 `DB_TEST_NAME`, 아니면 `DB_NAME`으로 연결
  - `GET /api/me` → 로그인 시 `200 {"member":{"id":1,"name":"데모회원"}}`, 비로그인 시 `401 {"member":null}`. 이메일은 응답에 넣지 않습니다(필요 없는 개인정보 노출 방지).

- [ ] **Step 1: 실패하는 테스트 작성** — `ApiMeTest extends CIUnitTestCase`, `use DatabaseTestTrait, FeatureTestTrait`. 쿠키는 요청 전에 `$_COOKIE['bm_auth'] = $token;`으로 설정하고 `tearDown()`에서 지웁니다.

```php
public function test_returns_401_without_cookie(): void
{   $this->get('api/me')->assertStatus(401)->assertJSONExact(['member' => null]); }

public function test_returns_member_for_valid_cookie(): void
{   $_COOKIE['bm_auth'] = service('sharedAuth')->attempt('a@test.local', 'pass1234!');
    $result = $this->get('api/me');
    $result->assertStatus(200);
    $result->assertJSONFragment(['member' => ['id' => $this->memberId, 'name' => '테스터']]); }

public function test_returns_401_for_forged_cookie(): void
{   $_COOKIE['bm_auth'] = str_repeat('f', 64);
    $this->get('api/me')->assertStatus(401); }
```

- [ ] **Step 2: 실행 → 실패 확인**

Run: `docker compose exec -w /var/www/app-ci4 php vendor/bin/phpunit tests/Feature/ApiMeTest.php`
Expected: FAIL (404 또는 서비스 없음)

- [ ] **Step 3: `Services::sharedAuth()`, `Api\Me::show()`, 경로 `$routes->get('api/me', 'Api\Me::show')` 구현**

- [ ] **Step 4: 실행 → 통과 확인**

Run: `docker compose exec -w /var/www/app-ci4 php vendor/bin/phpunit`
Expected: 전체 OK (Task 3 테스트 포함)

- [ ] **Step 5: 커밋, PR** — 브랜치 `phase1/api-me`, 메시지 `feat: CI4 로그인 회원 확인 API`

---

### Task 5: 레거시 로그인·로그아웃과 공유 로그인 끝-끝 검증

**왜:** 1단계의 완료 기준입니다. 레거시 화면에서 실제로 로그인하고, CI4가 그 회원을 알아보는 것을 **실제 HTTP 요청으로** 확인합니다. 레거시 코드는 의도적으로 절차형(include 방식)으로 작성하되, 보안 처리는 빠짐없이 넣습니다.

**Files:**
- Create: `legacy/inc/bootstrap.php`, `legacy/inc/csrf.php`, `legacy/public/login.php`, `legacy/public/logout.php`
- Modify: `legacy/public/index.php`
- Create: `scripts/check-shared-login.sh`
- Create: `docs/decisions/001-shared-login.md`

**Interfaces:**
- Consumes: `Db::connect`, `SharedAuth` (`require_once`로 직접 불러옴. 레거시는 composer를 쓰지 않는 설정)
- Produces (레거시 공통 함수, 2단계부터 모든 레거시 페이지가 사용):
  - `legacy/inc/bootstrap.php`: `db(): PDO`, `auth(): SharedAuth`, `current_member(): ?array` (쿠키 `bm_auth`로 조회, 요청당 1번만 조회), `e(?string $s): string` (`htmlspecialchars` 단축 함수), PHP 세션 시작
  - `legacy/inc/csrf.php`: `csrf_token(): string` (세션에 저장), `csrf_verify(?string $token): bool` (`hash_equals` 사용)
  - 폼의 CSRF 필드 이름: `_csrf`

- [ ] **Step 1: 검증 스크립트를 먼저 작성** — `scripts/check-shared-login.sh`. php 컨테이너 안에서 `curl`과 쿠키 파일로 아래 순서대로 확인하고, 하나라도 실패하면 이유를 출력하고 종료 코드 1로 끝납니다. 모두 통과하면 마지막 줄에 `ALL CHECKS PASSED`를 출력합니다.
  1. `GET /api/me` → `401`
  2. `GET /login.php`에서 숨은 필드 `_csrf` 값 추출
  3. `_csrf` 없이 `POST /login.php` → `400`, 로그인되지 않음
  4. 틀린 비밀번호로 로그인 → 응답에 `이메일 또는 비밀번호가 올바르지 않습니다.`
  5. 없는 이메일로 로그인 → 4번과 **같은 메시지**
  6. 데모 회원으로 로그인 → `302`, `Set-Cookie: bm_auth=...`에 `HttpOnly`와 `SameSite=Lax` 포함
  7. `GET /api/me` → `200`, `데모회원` 포함 (**CI4가 레거시 로그인을 알아봄**)
  8. `GET /` → `데모회원` 포함 (레거시도 알아봄)
  9. 로그아웃 전에 `bm_auth` 쿠키 값을 따로 저장
  10. `POST /logout.php` (CSRF 포함) → `302`
  11. `GET /api/me` → `401`
  12. 9번에서 저장한 예전 쿠키 값을 직접 보내서 `GET /api/me` → `401`
  13. `GET /inc/bootstrap.php` → `404`

Run: `docker compose exec php bash /var/www/scripts/check-shared-login.sh`
Expected: 1번은 통과하고 2번에서 FAIL (`login.php`가 아직 없음)

- [ ] **Step 2: `bootstrap.php`, `csrf.php` 구현** — `bootstrap.php`는 `shared/src`의 두 파일을 `require_once`하고, `session_name('BMLEGACY')`로 세션을 시작합니다.

- [ ] **Step 3: `login.php` 구현** — GET이면 폼 표시(이메일, 비밀번호, `_csrf`). POST이면: CSRF 실패 시 `400` → `auth()->attempt()` → 성공하면 `setcookie('bm_auth', $token, ['expires' => time() + 43200, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => getenv('COOKIE_SECURE') === '1'])`, `session_regenerate_id(true)`, `/`로 302. 실패하면 폼과 함께 고정 실패 메시지를 보여주고, 입력한 이메일은 이스케이프해서 다시 채웁니다.

- [ ] **Step 4: `logout.php` 구현 (POST만 허용)** — CSRF 확인 → `auth()->logout()` → 쿠키 삭제(과거 만료 시간) → `/`로 302. GET 요청은 `405`.

- [ ] **Step 5: `index.php` 수정** — 로그인 상태면 `e($member['name'])`님과 로그아웃 버튼(POST 폼, `_csrf` 포함), 아니면 로그인 링크

- [ ] **Step 6: 검증 스크립트 실행 → 통과 확인**

Run: `docker compose exec php bash /var/www/scripts/check-shared-login.sh`
Expected: 마지막 줄 `ALL CHECKS PASSED`
Run: `docker compose exec -w /var/www/app-ci4 php vendor/bin/phpunit`
Expected: 전체 OK

- [ ] **Step 7: 결정 기록 작성** — `docs/decisions/001-shared-login.md`: 상황(레거시와 CI4 공존), 검토한 방법 3가지(PHP 세션 공유 / CI4 DB 세션을 레거시가 읽기 / 공유 토큰 테이블), 선택과 이유, 감수한 단점(CI4 안에 MySQLi와 PDO 연결이 2개 생김, 12시간 고정 만료라 사용 중에도 로그아웃될 수 있음), 나중에 바꿀 조건

- [ ] **Step 8: README에 1단계 결과 추가** — "레거시와 CI4 로그인 공유" 한 단락과 검증 스크립트 실행 방법

- [ ] **Step 9: 커밋, PR** — 브랜치 `phase1/legacy-login`, 메시지 `feat: 레거시 로그인과 공유 로그인 검증 스크립트`. PR 본문에 검증 스크립트 출력 결과를 붙입니다. 머지하면 1단계 완료입니다.

---

## 1단계 완료 체크 (2026-12-01 완료)

- [x] `docker compose up -d` 후 `http://localhost:8080` 접속 가능
- [x] `vendor/bin/phpunit` 전체 통과 (공유 인증 7개 + API 4개 + 기본 5개 = 16개. API는 배열 쿠키 테스트 1개 추가)
- [x] `scripts/check-shared-login.sh` → `ALL CHECKS PASSED`
- [x] PR 5개가 `main`에 머지됨 (#1, #3, #5, #7, #9)
- [x] `docs/decisions/001-shared-login.md` 작성됨
- [x] GitHub에 `.env` 파일이 올라가지 않았음 (추적·이력·원격 모두 없음 확인)

실제 진행에서 계획서와 달라진 점은 `docs/plans/2026-12-01-phase2-legacy-shop.md`의 "1단계에서 실제로 달라진 점"에 정리했습니다.
