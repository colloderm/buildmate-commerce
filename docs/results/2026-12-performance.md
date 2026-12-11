# 6단계 성능 측정 기록

측정 환경: 측정 문 http://127.0.0.1:8082 (운영 모드, 측정 DB `buildmate_perf` = 시드 20261209, 주문 100만·주문 상품 165만·이벤트 912만·적립금 줄 210만, README "성능 측정 데이터"),
Ryzen 5 5600X·메모리 32GB·Docker Desktop(WSL2)·MySQL 8.4 버퍼 풀 기본 128MB.
방법: `scripts/measure-perf.sh` — 주소마다 첫 요청 1번 버리고 5번 재서 중앙값(괄호는 최소~최대). curl이 잰 전체 응답 시간(PHP·DB·nginx 포함).
기간 표기: 7일 = 12-03~12-09, 30일 = 11-10~12-09(일), 1년 = 주 단위, 2년 = 월 단위.

## 한눈에 보기 (6단계 끝, 2026-12-11)

같은 측정 DB에서 고치기 전과 고친 뒤를 잰 값입니다. 자세한 조건·방법·결과 비교는 아래 Task별 구역에, 전후 실행 계획은 맨 아래 부록에 있습니다.

| 화면·API | 고치기 전 | 고친 뒤 | 무엇을 바꿨나 | Task |
|---|---|---|---|---|
| 통계 API 퍼널 30일 | 47.07초 | **0.08초** | 인덱스 → 일별 집계 표 | 3 |
| 통계 API 매출 30일 / 2년 | 2.72초 / 4.36초(인덱스 뒤) | **0.08초 / 0.08초** | 인덱스 → 일별 집계 표 | 3 |
| 통계 API 견적 전환 30일 | 4.21초 | **0.08초** | 인덱스 → 일별 집계 표 | 3 |
| 관리자 첫 화면 `/admin` (대시보드) | 1.23초 | **0.15초** | 상태 인덱스, 재고 인덱스, 같은 날 한 번만 읽기 | 3·4 |
| 관리자 주문 30일 1쪽 / 마지막 쪽 | 1.64초 / 3.31초 | **0.09초 / 0.09초** | 기간 인덱스, 번호 먼저 찾기 | 5 |
| 관리자 주문 1년 + 구매확정 | 4.07초 | **0.64초** | 주문 상품 표에서 시작 + 인덱스 | 5 |
| 관리자 주문 1년 + 상품명 RTX | 6.99초 | **0.64초** | 주문 상품 표에서 시작 + 인덱스 | 5 |
| 관리자 주문 30일 화면 크기 | 154KB | **44KB** | 페이지 번호를 10개씩 | 페이지 번호 |
| 상품 검색 "시뮬레이션" + 가격순 500쪽 | 0.28~0.31초 | **0.15~0.18초** | 덮는 인덱스 `listing`, 번호 먼저 | 6 |
| 상품 목록 메인보드 + 메모리 종류 필터 | 0.23~0.24초 | **0.14초** | 필터 개수를 한 번 읽어 PHP에서 셈 | 6 |
| PC 견적 빈 화면 | 0.73초 · 7,382KB | **0.09초 · 12KB** | 칸마다 4만 8천 개 선택 상자 → 고르기 목록 20개씩 | 7 |
| 관리자 호환성 규칙 | 1.12초 | **0.12초** | 견적 200개를 한 번에 읽고 계산만 | 7 |
| 관리자 리뷰 10만 건 1,500쪽 | 0.69초 | **0.10초** | 번호 먼저 찾기 | 7 |

**마지막 확인 (2026-12-11, 오늘 데이터 14시까지 넣은 상태, 5~9번 중앙값):** 대시보드 30일 0.21초·1년(월) 0.32초·2년(월) 0.27초,
통계 API 30일 0.12~0.14초, 관리자 주문 30일 0.11초·1년 + 상품명 0.67초·1년 + 구매확정 0.54초, 상품 목록 0.13~0.16초,
PC 견적 0.10초, 규칙 0.15초, 리뷰 1,500쪽 0.12초. 위 표의 고친 뒤 값과 같은 수준이다.

**목표를 넘은 채 둔 것**
- 관리자 주문 1년 + 상품명 + 상태 1.3초, 모든 회원이 걸리는 이메일 검색 0.76초 (Task 5)
- 대시보드에서 오늘을 원본에서 계산하는 시간: 바쁜 하루 끝에는 0.42초(Task 4), 오늘 데이터가 있는 1년 화면 0.32초. 줄여야 하면 오늘 값을 1분쯤 캐시
- 검색은 이름 중간 글자 일치라 상품 수에 비례해 느려진다 (사용자 결정으로 유지, Task 6)

