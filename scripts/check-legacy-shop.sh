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
JAR="$(mktemp)"   # 쿠키 저장 파일 (로그인·회원가입처럼 세션이 필요한 흐름에서 브라우저 역할)

# 회원가입 검증용 테스트 회원: 실행마다 다른 이메일을 쓰고, 끝나면(실패해도) 지운다 (개발 DB에 쌓이지 않게)
TEST_EMAIL="check-$(date +%s)-$$@buildmate.local"
TEST_EMAIL2="check2-$(date +%s)-$$@buildmate.local"   # Task 6: "다른 회원" 역할
TEST_EMAIL3="check3-$(date +%s)-$$@buildmate.local"   # Task 8: 가입 전에 잠긴 이메일 역할
MY_IP="$(hostname -i | awk '{ print $1 }')"           # 11단계 Task 1: nginx가 보는 이 컨테이너의 주소 (IP별 로그인 제한 확인)
# 이 컨테이너에서 틀린 고객 로그인 기록을 지운다. 남기면 이어서 도는 검증 스크립트의 로그인까지 막힌다
clear_my_ip() { sql_one "DELETE FROM login_attempts WHERE scope = 'member' AND ip = ?" "$MY_IP" >/dev/null 2>&1 || true; }
cleanup() {
    rm -f "$HDR" "$BODY" "$JAR"
    # 이 스크립트가 만든 회원만 지운다. 로그인 토큰·장바구니는 외래 키(CASCADE)로 함께 지워진다
    sql_one "DELETE FROM members WHERE email IN (?, ?, ?)" "$TEST_EMAIL" "$TEST_EMAIL2" "$TEST_EMAIL3" >/dev/null 2>&1 || true
    # 로그인 실패 기록은 회원과 외래 키로 이어져 있지 않으므로 따로 지운다 (열쇠 = sha256(소문자 이메일))
    sql_one "DELETE FROM login_attempts WHERE email_hash IN (SHA2(LOWER(?), 256), SHA2(LOWER(?), 256), SHA2(LOWER(?), 256))" \
        "$TEST_EMAIL" "$TEST_EMAIL2" "$TEST_EMAIL3" >/dev/null 2>&1 || true
    clear_my_ip
    # 3단계 Task 6 단계가 만든 임시 특가 (장바구니 줄은 회원 삭제 때 함께 지워졌다)
    if [ -n "${DEAL_ID:-}" ]; then
        sql_one "DELETE FROM special_deals WHERE id = ?" "$DEAL_ID" >/dev/null 2>&1 || true
    fi
    if [ -n "${BEST_CHANGED:-}" ]; then restore_best; fi   # 12단계 Task 1 단계가 바꾼 베스트 순위
}
trap cleanup EXIT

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

# 쿠키 저장 파일을 쓰는 요청 (세션 유지). 사용: jreq POST /register.php --data-urlencode "email=..."
jreq() {
    local method=$1 path=$2
    shift 2
    STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" -X "$method" "$@" "${BASE}${path}")
}
new_session() { : > "$JAR"; }   # 쿠키를 비워 새 브라우저처럼 시작
extract_csrf() { sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1; }
location() { grep -i '^location:' "$HDR" | head -n 1 | tr -d '\r' | sed 's/^[Ll]ocation: //'; }
member_count() { sql_one "SELECT COUNT(*) FROM members WHERE email = ?" "$1"; }

# DB에서 값 하나를 조회한다 (화면에 나오지 않는 숨김 상품 번호 등). 검증용 조회와 테스트 회원 정리에만 쓴다.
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

# 2. 카테고리 8개가 메뉴 순서대로 슬롯에 나온다 (9단계 Task 1: 주변장치 추가)
next; NAMES=$(pick '<span class="name">[^<]+' 's/.*>//')
[ "$NAMES" = "CPU,메인보드,메모리,그래픽카드,저장장치,파워,케이스,주변장치" ] || fail "슬롯 카테고리 순서가 다름: $NAMES"
pass "슬롯 카테고리 8개 순서"

# 3. 슬롯의 상품 수는 판매 중 상품만 센다 (파워 5개 중 1개, 주변장치 10개 중 1개는 숨김)
next; COUNTS=$(pick '<span class="count">상품 [0-9]+개' 's/[^0-9]//g')
[ "$COUNTS" = "6,6,5,6,6,4,5,9" ] || fail "슬롯 상품 수가 다름: $COUNTS"
pass "슬롯 상품 수 (숨김 제외): $COUNTS"

# 4. 신상품 8개, 가장 최근 상품이 먼저 나온다
next; CARDS=$(grep -oE 'class="card" href="/products/[0-9]+"' "$BODY" | wc -l)
[ "$CARDS" -eq 8 ] || fail "신상품 카드가 8개여야 함: $CARDS"
# 특가 구역(3단계 Task 6)이 위에 올 수 있으므로 "새로 들어온 부품" 제목 아래에서 첫 카드를 찾는다
FIRST=$(sed -n '/<h2>새로 들어온 부품/,$p' "$BODY" | grep -oE '<span class="card-name">[^<]+' | head -1 | sed 's/.*>//')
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
grep -qE 'name="_csrf" value="[0-9a-f]{128}"' "$BODY" && grep -q 'name="email"' "$BODY" && grep -q 'name="password"' "$BODY" || fail "로그인 폼(_csrf, email, password)이 없음"
pass "로그인 화면 레이아웃·폼"

# ===== Task 3: 상품 목록·검색 (/products) =====

# 11. 전체 상품: 판매 중 47개(9단계 주변장치 9개 포함), 한 페이지 20개
next; get /products
[ "$STATUS" = 200 ] || fail "/products가 200이어야 함"
[ "$(total)" = 47 ] && [ "$(rows)" -eq 20 ] || fail "전체 47개·1페이지 20줄이어야 함: total=$(total) rows=$(rows)"
pass "전체 상품 47개, 1페이지 20줄"

# 12. 2페이지 20개·3페이지 나머지 7개, 페이지 링크는 정렬을 유지한다
next; get '/products?page=2'
[ "$(rows)" -eq 20 ] || fail "2페이지는 20줄이어야 함: $(rows)"
get '/products?page=3'
[ "$(rows)" -eq 7 ] || fail "3페이지는 7줄이어야 함: $(rows)"
getq /products sort=price_desc
grep -q 'href="/products?sort=price_desc&amp;page=2"' "$BODY" || fail "페이지 링크가 정렬(price_desc)을 유지하지 않음"
pass "2페이지 20줄·3페이지 7줄, 페이지 링크가 정렬 유지"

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
get /products; [ "$(total)" = 47 ] || fail "상품이 그대로 47개여야 함"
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

# ===== Task 5: 회원가입과 로그인 후 원래 페이지로 =====
TEST_PW='check-pass-1234'
TEST_NAME='검증<b>회원</b>'   # 이름의 HTML이 그대로 실행되지 않고 이스케이프되는지도 함께 본다

# 27. 비로그인 머리글: 회원가입 메뉴, 로그인 링크에 지금 보는 주소가 담긴다
next; get /products/4
grep -q 'href="/register.php"' "$BODY" || fail "머리글에 회원가입 링크가 없음"
grep -q 'href="/login.php?return=%2Fproducts%2F4"' "$BODY" || fail "로그인 링크에 현재 주소(/products/4)가 없음"
pass "머리글: 회원가입 메뉴, 로그인 링크에 현재 주소"

