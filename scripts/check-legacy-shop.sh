#!/usr/bin/env bash
#
# 레거시 쇼핑몰 화면 끝-끝 검증 (2단계, Task마다 단계를 늘려 간다)
#
# 무엇을: 실제 HTTP 요청으로 레거시 쇼핑몰 화면이 DB 데이터를 규칙대로 보여 주는지 확인한다.
#         (숨김 상품 비노출, 재고 표시, 샘플 데이터 안내, 공통 레이아웃 등)
# 전제:   CatalogSeeder 샘플 데이터 기준 (spark db:seed CatalogSeeder)
# 실행:   docker compose exec php bash /var/www/scripts/check-legacy-shop.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 하나라도 실패하면 이유를 출력하고 종료 코드 1
#
set -u

BASE="${BASE_URL:-http://nginx}"

HDR="$(mktemp)"
BODY="$(mktemp)"
trap 'rm -f "$HDR" "$BODY"' EXIT

STEP=0
STATUS=''

pass() { echo "PASS ${STEP}. $1"; }
fail() {
    echo "FAIL ${STEP}. $1"
    echo "---- 응답 (HTTP ${STATUS}) ----"
    head -c 600 "$BODY"
    echo
    exit 1
}
next() { STEP=$((STEP + 1)); }

# GET 요청. 결과: $STATUS, $HDR, $BODY  (-g: 주소의 [ ]를 curl 패턴으로 해석하지 않음, page[]=1 같은 공격 흉내용)
get() { STATUS=$(curl -s -g -o "$BODY" -D "$HDR" -w '%{http_code}' "${BASE}$1"); }

# 검색어처럼 한글·공백·특수문자가 든 값을 URL 인코딩해서 GET. 사용: getq /products 'q=삼성 990' 'sort=name'
getq() {
    local path=$1 args=()
    shift
    for kv in "$@"; do args+=(--data-urlencode "$kv"); done
    STATUS=$(curl -s -G -o "$BODY" -D "$HDR" -w '%{http_code}' "${args[@]}" "${BASE}${path}")
}

# DB에서 값 하나를 조회한다 (화면에 나오지 않는 숨김 상품 번호 등). 검증용 읽기 조회만 한다.
# php 컨테이너 안에서 실행되므로 공유 클래스 Db로 개발 DB에 접속하고, 값은 바인딩으로 넘긴다.
# 사용: sql_one "SELECT id FROM products WHERE name = ?" "LANCOOL 216 블랙"
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

# 응답이 404이고, nginx 기본 화면이 아니라 쇼핑몰 디자인(공통 머리글)인지
is_shop_404() { [ "$STATUS" = 404 ] && grep -q 'class="site-head"' "$BODY"; }

# 상품 목록 화면의 상품 줄 수, 첫 줄 상품명, "상품 N개"의 N
rows()      { grep -c 'class="row"' "$BODY"; }
first_row() { grep -oE '<a class="name" href="/products/[0-9]+">[^<]+' "$BODY" | head -n 1 | sed 's/.*>//'; }
total()     { grep -oE '<span class="total">상품 [0-9]+개' "$BODY" | sed 's/[^0-9]//g'; }

# 본문에서 정규식에 맞는 부분을 순서대로 꺼내 쉼표로 잇는다
pick() { grep -oE "$1" "$BODY" | sed -E "$2" | paste -sd, -; }

# ===== Task 2: 공통 레이아웃과 메인 =====

# 1. 메인이 공통 레이아웃(머리글·바닥글)으로 열린다
next; get /
[ "$STATUS" = 200 ] || fail "메인이 200이어야 함"
grep -q 'class="site-head"' "$BODY" && grep -q 'class="site-foot"' "$BODY" || fail "메인에 공통 머리글·바닥글이 없음"
pass "메인 200, 공통 머리글·바닥글"

# 2. 카테고리 7개가 메뉴 순서대로 슬롯에 나온다
next; NAMES=$(pick '<span class="name">[^<]+' 's/.*>//')
[ "$NAMES" = "CPU,메인보드,메모리,그래픽카드,저장장치,파워,케이스" ] || fail "슬롯 카테고리 순서가 다름: $NAMES"
pass "슬롯 카테고리 7개 순서"

# 3. 슬롯의 상품 수는 판매 중 상품만 센다 (파워 5개 중 1개는 숨김 → 4)
next; COUNTS=$(pick '<span class="count">상품 [0-9]+개' 's/[^0-9]//g')
[ "$COUNTS" = "6,6,5,6,6,4,5" ] || fail "슬롯 상품 수가 다름: $COUNTS"
pass "슬롯 상품 수 (숨김 제외): $COUNTS"

