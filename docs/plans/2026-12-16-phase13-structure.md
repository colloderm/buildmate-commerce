# 13단계(선택): 코드 구조 정리 상세 계획서

> **진행 방식:** 12단계와 같습니다. Task마다 Claude가 **계획 보고 → 승인 → 이슈·브랜치 생성 → 코드 작성(설명 주석 필수)·확인 → 작업 보고 → 사용자 확인 → 커밋·푸시·PR → 사용자가 머지 → 뒷정리** 순서로 진행합니다.

**목표 (사용자 요청 2026-12-16):** "MVC 패턴 준수, 의존성 주입(DI), Repository 패턴을 적용해 유지보수성을 높인 코드"라고 말할 수 있게, 점검에서 모자랐던 부분을 고칩니다.

- **Repository**(DB에서 읽는 일만 맡는 클래스): 컨트롤러에 흩어진 조회를 옮깁니다. → Task 1, 2, 4
- **MVC**(화면·요청 처리·데이터를 나누는 구조): 컨트롤러는 "입력 정리 → 서비스·Repository 호출 → 화면"만 합니다. → Task 1~4
- **의존성 주입**(필요한 객체를 안에서 만들지 않고 밖에서 받는 것): 예외로 남은 서비스 3개를 고칩니다. → Task 3
- 되돌아가지 않게 지키는 테스트와 설명 문서 → Task 1, 5

**끝났다는 기준:**
- 컨트롤러 25개 중 DB를 직접 부르는 파일이 15개 → **0개**이고, 다시 생기면 테스트가 실패합니다.
- 화면, 주소, DB 구조는 그대로이고, 실행되는 SQL도 일부러 합친 조회 말고는 그대로입니다. 기존 테스트 751개, 검증 스크립트 5개와 공개 점검, 이관 비교 3개가 모두 통과합니다.
- README에서 계층 구조와 쓴 패턴을 실제 코드 링크로 볼 수 있습니다.

## 조사한 것 (2026-12-16)

| 알게 된 것 | 반영 |
|---|---|
| 컨트롤러 25개 중 15개가 DB를 직접 조회(관련 줄 80개). 가장 많은 곳은 `Admin/Orders` 17줄 | Task 1~4로 나눠 옮김 |
| 컨트롤러가 직접 **바꾸는** 곳은 장바구니(수량 변경·빼기) 하나. 엑셀 내려받기는 작업 로그 때문에 컨트롤러가 트랜잭션을 엶 | Task 2 장바구니, Task 1 작업 로그 |
| 주문서를 열 때 재고를 선점하는 규칙이 `Controllers/Checkout::form()` 안에 있음 | Task 3: `Checkout` 서비스로 옮김 |
| `Checkout`·`OrderCancellation`·`PointAdjustment`가 필요한 객체를 생성자 안에서 `new`로 만듦 | Task 3: 생성자로 받음 |
| `RuleRepository`는 이름과 달리 입력 검사·저장·작업 로그까지 함 | Task 3: 읽기와 저장을 나눔 |
| 관리자 주문 검색은 조건에 따라 시작하는 표를 바꿔 100만 건에서 빨라지게 튜닝한 것(6단계). 측정 DB는 이미 삭제 | 쿼리는 글자 그대로 옮기고, 옮기기 전후의 SQL을 비교. 튜닝된 갈래는 테스트로 고정 |
| `service('cart')`를 꺼내면 DB 연결이 하나 더 열림 | 모든 화면 머리글에 나오는 장바구니 개수는 지금 연결을 그대로 쓰는 `MemberRepository`에 둠 |
| 화면 파일·필터·헬퍼에는 DB 조회가 없음 | 고칠 것 없음. 지키는 테스트에 화면 파일도 넣음 |
| DB 구조가 바뀌지 않음 | migrate와 시연 DB 다시 만들기가 필요 없음 |

## 계층 규칙 (모든 Task에 적용)

| 계층 | 하는 일 | 하지 않는 일 |
|---|---|---|
| 컨트롤러 `app/Controllers` | 입력 정리, 권한에 따른 가리기, 안내 문구, 이동, 화면 고르기 | DB 조회, 트랜잭션 |
| 서비스 `app/Services`, `shared/src` | 규칙이 있는 변경(결제, 재고, 적립금 등)과 그 트랜잭션·작업 로그 | 요청·화면 다루기 |
| Repository `app/Repositories` | 화면에 보여 줄 데이터 읽기 | 저장·수정·삭제, 입력 검사, 개인정보 가리기 |