**읽을 때 주의 (2026-12-10 바로잡음)**
- Task 3 표의 ① 칸은 5번 중앙값이 아니라 데우기 뒤 **한 번** 잰 값이고, ①·②의 30일은 11-09~12-08이다(③은 11-10~12-09). 차이가 10배 안팎이라 결론은 같지만 소수점까지 비교할 값은 아니다
- 측정 데이터는 2026-12-08까지, 이벤트는 그 앞 90일 치만 있다. 그래서 퍼널·견적의 1년·2년은 이벤트 90일 치를 읽은 시간이고, "오늘"이 든 기간은 오늘 데이터가 **없는** 상태로 잰 값이다(바쁜 오늘은 아래 Task 4에서 따로 잼)

## Task 3: 운영 통계 API (`/admin/api/stats/*`) — 목표 30일 0.3초 이내

| API | ① 인덱스 전 30일 | ② 인덱스 후 30일 | ② 1년 | ② 2년 | ③ 집계 표 30일 | ③ 1년 | ③ 2년 |
|---|---|---|---|---|---|---|---|
| 매출 sales | 2.72초 | 0.35초 | 1.96초 | 4.36초 | **0.08초** | 0.07초 | 0.08초 |
| 주문 상태 orders | 2.72초 | 0.40초 | 1.67초 | 2.81초 | **0.12초** | 0.12초 | 0.12초 |
| 퍼널 funnel | 47.07초 | 9.41초 | (안 잼) | — | **0.08초** | 0.07초 | 0.07초 |
| 견적 builds | 4.21초 | 1.79초 | 5.63초 | 6.01초 | **0.08초** | 0.10초 | 0.12초 |
| 특가 deals | 0.12초 | 0.08초 | 0.08초 | 0.10초 | 0.07초 | 0.08초 | 0.07초 |
| 적립금 points | 1.25초 | 0.38초 | (기간 무관) | | **0.07초** (10분 캐시) | | |
| 관리자 첫 화면 /admin | 1.23초 | **0.16초** | | | 0.13초 | | |

7일(오늘 포함, 단 오늘 데이터는 없음): 매출 0.12초, 주문 0.17초, 퍼널 0.09초, 견적 0.09초.

### ① → ② 인덱스 (마이그레이션 `AddStatsIndexes`, 모두 덮는 인덱스 = 표 본문을 안 읽음)
- `payments (status, approved_at, order_id)`: 결제 100만 줄 전체 읽기(type ALL) → 기간 범위만
- `order_items (order_id, status, line_total)`: 주문마다 표 본문 읽기 → 인덱스만. 외래 키용 자동 인덱스는 MySQL이 스스로 지움
- `order_items (status)`: 관리자 첫 화면 "배송 대기" 수 1.23초 → 0.16초
- `events (type, created_at, visitor_id)`: 퍼널 47초 → 9.4초 (900만 줄 본문 읽기 → 인덱스 범위 310만 줄)
- `events (visitor_id, type, created_at)`: 견적 전환의 "방문자의 7일 안 결제" 찾기 4.5초 → 1.8초. EventLog 중복 줄이기도 이 인덱스를 씀
- `point_entries (type, expires_at, remaining)`: 1.25초 → 0.38초

**한계:** 최근 30일에 상품 조회가 276만 건. 퍼널은 "같은 방문자는 1명"이라 인덱스만 읽어도 310만 줄의 중복 제거에 8.6초(`EXPLAIN ANALYZE`).
매출·주문은 1~2년이면 결제 20만~100만 줄을 매번 다시 더함 → 인덱스로는 목표를 못 맞춤.

### ② → ③ 일별 집계 표 (사용자 결정 2026-12-09)
- `stats_daily (day, metric, value, computed_at)`: 지난 날의 매출·주문 수·결제일별 상품 상태·퍼널 단계별 방문자·견적 저장/전환을 날마다 한 줄씩
- `spark stats:rollup`: 처음 2년 치 46.7초, 다음부터 하루 한 번 3.8초(빠진 날 + 견적 전환 7일 창이 열린 최근 8일 + 지난 집계 뒤 상태가 바뀐 주문의 결제일)
- 화면은 집계 표 + 집계 안 된 날(오늘)만 원본에서 계산. 응답에 `rolled_at`(집계 기준 시각)
- **정의가 바뀐 것:** 퍼널·견적 전환은 "기간 중 순 방문자"가 아니라 "날마다 방문자 수의 합"(같은 사람이 이틀 오면 2)
- 지난 날의 취소·상태 변경은 다음 집계 때 반영(하루 늦을 수 있음). 적립금 합계는 10분 캐시(키에 DB 이름)
- 집계 직후 첫 몇 번은 버퍼 풀이 식어 견적 1년이 1.1초까지 튐 → 다시 9번 재면 0.10초. 문제 조합 쿼리 자체는 24~88ms