# 4. 신상품 8개, 가장 최근 상품이 먼저 나온다
next; CARDS=$(grep -oE 'class="card" href="/products/[0-9]+"' "$BODY" | wc -l)
[ "$CARDS" -eq 8 ] || fail "신상품 카드가 8개여야 함: $CARDS"
FIRST=$(pick '<span class="card-name">[^<]+' 's/.*>//' | cut -d, -f1)
[ "$FIRST" = "라이젠7 7800X3D 정품 멀티팩" ] || fail "첫 신상품이 다름: $FIRST"
pass "신상품 8개, 첫 상품 '$FIRST'"

# 5. 숨김 상품은 어디에도 보이지 않는다
next; ! grep -qF 'MAXWELL PRO 600W' "$BODY" || fail "숨김 상품이 메인에 보임"
pass "숨김 상품 비노출"

# 6. 재고 표시: 품절 / N개 남음
next; grep -q 'class="stock out">품절' "$BODY" || fail "품절 표시가 없음 (LANCOOL 216)"
grep -q 'class="stock low">3개 남음' "$BODY" || fail "'3개 남음' 표시가 없음 (RTX 4070 SUPER)"
pass "재고 표시 (품절, N개 남음)"

# 7. 바닥글에 샘플 데이터 안내 (실제 쇼핑몰로 오해받지 않게)
next; grep -qF '샘플 데이터' "$BODY" || fail "샘플 데이터 안내가 없음"
pass "샘플 데이터 안내"

# 8. 카테고리 줄·검색은 최종 주소로 연결된다 (목록 화면은 Task 3)
next; grep -q 'href="/products?category=gpu"' "$BODY" && grep -q 'action="/products"' "$BODY" || fail "카테고리·검색 링크가 /products로 연결되지 않음"
pass "카테고리·검색 → /products"

# 9. CSS 파일이 CSS 형식으로 제공된다
next; get /assets/css/shop.css
[ "$STATUS" = 200 ] && grep -qi '^content-type: text/css' "$HDR" || fail "shop.css가 200, text/css여야 함"
pass "shop.css 200, text/css"

# 10. 로그인 화면도 같은 레이아웃이고 로그인 폼이 그대로 있다
next; get /login.php
[ "$STATUS" = 200 ] && grep -q 'class="site-head"' "$BODY" || fail "로그인 화면에 공통 머리글이 없음"
grep -qE 'name="_csrf" value="[0-9a-f]{64}"' "$BODY" && grep -q 'name="email"' "$BODY" && grep -q 'name="password"' "$BODY" || fail "로그인 폼(_csrf, email, password)이 없음"
pass "로그인 화면 레이아웃·폼"

# ===== Task 3: 상품 목록·검색 (/products) =====

# 11. 전체 상품: 판매 중 38개, 한 페이지 20개
next; get /products
[ "$STATUS" = 200 ] || fail "/products가 200이어야 함"
[ "$(total)" = 38 ] && [ "$(rows)" -eq 20 ] || fail "전체 38개·1페이지 20줄이어야 함: total=$(total) rows=$(rows)"
pass "전체 상품 38개, 1페이지 20줄"

# 12. 2페이지에는 나머지 18개, 페이지 링크는 정렬을 유지한다
next; get '/products?page=2'
[ "$(rows)" -eq 18 ] || fail "2페이지는 18줄이어야 함: $(rows)"
getq /products sort=price_desc
grep -q 'href="/products?sort=price_desc&amp;page=2"' "$BODY" || fail "페이지 링크가 정렬(price_desc)을 유지하지 않음"
pass "2페이지 18줄, 페이지 링크가 정렬 유지"

# 13. 카테고리 필터: 그래픽카드 6개, 메뉴에서 강조, 신상품순 첫 줄
next; get '/products?category=gpu'
[ "$(total)" = 6 ] && [ "$(rows)" -eq 6 ] || fail "그래픽카드 6개여야 함: $(total)"
grep -q 'href="/products?category=gpu" aria-current="page"' "$BODY" || fail "카테고리 메뉴에 그래픽카드 강조가 없음"
[ "$(first_row)" = "지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB" ] || fail "그래픽카드 신상품순 첫 줄이 다름: $(first_row)"
# 화면 안의 경로 표시·정렬 링크도 같은 카테고리를 유지해야 한다
# (머리글 include가 페이지 변수를 덮어써서 "케이스"로 바뀌던 버그를 막는 확인)
grep -q '&gt; 그래픽카드</div>' "$BODY" || fail "경로 표시가 '홈 > 그래픽카드'가 아님"
grep -q 'href="/products?category=gpu&amp;sort=price_asc"' "$BODY" || fail "정렬 링크가 그래픽카드 카테고리를 유지하지 않음"
pass "카테고리 필터 (그래픽카드 6개, 메뉴 강조, 신상품순, 경로·정렬 링크 유지)"

