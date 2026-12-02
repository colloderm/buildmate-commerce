# 2단계: 레거시 쇼핑몰 상세 계획서

> **진행 방식 (1단계 중 변경됨):** Task마다 Claude가 **계획 보고 → 승인 → 이슈·브랜치 생성 → 코드 작성(설명 주석 필수)·확인 → 작업 보고 → 사용자 확인 → 커밋·푸시·PR → 사용자 머지 → 뒷정리** 순서로 진행합니다. 브라우저로 볼 수 있는 결과는 앱 안 브라우저로 직접 보여 줍니다. 체크박스(`- [x]`)로 진행 상황을 표시하세요.

**목표:** 레거시(절차형 PHP)로 쇼핑몰의 기본 흐름을 만듭니다. 고객이 **회원가입 → 상품 목록·검색 → 상품 상세 → 장바구니 담기**까지 할 수 있고, 마이페이지 틀이 있습니다. 이 상태가 4장 이야기 구조의 "이관 전 레거시"입니다.

**구조:** 모든 화면은 `legacy/public/*.php` + `legacy/inc/`(공통 함수·레이아웃 include)로 만듭니다. 테이블은 1단계와 같이 **CI4 마이그레이션에서만** 만듭니다. 상품 목록·상세의 주소는 처음부터 `/products`, `/products/{id}` 형태로 두고 nginx가 레거시 파일로 연결합니다(아래 "주소 설계" 참고). 그래서 5단계에서 CI4로 옮길 때 **주소를 바꾸지 않고** nginx 연결만 바꾸면 됩니다.

**왜 레거시로 만드는가:** 설계 문서 4.2의 1단계("레거시 상태")입니다. 레거시다움은 **구조**(절차형, include, 일부 중복)로만 표현하고, 보안(바인딩, 이스케이프, CSRF, 비밀번호 해시)은 1단계와 똑같이 지킵니다.

**기술 스택:** 1단계 그대로 (PHP 8.4-FPM, MySQL 8.4, nginx 1.27, CodeIgniter 4.7.6 — 마이그레이션·시더·테스트용)

**설계 문서:** `docs/design.md` (4.2 이야기 구조, 6.1 쇼핑몰 화면, 7 데이터, 9.1 보안)

## 1단계에서 실제로 달라진 점 (이 계획서에 반영함)

| 1단계에서 알게 된 것 | 2단계 반영 |
|---|---|
| CI4 4.7은 요청 객체가 `$_COOKIE`를 직접 읽지 않음, `assertStatus()` 체이닝 불가 | CI4 테스트에서 쿠키는 `service('superglobals')->setCookie()`, 단언은 줄을 나눔 |
| 컨테이너에서 root로 만든 파일은 `www-data`가 못 씀 | CI4 명령(spark, phpunit)은 `-u www-data`, composer만 root. 업로드 폴더가 생기면 `www-data` 소유 확인 |
| CI4 `strictOn=false`면 MySQL 엄격 모드가 꺼짐 | 개발·테스트 모두 `strictOn=true` 유지. 금액·수량은 범위를 넘으면 에러가 나야 정상 |
| CI4 기본 예제 DB 테스트가 전체 실행 후 테스트 DB의 App 테이블을 롤백 | 우리 테스트는 각자 `$namespace='App'`, `$migrateOnce=true`로 테이블을 스스로 준비 |
| 레거시는 단위 테스트 대신 **실제 HTTP 검증 스크립트**가 잘 맞았음 | 레거시 화면은 `scripts/check-legacy-shop.sh`를 Task마다 단계를 늘려 가며 검증 |
| 배열 입력(`x[]=1`)이 500 에러를 낼 수 있음 | GET 입력에도 `get_string()`/`get_int()` 같은 입구 함수를 씀 |
| 로그인 시도 제한·만료 토큰 정리는 1단계 범위 밖 (ADR 001 "감수한 단점") | **Task 8**에서 처리 |

## 로드맵에서 바뀐 점 (2026-12-01 사용자 승인)