## Task 4: 대시보드 화면 (`/admin`) — 목표 30일·2년 0.3초 이내

2026-12-10, 첫 요청을 버리고 9번의 중앙값(괄호는 최소~최대). 화면 하나에 매출·오늘·주문 상태·퍼널·견적·문제 조합·특가·적립금과 할 일 3개가 모두 들어 있다.

| 주소 | 인덱스 전 | `products (status, stock)` 뒤 |
|---|---|---|
| 최근 30일(일) | 0.231초 (0.216~0.377) | **0.146초** (0.142~0.198) |
| 1년(주) | 0.296초 (0.287~0.379) | **0.176초** (0.159~0.196) |
| 2년(월) | 0.242초 (0.223~0.326, 5번) | **0.183초** (0.164~0.243) |

- 가장 느린 쿼리는 새 통계가 아니라 4단계부터 있던 "재고 5개 이하" 세기였다: 판매 중 상품 48,520줄을 다 읽어 75ms → 인덱스 범위만
- 쇼핑몰·관리자 상품 목록은 새 인덱스 뒤에도 느려지지 않음(그래픽카드 0.181 → 0.178초, 낮은 가격순 0.224 → 0.162초, 관리자 상품 0.113 → 0.093초)
- 한 화면이 같은 날을 여러 번 읽지 않게 `Stats`가 요청 동안 읽은 날을 기억한다(특히 원본에서 계산하는 오늘은 한 번만)
- 다음으로 큰 것은 "지금 전체" 상태별 수 67ms: 이미 인덱스만 읽고, 측정 데이터에 처리 중인 줄이 10만 개라서 드는 시간

### 바쁜 "오늘"을 바로 계산할 때 — 목표를 넘음
측정 DB의 12-08(주문 1,853건, 상품을 본 방문자 78,642명) 집계를 잠시 빼고 11-09~12-08을 열어, 하루가 거의 끝난 바쁜 오늘을 흉내 냈다(끝나고 다시 집계, 값이 같은 것 확인).

| | 집계돼 있음 | 하루 치를 바로 계산 |
|---|---|---|
| 화면 `/admin` | 0.185초 | **0.416초** (0.379~0.524) |
| API sales | 0.087초 | 0.315초 |
| API funnel | 0.087초 | 0.309초 |

- 늘어난 시간은 거의 다 퍼널의 "같은 방문자는 1명" 중복 제거(이벤트 약 11만 줄, 0.3초). 매출·주문 상태는 각 7~8ms
- 해 본 것: 먼저 `DISTINCT`로 줄인 뒤 세기 → 0.7~0.8초로 더 느림. 단계마다 쿼리를 나누기 → 0.21초, 화면은 여전히 0.3초를 넘어 넣지 않음
- 하루 방문자 8만 명의 늦은 밤에만 드는 시간이라 그대로 둔다. 줄여야 하면 오늘 값을 1분쯤 캐시하는 방법이 있다(오늘 숫자가 그만큼 늦게 보임)

### 집계 명령 고침
- 일부 날만 다시 집계(`--from --to`)한 뒤의 정기 집계가, 그 전에 다른 날에 생긴 취소를 놓치던 것 → 날마다 자기 집계 시각과 비교. 범위에 오늘이 있어도 오늘은 집계하지 않음
- 고친 뒤 정기 집계 3.1초(8일)

## Task 5: 관리자 주문 목록 (`/admin/orders`) — 목표 30일 0.3초, 1년 + 상태·상품명 1초 이내

2026-12-10. 30일 = 11-09~12-08(53,106건), 1년 = 2025-12-09~2026-12-08(575,119건).
"고친 뒤"는 5번의 중앙값(최소~최대). "고치기 전"은 3번의 중앙값이고, * 는 한 번만 잰 값이다.

