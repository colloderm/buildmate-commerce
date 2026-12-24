# BuildMate Commerce
[![CI](https://github.com/colloderm/buildmate-commerce/actions/workflows/ci.yml/badge.svg)](https://github.com/colloderm/buildmate-commerce/actions/workflows/ci.yml)

PC 부품·IT·가전을 직접 판매하는 전문몰과 관리자 페이지입니다. 레거시 PHP 쇼핑몰을 서비스를 멈추지 않고 CodeIgniter 4로 옮겨 가는 과정을 함께 담은 PHP 백엔드 포트폴리오입니다.
상품·회원·주문·통계 데이터는 모두 **시뮬레이션**이고, 결제는 모의 결제라 실제 돈이 나가지 않습니다.

## 직접 써 보기

**시연 주소: https://buildmate.tail85461d.ts.net**  
운영 시간: 매일 오전 10시 ~ 오후 7시 (한국 시간). 매일 처음 상태로 돌아가니 가입·주문·리뷰를 마음껏 해 보셔도 됩니다.

| 체험 계정 | 이메일 / 비밀번호 | 할 수 있는 것 |
|---|---|---|
| 고객 | `demo@buildmate.local` / `demo1234!` | 견적 짜기, 장바구니, 모의 결제, 주문 취소, 리뷰 |
| 관리자 (조회 전용) | `trial-admin@buildmate.local` / `trial-admin-1234` ([관리자 로그인](https://buildmate.tail85461d.ts.net/admin/login)) | 대시보드와 모든 관리 화면 보기. 바꾸기·엑셀 다운로드는 막혀 있고 개인정보는 가려서 보입니다 |

먼저 볼 곳: [PC 견적](https://buildmate.tail85461d.ts.net/builder) · [그래픽카드 스펙 필터](https://buildmate.tail85461d.ts.net/products?category=gpu) · [특가 상품 상세](https://buildmate.tail85461d.ts.net/products/11)(가격 변동·스펙·Q&A) · 관리자 대시보드(`/admin`)

## 화면으로 보기

시연 주소는 제 PC가 켜져 있을 때만 열립니다. 닫혀 있을 때도 핵심 흐름을 볼 수 있게 화면을 이어 붙였습니다(모두 시뮬레이션 데이터).

**PC 견적 → 호환성 검사 → 바로 주문**: 소켓이 다른 메인보드를 고르면 문제를 짚고, 이 칸만 바꾸면 맞는 부품을 추천합니다. 저장하면 공유 주소가 생기고, 바로 주문하면 주문서에서 재고를 30분 잡아 둡니다.

![PC 견적에서 소켓 문제를 고치고 주문서까지 가는 흐름](docs/media/gif-builder.gif)

**스펙 필터 → 상품 비교**: 필터를 고를 때마다 다른 필터의 남는 상품 수가 바뀌고, 비교 화면은 값이 다른 줄에 "다름"을 표시합니다.

![그래픽카드 스펙 필터와 비교 화면](docs/media/gif-filter-compare.gif)

**관리자 대시보드**: 30일 일별 → 1년 월별 → 월 막대를 누르면 그 달 일별. 집계 표에서 읽어 1년도 0.1초 안팎입니다.

![관리자 대시보드에서 기간을 바꾸고 월별에서 일별로 들어가는 흐름](docs/media/gif-dashboard.gif)

**상품 상세: 가격 변동 → 스펙 → Q&A**: 최근 1년 실제 판매가(특가 포함)를 계단식 그래프와 지금·최저·최고로, 스펙은 주요(필터 항목)·상세 두 묶음으로, Q&A는 산 회원만 질문하고 비공개로 남길 수 있습니다.

![상품 상세의 가격 변동 그래프, 주요·상세 스펙, 상품 Q&A](docs/media/gif-product-detail.gif)

## 무엇이 다른가

1. **호환성을 검사하는 견적, 그대로 주문까지.** 부품 7칸을 고르면 규칙 5개(CPU 소켓, 메모리 규격, 파워 용량, 폼팩터, 그래픽카드 길이)로 바로 검사하고,
   맞지 않으면 그 칸에 넣을 수 있는 판매 중인 부품을 추천합니다. 견적은 저장·공유하고 한 번에 장바구니나 주문서로 보냅니다.
   규칙의 종류는 코드로 고정하고 값만 관리자 화면에서 고칩니다(범용 규칙 엔진을 만들지 않음).
2. **그 효과를 재는 대시보드.** 상품 조회 → 담기 → 주문서 → 결제 퍼널, 견적 → 주문 전환, 자주 나는 호환성 문제를 관리자 대시보드에서 봅니다(시뮬레이션 데이터, 1년·2년은 월별이고 막대를 누르면 그 달의 일별). 같은 숫자를 JSON으로 주는 `/admin/api/stats/*`도 있습니다.
   방문자는 쿠키 번호로만 구분하고 이 기록에 IP는 남기지 않습니다([결정 기록 007](docs/decisions/007-event-log.md)).
3. **주문이 몰려도 재고가 맞는 한정 특가.** 1인 1개, 주문서를 여는 순간 30분 재고 선점, 같은 사람이 두 탭에서 동시에 사도 한 번만 승인됩니다.
   실제 HTTP 요청 1,000개를 동시에 보내 확인했습니다(아래 숫자).
4. **서비스를 멈추지 않는 레거시 이관.** 상품 목록·상세·장바구니를 주소는 그대로 두고 레거시 PHP에서 CI4로 옮겼고, 옮기기 전후 화면 값을 비교해 차이 0줄을 확인했습니다. 이 비교는 PR마다 GitHub Actions가 다시 돌립니다.
   두 시스템은 세션 대신 공유 로그인 토큰 하나로 같은 회원을 알아봅니다([이관 기록](docs/migration.md), [결정 기록 001](docs/decisions/001-shared-login.md)·[006](docs/decisions/006-product-migration.md)).

그 밖에: 최근 30일 판매 수량으로 매긴 메인 베스트(하루 한 번 계산해 두어 주문이 늘어도 메인 속도가 같음), 찜하기(연타하거나 동시에 눌러도 한 줄), 스펙 필터와 조건마다 남는 상품 수(패싯 카운트, [결정 기록 005](docs/decisions/005-product-specs.md)), 같은 카테고리 4개까지 상품 비교(값이 다른 줄 표시), 주문 **상품** 단위 상태와 부분 취소, 원장 방식 적립금(먼저 적립된 것부터 사용, 취소 시 원래 만료일로 복구),
역할 3개(대표·운영·조회 전용)와 작업 로그가 있는 관리자, 상품 엑셀 일괄 등록과 주문 엑셀 다운로드, 사진 리뷰와 관리자 숨김·답변,
정가가 바뀔 때마다 같은 트랜잭션으로 남기는 가격 이력과 특가를 합친 상세 가격 그래프, 산 회원만 쓰는 상품 Q&A(비공개 가능, 관리자는 목록·검색 조건으로 보며 바로 답변), 카테고리마다 늘린 상세 스펙(주요·상세 두 묶음),
키보드·마우스를 담은 주변장치 카테고리(견적 칸은 없음), 회원 비밀번호 변경(바꾸면 다른 기기 로그인이 풀림), 이메일·접속 주소(IP) 두 기준의 로그인 시도 제한([결정 기록 003](docs/decisions/003-admin-auth.md)), 상세 리뷰·Q&A 쪽 번호, 마이페이지 내 질문과 처음 답변 때 안내 메일(시뮬레이션 파일 보관함).

## 숫자로 보기

**동시성** ([측정 기록](docs/results/2026-12-concurrency.md)): 재고 100개 특가에 회원 1,000명이 동시에 주문서를 열고 끝까지 결제(앞의 50명은 두 탭에서 동시에)
→ 3회 모두 재고를 잡은 사람 정확히 100명, 한 회원 최대 승인 1건, 남은 재고 + 잡는 중 + 팔림 = 100, **규칙 위반 0건**.
요청마다 여는 DB 연결을 3개에서 2개로 줄여, 이때 쓰는 최대 연결이 147개에서 100개가 됐습니다(MySQL 한도 151).

**성능** ([측정 기록](docs/results/2026-12-performance.md)): 주문 100만 건·이벤트 912만 건 시뮬레이션 측정 DB에서 느린 곳을 재고 고쳤습니다.

| 화면·API | 고치기 전 | 고친 뒤 | 무엇을 바꿨나 |
|---|---|---|---|
| 통계 API 퍼널 30일 | 47.07초 | **0.08초** | 인덱스 → 일별 집계 표 |
| 관리자 첫 화면(대시보드) | 1.23초 | **0.15초** | 상태·재고 인덱스, 같은 날 한 번만 읽기 |
| 관리자 주문 1년 + 상품명 검색 | 6.99초 | **0.64초** | 주문 상품 표에서 시작 + 인덱스 |
| PC 견적 빈 화면 | 0.73초 · 7,382KB | **0.09초 · 12KB** | 칸마다 4만 8천 개 선택 상자 → 검색해 고르는 목록 |
| 관리자 리뷰 10만 건 1,500쪽 | 0.69초 | **0.10초** | 번호 먼저 찾기 |

**전송 크기**: 화면과 CSS·JS를 압축해 보내고, 버전이 붙은 CSS·JS는 브라우저가 1년 보관합니다.

| 받는 것 | 압축 전 | 압축 뒤 |
|---|---|---|
| 상품 목록 | 60.3KB | **8.0KB** |
| 상품 상세 | 19.5KB | **5.6KB** |
| `shop.css` | 67.5KB | **16.2KB** |

**검증**: 패키지 보안 권고 확인(composer audit), 정적 분석(PHPStan 5단계), phpunit 825개, 실제 HTTP로 흐름을 따라가는 검증 스크립트 6개, 이관 비교 3개를 PR마다 GitHub Actions가 빈 DB에서 돌립니다(6~8분).
재고·적립금·주문 상태·결제·호환성 검사는 테스트를 먼저 쓰고 만들었습니다.

## 구조

### 전체 시스템

```mermaid
flowchart TD
    V["방문자"] -- "HTTPS 고정 주소" --> T
    DEV["개발자 PC"] -- "localhost" --> W2 & W3
    DEV -- "PR" --> GA["GitHub Actions<br/>같은 구성을<br/>빈 DB로 띄워<br/>테스트·검증<br/>이관 비교"]

    subgraph DC["Docker Compose · 내 PC"]
        T["Tailscale Funnel"] --> W1
        subgraph WEB["nginx 1.27 · 같은 코드, 문 3개"]
            W1["시연 8081<br/>운영 모드"]
            W2["개발 8080<br/>디버그 도구<br/>PC 안에서만"]
            W3["성능 측정 8082<br/>운영 모드<br/>PC 안에서만"]
        end
        P["PHP 8.4-FPM<br/>CodeIgniter 4<br/>레거시 PHP"]
        SC["scheduler<br/>재고 선점 풀기<br/>멈춘 결제 정리<br/>적립금 소멸·안내<br/>일별 집계<br/>시연 DB 초기화"]
        subgraph DB["MySQL 8.4"]
            D1[("시연 DB<br/>매일 새로 만듦")]
            D2[("개발 DB")]
            D3[("측정 DB<br/>필요할 때만")]
        end
        W1 & W2 & W3 --> P
        P -- "시연 문" --> D1
        P -- "개발 문" --> D2
        P -- "측정 문" --> D3
        SC --> D1 & D2
    end
```

- 같은 코드에 nginx 문이 셋 있고, 들어온 문에 따라 연결할 DB와 모드가 정해집니다. 그래서 시연을 켜 둔 채 개발과 테스트를 할 수 있고, 방문자가 바꾼 것이 개발 DB에 남지 않습니다.
- 배포는 내 PC + Tailscale Funnel 고정 주소입니다([결정 기록 008](docs/decisions/008-deployment.md), 켜는 방법은 [운영·측정 안내](docs/operations.md)).
- CodeIgniter 4.7, Docker Compose, PHPUnit을 쓰고, 차트는 라이브러리 없이 SVG로 그립니다.

### 주소별로 누가 처리하나

```mermaid
flowchart TD
    B["브라우저"] --> N{"nginx<br/>경로로 나눔"}
    N -- "/admin /checkout /orders<br/>/builder /compare /api<br/>/products /wishlist /cart.php" --> C["CodeIgniter 4<br/>새로 만든 기능 + 옮긴 화면"]
    N -- "그 밖의 주소<br/>메인·로그인·마이페이지·리뷰 쓰기" --> L["레거시 PHP<br/>절차형"]
    C --> S["shared/src<br/>로그인 토큰·장바구니 담기·가격 표시·특가"]
    L --> S
    C --> D[("MySQL 8.4")]
    L --> D
    S --> D
```

- 두 시스템은 같은 DB를 쓰고, 스키마는 CI4 마이그레이션에서만 바꿉니다. 양쪽이 같아야 하는 규칙(로그인, 담기, 가격)은 프레임워크에 기대지 않는 `shared/src` 클래스 하나를 같이 씁니다.
- 레거시는 일부러 절차형(include, 중복)으로 두었지만 보안 구멍은 만들지 않았습니다: SQL 바인딩, 출력 이스케이프, POST + CSRF, `password_hash`. 전체 처리 방식은 [보안 처리 방식](#보안-처리-방식)에 그림과 표로 모았습니다.

### 코드 구조와 패턴

```mermaid
flowchart TD
    R["요청"] --> F["필터<br/>입력 검사·CSRF<br/>로그인·권한"]
    F --> C["컨트롤러 24개<br/>입력 정리<br/>화면 고르기"]
    C -- "규칙이 있는 변경" --> S["서비스<br/>결제·재고·적립금<br/>트랜잭션<br/>작업 로그"]
    C -- "화면에 보여 줄 읽기" --> P["Repository 8개<br/>읽기만"]
    S --> D[("MySQL 8.4")]
    P --> D
    C --> V["화면 파일<br/>이스케이프 출력"]
```

| 쓴 것 | 어떻게 |
|---|---|
| MVC + Repository | 컨트롤러와 화면 파일의 DB 호출 0개. 화면용 읽기는 [Repository 8개](app-ci4/app/Repositories)로 옮겼습니다(전에는 컨트롤러 15개가 직접 조회). 예: [주문 조회](app-ci4/app/Repositories/OrderRepository.php) |
| 의존성 주입 | 서비스는 필요한 객체를 생성자로 받고([주문·결제](app-ci4/app/Services/Checkout.php)), 조립은 [한 파일](app-ci4/app/Config/Services.php)에서 합니다 |
| 인터페이스로 바꿔 끼우기 | 결제는 [PaymentGateway](app-ci4/app/Services/Payment/PaymentGateway.php), 메일은 [Mailer](app-ci4/app/Services/Mail/Mailer.php) 뒤에 있습니다. 지금은 모의 결제와 파일 보관함이 끼워져 있습니다 |
| 상태 전이 표 | 주문 상품 상태 8개가 갈 수 있는 길을 [OrderStatus](app-ci4/app/Services/OrderStatus.php) 한 곳에 고정했고, 표에 없는 변경은 거부합니다 |
| 규칙을 지키는 테스트 | [LayerTest](app-ci4/tests/unit/LayerTest.php)가 컨트롤러의 DB 호출, Repository의 쓰기, 서비스 안에서 다른 서비스를 만드는 코드를 찾으면 실패합니다 |

- 레거시는 절차형 그대로이고, 상품 검색이나 통계처럼 계산이 섞인 읽기는 서비스에 남아 있습니다. 나눈 기준과 하지 않은 것은 [결정 기록 009](docs/decisions/009-layers.md)에 적었습니다.

### DB 구조 (ERD)

표 32개(마이그레이션 기록 표 제외)를 네 묶음으로 나눴습니다. 칸은 키와 핵심만 적었고, 다른 묶음의 표는 이름만 나옵니다.
PK는 기본 키, FK는 다른 표를 가리키는 칸, UK는 겹칠 수 없는 칸입니다. 선 끝의 갈래는 "여러 개", 동그라미는 "없을 수도 있음"입니다.

**주문 · 결제 · 재고 · 적립금** (11개)

```mermaid
erDiagram
    members ||--o{ orders : "주문"
    orders ||--o{ order_items : "주문 상품"
    products ||--o{ order_items : "팔린 상품"
    order_items ||--o{ order_item_status_logs : "상태 이력"
    orders ||--o| payments : "결제 1건"
    payments ||--o{ payment_cancels : "취소"
    order_items |o--o| payment_cancels : "부분 취소"
    members ||--o{ stock_reservations : "재고 선점"
    products ||--o{ stock_reservations : "잡힌 상품"
    orders |o--o{ stock_reservations : "확정한 주문"
    stock_reservations |o--o{ order_items : "쓴 선점"
    products ||--o{ special_deals : "특가"
    special_deals |o--o{ stock_reservations : "특가 선점"
    members ||--o{ point_entries : "적립금 원장"
    orders |o--o{ point_entries : "사용, 복구"
    order_items |o--o| point_entries : "구매확정 적립"
    point_entries |o--o{ point_entries : "소멸한 적립"
    orders ||--o{ point_usages : "쓴 적립금"
    point_entries ||--o{ point_usages : "어느 적립에서"

    members {
        bigint id PK
        varchar email UK
        varchar password_hash
    }
    products {
        bigint id PK
        int category_id FK
        int price "정가"
        int stock "지금 팔 수 있는 수량"
        varchar status "판매 중, 숨김"
    }
    orders {
        bigint id PK
        bigint member_id FK
        varchar order_no UK
        char order_key UK "중복 주문 방지"
        int paid_total
    }
    order_items {
        bigint id PK
        bigint order_id FK
        bigint product_id FK
        bigint reservation_id FK
        varchar product_name "주문 때 이름"
        int unit_price "주문 때 가격"
        int paid_amount
        varchar status "상품마다 따로"
    }
    order_item_status_logs {
        bigint id PK
        bigint order_item_id FK
        varchar from_status
        varchar to_status
        varchar actor_type
    }
    payments {
        bigint id PK
        bigint order_id FK,UK "주문마다 1건"
        varchar tid UK
        int amount
        varchar status
    }
    payment_cancels {
        bigint id PK
        bigint payment_id FK
        bigint order_item_id FK,UK
        int amount
        int points_restored
    }
    special_deals {
        bigint id PK
        bigint product_id FK
        int deal_price
        datetime starts_at
        datetime ends_at
    }
    stock_reservations {
        bigint id PK
        bigint member_id FK
        bigint product_id FK
        bigint order_id FK
        bigint deal_id FK
        varchar status
        datetime expires_at "30분"
        varchar active_key UK "회원과 상품마다 1개"
        varchar deal_key UK "특가 1인 1개"
    }
    point_entries {
        bigint id PK
        bigint member_id FK
        bigint order_id FK
        bigint order_item_id FK,UK
        bigint earn_entry_id FK
        int admin_id FK
        varchar type
        int amount
        int remaining "적립 줄의 남은 금액"
        datetime expires_at "1년"
    }
    point_usages {
        bigint id PK
        bigint order_id FK
        bigint earn_entry_id FK
        int amount
        int returned
    }
```

- **중복은 DB가 막습니다.** 코드가 먼저 "이미 있나?"를 확인해도 동시 요청은 그 사이에 끼어들 수 있어서, 같은 주문서(`order_key`), 주문마다 결제 1건(`payments.order_id`), 특가 1인 1개(`deal_key`)를 고유 키로 막습니다.
- **상태는 주문이 아니라 주문 상품에 있습니다.** 그래서 한 주문에서 일부만 취소하거나 환불할 수 있습니다. 상품 이름과 가격은 주문할 때 값을 복사해 둡니다.
- **적립금은 원장입니다.** 어느 적립에서 얼마를 썼는지(`point_usages`) 남겨, 취소하면 원래 만료일로 돌려줍니다.
- **지우는 규칙이 다릅니다.** 주문·결제·적립금이 가리키는 표는 지울 수 없고(RESTRICT), 장바구니·찜은 회원이나 상품과 함께 지워집니다(CASCADE).

<details>
<summary><b>상품 · 스펙 · 호환성</b> (8개)</summary>

```mermaid
erDiagram
    direction LR
    categories ||--o{ products : "분류"
    categories ||--o{ spec_attributes : "분류마다 항목"
    spec_attributes ||--o{ spec_options : "고르는 값"
    products ||--o{ product_spec_options : "고른 값"
    spec_attributes ||--o{ product_spec_options : "항목"
    spec_options ||--o{ product_spec_options : "선택지"
    products ||--o{ product_spec_numbers : "숫자 값"
    spec_attributes ||--o{ product_spec_numbers : "항목"
    spec_attributes ||--o{ compatibility_rules : "왼쪽 항목"
    spec_attributes |o--o{ compatibility_rules : "오른쪽 항목"
    products ||--o{ product_price_history : "정가 이력"
    products ||--o| best_sellers : "베스트 순위"

    categories {
        int id PK
        varchar slug UK
        varchar name
    }
    spec_attributes {
        int id PK
        int category_id FK
        varchar code UK
        varchar type "선택지, 숫자"
        tinyint is_filterable "목록 필터에 씀"
    }
    spec_options {
        int id PK
        int attribute_id FK
        varchar name
    }
    product_spec_options {
        bigint product_id PK,FK
        int option_id PK,FK
        int attribute_id FK
    }
    product_spec_numbers {
        bigint product_id PK,FK
        int attribute_id PK,FK
        int value
    }
    compatibility_rules {
        int id PK
        int left_attribute_id FK
        int right_attribute_id FK
        varchar kind "코드로 고정한 종류"
        json params "관리자가 고치는 값"
        tinyint is_enabled
    }
    product_price_history {
        bigint id PK
        bigint product_id FK
        int price
        datetime starts_at
    }
    best_sellers {
        bigint product_id PK,FK
        int quantity "최근 30일 판매"
        datetime computed_at "하루 한 번"
    }
```

- 스펙 값은 선택지(소켓, 메모리 종류)와 숫자(길이, 소비전력)를 표 두 개로 나눠, 필터가 인덱스만으로 상품을 찾게 했습니다([결정 기록 005](docs/decisions/005-product-specs.md)).

</details>

<details>
<summary><b>회원 활동</b>: 로그인 · 장바구니 · 찜 · 견적 · 리뷰 · Q&A (8개)</summary>

```mermaid
erDiagram
    direction LR
    members ||--o{ auth_tokens : "로그인"
    members ||--o{ cart_items : "장바구니"
    products ||--o{ cart_items : "담은 상품"
    members ||--o{ wishlist_items : "찜"
    products ||--o{ wishlist_items : "찜한 상품"
    members ||--o{ builds : "저장한 견적"
    builds ||--o{ build_items : "부품 칸"
    products ||--o{ build_items : "고른 부품"
    members ||--o{ reviews : "리뷰"
    products ||--o{ reviews : "리뷰 대상"
    order_items ||--o| reviews : "산 상품마다 1개"
    reviews ||--o{ review_photos : "사진"
    members ||--o{ product_questions : "질문"
    products ||--o{ product_questions : "질문 대상"

    auth_tokens {
        bigint id PK
        bigint member_id FK
        char token_hash UK "원래 토큰은 저장 안 함"
        datetime expires_at "12시간"
    }
    cart_items {
        bigint id PK
        bigint member_id FK "product_id와 함께 UK"
        bigint product_id FK
        smallint quantity
    }
    wishlist_items {
        bigint member_id PK,FK
        bigint product_id PK,FK
        datetime created_at
    }
    builds {
        bigint id PK
        bigint member_id FK
        varchar name
        char share_token UK "공유 주소"
    }
    build_items {
        bigint build_id PK,FK
        varchar slot PK "CPU, 메인보드 등"
        bigint product_id FK
    }
    reviews {
        bigint id PK
        bigint order_item_id FK,UK
        bigint member_id FK
        bigint product_id FK
        int replied_by FK
        tinyint rating
        tinyint is_hidden
    }
    review_photos {
        bigint id PK
        bigint review_id FK
        varchar file_name UK
    }
    product_questions {
        bigint id PK
        bigint product_id FK
        bigint member_id FK
        int answered_by FK
        tinyint is_private
        text answer
    }
```

- 레거시와 CI4는 세션 대신 `auth_tokens` 한 표로 로그인을 함께 씁니다([결정 기록 001](docs/decisions/001-shared-login.md)).

</details>

<details>
<summary><b>관리자 · 기록 · 통계</b> (5개)</summary>

```mermaid
erDiagram
    direction LR
    admins |o--o{ admin_action_logs : "한 일"
    admins |o--o{ point_entries : "지급, 회수"
    admins |o--o{ reviews : "답변"
    admins |o--o{ product_questions : "답변"

    admins {
        int id PK
        varchar email UK
        varchar role "대표, 운영자, 조회 전용"
        tinyint is_active
    }
    admin_action_logs {
        bigint id PK
        int admin_id FK
        varchar action
        json before_data "바뀐 칸만"
        json after_data
    }
    events {
        bigint id PK
        varchar type "상품 조회, 담기, 결제 등"
        char visitor_id "무작위 쿠키"
        json data
    }
    stats_daily {
        date day PK
        varchar metric PK
        bigint value
    }
    login_attempts {
        bigint id PK
        varchar scope "고객, 관리자"
        char email_hash
        varchar ip
    }
```

- `events`, `login_attempts`, `stats_daily`는 일부러 외래 키로 잇지 않았습니다. `events`는 기록이 회원·상품 정리를 막지 않게([결정 기록 007](docs/decisions/007-event-log.md)), `login_attempts`는 가입하지 않은 이메일도 똑같이 세어 가입 여부가 드러나지 않게, `stats_daily`는 다시 계산할 수 있는 날짜별 합계라서입니다.

</details>

## 보안 처리 방식

### 요청이 지나는 관문

검사 하나에 기대지 않고 여러 관문을 겹쳐 두었습니다. 붉은 칸은 그 관문에서 걸렸을 때의 응답입니다(CI4 화면 기준).

```mermaid
flowchart TD
    R["브라우저 요청<br/>HTTPS"] --> N["① nginx<br/>숨길 파일 차단<br/>보안 머리글"]
    N --> I["② 입력 검사<br/>깨진 글자<br/>NUL 문자"]
    I --> T["③ CSRF 토큰<br/>우리 화면에서<br/>보낸 요청인지"]
    T --> A["④ 로그인·권한<br/>요청마다<br/>DB에서 다시 확인"]
    A --> S["⑤ 서비스 규칙<br/>내 것인지<br/>재고·한도"]
    S --> D[("⑥ MySQL<br/>값은 바인딩<br/>중복은 고유 키")]
    D --> V["⑦ 화면<br/>이스케이프<br/>개인정보 가림"]

    N -.-> X1["404"]
    I -.-> X2["400"]
    T -.-> X3["403"]
    A -.-> X4["로그인 화면<br/>또는 403"]
    S -.-> X5["404 또는<br/>이유 안내"]
    D -.-> X6["동시에 온<br/>중복 거부"]

    classDef gate fill:#E1F5EE,stroke:#0F6E56,color:#04342C
    classDef stop fill:#FAECE7,stroke:#993C1D,color:#4A1B0C
    class N,I,T,A,S,D,V gate
    class X1,X2,X3,X4,X5,X6 stop
```

②와 ③은 값을 바꾸는 요청(POST)에서 검사합니다. 조회 요청은 컨트롤러가 값의 모양을 정리해 받습니다.

### 비밀번호 대입 막기

비밀번호를 확인하기 **전에** 시도를 먼저 적습니다. 확인한 뒤에 적으면 동시에 보낸 요청들이 서로의 실패를 보지 못해 제한을 넘습니다.

```mermaid
flowchart TD
    L["로그인 시도"] --> K["같은 이메일<br/>같은 IP끼리<br/>한 줄로 세우기"]
    K --> Q{"최근 10분에<br/>이메일 5번 또는<br/>IP 20번?"}
    Q -- "예" --> B["확인하지 않고<br/>거절"]
    Q -- "아니요" --> W["시도를 먼저 적음"]
    W --> C{"비밀번호 확인"}
    C -- "틀림" --> F["적은 시도가<br/>실패 기록이 됨"]
    C -- "맞음" --> O["실패 기록 지움<br/>새 로그인 발급"]

    classDef good fill:#E1F5EE,stroke:#0F6E56,color:#04342C
    classDef stop fill:#FAECE7,stroke:#993C1D,color:#4A1B0C
    class O good
    class B,F stop
```

| 틀린 비밀번호 15번을 동시에 보내면 | 비밀번호를 확인한 횟수 |
|---|---|
| 고치기 전 | 🟥🟥🟥🟥🟥🟥🟥🟥🟥🟥🟥🟥🟥🟥🟥 15번 |
| 고친 뒤 | 🟩🟩🟩🟩🟩⬜⬜⬜⬜⬜⬜⬜⬜⬜⬜ **5번** |

### 무엇을 어떻게 막고, 어디서 확인하나

| 막으려는 것 | 처리 방식 | 확인 |
|---|---|---|
| 🔑 비밀번호 대입 | 위 그림의 제한. 없는 이메일도 같은 문구로 답해 가입 여부가 드러나지 않음 | [로그인 스크립트](scripts/check-shared-login.sh): 동시 15번 |
| 🍪 로그인 탈취 | 비밀번호와 로그인 토큰은 해시만 저장. 쿠키는 HttpOnly·SameSite, 시연은 HTTPS 전용. 비밀번호를 바꾸면 다른 기기는 로그아웃 | [SharedAuthTest](app-ci4/tests/Shared/SharedAuthTest.php) · [AdminAuthTest](app-ci4/tests/Services/AdminAuthTest.php) |
| 💉 SQL 주입 | 값은 모두 바인딩으로 넘기고, SQL 글자에 이어 붙이지 않음 | [공개 점검](scripts/check-public.sh): 이상한 입력 24가지 |
| 📝 스크립트 삽입(XSS) | 출력할 때 이스케이프 (`esc()`, 레거시 `e()`) | [관리자 스크립트](scripts/check-admin.sh): 답변에 넣은 태그가 글자로 보임 |
| 🎭 요청 위조(CSRF) | 바꾸는 요청은 POST + 토큰. 토큰의 모양은 화면마다 다름 | 스크립트들: 토큰 없이 보내면 거절 |
| 🎣 피싱용 이동 주소 | 로그인 뒤에는 우리 사이트 안의 경로로만 이동 | [쇼핑몰 스크립트](scripts/check-legacy-shop.sh): 바깥 주소 4가지 |
| 👤 남의 주문 보기 | 조회 조건에 항상 회원 번호. 남의 것은 "없음"(404)으로 답함 | [OrdersTest](app-ci4/tests/Feature/OrdersTest.php) |
| 💳 중복·늦은 결제 | 승인은 조건부 변경으로 1번만, 주문 30분 뒤 결제 거절, 결과를 모르는 결제는 취소하고 5분마다 정리 | [주문 스크립트](scripts/check-checkout.sh): 동시 승인 10번 → 1번 |
| 📎 위장 파일 | 사진은 확장자가 아니라 내용으로 판별하고 웹 폴더 밖에 저장. 엑셀은 실제로 풀면서 크기를 셈 | 주문 스크립트: `.jpg`로 바꾼 PHP 파일 · [XlsxReaderTest](app-ci4/tests/Services/XlsxReaderTest.php): 크기를 속인 엑셀 |
| 📂 설정·소스 노출 | 웹 폴더 밖에 두고, 시연은 오류 내용과 서버 버전을 숨김 | 공개 점검: 숨길 파일 27개가 열리지 않음 |
| 📦 패키지 취약점 | 알려진 권고가 있으면 CI 실패 | [GitHub Actions](.github/workflows/ci.yml): `composer audit` |

### 관리자가 할 수 있는 일

관리자 로그인은 고객 로그인과 완전히 나눴습니다. 쿠키는 `/admin`에만 보내고, 30분 동안 쓰지 않거나 8시간이 지나면 로그아웃합니다.

| | 대표 | 운영자 | 조회 전용(체험) |
|---|:-:|:-:|:-:|
| 대시보드, 주문·상품·회원·리뷰·Q&A·규칙 보기 | ✅ | ✅ | ✅ |
| 고객 이름·이메일·전화·주소 | 그대로 | 그대로 | 🔒 가림 |
| 주문·상품·재고·특가·적립금 바꾸기, 리뷰·Q&A 답변 | ✅ | ✅ | — |
| 주문 엑셀 다운로드 | ✅ | ✅ | — |
| 관리자 계정 관리, 작업 로그 보기 | ✅ | — | — |

- 권한은 [표 하나](app-ci4/app/Config/AdminPermissions.php)에 고정했습니다. 권한을 붙이지 않은 관리자 주소가 생기면 [테스트](app-ci4/tests/Feature/Admin/AdminAccessTest.php)가 실패합니다.
- 주문·상품·적립금 등을 바꾸면 누가 무엇을 바꿨는지 작업 로그가 같은 트랜잭션으로 남습니다. 로그를 남기지 못하면 변경도 취소됩니다.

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
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed PriceHistorySeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed QuestionSeeder
   docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed DemoMemberSeeder
   ```
   체험용 계정: `demo@buildmate.local` / `demo1234!`
5. (선택) 체험용 관리자(조회 전용) 만들기: `docker compose exec -u www-data -w /var/www/app-ci4 php php spark db:seed DemoAdminSeeder`
   → http://localhost:8080/admin/login 에서 `trial-admin@buildmate.local` / `trial-admin-1234`.
   보기만 되고 바꾸기·엑셀 다운로드·비밀번호 변경은 막혀 있으며, 개인정보는 가려서 보입니다.

### 켜고 끄기와 정기 작업
- 한 번 `docker compose up -d` 한 뒤로는 **Docker Desktop이 켜지면(running) 컨테이너가 저절로 켜집니다**(`restart: always`).
  `docker compose stop`으로 멈춰 두었어도 Docker를 다시 켜면 다시 켜집니다. PC를 켤 때 Docker를 자동으로 실행할지는 Docker Desktop 설정에서 정합니다.
- 계속 꺼 두려면 `docker compose down` (컨테이너만 지우고 DB·볼륨은 그대로, 다시 켤 때 `docker compose up -d`)
- `scheduler` 컨테이너가 [`docker/scheduler/crontab`](docker/scheduler/crontab) 시각표대로 정기 작업을 돌립니다(Asia/Seoul, [supercronic](https://github.com/aptible/supercronic)).

  | 작업 | 언제 | 하는 일 |
  |---|---|---|
  | `reservations:release` | 5분마다 | 만료된 재고 선점(30분)을 풀어 재고를 되돌림 |
  | `payments:recover` | 5분마다 | 10분 넘게 "승인 중"에 멈춘 결제를 취소하고 실패로 끝냄 |
  | `points:expire` | 매일 03:10 | 유효기간(1년)이 지난 적립금 소멸 |
  | `points:notify-expiring` | 매일 03:20 | 소멸 30일 전 안내 메일(`app-ci4/writable/mail/` 보관함, 시뮬레이션) |
  | `stats:rollup` | 매일 03:30 | 대시보드 일별 집계, 메인 베스트 순위 |
  | `demo:refresh` | 매시 정각 | 시연 DB: 새벽 4시 뒤 하루 한 번 처음 상태로 다시 만들기, 그 사이엔 오늘 데이터 더하기 ([운영·측정 안내](docs/operations.md)) |
  | `reservations:release`, `payments:recover` (시연 DB) | 5분마다 | 시연 방문자의 만료된 재고 선점 풀기, 멈춘 결제 마무리 |

  실행 기록: `docker compose logs scheduler` (작업마다 시작·출력·`job succeeded`가 남습니다)
- MySQL 변경 기록(binlog)은 3일만 보관합니다(기본 30일, 복제를 쓰지 않음).

### 확인 명령
검증 스크립트는 통과하면 마지막 줄에 `ALL CHECKS PASSED`(이관 비교는 `차이 없음`)가 나옵니다. GitHub Actions도 PR마다 모두 돌립니다(이관 비교의 목록·상세는 새로 시드한 DB용 기준 `*-fresh.txt`를 씀, [`.github/workflows/ci.yml`](.github/workflows/ci.yml), 테스트 결과 화면 testdox.html은 실행 기록에 첨부).
```bash
docker compose exec -u www-data -w /var/www/app-ci4 php vendor/bin/phpstan analyse --memory-limit=1G   # 정적 분석: 없는 메서드·안 맞는 타입 ([OK] No errors)
docker compose exec -u www-data -w /var/www/app-ci4 php vendor/bin/phpunit
docker compose exec php bash /var/www/scripts/check-shared-login.sh   # 레거시 로그인 → CI4가 같은 회원을 알아봄
docker compose exec php bash /var/www/scripts/check-legacy-shop.sh    # 고객 쇼핑몰: 가입·로그인 제한·목록·상세·장바구니
docker compose exec php bash /var/www/scripts/check-checkout.sh       # 주문서·모의 결제·취소·적립금·리뷰
docker compose exec php bash /var/www/scripts/check-admin.sh          # 관리자 권한·작업 로그·주문·상품·특가·회원
docker compose exec php bash /var/www/scripts/check-builder.sh        # 스펙 필터·비교·견적·저장·동시 저장
docker compose exec -e PUBLIC_URL=http://nginx:8081 php bash /var/www/scripts/check-public.sh   # 공개 전 보안 점검
# 이관 전후 비교: 목록·상세 기준은 개발 DB의 재고·리뷰 값에 묶여 있고, 장바구니는 임시 데이터를 만들어 써서 어느 DB에서나 같음
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-products.txt list
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-product-detail.txt detail
docker compose exec php bash /var/www/scripts/compare-migration.sh check /var/www/docs/results/2026-12-migration-cart.txt cart
```

## 남은 한계

알고 있지만 이번 범위에서 하지 않은 것과 그 이유입니다.

| 한계 | 이유 · 바꾸려면 |
|---|---|
| 시연 주소는 제 PC가 켜져 있을 때만 열림 | 비용 0원을 고른 결과(ADR 008). 닫혀 있을 때는 위 GIF로 보완. compose 파일 그대로 클라우드 서버 한 대로 옮길 수 있음 |
| 결제는 모의 결제, 메일은 파일 보관함 | 실제 PG·메일 발송은 범위 밖(설계 2.2). 결제는 `PaymentGateway`, 메일은 `Mailer` 인터페이스 뒤에 있어 구현만 바꾸면 됨 |
| 상품 검색은 `LIKE` | 측정 DB에서 목록·검색이 0.12~0.20초라 전문 검색(FULLTEXT·검색 엔진)은 미룸. 형태소 검색이 필요해지면 바꿀 곳 |
| 서버 한 대, 무중단 배포 없음 | 시연 규모에는 충분. 세션은 파일, 캐시는 로컬이라 서버를 늘리려면 둘 다 공유 저장소로 옮겨야 함 |
| CI4 화면이 레거시보다 느림 (약 0.1초 vs 0.02초) | 프레임워크 자체 비용. OPcache 파일 확인을 꺼도 10~13%만 줄어듦([이관 기록](docs/migration.md)) |
| 로그인 제한은 IP를 여러 개 쓰는 공격에 약함 | 그때는 이메일별 제한(5번)만 남음. 같은 IP를 쓰는 사람이 20번 틀리면 그곳의 다른 사람도 10분 동안 새로 로그인하지 못함. 더 막으려면 CAPTCHA나 2단계 인증 |
| CSP 머리글(허용한 스크립트만 실행) 없음 | 지금은 출력 이스케이프로 막음. 화면 안에 직접 쓴 스크립트와 스타일을 파일로 옮긴 뒤 켜는 것이 순서 |
| 성능 숫자는 로컬 측정 DB(주문 100만) 기준 | 시연 DB는 주문 2만 건짜리 작은 데이터. 측정 DB는 측정이 끝나고 지움 |
| 시연 GIF 일부 장면은 글자가 조금 흐림 | 좁은 창에서 찍은 화면을 키워 맞춤 |

## 더 읽을 곳
- [설계 문서](docs/design.md) · [로드맵](docs/plans/2026-10-20-roadmap.md) · [단계별 상세 계획서](docs/plans/) (각 Task의 "실제로 달라진 점" 포함)
- 결정 기록: [001 로그인 공유](docs/decisions/001-shared-login.md) · [002 주문 경계](docs/decisions/002-checkout-boundary.md) · [003 관리자 로그인](docs/decisions/003-admin-auth.md) ·
  [004 개발 볼륨](docs/decisions/004-dev-volumes.md) · [005 상품 스펙](docs/decisions/005-product-specs.md) · [006 화면 이관](docs/decisions/006-product-migration.md) ·
  [007 이벤트 기록](docs/decisions/007-event-log.md) · [008 배포 방식](docs/decisions/008-deployment.md) · [009 코드 계층](docs/decisions/009-layers.md)
- 기록: [이관 기록](docs/migration.md) · [성능 측정](docs/results/2026-12-performance.md) · [동시성 측정](docs/results/2026-12-concurrency.md) · [스펙 필터 실행 계획](docs/results/2026-12-spec-filter-explain.md)
- [운영·측정 안내](docs/operations.md): 외부 시연 켜기, 시연 DB 초기화, 성능 측정용 대량 데이터 만들기
