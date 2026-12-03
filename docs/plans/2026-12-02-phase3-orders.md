# 3단계: CI4 주문/결제 + 리뷰 상세 계획서

> **진행 방식:** Task마다 Claude가 **계획 보고 → 승인 → 이슈·브랜치 생성 → 코드 작성(설명 주석 필수)·확인 → 작업 보고 → 사용자 확인 → 커밋·푸시·PR → 사용자 머지 → 뒷정리** 순서로 진행합니다. 브라우저로 볼 수 있는 결과는 앱 안 브라우저로 직접 보여 줍니다. 화면 작업은 `frontend-design` 스킬을 먼저 불러서 확정 디자인(코발트 & 알루미늄, `shop.css`)을 따릅니다. 체크박스(`- [ ]`)로 진행 상황을 표시하세요.

**목표:** 레거시 장바구니에서 **CI4 원페이지 주문서**로 넘어가 모의 결제까지 끝내고, 주문 내역에서 **주문 상품 단위로 부분 취소·구매 확정**을 할 수 있게 합니다. 구매 확정한 상품에는 **적립금**이 쌓이고 **리뷰**(레거시)를 쓸 수 있습니다. 특가 상품은 **재고 100개에 동시 요청 1,000건**을 보내도 100개를 넘게 팔지 않는다는 것을 증명합니다.

**구조:** 주문·결제는 **처음부터 CI4**(설계 4.2 2단계). 돈·재고 규칙은 컨트롤러가 아니라 `app-ci4/app/Services/`의 클래스에 두고 **PHPUnit으로 먼저 보호**합니다(설계 9.3). 화면은 CI4 뷰로 만들되 레거시와 같은 `shop.css`를 씁니다. 리뷰는 설계대로 **레거시** 화면입니다.

**왜 이 단계인가:** 설계 5.3(한정 특가에도 안전한 결제), 6.3(주문 상품 단위 상태·부분 취소), 7(적립금 원장)이 포트폴리오의 핵심 증거입니다. 레거시→CI4 경계(장바구니 → 주문서)가 처음 생기는 단계이기도 합니다.

**기술 스택:** 그대로 (PHP 8.4-FPM, MySQL 8.4, nginx 1.27, CodeIgniter 4.7.6)

**설계 문서:** `docs/design.md` (4.2, 5.3, 6.1, 6.3, 7, 9.1~9.3)

## 2단계에서 실제로 달라진 점 (이 계획서에 반영함)

| 2단계에서 알게 된 것 | 3단계 반영 |
|---|---|
| include된 레이아웃이 페이지 변수를 덮어씀 (Task 3, `$category`) | 레거시 리뷰 화면도 레이아웃 임시 변수는 `_nav_` 접두사. CI4 뷰는 뷰 데이터로 넘겨서 이 문제가 없음 |
| `post_int()` 기본값 1 때문에 `abc`가 1개로 담김 (Task 6) | 수량·금액·적립금 입력의 기본값은 **0(거부)**. "없음"을 유효한 값으로 바꾸지 않음 |
| 장바구니 합치기에 "읽고 → 계산 → 쓰기" 대신 **조건부 UPDATE**가 동시 요청에 안전했음 | 재고 선점·적립금 차감·결제 승인을 모두 조건부 UPDATE(`WHERE stock >= ?`, `WHERE status = 'ready'`)로 하고 바뀐 줄 수로 성공을 판단 |
| 테스트가 공유 테이블에 기록을 남기면 다른 테스트가 오염됨 (Task 8, `login_attempts`) | 테스트 `setUp()`은 **그 테스트가 건드리는 모든 테이블을 자식 → 부모 순서로** 비움. 새 테이블이 생기면 기존 테스트의 `setUp()`도 같이 고침 |
| 검증 스크립트가 고정 이메일을 쓰면 반복 실행 시 스스로 잠김 (Task 8) | 스크립트의 테스트 회원·주문은 실행마다 다른 값, 끝나면(실패해도) 정리. 데모·`test1` 계정은 검증에 쓰지 않음 |
| 마이그레이션 쓰기가 막혔는데 같은 묶음의 `migrate`가 빈 파일을 실행 (Task 6) | 파일 쓰기와 그 파일을 실행하는 명령은 따로 보냄 (CLAUDE.md 규칙) |
| 크론(정기 작업)이 없어 만료 토큰 정리를 "로그인 성공 시"에 붙였음 (Task 8, 계획의 "확률 1%" 대신 매번) | 선점 만료·적립금 소멸도 **조회할 때 만료를 판단**하는 방식(정리 작업이 없어도 결과가 맞음) + 기록 정리는 `spark` 명령으로 |
| 가입 직후 자동 로그인이 잠금에 걸리는 경우를 구현 중에 발견 (Task 8) | 상태가 여러 곳에서 바뀌는 기능은 계획 보고에 "다른 호출 지점" 목록을 넣음 |