- **상품 리뷰는 3단계 끝으로 이동했습니다.** 리뷰는 "구매 확정한 고객만 작성"인데(설계 6.1), 구매 확정은 3단계에서 만드는 **주문 상품 상태**입니다. 2단계에서 만들면 권한 검사를 흉내 내거나 주문 테이블을 미리 설계해야 합니다. 리뷰 화면은 계획대로 레거시로 만듭니다. 로드맵 문서에도 반영했습니다.
- 회원가입(1단계에서 미룸)과 로그인 보안 보강(ADR 001의 남은 단점)을 2단계에 넣었습니다.

## 화면 디자인 진행 방식

- 설계 문서상 "디자인 완성도 경쟁"은 비목표지만, 면접관이 처음 보는 화면이라 **깔끔하고 일관된 기본 디자인**은 갖춥니다.
- **Task 2 계획 보고 때 디자인 시안**(메인, 상품 목록, 상품 상세를 정적 HTML로)을 먼저 브라우저로 보여 드리고, 승인받은 색·글꼴·레이아웃을 `shop.css`와 공통 머리글·바닥글로 만듭니다. Task 3 이후 화면은 이 틀을 그대로 씁니다.
- **확정 (2026-12-01)**: 시안 `docs/plans/mockups/2026-12-01-phase2-shop-design.html`의 **코발트 & 알루미늄** — 그래파이트 머리글 `#232A35`, 코발트 버튼 `#2453D6`, 오렌지 강조 `#F26A1B`(장바구니 개수 한 곳), 알루미늄 그레이 바탕, 카테고리는 금색 접점이 있는 "메인보드 슬롯", 글꼴 IBM Plex Sans KR, 상품 목록은 행 나열. 특정 부품 제조사 색(NVIDIA 초록·AMD 빨강·인텔 하늘색)은 피함. 글자 대비는 모두 4.5:1 이상.
- 쇼핑몰 이름과 로고는 가상(BuildMate)이며, 컴퓨존·다나와의 화면을 베끼지 않습니다(설계 2.3).

## 전체 규칙 (모든 Task에 적용)

- 1단계 규칙 그대로: DB 바인딩, 출력 이스케이프(`e()`), 상태 변경은 POST + `_csrf`, 시간은 PHP에서 계산, 스키마는 CI4 마이그레이션만, `.env` 커밋 금지
- **돈은 정수(원 단위, `INT UNSIGNED`)**로 저장합니다. 소수(FLOAT)는 계산 오차가 생깁니다.
- 레거시 페이지 입력은 입구 함수로만 꺼냅니다: `post_string()`(1단계), `get_string()`, `get_int()`(2단계 추가). 배열·형식 오류는 기본값이나 실패로 처리합니다.
- 정렬·필터처럼 SQL 구조에 들어가는 값은 **허용 목록(화이트리스트)**에서만 고릅니다. 바인딩은 값만 막을 수 있고 `ORDER BY` 컬럼 이름은 막지 못하기 때문입니다.
- 로그인이 필요한 페이지는 로그인 페이지로 보내고, 로그인 후 원래 페이지로 돌아옵니다. 돌아올 주소는 **우리 사이트 안 경로만** 허용합니다(외부 주소로 보내는 오픈 리다이렉트 방지).
- 상품 이미지는 저작권 문제가 없는 **플레이스홀더**만 씁니다(설계 2.3). 상품 데이터는 샘플이며 화면 아래에 "샘플 데이터"로 표시합니다.
- 브랜치 `phase2/<짧은-이름>`, 커밋 접두사 `feat:` `fix:` `docs:` `chore:` `test:`, PR 본문에 `Closes #이슈번호`

## 확정된 값

| 항목 | 값 |
|---|---|
| 카테고리 (7개) | CPU `cpu`, 메인보드 `mainboard`, 메모리 `memory`, 그래픽카드 `gpu`, 저장장치 `storage`, 파워 `psu`, 케이스 `case` |
| 샘플 상품 | 카테고리마다 5~6개, 총 약 40개 (실제와 비슷한 이름·가격, 이미지는 플레이스홀더) |
| 상품 상태 | `on_sale`(판매중), `hidden`(숨김). 품절은 상태가 아니라 `stock = 0`으로 판단 |
| 목록 한 페이지 | 20개 |
| 정렬 (허용 목록) | `new`(신상품순, 기본), `price_asc`(낮은 가격순), `price_desc`(높은 가격순), `name`(이름순) |
| 검색 | 상품명 부분 일치(`LIKE`). 검색어의 `%`, `_`는 문자 그대로 검색되게 처리. 최대 50자 |
| 장바구니 수량 | 1~99, 담을 때 재고 이하인지 확인 (진짜 재고 확보는 3단계 주문서의 재고 선점) |
| 비밀번호 규칙 | 8자 이상, 72바이트 이하 (bcrypt가 72바이트 뒤를 무시하므로) |
| 로그인 시도 제한 (Task 8) | 같은 이메일로 10분 안에 5번 실패하면 10분 동안 로그인 거부. 메시지는 일반 실패와 구분 |