- Repository는 `final class`이고 생성자로 `BaseConnection $db`만 받습니다. `Config/Services.php`에 등록하고 `service('orderRepository')`처럼 꺼냅니다.
- 한 건 찾기(`find…`)는 없으면 `null`을 돌려줍니다. 404로 바꾸는 일은 컨트롤러가 합니다.
- 검색(`search`)은 `array{total: int, rows: list<array>}`를 돌려줍니다.
- 변경 중에 읽는 쿼리(잠금 `FOR UPDATE` 포함)는 그 트랜잭션을 맡은 서비스에 그대로 둡니다.

## 안 하는 것

| 안 하는 것 | 이유 |
|---|---|
| 표 32개마다 Repository 만들기 | 파일만 늘고 얻는 것이 적음. 화면이 읽는 것만 8개로 묶음 |
| Repository마다 인터페이스 두기 | 구현이 하나뿐이고 테스트는 진짜 DB로 함. 인터페이스는 바꿔 끼울 이유가 있는 결제·메일에만 둠 |
| 엔티티·ORM 도입 | 화면이 배열을 쓰고 있어 전부 바꿔야 하고, 튜닝한 쿼리를 잃을 수 있음 |
| 서비스 9개가 던지는 404 예외(`PageNotFoundException`) 바꾸기 | 동작에 문제가 없고 고치는 범위가 큼. ADR 009에 남은 점으로 적음 |
| 성능 측정 도구·시더 안의 `new` | 다른 DB 연결을 써야 해서 일부러 직접 만드는 곳 |
| 레거시 구조 바꾸기 | 레거시는 이관 전 모습을 보여 주는 부분 |

---

### Task 1: 주문 조회 Repository와 지키는 테스트

**왜:** DB 조회가 가장 많이 섞인 곳이 관리자 주문 화면입니다. 가장 어려운 곳에서 방식을 정하면 나머지는 같은 방법으로 옮기면 됩니다.

**확정할 값 (계획 보고에서 사용자 확인)**

| 항목 | 추천 | 이유 |
|---|---|---|
| 옮기는 방법 | 쿼리를 글자 그대로 옮김. 고치고 싶은 점이 보여도 따로 보고 | 구조와 동작을 함께 바꾸면 무엇 때문에 달라졌는지 모름 |
| 지키는 테스트 | 아직 안 옮긴 컨트롤러 목록을 테스트에 적고, 실제와 **정확히 같아야** 통과 | 새로 섞여도 실패하고, 옮기고 목록을 안 줄여도 실패함 |
| 관리자 일괄 진행 | `service('orders')`(`OrderCancellation`)에 함수 하나 추가 | 관리자 취소·환불이 이미 거기 있음. 새 클래스를 만들지 않음 |

**파일**
- 생성: `app/Repositories/OrderRepository.php`, `app/Libraries/Like.php`
- 생성: `tests/unit/LayerTest.php`, `tests/unit/LikeTest.php`, `tests/Repositories/OrderRepositoryTest.php`
- 수정: `Controllers/Admin/Orders.php`, `Controllers/Orders.php`, `Services/OrderCancellation.php`, `Services/AdminActivity.php`, `Config/Services.php`
- 수정: `likeLiteral`을 쓰는 관리자 컨트롤러 5개와 `BaseController`(함수 삭제), `Services/ProductSearch.php`(같은 일을 하는 줄)
- 문서: 이 계획서를 함께 커밋

**만드는 함수**