| 검색 | 고치기 전 | 고친 뒤 |
|---|---|---|
| 30일 1쪽 / 100쪽 | 1.64 / 1.52초 | **0.09 / 0.10초** |
| 30일 마지막 쪽(1,063) | 3.31초* | **0.09초** |
| 1년 1쪽 | 2.86초 | **0.17초** (0.16~0.23) |
| 1년 5,000쪽 / 마지막 쪽(11,503) | 3.11 / 4.16초* | **0.23 / 0.19초** |
| 1년 + 배송 대기 | 0.14초 | 0.11초 |
| 1년 + 취소 | 3.81초 | **0.11초** |
| 1년 + 구매확정 1쪽 / 5,000쪽 | 4.07 / 4.62초* | **0.64 / 0.78초** |
| 30일 + 상품명 RTX | 2.93초 | **0.15초** |
| 1년 + 상품명 RTX | 6.99초 | **0.64초** (0.52~1.33) |
| 1년 + 주문번호 앞부분 | 0.08초 | 0.11초 |
| 1년 + 상품명 SSD + 취소 | 4.67초* | 1.28초 |
| 1년 + 이메일 `perf-`(회원 10만 명 전부) | 1.71초* | 0.48초 |
| 엑셀 30일 53,106줄 | 6.4초* | 4.7초* |

**결과가 같은지:** 주소 22개의 건수·주문번호 순서·표 HTML과 엑셀 시트 내용을 고치기 전에 저장해 두고 비교 → 모두 같음.

### 고친 것 (마이그레이션 `AddOrderSearchIndexes`, `Admin\Orders::search`)
1. `orders (created_at)`: 30일만 봐도 100만 건을 다 읽던 것 → 기간만. 건수 쿼리 1.0초 → 0.02초(30일), 2.3초 → 0.15~0.24초(1년)
2. 건수를 셀 때 회원 표는 이메일로 찾을 때만 읽는다
3. 주문 번호 50개를 인덱스에서 먼저 찾고 그 50건만 본문을 읽는다 → 뒤쪽 쪽도 비슷하게 빠름. 한 쪽이 덜 찼으면 건수를 따로 세지 않는다
4. 상태·상품명 검색은 주문이 아니라 주문 상품 표에서 시작한다(주문 상품의 시각 = 주문 시각, 테스트로 지킴)
   - `order_items (status, created_at, order_id)`: 1년 + 구매확정 건수 4.9초 → 0.4~0.7초. `(status)` 인덱스를 대신함
   - `order_items (created_at, order_id, product_name)`: 1년 + 상품명 1.1초 → 0.4초
5. `orders (member_id, created_at)`: 회원이 많이 걸리는 이메일 검색에서 실행 계획에 따라 2초 또는 **194초**(회원마다 주문 본문을 읽음)이던 것 → 0.4초. 외래 키 인덱스를 대신함

인덱스는 합쳐서 약 163MB 늘었다(새로 242MB, 대신한 것 79MB). 가장 큰 것은 상품명 인덱스 124MB. 주문 저장이 얼마나 느려지는지는 재지 않았다.

### 해 보고 버린 것
- 상품명 인덱스를 이름 먼저 `(product_name, …)`로: 크기는 같은데 30일도 0.4초(기간을 좁혀도 이름을 다 훑음)
- 목록과 건수를 한 번에(`COUNT(*) OVER ()`): 많이 걸리는 낱말에서 3.2초(따로 하면 0.49초)
- "10,000건 이상"으로 건수 자르기: 3.9초로 빨라지지 않았고, 정확한 건수를 유지하기로 함(사용자 결정)

### 아직 목표를 넘는 것
- 1년 + 상품명 + 상태 1.3초. 거의 모든 상품에 있는 낱말("시뮬") + 구매확정이면 2.4초
- 30일이라도 **모든 회원이 걸리는** 이메일(`perf-`)은 0.76초, 거기에 상품명·상태까지 더하면 1.5초. 회원 1만 명이 걸리는 `perf-01`은 1년도 0.21초

### 대시보드 1년·2년을 월별로 (사용자 요청)
1년은 이번 달까지 12개월, 2년은 24개월을 매달 말일까지 합쳐 보여 주고, 막대를 누르면 그 달을 하루씩 본다. 15번 중앙값: 30일 0.14초, 1년 0.17~0.20초, 2년 0.18초.
무거운 주문 검색을 잇달아 잰 직후에는 1년이 1.3초까지 튀었다(버퍼 풀 128MB에서 이벤트가 밀려남) → 다시 재면 위 값.

## Task 6: 상품 목록·스펙 필터·검색 (`/products`) — 목표 0.2초 이내

2026-12-10. 상품 50,039개(판매 중 48,520개, 카테고리마다 약 7천 개). 옛 상태(코드 + 인덱스)와 새 상태를 **번갈아 두 번씩** 쟀다(5번의 중앙값 둘).
거의 빈 화면(`/compare`)이 0.10~0.12초라 줄일 수 있는 것은 그 위의 시간이다.