# 28. CSRF 토큰 없이 가입하면 거부, 회원도 생기지 않는다
next; new_session; jreq GET /register.php
CSRF=$(extract_csrf)
[ "$STATUS" = 200 ] && [ ${#CSRF} -eq 128 ] || fail "가입 화면에서 _csrf를 찾지 못함"
jreq POST /register.php --data-urlencode "email=${TEST_EMAIL}" --data-urlencode "password=${TEST_PW}" \
    --data-urlencode "password_confirm=${TEST_PW}" --data-urlencode "name=${TEST_NAME}"
[ "$STATUS" = 400 ] && [ "$(member_count "$TEST_EMAIL")" = 0 ] || fail "_csrf 없는 가입은 400이고 회원이 생기면 안 됨"
pass "_csrf 없이 가입 → 400, 회원 안 생김"

# 29. 입력 검사: 칸별 오류 문구, 회원은 생기지 않고, 이메일·이름은 다시 채워진다
next
signup() {   # 사용: signup 이메일 비밀번호 비밀번호확인 이름 [돌아갈주소]
    jreq POST /register.php --data-urlencode "_csrf=${CSRF}" --data-urlencode "email=$1" --data-urlencode "password=$2" \
        --data-urlencode "password_confirm=$3" --data-urlencode "name=$4" --data-urlencode "return=${5:-}"
}
signup "$TEST_EMAIL" 'short12' 'short12' "$TEST_NAME"
grep -qF '비밀번호는 8자 이상이어야 합니다.' "$BODY" || fail "7자 비밀번호 오류 문구가 없음"
grep -qF "name=\"email\" value=\"${TEST_EMAIL}\"" "$BODY" || fail "오류 후 이메일이 다시 채워지지 않음"
signup 'not-an-email' "$TEST_PW" "$TEST_PW" "$TEST_NAME";  grep -qF '이메일 형식이 올바르지 않습니다.' "$BODY" || fail "이메일 형식 오류 문구가 없음"
signup "$TEST_EMAIL" "$TEST_PW" 'different-1234' "$TEST_NAME"; grep -qF '비밀번호가 서로 다릅니다.' "$BODY" || fail "비밀번호 확인 불일치 문구가 없음"
signup "$TEST_EMAIL" "$TEST_PW" "$TEST_PW" '   ';             grep -qF '이름을 입력해 주세요.' "$BODY" || fail "빈 이름 오류 문구가 없음"
[ "$(member_count "$TEST_EMAIL")" = 0 ] || fail "잘못된 입력인데 회원이 생김"
pass "입력 검사 (비밀번호 7자·이메일 형식·확인 불일치·빈 이름), 회원 안 생김"

# 30. 정상 가입 → 돌아갈 주소로 이동, 바로 로그인 (CI4 /api/me도 새 회원을 알아봄)
next; signup "$TEST_EMAIL" "$TEST_PW" "$TEST_PW" "$TEST_NAME" /products/4
[ "$STATUS" = 302 ] && [ "$(location)" = /products/4 ] || fail "가입 성공은 302 → /products/4여야 함: $STATUS $(location)"
grep -i '^set-cookie: bm_auth=' "$HDR" | grep -qi 'httponly' || fail "가입 후 bm_auth(HttpOnly) 쿠키가 없음"
[ "$(member_count "$TEST_EMAIL")" = 1 ] || fail "가입 후 회원이 1명이어야 함"
jreq GET /api/me; [ "$STATUS" = 200 ] && grep -qF '검증' "$BODY" || fail "가입 직후 /api/me가 새 회원을 알아봐야 함"
jreq GET /;       grep -qF '검증&lt;b&gt;회원&lt;/b&gt;님' "$BODY" || fail "머리글에 새 회원 이름이 이스케이프되어 나와야 함"
pass "가입 → /products/4로 이동, 바로 로그인, /api/me 인식, 이름 이스케이프"

# 31. 이미 로그인했으면 가입 화면 대신 메인으로
next; jreq GET /register.php
[ "$STATUS" = 302 ] && [ "$(location)" = / ] || fail "로그인 상태의 가입 화면은 302 → /여야 함"
pass "로그인 상태에서 가입 화면 → 메인"

# 32. 같은 이메일(대소문자만 달라도)로 다시 가입하면 거부, DB에는 1건만
next; new_session; jreq GET /register.php; CSRF=$(extract_csrf)
signup "$(echo "$TEST_EMAIL" | tr '[:lower:]' '[:upper:]')" "$TEST_PW" "$TEST_PW" '다른이름'
grep -qF '이미 가입된 이메일입니다.' "$BODY" || fail "중복 가입 오류 문구가 없음"
[ "$(member_count "$TEST_EMAIL")" = 1 ] || fail "중복 가입 시도 후에도 회원은 1명이어야 함"
pass "같은 이메일(대문자) 재가입 → 거부, 1건 유지"

# 33. 로그인 후 돌아갈 주소: 사이트 안 경로만 허용 (오픈 리다이렉트 차단)
next
login_with_return() {   # 새 세션에서 테스트 회원으로 로그인하고 이동한 주소를 돌려준다
    new_session; jreq GET "/login.php"; local csrf; csrf=$(extract_csrf)
    jreq POST /login.php --data-urlencode "_csrf=${csrf}" --data-urlencode "email=${TEST_EMAIL}" \
        --data-urlencode "password=${TEST_PW}" --data-urlencode "return=$1"
    location
}
get '/login.php?return=%2Fproducts%2F4'
grep -q 'name="return" value="/products/4"' "$BODY" || fail "로그인 폼에 돌아갈 주소가 담기지 않음"
[ "$(login_with_return /products/4)" = /products/4 ] || fail "return=/products/4 → /products/4로 가야 함"
for bad in '//evil.com' 'https://evil.com' '/\evil.com' 'javascript:alert(1)'; do
    [ "$(login_with_return "$bad")" = / ] || fail "return=${bad} → /로 가야 함 (외부 이동 차단): $(location)"
done
pass "로그인 후 원래 페이지로, 외부 주소(//, https://, /\\, javascript:)는 메인으로"

# ===== Task 6: 장바구니 (DB 저장, 로그인 회원만) =====
PID=$(sql_one "SELECT id FROM products WHERE name = ?" "지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB")   # 899,000원, 재고 3
PID2=$(sql_one "SELECT id FROM products WHERE brand = ? AND name = ?" "삼성전자" "DDR5-5600 16GB")     # 62,000원, 재고 80

# 장바구니 상태는 DB에서 직접 확인한다 (화면 표시와 따로, 실제로 저장된 값)
cart_qty()  { sql_one "SELECT ci.quantity FROM cart_items ci JOIN members m ON m.id = ci.member_id WHERE m.email = ? AND ci.product_id = ?" "$1" "$2"; }
cart_rows() { sql_one "SELECT COUNT(*) FROM cart_items ci JOIN members m ON m.id = ci.member_id WHERE m.email = ?" "$1"; }
cart_item() { sql_one "SELECT ci.id FROM cart_items ci JOIN members m ON m.id = ci.member_id WHERE m.email = ? AND ci.product_id = ?" "$1" "$2"; }

# CI4 CSRF는 쿠키 방식이라 지금 쿠키 값으로 토큰을 만든다 (POST마다 새 토큰으로 바뀐다, check-checkout.sh와 같음)
# 쿠키에는 가리지 않은 값이 있다. 폼 토큰은 "가린 값 + 무작위 값"이라(14단계), 무작위 값을 0 32개로 두면 쿠키 값 그대로 만들 수 있다
jar_csrf() { awk '$6 == "csrf_cookie_name" { v = $7 } END { printf "%s%032d", v, 0 }' "$JAR"; }
# 담기 요청 (5단계 Task 5부터 CI4 POST /products/{id}/cart, 레거시 cart_add.php는 삭제).
# 사용: add_to_cart 상품번호 수량 [돌아갈주소]. CI4 토큰 쿠키가 있어야 하므로 먼저 CI4 화면(상품 상세)을 연다
add_to_cart() {
    jreq POST "/products/$1/cart" --data-urlencode "csrf_test_name=$(jar_csrf)" \
        --data-urlencode "quantity=$2" --data-urlencode "return=${3:-/products/$1}"
}
# 장바구니 화면의 변경·삭제 요청 (10단계 Task 2부터 CI4, 주소는 그대로). 사용: cart_action update 항목번호 수량 / cart_action delete 항목번호
cart_action() {
    jreq POST /cart.php --data-urlencode "csrf_test_name=$(jar_csrf)" --data-urlencode "action=$1" \
        --data-urlencode "item_id=$2" --data-urlencode "quantity=${3:-}"
}
# 방금 받은 이동(302·303)을 따라가서 안내를 본다. CI4는 APP_URL을 붙인 절대 주소로 보내므로 앞부분을 떼고 BASE로 요청한다
follow() { jreq GET "$(location | sed -E 's#^https?://[^/]+##')"; }

# 34. 비로그인: 담기·장바구니 모두 로그인 화면으로 (돌아갈 주소 포함), 아무것도 담기지 않음
next; new_session; jreq GET "/products/${PID}"
add_to_cart "$PID" 1
[ "$STATUS" = 303 ] && [[ "$(location)" == */login.php\?return=%2Fproducts%2F${PID}\&reason=cart ]] || fail "비로그인 담기는 로그인 화면(돌아갈 주소 + 장바구니 안내)으로 가야 함: $STATUS $(location)"
jreq GET /cart.php
[ "$STATUS" = 302 ] && [[ "$(location)" == */login.php\?return=%2Fcart.php ]] || fail "비로그인 장바구니는 로그인 화면으로 가야 함"
follow; grep -qF '로그인하면 장바구니를 쓸 수 있습니다.' "$BODY" || fail "로그인 화면에 장바구니 안내가 없음"
pass "비로그인 담기·장바구니 → 로그인 화면 (돌아갈 주소·안내 포함)"

# 35. 로그인 후 상세에 담기 폼 (CI4 주소, 수량 한도 = min(99, 재고 3)), CSRF 없는 담기는 CI4가 403
next; login_with_return /products/"$PID" >/dev/null
jreq GET "/products/${PID}"
grep -q "action=\"/products/${PID}/cart\"" "$BODY" && grep -q 'name="quantity" value="1" min="1" max="3"' "$BODY" || fail "상세에 담기 폼(CI4 주소, 수량 최대 3)이 없음"
jreq POST "/products/${PID}/cart" --data-urlencode "quantity=1"
[ "$STATUS" = 403 ] && [ "$(cart_rows "$TEST_EMAIL")" = 0 ] || fail "CSRF 없는 담기는 403이고 아무것도 담기면 안 됨"
pass "상세 담기 폼(CI4 주소, 최대 3), CSRF 없으면 403"

# 36. 담기 → 303으로 원래 상세 + ?cart=added (새로고침해도 다시 담기지 않게, PRG) + 안내 + 머리글 배지
#     CI4 고객 화면에는 세션이 없어 일회성 안내 대신 주소의 이유 코드로 안내한다: 원래 주소로 다시 열면 안내가 없다
next; add_to_cart "$PID" 1
[ "$STATUS" = 303 ] && [[ "$(location)" == */products/${PID}\?cart=added ]] || fail "담기 후 303 → /products/${PID}?cart=added여야 함: $STATUS $(location)"
follow
grep -qF '장바구니에 담았습니다.' "$BODY" || fail "담기 안내 문구가 없음"
grep -q 'href="/cart.php">장바구니<span class="cart-count">1</span>' "$BODY" || fail "머리글 장바구니 배지가 1이 아님"
jreq GET "/products/${PID}"; ! grep -qF '장바구니에 담았습니다.' "$BODY" || fail "원래 주소로 다시 열면 안내가 없어야 함"
[ "$(cart_qty "$TEST_EMAIL" "$PID")" = 1 ] || fail "수량 1이어야 함"
pass "담기 → 303 상세(?cart=added), 안내, 배지 1"

# 37. 같은 상품을 다시 담으면 줄이 늘지 않고 수량이 합쳐진다
next; add_to_cart "$PID" 2
[ "$(cart_qty "$TEST_EMAIL" "$PID")" = 3 ] && [ "$(cart_rows "$TEST_EMAIL")" = 1 ] || fail "1 + 2 = 3개, 한 줄이어야 함: $(cart_qty "$TEST_EMAIL" "$PID")"
pass "같은 상품 다시 담기 → 수량 합산 (3개, 한 줄)"

# 38. 재고(3)를 넘게 담으면 거부, 수량 그대로
next; add_to_cart "$PID" 1; follow
grep -qF '최대 3개' "$BODY" && [ "$(cart_qty "$TEST_EMAIL" "$PID")" = 3 ] || fail "재고 초과 담기는 거부되고 3개 그대로여야 함"
pass "재고 초과 담기 → 거부, 3개 유지"

# 39. 숨김·품절·없는 상품, 잘못된 수량은 담기지 않는다
next
# 돌아갈 곳은 목록(/products?cart=…): 숨김·없는 상품의 상세는 404라 거기서는 안내가 보이지 않는다
for bad in "$HIDDEN_ID" "$SOLD_ID" 999999; do
    add_to_cart "$bad" 1 /products; follow
    grep -qE '담을 수 없는 상품입니다\.|품절된 상품입니다\.' "$BODY" || fail "상품 ${bad} 담기 거부 문구가 없음"
done
# 숫자가 아닌 번호는 CI4 경로에 맞지 않아 쇼핑몰 404 (예전 cart_add.php의 product_id=abc 자리)
add_to_cart abc 1 /products; is_shop_404 || fail "숫자가 아닌 번호의 담기는 쇼핑몰 404여야 함: status=$STATUS"
for bad in 0 100 abc; do
    add_to_cart "$PID2" "$bad"; follow
    grep -qF '수량은 1~99개로 입력해 주세요.' "$BODY" || fail "수량 ${bad} 거부 문구가 없음"
done
[ "$(cart_rows "$TEST_EMAIL")" = 1 ] || fail "잘못된 담기 뒤에도 장바구니는 1줄이어야 함"
pass "숨김·품절·없는 상품, 수량 0·100·abc → 거부"

# 40. 장바구니 화면: 상품, 수량, 합계 (899,000 × 3 + 62,000 × 2 = 2,821,000)
next; add_to_cart "$PID2" 2
jreq GET /cart.php
[ "$STATUS" = 200 ] && grep -qF '지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB' "$BODY" || fail "장바구니에 담은 상품이 없음"
grep -q 'class="cart-total">2,821,000<small>원</small>' "$BODY" || fail "합계가 2,821,000원이 아님"
# 주문하기는 CI4 주문서로 가는 링크(GET)다 (3단계 Task 4). 여기서는 링크만 확인하고 누르지 않는다:
# 주문서를 열면 재고를 선점하므로, 주문서 흐름은 check-checkout.sh가 따로 확인하고 정리한다
grep -qF 'href="/checkout">주문하기</a>' "$BODY" || fail "주문하기 링크(/checkout)가 없음"
pass "장바구니 화면: 상품 2종, 합계 2,821,000원, 주문하기 링크"

# 41. 수량 변경: 2로 바꾸기 / 0·4(재고 초과)·abc는 거부
next; ITEM=$(cart_item "$TEST_EMAIL" "$PID")
cart_action update "$ITEM" 2; [ "$(cart_qty "$TEST_EMAIL" "$PID")" = 2 ] || fail "수량이 2로 바뀌어야 함"
for bad in 0 4 abc; do
    cart_action update "$ITEM" "$bad"; follow
    grep -qF '수량은 1~3개로 입력해 주세요.' "$BODY" || fail "수량 ${bad} 변경 거부 문구가 없음"
done
[ "$(cart_qty "$TEST_EMAIL" "$PID")" = 2 ] || fail "잘못된 변경 뒤에도 2개여야 함"
pass "수량 변경 → 2, 0·4·abc는 거부"

# 42. 다른 회원의 장바구니 항목은 번호를 알아도 바꾸거나 지울 수 없다
next
new_session; jreq GET /register.php; CSRF=$(extract_csrf)
signup "$TEST_EMAIL2" "$TEST_PW" "$TEST_PW" '다른회원'                   # 다른 회원 가입(바로 로그인)
jreq GET "/products/${PID2}"; add_to_cart "$PID2" 5
OTHER_ITEM=$(cart_item "$TEST_EMAIL2" "$PID2")
login_with_return /cart.php >/dev/null; jreq GET /cart.php   # 다시 첫 번째 회원
cart_action update "$OTHER_ITEM" 1; follow
grep -qF '장바구니 항목을 찾을 수 없습니다.' "$BODY" || fail "다른 회원 항목 변경이 거부되지 않음"
cart_action delete "$OTHER_ITEM"
[ "$(cart_qty "$TEST_EMAIL2" "$PID2")" = 5 ] || fail "다른 회원의 장바구니가 바뀌면 안 됨"
pass "다른 회원 항목(${OTHER_ITEM}) 변경·삭제 → 거부, 그대로"

# 43. 삭제 → 비면 안내
next
for p in "$PID" "$PID2"; do cart_action delete "$(cart_item "$TEST_EMAIL" "$p")"; done
follow
grep -qF '장바구니에서 뺐습니다.' "$BODY" && grep -qF '장바구니가 비어 있습니다' "$BODY" && [ "$(cart_rows "$TEST_EMAIL")" = 0 ] || fail "삭제 후 빈 장바구니 안내가 나와야 함"
pass "삭제 → 빈 장바구니 안내"

# 44. 품절 상품은 상세·목록에서 담기 버튼이 비활성. 목록 줄별 담기는 5단계 Task 4부터 CI4
#     (POST /products/{id}/cart, CI4 CSRF 토큰 csrf_test_name, 결과는 보던 목록으로 303 + ?cart= 안내)
next; jreq GET "/products/${SOLD_ID}"
grep -qE '<button[^>]*disabled[^>]*>품절</button>' "$BODY" || fail "품절 상품 상세에 비활성 '품절' 버튼이 없음"
jreq GET '/products?category=gpu'
[ "$(grep -cE 'action="/products/[0-9]+/cart"' "$BODY")" -eq 5 ] && grep -qE '<button[^>]*disabled[^>]*>품절</button>' "$BODY" || fail "그래픽카드 목록은 담기 폼 5개 + 품절 1개여야 함"
CI4_CSRF=$(sed -n 's/.*name="csrf_test_name" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1)
jreq POST "/products/${PID}/cart" --data-urlencode "csrf_test_name=${CI4_CSRF}" --data-urlencode "quantity=1" --data-urlencode "return=/products?category=gpu"
# CI4는 이동 주소를 APP_URL을 붙인 절대 주소로 보내므로 뒷부분만 비교한다
[ "$STATUS" = 303 ] && [[ "$(location)" == */products\?category=gpu\&cart=added ]] && [ "$(cart_qty "$TEST_EMAIL" "$PID")" = 1 ]     || fail "목록 담기는 303 → 보던 목록(&cart=added), 1개 담김이어야 함: $STATUS $(location)"
jreq GET '/products?category=gpu&cart=added'
grep -qF '장바구니에 담았습니다.' "$BODY" && grep -q '<span class="cart-count">1</span>' "$BODY" || fail "목록에 담기 안내·배지 1이 없음"
cart_action delete "$(cart_item "$TEST_EMAIL" "$PID")"   # 다음 단계가 빈 장바구니로 시작하게
[ "$(cart_rows "$TEST_EMAIL")" = 0 ] || fail "확인용으로 담은 줄이 지워지지 않음"
# 비로그인 목록 담기 → 로그인 화면(돌아갈 목록 + 장바구니 안내). 레거시 담기와 같은 문구
new_session; jreq GET '/products?category=gpu'
CI4_CSRF=$(sed -n 's/.*name="csrf_test_name" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1)
jreq POST "/products/${PID}/cart" --data-urlencode "csrf_test_name=${CI4_CSRF}" --data-urlencode "quantity=1" --data-urlencode "return=/products?category=gpu"
[ "$STATUS" = 303 ] && [[ "$(location)" == */login.php\?return=%2Fproducts%3Fcategory%3Dgpu\&reason=cart ]] || fail "비로그인 목록 담기는 로그인 화면으로: $STATUS $(location)"
jreq GET '/login.php?return=%2Fproducts%3Fcategory%3Dgpu&reason=cart'
grep -qF '로그인하면 장바구니를 쓸 수 있습니다.' "$BODY" && grep -q 'name="return" value="/products?category=gpu"' "$BODY" || fail "로그인 화면에 장바구니 안내·돌아갈 목록이 없음"
pass "품절 → 비활성 버튼 (상세·목록), 목록 줄별 담기(CI4: 303 + 안내, 비로그인 → 로그인 안내)"

# ===== Task 7: 마이페이지 틀 =====

# 45. 비로그인: 마이페이지 → 로그인 화면(돌아갈 주소 포함) + 화면에 맞는 안내. 장바구니 안내 문구는 그대로
next; new_session; jreq GET /mypage.php
[ "$STATUS" = 302 ] && [ "$(location)" = "/login.php?return=%2Fmypage.php" ] || fail "비로그인 마이페이지는 로그인 화면(return=/mypage.php)으로 가야 함: $STATUS $(location)"
follow; grep -qF '마이페이지는 로그인한 뒤 볼 수 있습니다.' "$BODY" || fail "마이페이지 로그인 안내 문구가 없음"
jreq GET "/products/${PID2}"; add_to_cart "$PID2" 1; follow
grep -qF '로그인하면 장바구니를 쓸 수 있습니다.' "$BODY" || fail "장바구니 로그인 안내 문구가 바뀌면 안 됨"
pass "비로그인 마이페이지 → 로그인 화면, 화면별 안내 문구"

# 46. 로그인하면 마이페이지로 돌아오고, 본인 정보(이름은 이스케이프)와 가입일이 보인다
next; [ "$(login_with_return /mypage.php)" = /mypage.php ] || fail "로그인 후 마이페이지로 돌아와야 함"
jreq GET /mypage.php
# 가입일은 "오늘"이 아니라 DB에 저장된 가입 시각과 비교한다: 가입(30단계)과 여기 사이에 자정이 지나면 날짜가 달라진다
JOINED=$(php -r 'echo date("Y년 n월 j일", strtotime($argv[1]));' -- "$(sql_one "SELECT created_at FROM members WHERE email = ?" "$TEST_EMAIL")")
[ "$STATUS" = 200 ] || fail "로그인 후 마이페이지는 200이어야 함"
grep -qF "<dd>${TEST_EMAIL}</dd>" "$BODY" || fail "이메일이 없음"
grep -qF '<dd>검증&lt;b&gt;회원&lt;/b&gt;</dd>' "$BODY" || fail "이름이 이스케이프되어 나와야 함"
grep -qF "<dd>${JOINED}</dd>" "$BODY" || fail "가입일(${JOINED})이 없음"
grep -q 'href="/mypage.php"' "$BODY" || fail "머리글에 마이페이지 링크가 없음"
pass "로그인 → 마이페이지: 이름(이스케이프)·이메일·가입일, 머리글 링크"

# 47. 장바구니 요약은 실제 담긴 상품 종류 수와 같다
next; grep -qF '담긴 상품 <strong>0</strong>종' "$BODY" || fail "빈 장바구니 요약이 0종이어야 함"
jreq GET "/products/${PID2}"; add_to_cart "$PID2" 1
jreq GET /mypage.php; grep -qF '담긴 상품 <strong>1</strong>종' "$BODY" || fail "상품을 담은 뒤 요약이 1종이어야 함"
pass "장바구니 요약 (0종 → 담은 뒤 1종)"

# 48. 최근 주문·적립금 (3단계 Task 7에서 "준비 중"을 실제 값으로 바꿈). 주문이 없는 새 회원: 빈 안내, 주문 내역 링크, 적립금 0원
#     (주문이 있을 때의 값은 scripts/check-checkout.sh 22단계가 확인)
next; grep -qF '아직 결제한 주문이 없습니다.' "$BODY" || fail "주문이 없으면 빈 안내가 있어야 함"
grep -qF 'href="/orders"' "$BODY" || fail "주문 내역(/orders) 링크가 없음"
grep -qF '쓸 수 있는 적립금 <strong>0</strong>원' "$BODY" || fail "새 회원 적립금은 0원이어야 함"
pass "최근 주문 없음 안내, 주문 내역 링크, 적립금 0원"

# ===== Task 8: 로그인 시도 제한 (같은 이메일 10분 안에 5번 틀리면 10분 잠금) =====
LOCK_MSG='로그인 시도가 너무 많습니다. 10분 뒤에 다시 시도해 주세요.'
FAIL_MSG='이메일 또는 비밀번호가 올바르지 않습니다.'
login_try() {   # 사용: login_try 이메일 비밀번호  (현재 세션의 $CSRF 사용, 결과는 $STATUS·$BODY)
    jreq POST /login.php --data-urlencode "_csrf=${CSRF}" --data-urlencode "email=$1" --data-urlencode "password=$2"
}
attempt_count() { sql_one "SELECT COUNT(*) FROM login_attempts WHERE email_hash = SHA2(LOWER(?), 256)" "$1"; }

# 49. 4번째 실패까지는 보통 실패 문구, 5번째 실패부터 잠김 문구
next; new_session; jreq GET /login.php; CSRF=$(extract_csrf)
for i in 1 2 3 4; do
    login_try "$TEST_EMAIL" wrong-password
    grep -qF "$FAIL_MSG" "$BODY" || fail "${i}번째 실패는 보통 실패 문구여야 함"
done
login_try "$TEST_EMAIL" wrong-password
grep -qF "$LOCK_MSG" "$BODY" || fail "5번째 실패에 잠김 문구가 없음"
pass "1~4번째 실패 → 보통 문구, 5번째 → 잠김 문구"

# 50. 잠긴 동안은 맞는 비밀번호여도 로그인되지 않고, 잠긴 동안의 시도는 기록이 늘지 않는다
next; login_try "$TEST_EMAIL" "$TEST_PW"
[ "$STATUS" = 200 ] && grep -qF "$LOCK_MSG" "$BODY" || fail "잠긴 이메일은 맞는 비밀번호여도 200 + 잠김 문구여야 함: $STATUS"
grep -qi '^set-cookie: bm_auth=' "$HDR" && fail "잠긴 상태인데 bm_auth 쿠키가 생김"
[ "$(attempt_count "$TEST_EMAIL")" = 5 ] || fail "실패 기록은 5줄이어야 함 (잠긴 동안 시도는 기록 안 함): $(attempt_count "$TEST_EMAIL")"
pass "잠김 → 맞는 비밀번호도 거부, 쿠키 없음, 기록 5줄 유지"

# 51. 대소문자만 바꿔도 같은 이메일로 잠겨 있다, 다른 회원은 영향 없음
next; login_try "$(echo "$TEST_EMAIL" | tr '[:lower:]' '[:upper:]')" "$TEST_PW"
grep -qF "$LOCK_MSG" "$BODY" || fail "대문자 이메일로도 잠김이어야 함"
login_try "$TEST_EMAIL2" "$TEST_PW"
[ "$STATUS" = 302 ] || fail "다른 회원은 로그인되어야 함: $STATUS"
pass "대문자 이메일도 잠김, 다른 회원은 로그인됨"

# 52. 없는 이메일도 똑같이 잠긴다 (잠김 문구로 가입 여부가 드러나지 않게). 그 이메일로 가입하면
#     가입은 되고 오류 화면 대신 로그인 화면에서 기다리라는 안내를 본다
next; new_session; jreq GET /login.php; CSRF=$(extract_csrf)
for i in 1 2 3 4 5; do login_try "$TEST_EMAIL3" wrong-password; done
grep -qF "$LOCK_MSG" "$BODY" || fail "없는 이메일도 5번째 실패에 잠김 문구여야 함"
jreq GET /register.php; CSRF=$(extract_csrf)
signup "$TEST_EMAIL3" "$TEST_PW" "$TEST_PW" '잠긴회원' /mypage.php
[ "$STATUS" = 302 ] && [ "$(location)" = "/login.php?return=%2Fmypage.php" ] || fail "잠긴 이메일 가입은 로그인 화면으로 가야 함: $STATUS $(location)"
[ "$(member_count "$TEST_EMAIL3")" = 1 ] || fail "가입은 되어야 함"
follow; grep -qF '10분 뒤에 로그인해 주세요' "$BODY" || fail "가입 후 잠김 안내가 없음"
pass "없는 이메일도 잠김, 그 이메일로 가입 → 가입됨 + 로그인 화면 안내 (오류 화면 아님)"

# 53. 로그인 성공 시 정리: 만료된 토큰·10분 지난 실패 기록이 지워지고, 성공한 이메일의 실패 기록도 지워진다
next
STALE_TOKEN=$(php -r 'echo bin2hex(random_bytes(32));')
STALE_KEY="stale-$(date +%s)-$$@buildmate.local"
sql_one "INSERT INTO auth_tokens (member_id, token_hash, expires_at, created_at) SELECT id, ?, '2000-01-01 00:00:00', '2000-01-01 00:00:00' FROM members WHERE email = ?" "$STALE_TOKEN" "$TEST_EMAIL2" >/dev/null
sql_one "INSERT INTO login_attempts (email_hash, attempted_at) VALUES (SHA2(LOWER(?), 256), '2000-01-01 00:00:00')" "$STALE_KEY" >/dev/null
new_session; jreq GET /login.php; CSRF=$(extract_csrf)
login_try "$TEST_EMAIL2" wrong-password
[ "$(attempt_count "$TEST_EMAIL2")" = 1 ] || fail "실패 기록 1줄이 생겨야 함"
login_try "$TEST_EMAIL2" "$TEST_PW"
[ "$STATUS" = 302 ] || fail "로그인 성공은 302여야 함"
[ "$(sql_one "SELECT COUNT(*) FROM auth_tokens WHERE token_hash = ?" "$STALE_TOKEN")" = 0 ] || fail "만료된 토큰이 지워지지 않음"
[ "$(attempt_count "$STALE_KEY")" = 0 ] || fail "10분 지난 실패 기록이 지워지지 않음"
[ "$(attempt_count "$TEST_EMAIL2")" = 0 ] || fail "성공한 이메일의 실패 기록이 지워지지 않음"
pass "로그인 성공 → 만료 토큰·오래된 실패 기록·본인 실패 기록 정리"

# ===== 3단계 Task 6: 특가 표시와 1인 1개 (레거시 화면. 주문서 쪽은 phpunit과 load-deal.sh) =====
# 임시 특가: RX 7600 (정가 339,000원)을 지금부터 1시간 299,000원에. 끝나면 cleanup이 지운다
DID=$(sql_one "SELECT id FROM products WHERE name LIKE ?" "%RX 7600 Fighter%")
DEAL_ID=$(php -r 'require "/var/www/shared/src/Db.php";
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME"));
    $now = date("Y-m-d H:i:s");
    $pdo->prepare("INSERT INTO special_deals (product_id, deal_price, starts_at, ends_at, created_at, updated_at) VALUES (?, 299000, ?, ?, ?, ?)")
        ->execute([$argv[1], date("Y-m-d H:i:s", time() - 60), date("Y-m-d H:i:s", time() + 3600), $now, $now]);
    echo $pdo->lastInsertId();' -- "$DID")

# 54. 상세·목록·메인에 정가 취소선 + 할인율 + 특가 가격 + 끝나는 시각, 상세 수량은 최대 1
next; jreq GET "/products/${DID}"
grep -qF '<p class="price is-deal">' "$BODY" && grep -qF '339,000원</s> <b class="off">11%</b>' "$BODY" && grep -qF '299,000<small>원</small>' "$BODY" \
    || fail "상세에 특가 표시(정가 취소선·11%·299,000원)가 없음"
grep -qF '<span class="deal-tag">특가</span>' "$BODY" && grep -qF '한 사람이 1개만 살 수 있습니다' "$BODY" && grep -q 'name="quantity" value="1" min="1" max="1"' "$BODY" \
    || fail "상세에 특가 표시·1인 1개 안내·수량 최대 1이 없음"
get "/products?category=gpu"; grep -qF '299,000<small>원</small>' "$BODY" || fail "목록에 특가 가격이 없음"
get "/"; grep -qF '진행 중인 특가' "$BODY" && grep -q "class=\"card is-deal\" data-deal-card href=\"/products/${DID}\"" "$BODY" || fail "메인에 진행 중인 특가 카드가 없음"
# 남은 시간: 서버가 남은 초(약 3600초)와 "00:59:5x"(만든 그 초에 열면 "01:00:00") 글자를 그리고, 카운트다운 스크립트를 불러온다
# (1초씩 줄이는 건 브라우저에서 확인)
grep -qE 'data-deal-remaining="3[56][0-9]{2}">0[01]:[0-9]{2}:[0-9]{2}</span>' "$BODY" && grep -qF '/assets/js/deal-countdown.js' "$BODY"     || fail "특가 남은 시간(서버 초·글자)이나 카운트다운 스크립트가 없음"
pass "특가 표시: 상세(취소선·11%·299,000원·1인 1개·수량 최대 1), 목록, 메인 특가 구역, 남은 시간 카운트다운"

# 55. 담기: 2개는 거부, 1개는 담김, 한 번 더 담으면 1인 1개로 거부 (조건부 UPDATE 한도 = 1)
next; jreq GET "/products/${DID}"
add_to_cart "$DID" 2; follow
[ -z "$(cart_qty "$TEST_EMAIL2" "$DID")" ] || fail "특가 2개는 담기면 안 됨"
add_to_cart "$DID" 1; follow
[ "$(cart_qty "$TEST_EMAIL2" "$DID")" = 1 ] || fail "특가 1개는 담겨야 함"
add_to_cart "$DID" 1; follow
grep -qF '특가 상품은 1인 1개만 살 수 있습니다' "$BODY" && [ "$(cart_qty "$TEST_EMAIL2" "$DID")" = 1 ] || fail "두 번째 담기는 1인 1개로 거부되어야 함"
pass "특가 담기: 2개 거부, 1개 담김, 또 담기 → 1인 1개 안내, 수량 1 그대로"

# 56. 장바구니: 특가 가격으로 계산, 수량 2로 변경 거부. 특가 전에 2개 담아 둔 경우 이유를 보여 주고 합계에서 뺀다
next; jreq GET /cart.php
grep -qF '299,000<small>원</small>' "$BODY" || fail "장바구니에 특가 가격이 없음"
cart_action update "$(cart_item "$TEST_EMAIL2" "$DID")" 2; follow
grep -qF '수량은 1~1개로 입력해 주세요.' "$BODY" && [ "$(cart_qty "$TEST_EMAIL2" "$DID")" = 1 ] || fail "특가 수량 2 변경은 거부되어야 함"
sql_one "UPDATE cart_items SET quantity = 2 WHERE id = ?" "$(cart_item "$TEST_EMAIL2" "$DID")" >/dev/null
jreq GET /cart.php
grep -qF '특가 상품은 1인 1개만 살 수 있습니다. 수량을 1개로 바꿔 주세요.' "$BODY" || fail "2개 담긴 특가에 이유가 없음"
pass "특가 장바구니: 특가 가격, 수량 2 변경 거부, 특가 전에 2개 담은 줄은 이유 표시"

# ===== 5단계 Task 3: 담기 규칙을 공용 클래스(shared/src/Cart.php)로 옮김. 위 34~39·55단계가 문구·동작이 같은지 본다 =====

# 57. 같은 회원이 재고 3개 상품을 동시에 10번 1개씩 담기 → 장바구니 1줄, 수량 정확히 3 (한도를 넘지 않고, 줄이 둘로 갈라지지 않음)
#     처음 담기가 겹치면 INSERT 하나만 성공하고 나머지는 1062 → 조건부 UPDATE를 다시 시도한다 (Cart::add).
#     요청마다 따로 로그인한 세션을 쓴다: 한 세션이면 PHP 파일 세션의 잠금 때문에 요청이 차례로 처리되어 DB 동시성을 확인하지 못한다.
#     두 번째 테스트 회원을 쓴다 (첫 번째 회원은 49단계에서 일부러 잠가 두어 10분 동안 로그인할 수 없다)
next; sql_one "DELETE ci FROM cart_items ci JOIN members m ON m.id = ci.member_id WHERE m.email = ? AND ci.product_id = ?" "$TEST_EMAIL2" "$PID" >/dev/null
MAIN_JAR="$JAR"; PAR="$(mktemp -d)"
for i in $(seq 1 10); do
    JAR="${PAR}/jar${i}"; new_session
    jreq GET /login.php; CSRF=$(extract_csrf); login_try "$TEST_EMAIL2" "$TEST_PW"
    [ "$STATUS" = 302 ] || fail "동시 담기용 ${i}번째 로그인이 안 됨"
    jreq GET "/products/${PID}"; jar_csrf > "${PAR}/token${i}"   # 5단계 Task 5부터 담기는 CI4 (쿠키 토큰)
done
JAR="$MAIN_JAR"
for i in $(seq 1 10); do
    curl -s -o /dev/null -w '%{http_code}\n' -b "${PAR}/jar${i}" -X POST --data-urlencode "csrf_test_name=$(cat "${PAR}/token${i}")" \
        --data-urlencode "quantity=1" --data-urlencode "return=/products/${PID}" \
        "${BASE}/products/${PID}/cart" > "${PAR}/code${i}" &
done
wait
CODES=$(cat "${PAR}"/code* | sort | uniq -c | awk '{ print $2 "x" $1 }' | tr '\n' ' ')
rm -rf "$PAR"
[ "$CODES" = "303x10 " ] || fail "동시 담기 10번은 모두 303이어야 함 (DB 오류 없이): ${CODES}"
ROWS=$(sql_one "SELECT COUNT(*) FROM cart_items ci JOIN members m ON m.id = ci.member_id WHERE m.email = ? AND ci.product_id = ?" "$TEST_EMAIL2" "$PID")
[ "$ROWS" = 1 ] && [ "$(cart_qty "$TEST_EMAIL2" "$PID")" = 3 ] || fail "동시 담기 뒤 1줄·수량 3이어야 함 (줄 ${ROWS}, 수량 $(cart_qty "$TEST_EMAIL2" "$PID"))"
pass "동시 담기 10번(재고 3) → 모두 303, 장바구니 1줄·수량 3"

# ===== 9단계 Task 2: 회원 비밀번호 변경 (레거시 /password.php, SharedAuth::changePassword) =====
# 두 번째 테스트 회원으로 두 기기(A, B)에서 로그인한 뒤 A에서 바꾼다. 비밀번호는 끝까지 다시 채워지지 않는다.
NEW_PW='check-newpass-5678'
JAR_A="$(mktemp)"; JAR_B="$(mktemp)"; MAIN_JAR="$JAR"
JAR="$JAR_B"; new_session; jreq GET /login.php; CSRF=$(extract_csrf); login_try "$TEST_EMAIL2" "$TEST_PW"
[ "$STATUS" = 302 ] || fail "기기 B 로그인이 안 됨"
JAR="$JAR_A"; new_session; jreq GET /login.php; CSRF=$(extract_csrf); login_try "$TEST_EMAIL2" "$TEST_PW"
[ "$STATUS" = 302 ] || fail "기기 A 로그인이 안 됨"
change_pw() {   # 사용: change_pw 지금 새 확인  (현재 세션의 $CSRF 사용)
    jreq POST /password.php --data-urlencode "_csrf=${CSRF}" --data-urlencode "current_password=$1" --data-urlencode "password=$2" --data-urlencode "password_confirm=$3"
}

# 58. 거부: 비로그인은 로그인 화면으로, CSRF 없음 400, 지금 비밀번호 틀림·규칙 미달·지금과 같음·확인 다름은 422 + 칸별 안내
next; STATUS=$(curl -s -o /dev/null -D "$HDR" -w '%{http_code}' "${BASE}/password.php")
[ "$STATUS" = 302 ] && [[ "$(location)" == /login.php\?return=%2Fpassword.php* ]] || fail "비로그인 비밀번호 변경은 로그인 화면으로: $STATUS $(location)"
jreq GET /password.php; CSRF=$(extract_csrf)
[ "$STATUS" = 200 ] && grep -q 'name="current_password"' "$BODY" || fail "비밀번호 변경 화면이 열리지 않음: $STATUS"
jreq POST /password.php --data-urlencode "current_password=${TEST_PW}" --data-urlencode "password=${NEW_PW}" --data-urlencode "password_confirm=${NEW_PW}"
[ "$STATUS" = 400 ] || fail "CSRF 없는 변경은 400이어야 함: $STATUS"
change_pw 'wrong-pass-0000' "$NEW_PW" "$NEW_PW"; [ "$STATUS" = 422 ] && grep -qF '지금 비밀번호가 맞지 않습니다.' "$BODY" || fail "지금 비밀번호 틀림은 422 + 안내: $STATUS"
! grep -qF "$NEW_PW" "$BODY" || fail "오류 화면에 입력한 비밀번호가 다시 채워짐"
change_pw "$TEST_PW" 'short' 'short';     [ "$STATUS" = 422 ] && grep -qF '8자 이상이어야 합니다.' "$BODY" || fail "8자 미만은 422: $STATUS"
change_pw "$TEST_PW" "$TEST_PW" "$TEST_PW"; [ "$STATUS" = 422 ] && grep -qF '지금 비밀번호와 다른 비밀번호' "$BODY" || fail "지금과 같은 비밀번호는 422: $STATUS"
change_pw "$TEST_PW" "$NEW_PW" 'different-9999'; [ "$STATUS" = 422 ] && grep -qF '새 비밀번호가 서로 다릅니다.' "$BODY" || fail "확인 다름은 422: $STATUS"
pass "비밀번호 변경 거부 (비로그인 → 로그인, CSRF 400, 틀림·짧음·같음·확인 다름 422, 비밀번호 다시 안 채움)"

# 59. 성공: A는 303 → 마이페이지(안내, 로그인 유지), B는 레거시·CI4 모두 로그인 풀림, 옛 비밀번호 실패·새 비밀번호 성공
next; change_pw "$TEST_PW" "$NEW_PW" "$NEW_PW"
[ "$STATUS" = 303 ] && [ "$(location)" = /mypage.php ] || fail "변경 성공은 303 → /mypage.php: $STATUS $(location)"
jreq GET /mypage.php
[ "$STATUS" = 200 ] && grep -qF '비밀번호를 바꿨습니다.' "$BODY" || fail "기기 A는 로그인 유지 + 안내가 있어야 함: $STATUS"
JAR="$JAR_B"; jreq GET /mypage.php
[ "$STATUS" = 302 ] && [[ "$(location)" == /login.php* ]] || fail "기기 B는 레거시 마이페이지에서 로그인 풀림: $STATUS $(location)"
jreq GET /orders
[[ "$STATUS" == 30[23] ]] && [[ "$(location)" == */login.php* ]] || fail "기기 B는 CI4 주문 목록에서도 로그인 풀림: $STATUS $(location)"
new_session; jreq GET /login.php; CSRF=$(extract_csrf); login_try "$TEST_EMAIL2" "$TEST_PW"
[ "$STATUS" != 302 ] || fail "옛 비밀번호로 로그인되면 안 됨"
login_try "$TEST_EMAIL2" "$NEW_PW"; [ "$STATUS" = 302 ] || fail "새 비밀번호로 로그인되어야 함: $STATUS"
JAR="$MAIN_JAR"; rm -f "$JAR_A" "$JAR_B"
pass "비밀번호 변경 성공 (기기 A 유지·안내, 기기 B 레거시·CI4 로그아웃, 새 비밀번호로만 로그인)"

# ===== 11단계 Task 1: 접속 주소(IP) 기준 로그인 제한, 체험 계정은 이메일로 잠그지 않음 =====
clear_my_ip   # 위 단계들이 남긴 실패 기록을 지우고 0부터 센다

# 60. 비밀번호를 공개한 데모 계정: 5번 틀려도 보통 실패 문구이고, 맞는 비밀번호로 바로 로그인된다 (남이 잠글 수 없음)
next; new_session; jreq GET /login.php; CSRF=$(extract_csrf)
for _ in 1 2 3 4 5; do login_try demo@buildmate.local wrong-password; done
grep -qF "$FAIL_MSG" "$BODY" || fail "데모 계정은 5번 틀려도 잠김 문구가 나오면 안 됨"
login_try demo@buildmate.local 'demo1234!'
[ "$STATUS" = 302 ] || fail "5번 틀린 뒤에도 데모 계정으로 로그인되어야 함: $STATUS"
jreq GET /login.php; CSRF=$(extract_csrf); jreq POST /logout.php --data-urlencode "_csrf=${CSRF}"
pass "데모 계정은 5번 틀려도 잠기지 않음"

# 61. 이메일을 매번 바꿔도 같은 IP에서 20번 틀리면 막힌다. 개발 문은 방문자가 보낸 X-Forwarded-For를 믿지 않으므로 주소를 지어내도 소용없다
next; new_session; jreq GET /login.php; CSRF=$(extract_csrf)
for i in $(seq 1 20); do
    STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" -H "X-Forwarded-For: 203.0.113.${i}" \
        --data-urlencode "_csrf=${CSRF}" --data-urlencode "email=ip-${i}-${TEST_EMAIL}" --data-urlencode "password=wrong-password" "${BASE}/login.php")
    if [ "$i" -lt 20 ]; then grep -qF "$FAIL_MSG" "$BODY" || fail "${i}번째까지는 보통 실패 문구여야 함"; fi
done
grep -qF "$LOCK_MSG" "$BODY" || fail "같은 IP의 20번째 실패에 잠김 문구가 없음"
[ "$(sql_one "SELECT COUNT(*) FROM login_attempts WHERE scope = 'member' AND ip = ?" "$MY_IP")" = 20 ] || fail "실패 20줄이 이 컨테이너 주소(${MY_IP})로 남아야 함"
login_try "$TEST_EMAIL2" "$NEW_PW"
[ "$STATUS" = 200 ] && grep -qF "$LOCK_MSG" "$BODY" || fail "잠긴 IP에서는 맞는 비밀번호여도 막혀야 함: $STATUS"
clear_my_ip; login_try "$TEST_EMAIL2" "$NEW_PW"
[ "$STATUS" = 302 ] || fail "기록이 없어지면 다시 로그인되어야 함: $STATUS"
pass "이메일을 바꿔 가며 20번 실패 → 그 IP 잠김 (지어낸 X-Forwarded-For는 무시)"

# ===== 12단계 Task 1: 메인 베스트 =====
# 순위 표(best_sellers)를 잠깐 바꿔 확인하고 원래 줄로 되돌린다. 순위 계산 자체는 phpunit(BestSellersTest)이 본다
BEST_JSON="SELECT JSON_ARRAYAGG(JSON_OBJECT('p', product_id, 'q', quantity, 'c', CAST(computed_at AS CHAR))) FROM best_sellers"
BEST_SAVED=$(sql_one "$BEST_JSON")
restore_best() {
    sql_one "DELETE FROM best_sellers" >/dev/null
    if [ -n "$BEST_SAVED" ]; then
        sql_one "INSERT INTO best_sellers (product_id, quantity, computed_at)
            SELECT j.p, j.q, j.c FROM JSON_TABLE(?, '\$[*]' COLUMNS (p BIGINT PATH '\$.p', q INT PATH '\$.q', c DATETIME PATH '\$.c')) j" "$BEST_SAVED" >/dev/null
    fi
}
best_ids() { grep -oE 'class="card is-best" href="/products/[0-9]+"' "$BODY" | grep -oE '[0-9]+' | paste -sd, -; }

# 62. 숨김 상품이 1등이어도 빠지고, 남은 상품이 많이 팔린 순서로 1~4위. 4개가 안 되면 구역이 없다
next; BEST_CHANGED=1
sql_one "DELETE FROM best_sellers" >/dev/null
sql_one "INSERT INTO best_sellers (product_id, quantity, computed_at) SELECT id, 1000000, ? FROM products WHERE name LIKE ? AND status = 'hidden' LIMIT 1" "$(date '+%F %T')" '%MAXWELL PRO 600W%' >/dev/null
sql_one "INSERT INTO best_sellers (product_id, quantity, computed_at) SELECT id, id, ? FROM products WHERE status = 'on_sale' ORDER BY id DESC LIMIT 5" "$(date '+%F %T')" >/dev/null
[ "$(sql_one "SELECT COUNT(*) FROM best_sellers")" = 6 ] || fail "확인용 순위 6줄(숨김 1 + 판매 중 5)을 넣지 못함"
EXPECTED=$(sql_one "SELECT GROUP_CONCAT(id ORDER BY id DESC) FROM (SELECT id FROM products WHERE status = 'on_sale' ORDER BY id DESC LIMIT 4) t")
get /
[ "$STATUS" = 200 ] && [ "$(best_ids)" = "$EXPECTED" ] || fail "베스트 4개의 순서가 다름: $(best_ids) (기대 ${EXPECTED})"
[ "$(grep -oE '<span class="rank">[0-9]위' "$BODY" | grep -oE '[0-9]' | paste -sd, -)" = 1,2,3,4 ] || fail "순위 표시가 1~4위가 아님"
! grep -qF 'MAXWELL PRO 600W' "$BODY" || fail "숨김 상품이 베스트에 보임"
grep -qF '시뮬레이션 주문' "$BODY" || fail "시뮬레이션 주문이라는 안내가 없음"
sql_one "DELETE FROM best_sellers ORDER BY quantity LIMIT 2" >/dev/null   # 판매 중 3개만 남김
get /
[ "$STATUS" = 200 ] && ! grep -qF '<h2>베스트</h2>' "$BODY" || fail "4개가 안 되면 베스트 구역이 없어야 함: $STATUS"
restore_best
[ "$(sql_one "$BEST_JSON")" = "$BEST_SAVED" ] || fail "베스트 순위를 원래대로 되돌리지 못함 (spark stats:rollup으로 다시 계산할 것)"
BEST_CHANGED=
pass "메인 베스트 (많이 팔린 순 1~4위, 숨김 제외, 4개 미만이면 숨김)"

# ===== 14단계: 글자가 아닌 입력 =====

# 63. NUL이 든 비밀번호, UTF-8이 아닌 이름으로 가입 → 서버 오류가 아니라 칸별 안내, 회원은 안 생김
next; new_session; BAD_EMAIL="bad-${TEST_EMAIL}"
bad_register() {   # $1 비밀번호 $2 이름 (둘 다 주소 인코딩된 그대로 보낸다)
    jreq GET /register.php
    jreq POST /register.php --data "_csrf=$(extract_csrf)&password=$1&password_confirm=$1&name=$2" --data-urlencode "email=${BAD_EMAIL}"
}
bad_register 'abcd%00efgh1' 'a'
grep -qF '비밀번호는 8자 이상' "$BODY" || fail "NUL이 든 비밀번호에 칸별 안내가 없음"
bad_register 'abcdefgh1' '%ff%fe'
grep -qF '이름을 입력' "$BODY" || fail "깨진 이름에 칸별 안내가 없음"
[ "$(member_count "$BAD_EMAIL")" = 0 ] || fail "잘못된 입력으로 회원이 생김"
pass "NUL·깨진 글자로 가입 → 칸별 안내, 회원 없음"

echo "ALL CHECKS PASSED"