| 클래스 | 함수 |
|---|---|
| `OrderRepository` (관리자) | `ids(array $filters, int $limit, int $offset = 0): array`, `count(array $filters): int`, `summaries(array $ids): array`, `find(string $orderNo): ?array`, `items(int $orderId): array`, `item(string $orderNo, int $itemId): ?array`, `history(array $itemIds): array`, `payment(int $orderId): ?array`, `cancels(int $paymentId): array`, `numbers(array $orderIds): array`, `itemsIn(array $orderIds, string $status): array` |
| `OrderRepository` (고객) | `approved(int $memberId, int $limit, int $offset): array{total: int, rows: list<array>}`, `cancelsByItem(int $paymentId): array`, `reviewedItemIds(array $itemIds): array`, `earnedPoints(int $memberId, int $itemId): int` |
| `OrderCancellation` | `advanceByAdmin(int $adminId, array $itemIds, string $from): array`(`OrderStatus::advanceMany`의 결과 그대로) |
| `AdminActivity` | `recordAlone(...)`: `record()`와 같은 인자. 다른 변경 없이 로그만 남길 때 스스로 트랜잭션을 엶(엑셀 내려받기) |
| `Like` | `literal(string $value): string`: 검색어의 `%`·`_`·`!`를 글자 그대로 찾게 함 |

`AWAITING`(배송 대기) 상수도 `OrderRepository`로 옮깁니다. 엑셀용 번호 읽기는 지금처럼 한 줄씩 읽습니다(DB 결과 10만 줄을 한꺼번에 배열로 만들지 않게).

**단계**
- [x] **Step 1:** 바꾸기 전 SQL 기록: 전체 테스트와 관리자 주문 검색 조합 22개를 돌리며 실행된 SQL을 파일로 남김(값은 `?`로 바꿔 모양만). 임시 코드라 커밋하지 않음
- [x] **Step 2:** 실패하는 테스트
  - `LayerTest`: 컨트롤러와 화면 파일에 `db_connect(`, `->table(`, `->query(`, `Database::connect`, `->transStart(`, `->transBegin(`이 있는 파일 목록 = 아직 안 옮긴 13개 / Repository에는 `->insert(`, `->update(`, `->delete(`, `->replace(`가 없음
  - `LikeTest`: `50%_!` → `50!%!_!!`
  - `OrderRepositoryTest`: 상태만 고르면 `order_items`에서, 이메일이 있으면 `orders`에서 시작하는 SQL / 구매확정 + 상품명일 때 상태 쪽에 기간이 없음 / 상품이 여러 줄 맞아도 주문은 한 번 / 빈 번호 목록은 빈 배열 / 다른 주문의 상품 번호를 섞으면 `null`
  - `OrderCancellationTest`: `advanceByAdmin`이 상태와 작업 로그를 함께 남김
- [x] **Step 3:** 구현하고 두 컨트롤러의 DB 호출을 0으로
- [x] **Step 4:** Step 1을 다시 돌려 SQL 비교 → 다른 줄 0
- [x] **Step 5:** 전체 확인, 브라우저로 관리자 주문 목록·상세·엑셀과 고객 주문 내역 확인 → 작업 보고 → 커밋·PR (`refactor: 주문 조회를 Repository로 분리`)

**실제로 달라진 점 (2026-12-16)**
- 쿼리는 그대로 옮겼고, 한 곳만 줄었습니다. 배송 진행을 누를 때 로그인한 관리자를 두 번 읽던 것이 한 번이 되었습니다(로그 함수를 컨트롤러에서 만들 때 한 번 더 읽고 있었음).
- 비교 결과: 관리자 주문 주소 27개(검색 조합 24개와 2쪽·상세·엑셀)는 SQL과 화면 HTML이 모두 같습니다. 목록에서 "로그인한 관리자 확인"과 "주문 내용 읽기"의 순서만 서로 바뀌었습니다.
- 바꾸기 전 SQL 기록은 끝부분에서 끊겨 테스트 44개(재고 선점·재고 변경·장바구니·특가·통계)는 SQL을 비교하지 못했습니다. 이번에 고친 조회를 쓰지 않는 테스트이고, 바꾼 뒤에도 모두 통과합니다. 다음 Task에서는 `memory_limit`을 늘려 끝까지 기록합니다.
- `summaries()`는 지금의 `details`와 `withItems`를 합친 것입니다. 고객 주문 내역과 관리자 목록이 같은 요약 함수를 씁니다(전에는 같은 계산이 두 컨트롤러에 따로 있었습니다).

---

### Task 2: 상품·리뷰 조회와 장바구니 변경

**왜:** 상품 상세는 한 함수에서 쿼리 5개를 직접 부르고, 장바구니는 컨트롤러가 DB를 직접 바꾸는 유일한 곳입니다.

**확정할 값 (계획 보고에서 사용자 확인)**