## 레거시 ↔ CI4 경계 원칙 (로드맵의 "미리 알아둘 위험" 해결안)

로드맵은 "레거시 화면에서 CI4로 보내는 요청의 CSRF 토큰을 누가 발급·검증하나"를 3단계 숙제로 남겼습니다. 다음 원칙으로 **문제 자체가 생기지 않게** 합니다.

1. **레거시 → CI4는 링크(GET)로만 넘어갑니다.** 장바구니의 "주문하기"는 `/checkout` 링크, 마이페이지의 "주문 내역"은 `/orders` 링크입니다.
2. **상태를 바꾸는 POST는 그 화면을 만든 쪽이 검증합니다.** 주문·결제·취소·구매 확정 버튼은 모두 CI4 화면에 있고 CI4 CSRF로, 리뷰 작성은 레거시 화면에 있고 레거시 `_csrf`로 검증합니다. 두 시스템이 서로의 토큰을 볼 일이 없습니다.
3. **로그인은 1단계의 `bm_auth` 공유 그대로**입니다. CI4에서는 로그인 필터 하나(`member`)로 `/checkout`, `/orders`를 보호하고, 비로그인이면 레거시 `/login.php?return=…`으로 보냅니다(2단계 `safe_return_path()` 규칙과 같은 주소 형식).
4. **같은 규칙을 두 곳에 구현하지 않습니다**(설계 4.2). 주문 상태 변경 규칙은 CI4 `OrderStatus`에만 있고, 레거시(리뷰)는 `status = 'confirmed'`를 **읽기만** 합니다.

`/checkout`에 GET으로 들어올 때 재고를 선점하므로, 다른 사이트가 링크로 회원을 주문서에 들여보내면 그 회원 이름으로 재고가 30분 잡힐 수 있습니다. 선점은 **회원·상품당 하나만**(다시 들어오면 기존 선점을 재사용) 만들어 피해를 "그 회원이 담은 수량, 30분"으로 묶습니다. ADR로 남깁니다(Task 4).

## 전체 규칙 (모든 Task에 적용)

- 1·2단계 규칙 그대로: 바인딩, 이스케이프(CI4 `esc()`), 상태 변경은 POST + CSRF, 시간은 PHP에서 계산(Asia/Seoul), 스키마는 CI4 마이그레이션만, 돈은 정수(원), `.env` 커밋 금지
- **돈·재고·적립금·주문 상태·결제는 테스트 먼저**(설계 9.3). 테스트가 실패하는 것을 확인한 뒤 구현
- **재고 차감, 적립금 사용, 주문 생성은 하나의 트랜잭션**(설계 9.2). 트랜잭션 안에서 실패하면 전부 되돌림
- 금액은 **주문 시점 값을 주문 상품에 복사**해 둡니다(상품 가격이 나중에 바뀌어도 주문 금액은 그대로)
- 상태 변경은 전부 **이력 테이블에 한 줄씩**(누가: 회원/시스템, 언제, 무엇 → 무엇). 관리자 작업 로그(4단계)의 바탕
- 레거시 화면은 `scripts/check-legacy-shop.sh`, CI4 주문 흐름은 새 스크립트 `scripts/check-checkout.sh`로 실제 HTTP 검증
- 브랜치 `phase3/<짧은-이름>`, 커밋 접두사 `feat:` `fix:` `docs:` `chore:` `test:`, PR 본문에 `Closes #이슈번호`

## 확정된 값 (2026-12-02 계획서 승인으로 확정)