| 화면 | 고치기 전 | 고친 뒤 |
|---|---|---|
| 전체 상품 2,000쪽 | 0.19 / 0.20초 | **0.12 / 0.14초** |
| 전체 상품 낮은 가격순 / 이름순 | 0.23~0.24 / 0.24~0.25초 | **0.13 / 0.14초** |
| 검색 `RTX`(4개) / 없는 낱말 | 0.22~0.24 / 0.22초 | **0.13~0.14 / 0.12~0.13초** |
| 검색 "시뮬레이션"(거의 전부) + 가격순 500쪽 | 0.28~0.31초 | **0.15~0.18초** |
| 그래픽카드, 필터 없음 | 0.16초 | 0.12~0.15초 |
| 그래픽카드 + 칩셋 1개 | 0.14~0.16초 | 0.13~0.14초 |
| 그래픽카드 + 길이 300 이하 | 0.19~0.21초 | **0.14초** |
| 그래픽카드 + 없는 낱말 | 0.22~0.25초 | **0.12초** |
| 메인보드 + 메모리 종류 | 0.23~0.24초 | **0.14초** |
| CPU + 메모리 종류 + 코어 수 | 0.23~0.25초 | **0.15~0.17초** |

잰 43개 주소가 모두 목표 안이다. 딱 한 번 넘은 것은 `q=RTX&page=2`로, 한 회차 0.202초(다른 회차 0.137초).

**결과가 같은지:** 43개 주소의 상품 순서와 화면 본문(건수·필터 개수 포함)을 고치기 전에 저장해 두고 비교 → 모두 같음. 이관 비교 2개도 차이 0.

### 고친 것 (마이그레이션 `AddProductListingIndex`, `Services\ProductSearch`)
1. 번호 20개를 인덱스에서 먼저 찾고 그 20개만 본문을 읽는다. 2,000쪽의 목록 쿼리 112 → 11ms. 한 쪽이 덜 찼으면 건수를 따로 세지 않는다
2. 인덱스 `listing (status, category_id, created_at, price, brand, name)`: 검색·정렬에 쓰는 칸이 다 들어 있어 본문을 안 읽는다.
   MySQL이 스스로는 잘 고르지 않아 쿼리에서 지정한다(`/*+ INDEX(p listing) */`). 검색 건수 83 → 22ms, 가격순 99 → 17ms, 이름순 98 → 32ms, 그래픽카드에서 없는 낱말 87 → 4ms
3. 필터 옆 개수: 항목마다 쿼리 1번(조건을 매번 다시 찾음) → "값마다 상품 번호 목록"을 한 번 읽어 PHP에서 겹치는 번호를 센다. 12가지 경우 32~90 → 14~19ms

새 인덱스는 5.5MB이고 앞 세 칸이 같은 원래 인덱스를 대신한다. 1,000줄 엑셀 등록은 0.72 → 0.61초로 느려지지 않았다(5번 중앙값, 측정 DB에서 등록하고 되돌림).

### 해 보고 버린 것
- 조건이 같은 항목끼리만 한 쿼리로 묶기(처음 계획): 그래픽카드 두 항목이 25 → 19ms뿐
- 인덱스를 지정하지 않기: 앞 칸(status)이 같은 작은 인덱스를 골라 본문을 4만 8천 번 읽음(검색 건수 52~81ms)
- `(status, created_at)`에도 같은 칸 붙이기: MySQL이 이번에는 재고 인덱스를 골라 더 느려짐
- 값을 한 줄씩 읽어 PHP에서 세기: 16~25ms. 번호를 JSON 목록으로 묶어 받는 쪽이 12가지 모두 더 빠름

### 남은 한계
- 검색은 이름 중간 글자 일치라 상품 수에 비례해 느려진다(사용자 결정으로 유지). 상품이 수십만 개가 되면 전문 검색 인덱스로
- 필터 개수는 카테고리의 값을 모두 읽는다. 한 카테고리가 수만 개가 되면 미리 세어 두는 표로
- 측정용 상품 이름은 "메인보드 시뮬레이션 모델 050000"처럼 단순하다. 실제 이름에서는 검색 시간이 다를 수 있다

## Task 7: 기존 화면 성능 점검 — 목표 견적·규칙 화면 0.2초, 견적 화면 100KB 이내

2026-12-10. 측정 문 8082에서 쇼핑몰·관리자 화면 33개를 재고 느린 곳을 고쳤다. 고치기 전은 5번, 고친 뒤는 9번(리뷰 검색·답변 없음은 5번)의 중앙값.