| 항목 | 추천 | 이유 |
|---|---|---|
| 장바구니 변경 | 담기 규칙이 있는 `shared/src/Cart.php`에 추가 | 담기·수량 변경·빼기가 한 클래스에 모임. 수량 한도도 이미 여기 있음 |
| 카테고리 목록 | 화면마다 조금씩 다른 조회 4개를 하나로 합침 | 같은 작은 표를 읽음. **이 조회는 SQL이 달라짐**(읽는 칸과 정렬 기준이 늘어남). 나오는 순서가 같은지 테스트로 확인 |
| 리뷰·Q&A 쪽 계산 | 컨트롤러에 그대로 | 주소 값을 다루는 일이라 컨트롤러의 몫 |

**파일**
- 생성: `app/Repositories/ProductRepository.php`, `ReviewRepository.php`, `MemberRepository.php`, 각각의 테스트(`tests/Repositories/`)
- 수정: `Controllers/Products.php`, `Cart.php`, `BaseController.php`, `Admin/Products.php`, `Admin/ProductImports.php`, `Admin/Reviews.php`, `shared/src/Cart.php`, `tests/Shared/CartTest.php`, `Config/Services.php`, `LayerTest`(목록에서 6개 삭제)

**만드는 함수**

| 클래스 | 함수 |
|---|---|
| `ProductRepository` | `findOnSale(int $id): ?array`, `isOnSale(int $id): bool`, `find(int $id): ?array`, `search(array $filters, int $limit, int $offset): array`, `categories(): array`(`id`, `slug`, `name`) |
| `ReviewRepository` | `stats(int $productId): array{total: int, average: float}`, `shown(int $productId, int $limit, int $offset): array`, `photos(array $reviewIds): array`, `search(array $filters, int $limit, int $offset): array`, `find(int $id): ?array`, `photoFile(int $id): ?array` |
| `MemberRepository` | `cartCount(int $memberId): int` (Task 3, 4에서 함수를 더함) |
| `BuildMate\Shared\Cart` | `changeQuantity(int $memberId, int $itemId, int $quantity): void`, `remove(int $memberId, int $itemId): void` |

"재고 적음" 기준값 `Home::LOW_STOCK`은 `ProductRepository::LOW_STOCK`으로 옮깁니다. 상품 목록과 첫 화면이 함께 쓰는 값이기 때문입니다.

**단계**
- [x] **Step 1:** 바꾸기 전 SQL 기록, 상품 목록·상세 응답 시간 기록(시연 문 8081, 각 30번의 가운데 값)
- [x] **Step 2:** 실패하는 테스트: 다른 회원 번호로 수량 변경·빼기를 하면 아무것도 안 바뀜 / 숨긴 상품은 `findOnSale`이 `null`, `find`는 나옴 / 리뷰가 없으면 개수 0·평균 0 / 숨긴 리뷰 제외 / 두 쪽에 걸친 리뷰의 순서 / 카테고리 순서 / 빈 번호 목록은 빈 배열
- [x] **Step 3:** 구현하고 컨트롤러 6개의 DB 호출을 0으로
- [x] **Step 4:** SQL 비교(카테고리와 장바구니 변경만 다름), 이관 비교 3개 차이 0, 응답 시간이 흔들리는 범위 안인지 확인
- [x] **Step 5:** 전체 확인, 브라우저로 상품 상세·장바구니·관리자 상품·리뷰 확인 → 작업 보고 → 커밋·PR (`refactor: 상품·리뷰 조회 분리와 장바구니 변경 규칙 이동`)

**실제로 달라진 점 (2026-12-16)**
- 이번에는 전체 테스트의 SQL을 끝까지 기록했습니다(`memory_limit=1G`). 전·후 모두 SQL을 실행한 테스트 659개에서 달라진 SQL은 계획한 두 가지뿐입니다. 카테고리 조회 204번이 하나의 모양(`id, slug, name`, `sort_order, id` 순)으로 바뀌었고, 장바구니 수량 변경 2번과 빼기 1번이 `shared/src/Cart.php`로 옮겨 갔습니다.
- 장바구니 변경은 PDO 연결로 실행되어 SQL 기록에 남지 않습니다. 대신 `CartTest`(남의 줄 번호로 바꾸기·빼기)와 `CartPageTest`로 확인했습니다.
- 쇼핑몰·관리자 주소 158개의 화면 HTML은 특가 남은 시간처럼 현재 시각으로 계산하는 값과 개발용 오류 화면의 줄 번호 말고는 같습니다.
- 응답 시간(시연 문 8081, 30번의 가운데 값): 상품 목록 0.094 → 0.068초, 상세 0.091 → 0.086초. 조회가 그대로라 빨라진 것이 아니라 측정할 때마다 흔들리는 범위로 봅니다. 느려지지 않은 것만 확인했습니다.
- `Admin/Home.php`는 "재고 적음" 기준값을 쓰는 줄만 고쳤습니다. 이 파일의 조회는 Task 4에서 옮깁니다.

