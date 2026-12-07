# 005. 상품 스펙 저장: 항목 정의 표 + 종류별 값 표

- 상태: 채택 (5단계 Task 1, 2026-12-07, 이슈 #72)
- 관련 파일: `app-ci4/app/Database/Migrations/2026-12-07-100000_CreateProductSpecs.php`, `app-ci4/app/Services/ProductSpecs.php`,
  `app-ci4/app/Database/Seeds/SpecSeeder.php`(샘플 값, **시뮬레이션**), `app-ci4/tests/Services/{ProductSpecsTest,SpecSeederTest}.php`
- 검증: phpunit(스펙 14개 + 시더 2개), 아래 "EXPLAIN"

## 상황

CPU는 소켓·코어 수, 그래픽카드는 길이·소비전력, 케이스는 지원 폼팩터처럼 **카테고리마다 스펙 항목이 다르다.** 이 값으로 할 일:

1. 상품 목록 필터와 패싯 개수 (Task 6): "AM5 (6)", "길이 330mm 이하" → 6단계 성능 측정 대상
2. 같은 카테고리 상품 비교 (Task 7)
3. PC 견적 호환성 검사 (Task 8): CPU 소켓 = 보드 소켓, 그래픽카드 길이 ≤ 케이스 최대 길이 …
4. 관리자 입력 (Task 2): 틀린 값(오타, 다른 항목의 선택지)을 막아야 1~3이 맞게 동작한다

## 검토한 방법

| | 방법 | 패싯·필터 쿼리 | 값 검사 | 카테고리 추가 | 호환성 규칙과 연결 | 오타 |
|---|---|---|---|---|---|---|
| A | **항목 정의 표 + 값 표** (종류를 정해 둔 EAV) | 선택지 번호로 GROUP BY 한 번, 숫자는 인덱스 범위 검색 | 정의 표를 보고 서비스가 검사 + 외래 키 | 시더에 줄만 추가 | 규칙이 항목 코드(`cpu.socket`)를 가리킴 | 선택지를 번호로 가리켜 생기지 않음 |
| B | `products.specs` JSON 칸 + 다중 값 인덱스 | 패싯은 `JSON_TABLE` 펼친 뒤 GROUP BY, 숫자 범위는 생성 칼럼이 항목마다 필요 | 서비스만 검사 (DB는 모양을 모름) | 숫자 항목마다 생성 칼럼·인덱스 추가 | JSON 경로를 가리킴 | 글자로 저장돼 "DDR5"/"ddr5"가 섞일 수 있음 |
| C | 카테고리별 표 (`cpu_specs`, `gpu_specs` …) | 칼럼마다 인덱스, 가장 단순 | 칼럼 타입이 검사 | 카테고리마다 마이그레이션 + 코드 | 표·칼럼 이름을 가리킴 | ENUM이면 막히지만 바꾸려면 ALTER |

## 결정

**A**를 쓴다. 표 4개:

- `spec_attributes`: 카테고리별 항목. `code` 유일(예 `gpu.length`), 종류 `option`/`number`, 단위, 여러 값 여부, 필터 여부, 숫자 필터 구간(JSON), 순서
- `spec_options`: 선택지(AM5, DDR5 …). 항목 + 이름 유일
- `product_spec_options`: 상품이 고른 선택지. 기본 키 (상품, 선택지), 여러 값 항목(케이스 지원 폼팩터)은 줄이 여러 개
- `product_spec_numbers`: 상품의 숫자 값. 기본 키 (상품, 항목) = 항목당 숫자 하나

항목 정의는 마이그레이션·시더로만 만든다. 관리자는 값만 입력한다(규칙 종류는 코드, 값은 관리자: 설계 13-12와 같은 원칙).

### 계획서와 다른 점: 값 표를 둘로 나눔

계획서는 값 표를 하나(`product_specs`: 선택지 번호 NULL, 숫자 NULL)로 적었다. 만들면서 나눴다.

- 한 표면 두 칸 중 하나가 늘 NULL이다. MySQL 유일 조건은 NULL이 든 줄끼리 겹친다고 보지 않으므로
  "상품 + 항목마다 숫자 하나"를 DB가 지킬 수 없다(코드가 실수하면 길이가 두 개인 그래픽카드가 생긴다).
- 나누면 기본 키만으로 지켜지고, 각 표의 인덱스가 짧아진다.
- 선택지 표에는 복합 외래 키 (option_id, attribute_id) → spec_options(id, attribute_id)를 걸었다.
  "소켓" 항목에 "DDR5" 선택지를 적는 실수를 서비스뿐 아니라 DB도 막는다(테스트 `testDatabaseRefusesAnOptionStoredUnderAnotherAttribute`).

### 숫자는 정수

지금 항목(W, mm, GB, 개)에 소수가 없다. 0 ~ 1,000,000 정수만 받고, 소수가 필요한 항목이 생기면 그때 칸을 바꾼다.

## EXPLAIN (개발 DB, 샘플 39개 상품)

| 쿼리 | 쓰는 인덱스 | 비고 |
|---|---|---|
| 그래픽카드 길이 ≤ 330 (`product_spec_numbers` + 항목 코드) | `attribute_id_value_product_id` (range) | Using index: 표 본문을 읽지 않음 |
| CPU 소켓 패싯 (`GROUP BY option_id`) | `attribute_id_option_id_product_id` (ref) | Using index |

상품 수가 적어 실제 시간은 의미가 없다. 대용량 측정은 6단계에서 한다.

## 감수한 것

- **조회 쿼리가 길다**: 상품 하나의 스펙을 보려면 표 두 개를 읽어 항목 표와 이어야 한다. `ProductSpecs::of()` 한 곳에 모았다.
- **항목 순서·이름 변경은 개발자 일**: 관리자 화면에서 항목을 만들거나 지울 수 없다. 호환성 규칙이 코드를 가리키기 때문.
- **샘플 값은 시뮬레이션**: 실제 제품 사양과 다를 수 있다. 호환성 확인용 조합(DDR4 메모리 + DDR5 보드, 307mm 그래픽카드 + 300mm 케이스 등)을 일부러 넣었다.

## 되돌리기

`php spark migrate:rollback`(이 마이그레이션 묶음)으로 표 4개를 지운다. 상품 표는 바뀌지 않는다.
