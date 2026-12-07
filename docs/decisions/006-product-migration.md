# 006. 레거시 화면을 CI4로 옮기는 방법: 같은 주소, 전후 비교, 담기 규칙 공용화

- 상태: 채택 (5단계 Task 3·4, 2026-12-07)
- 관련 코드: `docker/nginx/default.conf`(`/products` 두 줄), `app-ci4/app/Controllers/Products.php`, `app-ci4/app/Services/ProductSearch.php`,
  `shared/src/Cart.php`·`CartResult.php`(담기 규칙), `shared/src/ShopFormat.php`(가격·재고 표시), `legacy/public/login.php`(`reason=cart`)
- 검증: `scripts/compare-migration.sh` + `docs/results/2026-12-migration-products.txt`(이관 전 기준), `app-ci4/tests/Feature/ProductsListTest.php`,
  `tests/Services/ProductSearchTest.php`, `tests/Shared/{CartTest,ShopFormatTest}.php`, `scripts/check-legacy-shop.sh`
- 기록: `docs/migration.md`

## 상황

설계 4.2 3단계: 레거시로 만든 상품 목록·검색과 상품 상세를 CI4로 옮긴다. 서비스 중단 없이, 같은 DB, 로그인 공유(ADR 001)를 유지한 채로.
옮기면서 생기는 문제는 셋이다.

1. **"옮기기 전과 같다"를 어떻게 보여 줄까.** 사람이 눈으로 화면을 비교하면 놓친다.
2. **같은 규칙이 두 곳에 생긴다.** 목록의 "담기"가 CI4로 오면 담기 규칙(수량 1~99, 재고 한도, 특가 1개, 합치기, 동시 담기)이 레거시 `cart_add.php`와 CI4에 따로 생긴다(설계 4.2 공존 조건 위반). 가격·재고 표시 글자도 마찬가지다.
3. **고객 화면의 CI4에는 세션이 없다.** 레거시는 담기 결과를 세션의 일회성 안내(flash)로 다음 화면에 보여 준다. CI4 세션은 관리자 전용이다(ADR 003: 쿠키 `bm_admin`, Path=/admin).

## 검토한 방법

| | 방법 | 장점 | 단점 |
|---|---|---|---|
| 주소 | A. 새 주소(`/shop/products`)로 만들고 옛 주소는 이동 | 두 화면을 나란히 비교하기 쉬움 | 링크·즐겨찾기·검색 결과가 바뀐다. 이동이 한 번 더 생긴다 |
| | **B. 같은 주소, nginx 규칙만 CI4로** | 바깥에서 보면 바뀐 것이 없다. 되돌리기는 nginx 한 줄 | 같은 순간에 두 구현을 함께 볼 수 없다 → 이관 전에 기록해 둬야 한다 |
| 비교 | A. HTML 전체 diff | 도구가 단순 | 들여쓰기·토큰·남은 초처럼 의미 없는 차이로 가득 찬다 |
| | **B. 의미 있는 값만 뽑아 diff** (`compare-migration.sh`) | 0줄이면 "같다"고 말할 수 있다 | 뽑는 항목을 잘못 고르면 차이를 놓친다 → 단위·기능 테스트가 규칙을 따로 본다 |
| 규칙 | A. CI4에 담기 규칙을 다시 작성 | 빠르다 | 규칙이 두 곳 |
| | **B. 공용 클래스 `shared/src/Cart.php`로 옮기고 양쪽이 호출** (Task 3에서 먼저) | 규칙·문구가 한 곳 | 레거시가 공용 클래스를 손으로 require해야 한다 |
| 결과 안내 | A. CI4 고객 화면에도 세션을 켠다 | 레거시와 같은 flash | 세션이 둘(레거시·CI4)이 되고, 001에서 피한 세션 문제가 다시 생긴다 |
| | **B. 돌아갈 주소에 이유 코드만** (`?cart=added`, `?cart=limit&max=3`) | 세션 없음. 문구는 `Cart::message()` 한 곳에서 | 새로고침하면 안내가 다시 보인다. 주소에 값이 남는다 |

## 결정

모두 **B**를 쓴다.

- **주소 그대로**: nginx의 `location = /products`와 `location ~ ^/products/\d+/cart$`만 CI4로 보낸다. 상세 `/products/{id}`는 Task 5까지 레거시다.
- **먼저 기록, 나중에 옮김**: 레거시 상태에서 `compare-migration.sh record`로 35개 주소의 결과를 `docs/results/`에 남기고, 옮긴 뒤 `check`가 0줄이어야 한다. 비교가 통과한 뒤 레거시 `products.php`를 같은 PR의 마지막 커밋에서 지운다.
- **규칙은 공용 클래스 하나**: 담기는 `BuildMate\Shared\Cart::add()`(Task 3), 가격·재고·특가 표시 글자는 `BuildMate\Shared\ShopFormat`. 레거시 `format_price()`·`price_html()`·`stock_status()`는 이 클래스를 부르는 얇은 함수가 됐다.
- **결과 안내는 이유 코드**: `POST /products/{id}/cart`는 303으로 보던 목록에 `cart=<이유>`를 붙여 돌려보낸다. 목록은 **알고 있는 코드만** `Cart::message()`로 문구를 만든다(주소의 글자를 그대로 화면에 쓰지 않는다). `max`는 1~99만 믿는다.
- **경계는 ADR 002 그대로**: 목록의 담기 폼은 그 화면을 만든 CI4가 CI4 CSRF로 검증한다. 비로그인이면 `/login.php?return=<보던 목록>&reason=cart`로 보내고, 레거시 로그인 화면이 정해 둔 값 `cart`일 때만 "로그인하면 장바구니를 쓸 수 있습니다." 안내를 띄운다(레거시 담기와 같은 문구).
- **돌아갈 주소는 상품 목록만**: `/products` 또는 `/products?…`가 아니면 `/products`. 목록 폼이 보내는 값이 이것뿐이라 넓히지 않는다(오픈 리다이렉트 방지).

## 결과

- 비교 35개 주소 차이 0줄, `check-legacy-shop.sh` 57단계 통과(목록 폼 주소가 바뀐 39·44단계만 고침).
- 받아들이는 한계: 담기 안내가 주소에 남아 새로고침하면 다시 보인다. 레거시 화면에서 `/products`로 돌아가는 담기는 레거시 안내를 보여 줄 곳이 없다(지금 그런 폼은 없다).
- Task 5(상세 이관)가 같은 방법을 쓴다: 비교 주소 추가 → nginx 한 줄 → `product.php`·`cart_add.php` 삭제.