| 화면 | 고치기 전 | 고친 뒤 |
|---|---|---|
| PC 견적, 빈 화면 | 0.73초 · 7,382KB | **0.09초 · 12KB** |
| PC 견적, 문제가 있는 견적(대체 부품 추천) | 0.86초 · 7,385KB | **0.14초 · 17KB** |
| PC 견적, 부품 7개 | 0.68초 · 7,385KB | **0.09초 · 18KB** |
| PC 견적, 고르기 목록을 연 화면(새로 생김) | - | 0.16~0.17초 · 22~34KB |
| 견적 검사 API | 0.30초 | **0.11초** |
| 관리자 호환성 규칙 | 1.12초 | **0.12초** |
| 관리자 리뷰(10만 건) 첫 쪽 / 1,500쪽 | 0.40 / 0.69초 | **0.10 / 0.10초** |
| 관리자 리뷰 검색 `RTX` / 답변 없음 | 0.32 / 0.31초 | **0.11 / 0.10초** |

나머지 화면은 고친 뒤 측정에서 0.01~0.18초이고, 관리자 상품 목록의 1,000쪽만 0.21초(고치기 전 0.17초, 이 쿼리는 안 바꿈 = 흔들림)다.

**결과가 같은지:** 견적 150개(문제 있는 것 106개, 추천 139칸)의 검사 API 응답, 규칙 화면, 리뷰 목록 98개 주소를 고치기 전에 저장해 두고 비교 → 같음(규칙 화면의 CSS 버전 번호만 다름).

### 고친 것
1. **견적 부품 고르기:** 칸마다 판매 중 상품을 모두 선택 상자에 넣던 것(약 4만 8천 개) → 고르기를 누른 칸만 20개씩. 상품 목록과 같은 `ProductSearch`라 Task 6의 인덱스를 그대로 쓴다
2. **대체 부품 추천:** 후보 수천 개를 하나씩 검사 → 규칙이 보는 스펙 값이 같은 부품은 한 번만 검사하고, 가격이 가까운 순서로 3개가 차면 멈춤
3. **규칙 화면의 "걸린 견적":** 견적 200개를 하나씩 검사(쿼리 약 3,000번) → 상품·스펙·규칙을 한 번에 읽고 계산만 200번
4. **관리자 리뷰 목록:** 상품·회원을 붙인 채 세고 건너뛰던 것 → 리뷰 번호 50개를 먼저 찾고 그 50개만 붙임. 새 인덱스 없음
5. **아주 큰 쪽 번호:** `?page=99999999999999999999`가 관리자 목록 7곳에서, `?page=9223372036854775807`이 상품 목록에서 500이었다 → 빈 목록(200)

### 쿼리만 확인하고 고치지 않은 것
- 특가: 1만 건을 넣었다가 되돌리며 확인. 진행 중 특가 찾기 2.8ms, 관리자 목록 4ms(표 전체를 읽지만 작다)
- 로그인 회원 화면(마이페이지·적립금·주문 내역·장바구니·저장 견적): 주문 36건, 적립금 줄 105개, 저장 견적 7개인 회원으로 쿼리마다 0.4~40ms. 로그인한 화면 전체 시간은 재지 않았다

## Task 8: 오늘 데이터 명령 (`spark perf:today`)

`perf:generate`는 어제까지만 만들어 대시보드의 "오늘"이 비어 보였다. `perf:today`는 오늘 0시 ~ 지금의 주문·결제·이벤트를 더한다.
- 주문 수 = 최근 7일 하루 평균, 시간대 가중치는 생성기와 같음. 그날 시각표는 시드 + 날짜로 고정이고 이미 넣은 주문 뒤의 것만 넣는다(두 번 돌려도 한 번 돌린 것과 같음, 테스트로 확인)
- 2026-12-11 14:10에 측정 DB에 실행: 주문 427건(결제 승인 419·실패 8), 주문 상품 677줄, 이벤트 24,440줄, 31.8초(회원 10만 명 읽기 포함). 바로 다시 실행 → "더할 주문 없음" 0.7초
- 측정 DB에는 12-09·12-10 데이터가 없어(생성 기준일이 12-09) 그 이틀이 "최근 7일"에서 0으로 세어졌다. 매일 생성하는 배포 사이트에서는 생기지 않는다
- 단순하게 둔 것: 오늘 주문은 적립금을 쓰지 않고, 재고를 줄이지 않고, 저장 견적이 없고, 상태는 넣는 순간 기준

## 측정 데이터 정리 (2026-12-11, 사용자 지시)

측정이 끝나 측정 DB를 지웠다. 다시 만들려면 README "성능 측정 데이터"의 `perf:generate --seed 20261209 --until 2026-12-09`(약 2시간, 같은 데이터).
Task 7에서 따로 넣은 시뮬레이션 리뷰 10만 건은 생성기에 없어 다시 만들어지지 않는다.