# 14. 숨김 상품은 목록에서도 빠진다 (파워 5개 중 1개 숨김)
next; get '/products?category=psu'
[ "$(rows)" -eq 4 ] && ! grep -qF 'MAXWELL PRO 600W' "$BODY" || fail "파워는 4줄이고 숨김 상품이 없어야 함: $(rows)"
pass "숨김 상품 목록 제외 (파워 4개)"

# 15. 정렬 3종 (그래픽카드)
next
getq /products category=gpu sort=price_asc;  [ "$(first_row)" = "라데온 RX 7600 Fighter 8GB" ] || fail "낮은 가격순 첫 줄이 다름: $(first_row)"
getq /products category=gpu sort=price_desc; [ "$(first_row)" = "지포스 RTX 4070 Ti SUPER Trinity Black 16GB" ] || fail "높은 가격순 첫 줄이 다름: $(first_row)"
getq /products category=gpu sort=name;       [ "$(first_row)" = "DUAL 지포스 RTX 4060 OC 8GB" ] || fail "이름순 첫 줄이 다름: $(first_row)"
pass "정렬 (낮은 가격순, 높은 가격순, 이름순)"

# 16. 허용 목록에 없는 정렬 값은 SQL에 들어가지 않고 기본(신상품순)이 된다
next; getq /products category=gpu 'sort=id;DROP TABLE products'
[ "$STATUS" = 200 ] && [ "$(first_row)" = "지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB" ] || fail "잘못된 정렬 값이 기본 정렬로 처리되지 않음"
get /products; [ "$(total)" = 38 ] || fail "상품이 그대로 38개여야 함"
pass "정렬 값 주입 → 기본 정렬, 상품 테이블 그대로"

# 17. 없는 카테고리는 404
next; get '/products?category=nope'
[ "$STATUS" = 404 ] || fail "없는 카테고리는 404여야 함"
pass "없는 카테고리 → 404"

# 18. 검색: 부분 일치 / 여러 단어는 모두 포함(AND)으로 좁혀진다
#     '990'은 "990 PRO"와 "라이젠9 9900X" 둘 다 맞고, 브랜드를 더한 '삼성 990'은 990 PRO 하나만 맞는다
next
getq /products q=990;        [ "$(total)" = 2 ] || fail "'990' 검색은 2개(990 PRO, 9900X)여야 함: $(total)"
getq /products 'q=삼성 990'; [ "$(total)" = 1 ] && [ "$(first_row)" = "990 PRO M.2 NVMe 2TB" ] || fail "'삼성 990'(브랜드+상품명) 검색은 990 PRO 1개여야 함: $(total)"
grep -q 'name="q" value="삼성 990"' "$BODY" || fail "검색창에 검색어가 다시 채워지지 않음"
pass "검색 ('990' → 2개, '삼성 990' → 1개), 검색어 유지"

# 19. LIKE 특수문자는 글자 그대로 검색 (처리하지 않으면 '_'가 아무 글자가 되어 전부 검색됨)
next
getq /products 'q=_'; [ "$(total)" = 1 ] && [ "$(first_row)" = "WD_BLACK SN850X M.2 NVMe 1TB" ] || fail "'_' 검색은 WD_BLACK 1개여야 함: $(total)"
getq /products 'q=%'; [ "$STATUS" = 200 ] && grep -q '에 맞는 상품이 없습니다' "$BODY" || fail "'%' 검색은 결과 없음이어야 함"
pass "LIKE 특수문자 '_' → 1개, '%' → 0개"

# 20. SQL·스크립트 공격 문자열도 에러 없이 처리하고, 화면에는 이스케이프해서 보여 준다
next
getq /products "q=' OR 1=1 -- "; [ "$STATUS" = 200 ] || fail "따옴표 검색어에서 에러"
getq /products 'q=<script>alert(1)</script>'
[ "$STATUS" = 200 ] && grep -qF '&lt;script&gt;alert(1)&lt;/script&gt;' "$BODY" && ! grep -qF '<script>alert(1)' "$BODY" || fail "검색어가 이스케이프되지 않음"
pass "따옴표·<script> 검색어 → 에러 없음, 이스케이프"