## 주소 설계 (5단계 이관 대비)

| 주소 | 2단계 (레거시) | 5단계 (CI4로 이관) |
|---|---|---|
| `/products` (`?category=&q=&sort=&page=`) | nginx → `legacy/public/products.php` | nginx → CI4 |
| `/products/{id}` | nginx → `legacy/public/product.php?id={id}` | nginx → CI4 |
| `/cart`, `/mypage`, `/register` 등 | 그대로 `.php` 파일 (`/cart.php` …) | 레거시로 유지 |

이관 대상인 상품 목록·상세만 깔끔한 주소를 씁니다. 그래야 5단계에서 **같은 주소로 이관 전후 응답을 비교**할 수 있습니다. 레거시로 남는 화면은 레거시답게 `.php` 주소를 그대로 씁니다.

## 리뷰 포인트 (테스트가 놓치기 쉬운 상황)

1. 검색어에 `%`, `_`, `'`, `<script>`를 넣어도 SQL 에러나 화면 깨짐이 없고, 글자 그대로 검색·표시되어야 합니다. → Task 3 검증 스크립트
2. `sort=id;DROP TABLE` 같은 값은 기본 정렬로 처리되어야 합니다. → Task 3
3. `page=-1`, `page=abc`, `page=99999`는 에러 없이 1페이지 또는 빈 목록이어야 합니다. → Task 3
4. 숨김 상품은 목록·검색·상세·장바구니 어디에서도 보이거나 담기면 안 됩니다. → Task 3, 4, 6
5. 다른 회원의 장바구니 항목을 수정·삭제할 수 없어야 합니다(항목 번호만 바꿔서 보내는 공격). → Task 6
6. 로그인 후 돌아갈 주소에 `//evil.com`이나 `https://evil.com`을 넣어도 우리 사이트 안으로만 이동해야 합니다. → Task 5, 6
7. 같은 이메일로 두 번 가입할 수 없어야 합니다(DB UNIQUE + 화면 메시지). → Task 5

---

## 최종 폴더 구조 (2단계 끝, 새로 생기거나 바뀌는 것만)

```
docker/nginx/default.conf          # /products, /products/{id} → 레거시 파일 연결 추가
legacy/
├─ inc/
│  ├─ bootstrap.php                # get_string(), get_int(), safe_return_path() 추가
│  ├─ layout_header.php            # 공통 머리글 (로고, 카테고리 메뉴, 검색창, 로그인 상태, 장바구니 개수)
│  └─ layout_footer.php            # 공통 바닥글 ("샘플 데이터" 표시)
└─ public/
   ├─ index.php                    # 메인: 배너, 카테고리, 신상품
   ├─ products.php                 # 상품 목록·검색 (주소 /products)
   ├─ product.php                  # 상품 상세 (주소 /products/{id})
   ├─ register.php                 # 회원가입
   ├─ cart.php                     # 장바구니 보기·수량 변경·삭제
   ├─ cart_add.php                 # 장바구니 담기 (POST)
   ├─ mypage.php                   # 마이페이지 틀
   └─ assets/                      # CSS, 플레이스홀더 이미지
app-ci4/
├─ app/Database/Migrations/        # CreateCategories, CreateProducts, CreateCartItems, CreateLoginAttempts
├─ app/Database/Seeds/             # CatalogSeeder (카테고리 7 + 샘플 상품)
└─ tests/Shared/                   # 로그인 시도 제한 테스트 (Task 8)
shared/src/
└─ SharedAuth.php                  # 로그인 시도 제한·만료 토큰 정리 추가 (Task 8)
scripts/check-legacy-shop.sh       # 2단계 레거시 화면 끝-끝 검증 (Task마다 단계 추가)
```