---

### Task 3: 의존성 주입과 주문서 규칙

**왜:** 생성자만 보고 "이 서비스가 무엇에 기대는지" 알 수 있어야 하고, 테스트에서 바꿔 끼울 수 있어야 합니다. 지금 세 서비스는 안에서 몰래 만들어 씁니다. 재고 선점이라는 중요한 규칙도 컨트롤러에 있습니다.

**확정할 값 (계획 보고에서 사용자 확인)**

| 항목 | 추천 | 이유 |
|---|---|---|
| 새로 등록할 서비스 | `pointLedger`, `stockReservation`, `paymentGateway` 3개 | 여러 곳에서 씀. 결제사를 바꿀 때 고칠 곳도 두 군데에서 한 군데로 줄어듦 |
| 등록하지 않는 것 | `BestSellers`, `PointExpiryNotice` | 부르는 명령이 하나뿐(12단계 결정 유지). 안내 메일 명령은 `service('mailer')`만 쓰게 고침 |
| 호환성 규칙 클래스 | 읽기는 `App\Repositories\RuleRepository`, 검사·저장·로그는 `RuleCatalog`로 나눔 | `ProductCatalog`·`DealCatalog`와 이름이 맞고, "Repository는 읽기만" 규칙에 예외가 없어짐 |

**파일**
- 수정: `Services/Checkout.php`, `OrderCancellation.php`, `PointAdjustment.php`, `StockReservation.php`, `Config/Services.php`, `Controllers/Checkout.php`, `Repositories/MemberRepository.php`
- 수정: 명령 `ExpirePoints`, `NotifyExpiringPoints`, `ReleaseReservations`
- 나눔: `Services/Compatibility/RuleRepository.php` → `app/Repositories/RuleRepository.php` + `Services/Compatibility/RuleCatalog.php`. 참조하는 파일 10개(화면 3, 컨트롤러 2, 테스트 2, 그 밖에 3)도 함께
- 테스트: `CheckoutServiceTest`, `OrderCancellationTest`(생성자 호출 4곳), `LayerTest`(목록에서 1개 삭제)

**바뀌는 생성자와 새 함수**

| 클래스 | 모양 |
|---|---|
| `Checkout` | `(BaseConnection $db, PaymentGateway $gateway, SpecialDeals $deals, StockReservation $reservations, PointLedger $points, EventLog $events)` |
| `OrderCancellation` | `(BaseConnection $db, PaymentGateway $gateway, PointLedger $points, StockReservation $reservations, AdminActivity $activity)` |
| `PointAdjustment` | `(BaseConnection $db, AdminActivity $activity, PointLedger $ledger)` |
| `RuleCatalog` | `(BaseConnection $db, AdminActivity $activity, RuleRepository $rules)` |
| `Checkout::reserveCart` | `(int $memberId): array{items: list<array>, blocked: list<array>, hold_until: ?string}`: 장바구니를 선점하고 살 수 있는 것과 없는 것(이유 포함)을 나눔 |
| `StockReservation::expiresAt` | `(int $reservationId): string` |
| `MemberRepository::phone` | `(int $memberId): ?string` |

**단계**
- [x] **Step 1:** 실패하는 테스트
  - `reserveCart`: 빈 장바구니는 세 값이 모두 비어 있음 / 품절 상품은 `blocked`에 이유와 함께 / 다른 회원이 마지막 재고를 먼저 잡으면 `blocked` / `hold_until`은 가장 이른 시각 / 두 번 불러도 선점은 한 줄
  - `LayerTest`: 서비스가 `app/Services`의 다른 클래스를 `$this->… = new …`로 만드는 줄이 없음(성능 측정 도구 폴더 제외. 엑셀 라이브러리를 감싼 `XlsxWriter`는 우리 서비스를 만드는 것이 아니라 해당 없음)