| 항목 | 값 | 이유 |
|---|---|---|
| 배송비 | **무료** (모든 주문) | 배송비 규칙은 증명 대상이 아니고, 부분 취소 시 배송비 재계산이 계산 규칙을 흐림 |
| 부분 취소 단위 | **주문 상품 한 줄 전체** (같은 줄의 수량 일부 취소는 안 함) | 설계는 "주문 상품 단위 상태". 수량 일부 취소는 줄 나누기가 필요해 범위가 커짐 |
| 재고 선점 시간 | **30분** (2026-12-02 사용자 결정, 처음 10분) | 설계 5.3 |
| 재고 방식 | `products.stock` = **지금 팔 수 있는 수량**. 선점할 때 조건부 UPDATE로 빼고, 선점이 풀리면 되돌림 | DB가 "재고 ≥ 요청 수량"을 한 번에 판단 → 동시 요청에도 음수가 안 됨 |
| 선점 만료 처리 | 정기 작업 없이 **다음 선점·결제 때 그 상품의 만료 선점을 먼저 풀기** + `spark reservations:release` 명령 | 2단계 Task 8과 같은 이유(크론 없음). 풀기는 `WHERE status='active'` 조건부라 두 번 풀리지 않음 |
| 결제 승인 때 선점이 이미 만료됨 | 재고가 남아 있으면 **다시 선점**해서 승인, 없으면 결제 실패 처리 | 설계 5.3 증명 항목 (2) |
| 중복 결제 방지 | 주문서를 열 때 **주문 키**(무작위 32바이트)를 숨은 칸에 넣고 `orders.order_key` UNIQUE. 같은 키로 두 번 오면 첫 주문을 돌려줌. 결제 승인은 `status='ready'`일 때만 바꾸는 조건부 UPDATE | 연타·새로고침·네트워크 재시도 모두 같은 키 |
| 모의 결제 | `PaymentGateway` 인터페이스 + `MockPaymentGateway`. 흐름 준비(ready) → 승인(approved)/실패(failed) → 취소(부분 취소 가능). 모의 결제창에서 "승인 / 실패(잔액 부족)"를 고름 | 설계 13-4: 나중에 실제 PG로 바꾸기 쉽게 |
| 적립금 사용 | 최소 단위 없음, 결제 금액 이하, 보유 잔액 이하. 사용분은 주문 상품별 결제 금액 비율로 **주문할 때 나눠 저장**(나머지 원은 마지막 상품) | 부분 취소 때 다시 계산하지 않고 저장된 값을 되돌리면 됨 → 계산이 한 번, 테스트하기 쉬움 |
| 적립 | 구매 확정한 주문 상품의 **실결제액(적립금 사용분 제외) × 1%, 원 미만 버림**, 유효기간 1년 | 설계 7 |
| 적립금 사용 순서 | 만료일이 가까운 적립 건부터. 어느 적립 건에서 얼마를 썼는지 기록 | 취소 때 원래 만료일로 복구해야 해서(설계 7) |
| 특가 | `special_deals`(상품, 특가 가격, 시작·끝 시각). 특가 기간에는 수량 1개만, 회원당 1개(선점·결제 완료 합산). 재고는 상품 재고를 그대로 씀 | 설계 5.3, CLAUDE.md "1인 1개" |
| 주문 번호 | `BM` + 날짜 + 일련번호 (예: `BM20261202-000123`). 조회는 항상 "내 주문인지" 확인 | 번호를 추측해도 남의 주문은 404 |
| 구매 확정 전 상태 진행 | 배송 처리는 4단계(관리자). 3단계에서는 개발용 `spark orders:advance {주문상품}` 명령으로 결제완료 → 상품준비중 → 배송중 → 배송완료를 진행 | 구매 확정·리뷰를 3단계에서 시연·검증하려면 배송완료가 필요 |

## 주문 상품 상태 (설계 6.3)

```
pending_payment(결제대기) → paid(결제완료) → preparing(상품준비중) → shipping(배송중) → delivered(배송완료) → confirmed(구매확정)
pending_payment → cancelled (결제 실패·포기)
paid, preparing → cancelled (고객 부분 취소: 재고·결제·적립금 되돌림)
delivered → refunded (환불: 규칙만 정의, 실행은 4단계 관리자)
```

- 위에 없는 변경은 전부 거부(예외). 규칙은 `OrderStatus` 클래스 한 곳에만 둡니다.
- **주문 전체 상태는 저장하지 않고** 주문 상품들의 상태에서 계산합니다(예: 일부 취소 + 나머지 배송중 → "부분 취소"). 두 곳에 저장하면 어긋날 수 있기 때문입니다.

## 리뷰 포인트 (테스트가 놓치기 쉬운 상황)