---

### Task 1: 상품 기본 테이블과 샘플 데이터

**왜:** 화면을 만들기 전에 보여 줄 상품이 있어야 합니다. 스펙(소켓, 메모리 규격 등)은 5단계에서 "카테고리별 스펙 저장 방식"을 따로 설계하므로, 여기서는 모든 상품에 공통인 기본 정보만 만듭니다.

**Files:**
- Create: `app-ci4/app/Database/Migrations/…CreateCategories.php`, `…CreateProducts.php`
- Create: `app-ci4/app/Database/Seeds/CatalogSeeder.php`
- (변경) 플레이스홀더 이미지는 Task 2로 이동: 승인된 시안의 부품별 아이콘 7개가 화면 디자인의 일부라서. `image_path`는 NULL

**테이블:**

| 테이블 | 컬럼 |
|---|---|
| `categories` | `id` INT UNSIGNED PK, `slug` VARCHAR(30) UNIQUE, `name` VARCHAR(50), `sort_order` SMALLINT UNSIGNED, `created_at`, `updated_at` |
| `products` | `id` BIGINT UNSIGNED PK, `category_id` → categories, `name` VARCHAR(200), `brand` VARCHAR(50), `price` INT UNSIGNED, `stock` INT UNSIGNED, `status` VARCHAR(20) (`on_sale`/`hidden`), `description` TEXT NULL, `image_path` VARCHAR(255) NULL, `created_at`, `updated_at`. 인덱스: (`status`, `category_id`, `created_at`), (`status`, `created_at`) |

- [x] **Step 1:** 마이그레이션 2개 작성 → `spark migrate`
- [x] **Step 2:** `CatalogSeeder` 작성 (카테고리 7개, 샘플 상품 39개: 숨김 1·품절 2·재고 5개 이하 6, 재실행 안전 — 중복 판단은 카테고리+**브랜드**+이름) → `spark db:seed CatalogSeeder`
- [x] **Step 3:** 확인: 카테고리별 상품 수, 숨김·품절 상품 존재, rollback → migrate → seed, 외래 키 RESTRICT·음수 가격 거부, EXPLAIN 인덱스 사용, 전체 phpunit OK
- [x] **Step 4:** 작업 보고 → 커밋·PR (`feat: 카테고리·상품 테이블과 샘플 데이터`)

### Task 2: 레거시 공통 레이아웃과 메인

**왜:** 모든 레거시 화면이 같은 머리글(카테고리 메뉴, 검색창, 로그인 상태, 장바구니 개수)과 바닥글을 include합니다. 레거시다운 include 구조이면서, 중복을 줄여 이후 화면 작업을 빠르게 합니다.

**Files:** Create `legacy/inc/layout_header.php`, `layout_footer.php`, `legacy/public/assets/css/shop.css`, 부품별 아이콘 7개(`legacy/public/assets/img/parts/*.svg`, 상품 사진이 없을 때 표시) · Modify `legacy/public/index.php`, `legacy/public/login.php` · Commit 승인된 시안 `docs/plans/mockups/…`

- [x] **Step 0:** (계획 보고 때) 디자인 시안을 정적 HTML로 보여 드리고 승인받기 — 메인, 상품 목록, 상품 상세
- [x] **Step 1:** 검증 스크립트 `scripts/check-legacy-shop.sh` 시작 (메인에 카테고리 7개, 신상품 8개, 숨김 상품 안 보임, "샘플 데이터" 표시) → 실패 확인
- [x] **Step 2:** 승인된 시안대로 레이아웃 include 2개와 `shop.css`, 메인(배너, 카테고리, 신상품 8개). 베스트·특가는 판매 데이터가 생기는 3단계 이후에 추가하고 지금은 섹션을 만들지 않음. 기존 로그인 화면도 같은 레이아웃으로 바꿈
- [x] **Step 3:** 스크립트 통과 + `check-shared-login.sh` 여전히 통과
- [x] **Step 4:** 브라우저로 메인 보여 드리기 → 작업 보고 → 커밋·PR

### Task 3: 상품 목록·검색 (`/products`)