- [x] **Step 2:** 생성자 주입과 서비스 등록, 주문서 규칙 옮기기, 명령 고치기
- [x] **Step 3:** 호환성 규칙 클래스 나누기
- [x] **Step 4:** 동시 요청 확인: `check-checkout.sh`(동시 결제·동시 취소), `load-deal.sh` 한 번(특가 1인 1개·재고 초과 0)
- [x] **Step 5:** 전체 확인, 브라우저로 주문서 → 모의 결제 → 취소, 관리자 규칙 화면 확인 → 작업 보고 → 커밋·PR (`refactor: 서비스 생성자 주입과 주문서 선점 규칙 이동`)

**실제로 달라진 점 (2026-12-16)**
- 전체 테스트 779개(새로 6개)가 통과했고, SQL을 실행한 기존 테스트에서 달라진 SQL은 없습니다. 새 테스트가 준비 데이터를 넣은 줄만 늘었습니다.
- `reserveCart` 테스트를 하나 더 넣었습니다: "살 수 있다"고 판단한 바로 다음 순간에 재고가 사라져도 지금 이유를 보여 줍니다. 판단 쿼리 직후에 재고를 없애 그 순간을 만듭니다.
- 규칙 종류(`KINDS`)와 화면 글자(`margin`)는 읽을 때 쓰므로 `RuleRepository`에, 입력 한도와 폼 칸 값(`formValues`)은 저장할 때 쓰므로 `RuleCatalog`에 두었습니다.
- `Controllers/Admin/Members.php`의 `new PointLedger`는 남아 있습니다. 이 화면의 조회를 옮기는 Task 4에서 함께 고칩니다.
- 특가 동시 요청(1,000명)은 규칙 위반 0입니다. 처음에는 전체 테스트와 함께 돌려 주문서 10건이 500이었습니다(`Too many connections`). 단독으로 돌리면 0건입니다.
- 그 원인은 이번 변경이 아닙니다. 주문서 한 번에 여는 DB 연결은 옛 코드와 새 코드 모두 3개이고, PHP 작업자 50개 × 3개 = 150개라 DB 한도(151개)에 거의 닿아 있습니다. 고치는 일은 따로 정합니다.

---

### Task 4: 나머지 관리자 화면

**왜:** 남은 컨트롤러 6개를 옮기면 지키는 테스트의 예외 목록이 비고, "컨트롤러는 DB를 부르지 않는다"가 예외 없는 규칙이 됩니다.

**확정할 값 (계획 보고에서 사용자 확인)**

| 항목 | 추천 | 이유 |
|---|---|---|
| 첫 화면 할 일 숫자 4개 | 각 Repository에 세는 함수 하나씩 | 그 표를 아는 곳이 기준도 앎. 첫 화면 전용 클래스를 따로 만들지 않음 |
| 관리자 계정과 작업 로그 | `AdminRepository` 하나 | 둘 다 대표만 보는 화면이고, 로그가 관리자 이름을 함께 씀 |
| 개인정보 가리기 | 컨트롤러에 그대로 | 보는 사람의 역할에 따라 달라지는 일. Repository는 누가 보는지 모름 |

**파일**
- 생성: `app/Repositories/QuestionRepository.php`, `DealRepository.php`, `AdminRepository.php`와 각각의 테스트
- 수정: `Admin/Members.php`, `Questions.php`, `Deals.php`, `Admins.php`, `Logs.php`, `Home.php`, `MemberRepository`·`OrderRepository`·`ProductRepository`·`ReviewRepository`, `Config/Services.php`, `LayerTest`(목록이 빈 배열이 됨)

**만드는 함수**