# 21. 잘못된 페이지 값은 1페이지, 너무 큰 페이지는 빈 목록 안내
next
for bad in 'page=-1' 'page=abc' 'page[]=1' 'category[]=gpu'; do
    get "/products?${bad}"; [ "$STATUS" = 200 ] && [ "$(rows)" -eq 20 ] || fail "${bad} → 1페이지(20줄)여야 함: status=$STATUS rows=$(rows)"
done
get '/products?page=999'; [ "$STATUS" = 200 ] && [ "$(rows)" -eq 0 ] || fail "page=999는 200, 빈 목록이어야 함"
pass "page=-1·abc·배열 → 1페이지, page=999 → 빈 목록"

# ===== Task 4: 상품 상세 (/products/{id}) =====

# 22. 목록의 첫 상품 링크를 따라가면 상세 화면 (화면에 있는 링크를 실제로 따라간다)
next; get '/products?category=gpu'
ID=$(grep -oE '<a class="name" href="/products/[0-9]+"' "$BODY" | head -n 1 | grep -oE '[0-9]+')
get "/products/${ID}"
[ "$STATUS" = 200 ] || fail "/products/${ID}가 200이어야 함"
grep -qF '<title>지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB - BuildMate</title>' "$BODY" || fail "문서 제목이 상품명이 아님"
grep -qF '<h1>지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB</h1>' "$BODY" || fail "상품명 제목이 없음"
grep -qF '899,000<small>원</small>' "$BODY" && grep -q 'class="stock low">3개 남음' "$BODY" || fail "가격·재고 표시가 다름"
grep -qF '<a href="/products?category=gpu">그래픽카드</a>' "$BODY" || fail "경로 표시가 그래픽카드 목록으로 연결되지 않음"
grep -qF '샘플 데이터: 실제 판매 상품이 아닙니다' "$BODY" || fail "상품 설명(샘플 데이터 표시)이 없음"
pass "목록 → 상세 (/products/${ID}): 제목·가격·재고·경로·설명"

# 23. 품절 상품은 상세에서도 품절로 보인다
next; SOLD_ID=$(sql_one "SELECT id FROM products WHERE name = ?" "LANCOOL 216 블랙")
get "/products/${SOLD_ID}"
[ "$STATUS" = 200 ] && grep -q 'class="stock out">품절' "$BODY" || fail "품절 상품(${SOLD_ID}) 상세에 품절 표시가 없음"
pass "품절 상품 상세 (/products/${SOLD_ID})"

# 24. 숨김 상품은 번호를 알아도 열리지 않는다 (없는 상품과 같은 404, 이름도 드러나지 않음)
next; HIDDEN_ID=$(sql_one "SELECT id FROM products WHERE status = 'hidden' LIMIT 1")
get "/products/${HIDDEN_ID}"
is_shop_404 && ! grep -qF 'MAXWELL' "$BODY" || fail "숨김 상품(${HIDDEN_ID})은 404이고 이름이 보이면 안 됨: status=$STATUS"
pass "숨김 상품 (/products/${HIDDEN_ID}) → 404"

# 25. 없는 번호, 잘못된 주소는 모두 쇼핑몰 디자인의 404 (상태 코드도 404)
next
for path in /products/999999 /products/0 /products/abc /products/12/ '/product.php?id=abc' /products/99999999999999999999 /nope; do
    get "$path"; is_shop_404 || fail "${path} → 쇼핑몰 디자인 404여야 함: status=$STATUS"
done
pass "없는 번호·잘못된 주소·없는 페이지 → 쇼핑몰 404"

# 26. 메인의 신상품 카드 8개가 모두 상세로 열린다 (Task 2에서 미리 연결한 링크)
next; get /
for card in $(grep -oE 'class="card" href="/products/[0-9]+"' "$BODY" | grep -oE '/products/[0-9]+'); do
    code=$(curl -s -o /dev/null -w '%{http_code}' "${BASE}${card}")
    [ "$code" = 200 ] || { STATUS=$code; fail "메인 카드 ${card} → 200이어야 함"; }
done
pass "메인 신상품 카드 8개 → 상세 200"

echo "ALL CHECKS PASSED"