1. 결제 버튼 연타·새로고침·같은 요청 재전송 → 주문 1건, 결제 승인 1번. → Task 5
2. 선점이 만료된 뒤 결제 승인: 재고가 있으면 재선점, 없으면 실패. 어느 경우에도 재고가 음수가 아님. → Task 2, 5, 6
3. 적립금으로 일부 결제한 주문을 부분 취소 → 취소한 줄의 결제액·적립금만 정확히 돌아옴. 모든 줄을 취소하면 처음 결제·사용한 금액과 1원도 다르지 않음. → Task 3, 7
4. 복구할 적립금의 원래 만료일이 이미 지났으면 복구하지 않음. → Task 3
5. 남의 주문 번호·주문 상품 번호로 조회·취소·구매 확정 불가(404). → Task 7
6. 특가 1인 1개: 같은 회원이 동시에 두 탭에서 주문해도 1개만. → Task 6
7. 구매 확정하지 않은 상품, 남의 주문 상품, 이미 리뷰를 쓴 주문 상품에는 리뷰를 쓸 수 없음. → Task 8
8. 리뷰 사진: 확장자를 `.jpg`로 바꾼 PHP 파일, 너무 큰 파일은 거부. 저장 위치는 웹에서 직접 실행할 수 없는 곳. → Task 8
9. 장바구니에서 숨김·품절이 된 상품은 주문서에서 빠지고 이유가 보임(2단계 장바구니 규칙과 같음). → Task 4

---

## 최종 폴더 구조 (3단계 끝, 새로 생기거나 바뀌는 것만)

```
docker/nginx/default.conf               # 바뀌지 않음 (/checkout, /orders는 1단계부터 CI4로 감)
app-ci4/app/
├─ Config/Routes.php, Filters.php        # /checkout, /orders 경로, member 로그인 필터, CSRF
├─ Filters/MemberFilter.php              # bm_auth로 회원 확인, 비로그인 → 레거시 로그인
├─ Services/                             # 돈·재고 규칙 (테스트로 보호)
│  ├─ OrderStatus.php                    # 상태 전이 규칙
│  ├─ StockReservation.php               # 재고 선점·만료·재선점
│  ├─ PointLedger.php                    # 적립금 원장 (적립·사용·복구·소멸·잔액)
│  ├─ Checkout.php                       # 주문 생성 (한 트랜잭션)
│  ├─ OrderCancellation.php              # 부분 취소·구매 확정
│  └─ Payment/{PaymentGateway,MockPaymentGateway}.php
├─ Controllers/{Checkout,Orders,MockPg}.php
├─ Commands/                             # reservations:release, orders:advance (개발용), points:expire
├─ Views/layouts/shop.php, checkout/, orders/   # 레거시와 같은 머리글·바닥글 모양, shop.css 공유
└─ Database/Migrations/                  # 아래 "테이블"
app-ci4/tests/Services/                  # 위 서비스별 테스트
legacy/public/
├─ cart.php                              # "주문하기" → /checkout 링크 (준비 중 표시 제거)
├─ mypage.php                            # 주문 내역 요약·적립금 잔액, /orders 링크
├─ product.php, index.php, products.php  # 특가 가격 표시, 상품 상세에 리뷰 목록
├─ review_write.php                      # 리뷰 작성 (구매 확정 상품만)
└─ review_photo.php                      # 리뷰 사진 내려주기 (저장 위치는 웹 루트 밖)
scripts/check-checkout.sh                # CI4 주문 흐름 끝-끝 검증
scripts/load-deal.sh                     # 특가 동시성 증명 (재고 100 / 요청 1,000)
docs/decisions/002-checkout-boundary.md  # 레거시↔CI4 경계, GET 선점의 위험과 제한
docs/results/2026-12-concurrency.md      # 동시성 측정 환경·방법·결과
```

**테이블 (마이그레이션):** `orders`, `order_items`, `order_item_status_logs`, `stock_reservations`, `payments`, `payment_cancels`, `point_entries`(적립 건, 남은 금액·만료일), `point_usages`(어느 적립 건에서 얼마 썼나), `special_deals`, `reviews`, `review_photos`

---

### Task 1: 주문 테이블과 상태 규칙

**왜:** 이후 모든 Task가 기대는 바탕입니다. 상태 규칙을 먼저 테스트로 못 박아 두면 결제·취소·관리자(4단계)가 같은 규칙을 씁니다.