| 클래스 | 함수 |
|---|---|
| `MemberRepository` | `search(string $query, int $limit, int $offset): array`(잔액·주문 수 포함), `find(int $id): ?array`, `paidSummary(int $id): array{count: int, total: int}`, `recentOrders(int $id, int $limit): array`, `ledger(int $id, int $limit, int $offset): array` |
| `QuestionRepository` | `search(array $filters, int $limit, int $offset): array`, `waitingCount(): int` |
| `DealRepository` | `search(string $state, int $productId, string $now, int $limit, int $offset): array`, `find(int $id): ?array`, `openOf(int $productId, string $now, int $exceptId): array` |
| `AdminRepository` | `all(): array`, `find(int $id): ?array`, `logs(array $filters, int $limit, int $offset): array`, `targetLabels(array $rows): array` |
| 첫 화면 숫자 | `OrderRepository::awaitingCount(): int`, `ProductRepository::lowStockCount(): int`, `ReviewRepository::unansweredCount(): int` |

**단계**
- [x] **Step 1:** 바꾸기 전 SQL 기록
- [x] **Step 2:** 실패하는 테스트: 만료된 적립금은 잔액에서 빠짐 / 결제 안 된 주문은 세지 않음 / 특가 상태 경계(시작 시각과 같으면 진행 중, 끝 시각과 같으면 끝남) / 로그 끝 날짜는 하루 전체 포함 / 지운 특가의 로그도 오류 없이 나옴 / 첫 화면 숫자 4개 / 빈 번호 목록은 빈 배열
- [x] **Step 3:** 구현하고 예외 목록 비우기
- [x] **Step 4:** SQL 비교. 관리자 계정 조회처럼 칸이 겹쳐 합친 것이 있으면 작업 보고에 하나씩 적음
- [x] **Step 5:** 전체 확인, 브라우저로 관리자 화면 6개를 대표와 조회 전용 계정으로 확인(조회 전용은 개인정보가 가려지는지) → 작업 보고 → 커밋·PR (`refactor: 관리자 조회를 Repository로 분리`)

**실제로 달라진 점 (2026-12-16)**
- 전체 테스트 797개(새로 18개)가 통과했고, 기존 테스트에서 달라진 SQL은 아래 세 곳뿐입니다. 바꾸기 전후의 관리자 화면 389개(조건 조합, 대표·조회 전용)도 마지막 로그인 시각 말고는 HTML이 같습니다.
  - 작업 로그의 관리자 이름: 세 칸만 읽던 조회 대신 계정 목록 조회(`AdminRepository::all`)를 함께 씁니다.
  - 특가 화면의 상품 정보: 이미 있는 `ProductRepository::find`를 씁니다.
  - 작업 로그의 호환성 규칙 이름: 로그 한 줄마다 조회 3번(한 쪽 50줄이면 150번)이던 것을 모든 규칙을 한 번만 읽어 3번으로 줄였습니다. 계획서에 없던 것으로, 옮기다가 찾아 승인받고 고쳤습니다. 규칙 로그가 늘어도 조회 수가 그대로인지 테스트가 지킵니다.
- 규칙 이름은 `targetLabels`에 넣지 않았습니다. 스펙 항목으로 만드는 글자라 `RuleRepository`만 알기 때문에 컨트롤러가 두 Repository를 함께 씁니다.
- Task 3에서 남긴 `Controllers/Admin/Members.php`의 `new PointLedger`를 `service('pointLedger')`로 바꿨습니다.
- `LayerTest`의 예외 목록은 빈 배열로 두지 않고 상수째 지웠습니다.

---

### Task 4-1: 요청마다 여는 DB 연결 줄이기 (2026-12-16 추가)

**왜:** Task 3에서 찾은 문제(요청당 연결 3개 × 작업자 50 = 150, MySQL 한도 151)를 고칩니다. 처음에는 한도를 올리려 했지만, 클래스마다 PDO를 따로 여는 것이 원인이라 하나를 함께 쓰게 했습니다(승인).

**파일:** `Config/Services.php`(`pdo` 서비스, 로그인·특가·장바구니·관리자 로그인 제한이 함께 씀), `LayerTest`(PDO를 여는 곳은 한 군데), `docker/php/fpm-pool.conf`(틀린 주석), `docs/results/2026-12-concurrency.md`(측정값)

**결과:** CI4 화면의 요청당 연결 3 → 2개, 특가 동시 요청의 최대 연결 147 → 100개. 전체 테스트와 함께 돌려도 102개, 거부 0건입니다.

---

### Task 5: 문서와 13단계 마무리

**왜:** 구조가 좋아져도 저장소를 처음 보는 사람이 알아보지 못하면 소용이 없습니다.

**확정할 값 (계획 보고에서 사용자 확인)**