| 지운 것 | 크기 |
|---|---|
| 측정 DB `buildmate_perf` (확인용 관리자 포함) | 3,609MB |
| MySQL 변경 기록(binlog) 16개 (`PURGE BINARY LOGS`, 새 파일 하나만 남김) | 약 1.9GB |
| 측정 중 끊긴 엑셀 내려받기의 빈 파일·조각 폴더, 측정용 임시 스크립트·비밀번호 파일 | 아주 작음 |

- MySQL 데이터 폴더 6.9GB → 245MB. 측정 문 8082는 이제 오류(500)를 낸다. 개발(8080)·시연·테스트 DB는 그대로
- Docker 디스크 파일(`docker_data.vhdx`, 14.3GB)은 저절로 줄지 않는다. 빈 공간은 Docker가 다시 쓴다. 파일까지 줄이려면 Docker를 끄고 따로 압축해야 해서 하지 않음

## 부록: 튜닝 전후 실행 계획 (`EXPLAIN`)

2026-12-11, 측정 DB를 지우기 전에 받았다. 표는 `EXPLAIN`의 칸 일부(table·type·key·rows·filtered·Extra).
`type ALL` = 표 전체 읽기, `range`/`ref` = 인덱스로 범위만, `Using index` = 표 본문을 안 읽고 인덱스만 읽음, `rows` = MySQL이 예상한 읽을 줄 수.

**"고치기 전"은 어떻게 봤나:** 새 인덱스는 `IGNORE INDEX`로 빼고, 옛 쿼리 모양(고치기 전 커밋의 코드)으로 봤다.
단 새 인덱스가 대신하며 지운 옛 인덱스(주문 상품·주문의 외래 키 인덱스, 상품의 `(status, category_id, created_at)`)는 다시 만들 수 없어,
고치기 전 계획에서 그 자리에 새 인덱스(`order_id_status_total`)나 다른 인덱스가 나온다. 시간은 위 Task별 표가 실제로 잰 값이다.

#### Task 5: 주문 목록 30일 건수

고치기 전
```sql
SELECT COUNT(*) FROM orders o IGNORE INDEX (created_at, member_created) JOIN members m ON m.id = o.member_id WHERE o.created_at >= '2026-11-09 00:00:00' AND o.created_at < '2026-12-09 00:00:00'
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| o | ALL | - | 984739 | 11.11 | Using where |
| m | eq_ref | PRIMARY | 1 | 100.00 | Using index |

고친 뒤
```sql
SELECT COUNT(*) FROM orders t WHERE t.created_at >= '2026-11-09 00:00:00' AND t.created_at < '2026-12-09 00:00:00'
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| t | range | created_at | 108606 | 100.00 | Using where; Using index |

#### Task 5: 주문 목록 1년 + 구매확정 건수

고치기 전
```sql
SELECT COUNT(*) FROM orders o IGNORE INDEX (created_at, member_created) JOIN members m ON m.id = o.member_id WHERE o.created_at >= '2025-12-09 00:00:00' AND o.created_at < '2026-12-09 00:00:00' AND o.id IN (SELECT order_id FROM order_items IGNORE INDEX (status_created_order, created_order_name) WHERE status IN ('confirmed'))
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| o | ALL | - | 984739 | 11.11 | Using where |
| m | eq_ref | PRIMARY | 1 | 100.00 | Using index |
| order_items | ref | order_id_status_total | 1 | 100.00 | Using index; FirstMatch(m) |

고친 뒤
```sql
SELECT COUNT(*) FROM (SELECT t.created_at, t.order_id FROM order_items t WHERE t.status IN ('confirmed') AND t.created_at >= '2025-12-09 00:00:00' AND t.created_at < '2026-12-09 00:00:00' GROUP BY t.created_at, t.order_id) x
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| <derived2> | ALL | - | 816148 | 100.00 | - |
| t | range | status_created_order | 816148 | 100.00 | Using where; Using index |

#### Task 5: 주문 목록 1년 + 상품명 RTX 건수

고치기 전
```sql
SELECT COUNT(*) FROM orders o IGNORE INDEX (created_at, member_created) JOIN members m ON m.id = o.member_id WHERE o.created_at >= '2025-12-09 00:00:00' AND o.created_at < '2026-12-09 00:00:00' AND o.id IN (SELECT order_id FROM order_items IGNORE INDEX (status_created_order, created_order_name) WHERE product_name LIKE '%RTX%' ESCAPE '!')
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| o | ALL | - | 984739 | 11.11 | Using where |
| m | eq_ref | PRIMARY | 1 | 100.00 | Using index |
| order_items | ref | order_id_status_total | 1 | 11.11 | Using where; FirstMatch(m) |

고친 뒤
```sql
SELECT COUNT(*) FROM (SELECT t.created_at, t.order_id FROM order_items t WHERE t.product_name LIKE '%RTX%' ESCAPE '!' AND t.created_at >= '2025-12-09 00:00:00' AND t.created_at < '2026-12-09 00:00:00' GROUP BY t.created_at, t.order_id) x
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| <derived2> | ALL | - | 90674 | 100.00 | - |
| t | range | created_order_name | 816148 | 11.11 | Using where; Using index |

