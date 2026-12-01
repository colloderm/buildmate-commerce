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

# GET 요청. 결과: $STATUS, $HDR, $BODY
get() { STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' "${BASE}$1"); }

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

echo "ALL CHECKS PASSED"