| 항목 | 추천 | 이유 |
|---|---|---|
| README 구역 | "코드 구조와 패턴" 하나: 계층 그림 1개와 표 1개 | 읽는 사람이 1분 안에 확인하게 |
| 표에 적을 것 | Repository, 의존성 주입, 인터페이스로 바꿔 끼우기(결제·메일), 상태 전이 표, 지키는 테스트. 줄마다 실제 파일 링크 | 쓴 것만 적음. 패턴 이름을 늘리려고 끼워 맞추지 않음 |
| 남은 점 | 레거시는 절차형 그대로이고, 서비스 일부가 404 예외를 던진다고 밝힘 | 사실대로 적는 편이 설명하기 쉬움 |

**파일**
- 생성: `docs/decisions/009-layers.md`(왜 화면 읽기만 Repository로 했나, 하지 않은 것과 이유, 남은 점)
- 수정: `README.md`, `docs/design.md`(ADR 009 링크 한 줄), `docs/plans/2026-10-20-roadmap.md`(13단계 줄과 마지막 상태의 테스트 수)

**단계**
- [x] **Step 1:** ADR 009, README 구역, 로드맵, 설계 문서
- [x] **Step 2:** README 링크가 모두 열리는지, 그림이 GitHub에서 보이는지 확인
- [x] **Step 3:** 전체 확인 → 작업 보고 → 커밋·PR (`docs: 코드 구조와 패턴 설명`)

**실제로 달라진 점 (2026-12-16)**
- 남은 점을 하나 더 적었습니다: 상품 검색, 대시보드 통계, 상품 상세 Q&A처럼 계산이나 공개 규칙이 섞인 읽기는 서비스에 남아 있습니다.
- 문서만 바꾼 Task라 로컬 전체 테스트는 다시 돌리지 않았습니다. 같은 코드가 Task 4-1의 PR에서 전체 테스트와 CI를 통과했고, 이 PR의 CI가 다시 돌립니다.
- 13단계 동안 기존 테스트 751개는 하나도 지우지 않았고 47개가 늘어 798개가 됐습니다.

---

## Task마다 하는 전체 확인

| 확인 | 기대 결과 |
|---|---|
| `phpunit` | 실패 0. 기존 751개는 지우지 않음(생성자 호출만 고침) |
| PHPStan 5단계 | 오류 0 |
| 검증 스크립트 5개와 공개 점검 | 모두 통과 |
| 이관 비교 3개(목록·상세·장바구니) | 차이 0. 기준 파일은 다시 기록하지 않음 |

## 위험과 막는 방법

| 위험 | 막는 방법 |
|---|---|
| 옮기다가 쿼리가 달라져 결과나 속도가 바뀜 | 전후 SQL 비교, 튜닝된 갈래는 테스트로 고정 |
| 생성자가 바뀌어 다른 곳이 깨짐 | `Checkout`·`OrderCancellation`을 직접 만드는 곳(서비스 등록 파일 1개, 테스트 4곳)을 미리 찾아 둠. 놓친 곳은 PHPStan과 테스트가 잡음 |
| 공유 객체가 옛 값을 들고 있음 | 새로 공유하는 `PointLedger`·`StockReservation`·Repository는 DB 연결 말고 저장해 두는 값이 없음 |
| 주문·결제처럼 중요한 코드를 건드림 | Task 3에서 동시 요청까지 다시 확인. 결제 승인과 취소의 순서는 바꾸지 않음 |
| 여러 Task가 같은 파일을 고침 | 한 번에 한 Task만 진행하고, 머지된 뒤에 다음을 시작 |

## 13단계 완료 체크

(마지막 PR 뒤에 칸만 채우는 PR을 따로 만들지 않도록, 머지 여부는 여기 두지 않습니다.)

- [x] 컨트롤러와 화면 파일의 DB 호출 0, 예외 목록이 빈 채로 `LayerTest` 통과
- [x] 서비스 생성자가 다른 서비스를 직접 만들지 않음
- [x] 전후 SQL 비교에서 일부러 합친 것 말고는 다른 줄 0
- [x] phpunit, PHPStan, 검증 스크립트 5개와 공개 점검, 이관 비교 3개 통과
- [x] README "코드 구조와 패턴"과 ADR 009, 로드맵 13단계 줄