#### Task 6: 상품 목록 그래픽카드 낮은 가격순 100쪽

고치기 전
```sql
SELECT p.id, p.name, p.brand, p.price, p.stock, c.slug FROM products p IGNORE INDEX (listing) JOIN categories c ON c.id = p.category_id WHERE p.status = 'on_sale' AND p.category_id = 4 ORDER BY p.price ASC, p.id ASC LIMIT 1980, 20
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| c | const | PRIMARY | 1 | 100.00 | Using filesort |
| p | ref | products_category_id_foreign | 7059 | 50.00 | Using where |

고친 뒤
```sql
SELECT /*+ INDEX(p listing) */ p.id FROM products p WHERE p.status = 'on_sale' AND p.category_id = 4 ORDER BY p.price ASC, p.id ASC LIMIT 1980, 20
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| p | ref | listing | 13412 | 100.00 | Using index; Using filesort |

#### Task 6: 상품 검색 RTX 건수

고치기 전
```sql
SELECT COUNT(*) FROM products p IGNORE INDEX (listing) JOIN categories c ON c.id = p.category_id WHERE p.status = 'on_sale' AND CONCAT(p.brand, ' ', p.name) LIKE '%RTX%' ESCAPE '!'
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| p | ref | status_stock | 24718 | 100.00 | Using where |
| c | eq_ref | PRIMARY | 1 | 100.00 | Using index |

고친 뒤
```sql
SELECT /*+ INDEX(p listing) */ COUNT(*) AS n FROM products p WHERE p.status = 'on_sale' AND CONCAT(p.brand, ' ', p.name) LIKE '%RTX%' ESCAPE '!'
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| p | ref | listing | 24718 | 100.00 | Using where; Using index |

#### Task 3: 퍼널 30일 (날마다 단계별 방문자)

고치기 전
```sql
SELECT DATE(created_at) AS day, type, COUNT(DISTINCT visitor_id) FROM events IGNORE INDEX (type_created_visitor, visitor_type_created) WHERE type IN ('product_view','cart_add','checkout_enter','payment_approved') AND created_at >= '2026-11-09 00:00:00' AND created_at < '2026-12-09 00:00:00' GROUP BY day, type
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| events | ALL | - | 8897312 | 4.44 | Using where; Using filesort |

고친 뒤
```sql
SELECT DATE(created_at) AS day, type, COUNT(DISTINCT visitor_id) FROM events WHERE type IN ('product_view','cart_add','checkout_enter','payment_approved') AND created_at >= '2026-11-09 00:00:00' AND created_at < '2026-12-09 00:00:00' GROUP BY day, type
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| events | range | type_created_visitor | 5149644 | 100.00 | Using where; Using index; Using filesort |

#### Task 3: 매출 30일 (날마다 결제 승인 합계)

고치기 전
```sql
SELECT DATE(p.approved_at) AS day, COUNT(DISTINCT p.order_id), SUM(i.line_total) FROM payments p IGNORE INDEX (status_approved_at) JOIN order_items i ON i.order_id = p.order_id WHERE p.status = 'approved' AND p.approved_at >= '2026-11-09 00:00:00' AND p.approved_at < '2026-12-09 00:00:00' GROUP BY day
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| p | ALL | - | 994716 | 11.11 | Using where; Using filesort |
| i | ref | order_id_status_total | 1 | 100.00 | Using index |

고친 뒤
```sql
SELECT DATE(p.approved_at) AS day, COUNT(DISTINCT p.order_id), SUM(i.line_total) FROM payments p JOIN order_items i ON i.order_id = p.order_id WHERE p.status = 'approved' AND p.approved_at >= '2026-11-09 00:00:00' AND p.approved_at < '2026-12-09 00:00:00' GROUP BY day
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| p | range | status_approved_at | 105626 | 100.00 | Using where; Using index; Using filesort |
| i | ref | order_id_status_total | 1 | 100.00 | Using index |

#### Task 3: 집계 표 읽기 (③, 2년)

고친 뒤
```sql
SELECT day, metric, value FROM stats_daily WHERE day >= '2024-12-09' AND day <= '2026-12-08'
```
| table | type | key | rows | filtered | Extra |
|---|---|---|---|---|---|
| stats_daily | range | PRIMARY | 2098 | 100.00 | Using where |