**왜:** 쇼핑몰의 중심 화면이고 5단계 이관 대상입니다. 정렬·검색·페이징은 SQL 인젝션이 숨어들기 쉬운 곳이라 허용 목록과 바인딩을 확실히 합니다.

**Files:** Modify `docker/nginx/default.conf`, `legacy/inc/bootstrap.php`(`get_string`, `get_int`) · Create `legacy/public/products.php`

- [x] **Step 1:** 검증 단계 추가 (카테고리 필터, 검색, 정렬 4종, 페이징, 리뷰 포인트 1~4) → 실패 확인
- [x] **Step 2:** nginx 규칙 `/products` → `products.php` (CI4 경로 규칙보다 아래, 레거시 규칙 안)
- [x] **Step 3:** 목록 구현: 숨김 제외, 카테고리·검색어·정렬(허용 목록)·페이지(20개), 총 개수와 페이지 번호, 품절 표시
- [x] **Step 4:** 스크립트 통과 → 브라우저로 보여 드리기 → 작업 보고 → 커밋·PR

### Task 4: 상품 상세 (`/products/{id}`)

**Files:** Modify `docker/nginx/default.conf` · Create `legacy/public/product.php`

- [x] **Step 1:** 검증 단계 추가 (정상 상품, 없는 번호 404, 숨김 상품 404, 품절이면 담기 버튼 비활성, `/products/abc` 404) → 실패 확인
- [x] **Step 2:** 상세 구현: 이미지, 이름, 브랜드, 가격, 재고 표시(넉넉함/얼마 안 남음/품절), 설명, 장바구니 담기 폼(Task 6에서 동작)
- [x] **Step 3:** 스크립트 통과 → 브라우저 → 작업 보고 → 커밋·PR

### Task 5: 회원가입 (`/register.php`)

**왜:** 1단계에서는 데모 회원만 있었습니다. 레거시로 유지하는 화면입니다(설계 6.1).

**Files:** Create `legacy/public/register.php` · Modify `legacy/inc/bootstrap.php`(`safe_return_path`), `legacy/public/login.php`(돌아갈 주소 지원)