**Files:** 마이그레이션 `orders`(번호, 회원, 주문 키 UNIQUE, 상품 합계, 적립금 사용, 결제 금액, 시각), `order_items`(상품, 이름·가격 복사본, 수량, 줄 금액, 나눠 저장한 적립금 사용분, 실결제액, 상태), `order_item_status_logs` · `Services/OrderStatus.php` · 테스트 `tests/Services/OrderStatusTest.php`

**Interfaces:** `OrderStatus::canTransition(from, to): bool`, `OrderStatus::transition(PDO|DB, itemId, from, to, actor)`(조건부 UPDATE `WHERE status = from` + 이력 한 줄, 바뀐 줄이 0이면 예외), `OrderStatus::summarize(array $itemStatuses): string`(주문 전체 상태 계산)

- [ ] **Step 1:** 실패하는 테스트 (허용 전이 전부 통과, 그 밖 전부 거부, 동시에 같은 전이를 두 번 하면 한 번만 성공, 이력 기록, 주문 전체 상태 계산)
- [ ] **Step 2:** 마이그레이션 → 구현 → 테스트 통과 → rollback·migrate 왕복 확인
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 주문 테이블과 주문 상품 상태 규칙`)

### Task 2: 재고 선점

**왜:** 설계 5.3의 핵심. 주문서에 들어온 고객의 재고를 30분 잡아 두고, 결제하지 않으면 풀어 줍니다.

**Files:** 마이그레이션 `stock_reservations`(회원, 상품, 수량, 만료 시각, 상태 active/consumed/released, 주문) · `Services/StockReservation.php` · `Commands/ReleaseReservations.php` · 테스트

**Interfaces:** `reserve(memberId, productId, qty): reservationId|null`(같은 회원·상품의 살아 있는 선점이 있으면 재사용·수량 조정), `releaseExpired(productId = null): int`, `consume(reservationId, orderId): bool`(만료됐으면 재선점 시도)

- [ ] **Step 1:** 실패하는 테스트 (재고보다 많이 선점 불가, 만료 선점은 한 번만 풀림, 풀린 재고를 다른 회원이 선점, 만료 후 결제 → 재고 있으면 재선점·없으면 실패, 재고가 음수가 되지 않음)
- [ ] **Step 2:** 구현 → 통과 → `spark reservations:release` 확인
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 재고 선점과 만료 해제`)

### Task 3: 적립금 원장

**왜:** 설계 7. 잔액만 저장하지 않고 적립·사용·복구·소멸을 쌓아서 언제든 잔액을 다시 계산합니다. 부분 취소 계산의 바탕이라 주문서보다 먼저 만듭니다.

**Files:** 마이그레이션 `point_entries`, `point_usages` · `Services/PointLedger.php` · `Commands/ExpirePoints.php` · 테스트

**Interfaces:** `earn(memberId, amount, orderItemId, now)`, `use(memberId, amount, orderId, now)`(만료 가까운 것부터, 잔액 부족이면 예외, 동시 사용에도 잔액이 음수가 안 됨), `restore(orderId, amount, now)`(쓴 적립 건에 원래 만료일로 되돌림, 이미 만료된 건은 건너뜀), `balance(memberId, now)`, `expire(now)`

- [ ] **Step 1:** 실패하는 테스트 (FIFO 사용, 여러 적립 건에 걸친 사용, 부분 복구, 만료된 건 복구 안 함, 만료 후 잔액, 원장으로 다시 계산한 잔액 = 남은 금액 합)
- [ ] **Step 2:** 구현 → 통과
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 적립금 원장`)

### Task 4: 원페이지 주문서 (`/checkout`)

**왜:** 레거시 장바구니 → CI4로 넘어가는 첫 화면. 처음 만드는 CI4 화면이라 **CI4 공통 레이아웃**(레거시와 같은 머리글·바닥글 모양, 같은 `shop.css`)도 여기서 만듭니다. `frontend-design` 스킬을 먼저 부릅니다.

**Files:** `Filters/MemberFilter.php`, `Config/Routes.php`·`Filters.php`(CSRF), `Controllers/Checkout.php`(GET), `Views/layouts/shop.php`, `Views/checkout/form.php`, `legacy/public/cart.php`("주문하기" 링크) · `docs/decisions/002-checkout-boundary.md` · 테스트(CI4 기능 테스트) · `scripts/check-checkout.sh`

**화면:** 주문 상품(선점 결과·남은 시간), 배송지(이름·연락처·주소, 시뮬레이션 데이터로 표시), 적립금 보유액·사용 입력, 결제 금액, 모의 결제 수단, "결제하기". 주문할 수 없는 상품은 빠지고 이유 표시.

- [ ] **Step 1:** 실패하는 테스트 (비로그인 → 레거시 로그인으로, 빈 장바구니 → 장바구니로, 선점·재사용, 숨김·품절 제외)
- [ ] **Step 2:** 구현 → 테스트·스크립트 통과 → 브라우저 확인(장바구니 → 주문서)
- [ ] **Step 3:** ADR 002 → 작업 보고 → 커밋·PR (`feat: CI4 원페이지 주문서와 재고 선점 연결`)

### Task 5: 주문 생성과 모의 결제

**왜:** 설계 5.3 "중복 결제 방지"와 "실제 PG 흐름을 흉내 낸 모의 결제". 주문 생성·재고·적립금이 한 트랜잭션.

**Files:** 마이그레이션 `payments`, `payment_cancels` · `Services/Checkout.php`, `Services/Payment/*` · `Controllers/Checkout.php`(POST), `Controllers/MockPg.php`(모의 결제창), `Views/checkout/complete.php` · 테스트 · `check-checkout.sh` 단계 추가

**흐름:** POST `/checkout`(주문 키) → 주문·주문 상품(결제대기) 생성 + 적립금 사용 + 결제 준비 → 모의 결제창 → 승인: 선점 소비(만료 시 재선점), 결제완료, 장바구니에서 산 상품 제거 / 실패: 주문 상품 취소, 적립금 복구, 선점 해제

- [ ] **Step 1:** 실패하는 테스트 (같은 주문 키 두 번 → 1건, 승인 두 번 → 1번, 실패 시 전부 되돌림, 트랜잭션 중간 실패 시 아무것도 남지 않음, 적립금 나눠 저장 합계 = 사용액)
- [ ] **Step 2:** 구현 → 통과 → 스크립트(연타 흉내: 같은 요청 동시 10번) → 브라우저 확인(승인·실패 둘 다)
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 주문 생성과 모의 결제, 중복 결제 방지`)

### Task 6: 특가와 동시성 증명

**왜:** 설계 5.3의 증명. "재고 100개 / 서로 다른 고객 1,000명 동시 요청"에서 (1) 선점 성공이 정확히 100건, (2) 만료·재선점이 섞여도 결제 완료가 100건 이하이고 재고가 음수가 아님.

**Files:** 마이그레이션 `special_deals` · 특가 가격 적용(주문서·레거시 메인·목록·상세 표시) · 1인 1개 규칙 · `scripts/load-deal.sh`(테스트 회원 1,000명과 토큰을 만들고 `xargs -P`로 동시 요청, 끝나면 정리) · `docs/results/2026-12-concurrency.md`

- [ ] **Step 1:** 1인 1개 실패하는 테스트 (같은 회원 동시 2건 → 1건, 수량 2 거부, 특가 기간 밖에는 정가)
- [ ] **Step 2:** 구현 → 통과 → 레거시 화면 특가 표시(`frontend-design`) → 동시성 측정 여러 번 → 결과 문서(사양·건수·시간·결과)
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 특가 1인 1개와 동시성 증명`)

### Task 7: 주문 내역, 부분 취소, 구매 확정

**왜:** 설계 6.3. 주문 상품 한 줄을 취소하면 그 줄의 재고·결제액·적립금만 되돌리고, 구매 확정하면 1% 적립.

**Files:** `Services/OrderCancellation.php` · `Controllers/Orders.php`, `Views/orders/{index,show}.php` · `Commands/AdvanceOrder.php`(개발용) · `legacy/public/mypage.php`(주문 요약·적립금 잔액·링크) · 테스트 · 스크립트 단계 추가

- [ ] **Step 1:** 실패하는 테스트 (적립금 섞인 주문의 부분 취소 금액, 모든 줄 취소 = 처음 금액과 같음, 배송중은 취소 불가, 구매 확정 1% 버림, 남의 주문 404, 결제 부분 취소 기록)
- [ ] **Step 2:** 구현 → 통과 → 화면(`frontend-design`) → 브라우저 확인(주문 → 한 줄 취소 → `orders:advance` → 구매 확정 → 적립금 증가)
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 주문 내역·부분 취소·구매 확정`)

**작업 중 추가 (2026-12-03 사용자 요청, 같은 PR):** 적립금 내역 화면 `legacy/public/points.php`(설계 6.1 마이페이지 "적립금 내역", 이 계획서에서 빠져 있던 것) · 소멸 30일 전 안내 메일(새 정책, 설계 7 반영): `point_entries.expiry_notified_at`, `Services/PointExpiryNotice.php`, `Services/Mail/{Mailer,FileMailer}`(보관함 `writable/mail/`, 시뮬레이션), `spark points:notify-expiring` · `check-checkout.sh` 23~25단계. 커밋 `feat: 적립금 내역과 소멸 예정 안내 메일`

**계획서와 다른 점:** `payment_cancels`에 `order_item_id`·`points_restored`·`points_forfeited`(취소 안내를 기록에서 읽으려고) · `orders:advance`는 주문 번호도 받음 · 두 탭 개선: `Checkout::approve`가 PG 승인 전에 "선점이 다른 주문에서 이미 결제됨"을 거절(Task 6 후속)

### Task 8: 상품 리뷰 (레거시)

**왜:** 설계 6.1 "구매 확정 고객만 작성, 사진 첨부". 2단계에서 옮겨 온 항목입니다(로드맵). 관리자 숨김·답변은 4단계.

**Files:** 마이그레이션 `reviews`(주문 상품 UNIQUE: 주문 상품 하나에 리뷰 하나, 별점 1~5, 내용, 숨김 여부), `review_photos` · `legacy/public/review_write.php`, `review_photo.php`, `product.php`(리뷰 목록·평균 별점) · 업로드 저장 폴더(웹 루트 밖, `www-data` 소유) · `check-legacy-shop.sh` 단계 추가

**업로드 규칙:** jpg·png·webp만, 실제 내용 검사(`finfo` MIME + 이미지로 열리는지), 1장 5MB·최대 3장, 파일 이름은 무작위로 새로 짓기, 내려줄 때 `Content-Type` 고정·`X-Content-Type-Options: nosniff`

- [ ] **Step 1:** 화면 계획(`frontend-design`) → 실패하는 검증 단계 추가 (리뷰 포인트 7·8)
- [ ] **Step 2:** 구현 → 스크립트 통과 → 브라우저 확인(구매 확정한 상품에 사진 리뷰)
- [ ] **Step 3:** 작업 보고 → 커밋·PR (`feat: 레거시 상품 리뷰`)

**계획서와 다른 점 (2026-12-03 승인):** 검증 단계는 `check-checkout.sh` 26~33단계(리뷰에는 구매 확정한 상품이 필요해서 그 흐름이 있는 스크립트에) · 이미지 검사는 `finfo` + `getimagesize()`(PHP 컨테이너에 GD가 없어 재인코딩 안 함, 대신 웹 루트 밖 저장 + 형식 고정 + nosniff + CSP) · 업로드 한도 PHP `upload_max_filesize 5M`·`post_max_size 16M`, nginx `client_max_body_size 16m` · 저장 폴더 `legacy/storage/review-photos/`(git 제외, `www-data` 소유로 만들어 둠) · CI4 주문 상세에 "리뷰 쓰기"/"리뷰를 썼습니다" · 하지 않음: 리뷰 수정·삭제, 리뷰 적립금, 목록 쪽 나누기(최근 20건), 평균 별점 미리 저장

---

## 3단계 완료 체크 (2026-12-03 `main` `e2b2e95`에서 확인)

- [x] 장바구니 → 주문서 → 모의 결제(승인·실패) → 주문 내역 → 부분 취소 → 구매 확정 → 적립금 → 리뷰가 브라우저에서 동작 (데모 회원 주문 BM20261203-8C84AD로 Task마다 확인)
- [x] `vendor/bin/phpunit` 전체 통과: 135개
- [x] `check-checkout.sh` 33단계, `check-legacy-shop.sh` 56단계, `check-shared-login.sh` 13단계 → `ALL CHECKS PASSED`
- [x] 동시성 증명(재고 100 / 요청 1,000) 결과: `docs/results/2026-12-concurrency.md` (3회 모두 규칙 위반 0)
- [x] 리뷰 포인트 1~9가 테스트나 검증 스크립트로 확인됨
- [x] ADR 002(레거시↔CI4 경계) 작성됨
- [x] PR 8개 머지: #31·#33·#35·#37·#39·#41·#43·#45 (Task 7에 적립금 내역·소멸 예정 안내 메일 추가)