- [x] **Step 1:** 검증 단계 추가 (CSRF 없음 400, 비밀번호 7자 거부, 이메일 형식 오류, 가입 성공 → 자동 로그인 → `/api/me`가 새 회원 인식, 같은 이메일 재가입 거부, `return=//evil.com` 무시) → 실패 확인
- [x] **Step 2:** 가입: 입력 검사 → `password_hash` → INSERT(UNIQUE 위반은 "이미 가입된 이메일") → `SharedAuth::attempt`로 바로 로그인
- [x] **Step 3:** 로그인 후 돌아갈 주소(`return`) 지원: `/`로 시작하고 `//`·`\`로 시작하지 않는 경로만 허용
- [x] **Step 4:** 스크립트 통과 → 브라우저 → 작업 보고 → 커밋·PR

### Task 6: 장바구니 (DB 저장, 로그인 회원만)

**왜:** 3단계에서 레거시 장바구니 → CI4 주문서로 넘어갑니다. 두 시스템이 같은 장바구니를 보려면 세션이 아니라 **DB**에 있어야 합니다(로드맵 "2→3단계 경계").

**테이블:** `cart_items` — `id` BIGINT UNSIGNED PK, `member_id` → members (회원 삭제 시 CASCADE), `product_id` → products, `quantity` SMALLINT UNSIGNED, `created_at`, `updated_at`. **UNIQUE(`member_id`, `product_id`)**: 같은 상품을 또 담으면 줄이 늘지 않고 수량이 늘어납니다.

**Files:** Create 마이그레이션 `…CreateCartItems.php`, `legacy/public/cart.php`, `legacy/public/cart_add.php`

- [x] **Step 1:** 검증 단계 추가 (비로그인 담기 → 로그인으로 이동, 담기, 같은 상품 다시 담기 → 수량 합산, 재고 초과 거부, 숨김 상품 거부, 수량 변경, 삭제, **다른 회원의 항목 번호로 수정·삭제 시도 → 실패**, 머리글 장바구니 개수) → 실패 확인
- [x] **Step 2:** 마이그레이션 → 담기(`INSERT … ON DUPLICATE KEY UPDATE`로 수량 합산, 합산 후 최대 99·재고 이하 확인) → 보기(합계 금액, 품절·숨김된 항목 안내) → 수량 변경·삭제(항상 `WHERE id = ? AND member_id = ?`)
- [x] **Step 3:** 스크립트 통과 → 브라우저 → 작업 보고 → 커밋·PR

### Task 7: 마이페이지 틀 (`/mypage.php`)

**왜:** 3단계의 주문 내역, 적립금 내역이 들어갈 자리입니다. 설계 2.3 "반쯤 만든 기능 노출 금지"에 따라, 아직 없는 기능은 "3단계에서 제공 예정"으로 분명히 표시합니다.

**Files:** Create `legacy/public/mypage.php`

- [x] **Step 1:** 검증 단계 추가 (비로그인 → 로그인으로 이동 후 돌아옴, 회원 정보 표시) → 실패 확인
- [x] **Step 2:** 회원 정보(이름, 이메일, 가입일), 주문 내역·적립금은 "준비 중" 안내
- [x] **Step 3:** 스크립트 통과 → 브라우저 → 작업 보고 → 커밋·PR

### Task 8: 로그인 보안 보강 (시도 제한, 만료 토큰 정리)

**왜:** ADR 001의 "감수한 단점" 3·4번입니다. 회원가입이 열리면 실제 계정이 생기므로 무차별 대입 방지가 필요합니다. 로그인 판단은 공유 클래스에 있으므로 **`SharedAuth`에 추가하고 테스트로 보호**합니다(테스트 먼저).

**테이블:** `login_attempts` — `id`, `email_hash` CHAR(64) (이메일 원문 대신 해시: 실패 기록에 개인정보를 남기지 않음), `attempted_at` DATETIME, 인덱스(`email_hash`, `attempted_at`)

**Files:** Create 마이그레이션 `…CreateLoginAttempts.php` · Modify `shared/src/SharedAuth.php`, `legacy/public/login.php` · Test `app-ci4/tests/Shared/SharedAuthThrottleTest.php` · Modify `docs/decisions/001-shared-login.md`(단점 3·4 해결 기록)

**Interfaces (추가):**
- `SharedAuth::attempt()`가 제한 중이면 로그인 검사 없이 실패. 호출한 쪽이 구분할 수 있게 `SharedAuth::isLocked(string $email): bool` 추가
- `SharedAuth::purgeExpired(): int` — 만료된 토큰과 오래된 시도 기록을 지우고 지운 개수를 돌려줌. 로그인 성공 시 가끔(확률 1%) 실행

- [x] **Step 1:** 실패하는 테스트 (5번 실패 → 6번째는 맞는 비밀번호여도 거부, 10분 지나면 다시 가능, 성공하면 실패 기록 초기화, 다른 이메일은 영향 없음, `purgeExpired`) → 실패 확인
- [x] **Step 2:** 구현 → 테스트 통과 → 레거시 로그인 화면 메시지 연결 → 두 검증 스크립트 통과
- [x] **Step 3:** ADR 001 갱신 → 작업 보고 → 커밋·PR

---

## 2단계 완료 체크 (2026-12-02 완료)

- [x] 회원가입 → 로그인 → 상품 목록·검색 → 상세 → 장바구니 담기·수정·삭제가 브라우저에서 동작
- [x] `scripts/check-legacy-shop.sh`(53단계) → `ALL CHECKS PASSED`, `scripts/check-shared-login.sh`(13단계) 여전히 통과
- [x] `vendor/bin/phpunit` 전체 통과 (24개: 1단계 16개 + 로그인 시도 제한 8개)
- [x] 리뷰 포인트 1~7이 검증 스크립트나 테스트로 확인됨 (1→19·20단계, 2→16, 3→21, 4→5·14·24·39, 5→42, 6→33, 7→32)
- [x] PR 8개가 `main`에 머지됨 (#13, #15, #17, #19, #21, #23, #25, #27. 계획서 PR #11 별도)
- [x] (승인 시) 로드맵 문서에 리뷰 이동 반영

실제 진행에서 계획서와 달라진 점은 `docs/plans/2026-12-02-phase3-orders.md`의 "2단계에서 실제로 달라진 점"에 정리했습니다.
