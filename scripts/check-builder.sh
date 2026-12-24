#!/usr/bin/env bash
#
# 견적·비교·필터 HTTP 검증 (5단계, Task 6부터 단계를 늘려 간다: Task 7 비교, Task 9~10 견적)
#         견적(Task 9): /builder 화면, 즉시 검사 API, 추천 적용으로 문제가 사라지는 흐름, 이상한 주소 값
#         견적 저장(Task 10): 저장 → 비로그인 공유 화면 → 바로 주문 → 내 견적·삭제, 49개에서 10개 세션 동시 저장 → 1개만
#
# 무엇을: 실제 HTTP 요청으로 상품 목록 스펙 필터(Task 6)와 상품 비교(Task 7)가 규칙대로 동작하는지 확인한다.
#         필터: 항목 안 OR·항목끼리 AND, 숫자 구간, 숨김 상품 제외, 이상한 값은 오류 없이 무시
#         비교: 비교함 쿠키 담기·거절(다른 카테고리·5개째)·CSRF·조작한 쿠키 정리·비우기
#         기대 개수는 DB에서 직접 센 값과 비교한다 (샘플 데이터가 바뀌어도 규칙 확인은 그대로).
# 전제:   CatalogSeeder·SpecSeeder 샘플 데이터 (spark db:seed CatalogSeeder, SpecSeeder)
# 실행:   docker compose exec php bash /var/www/scripts/check-builder.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 하나라도 실패하면 이유를 출력하고 종료 코드 1
#         DB는 읽기만 한다. 예외: 견적 담기·저장 검증(21~27단계)의 임시 회원과 그 장바구니·저장 견적은 끝날 때 지운다
#         (견적은 회원을 지우면 CASCADE로 함께 지워진다).
#         비교함은 이 스크립트의 쿠키 파일에만 남고 끝나면 지운다
#
set -u

BASE="${BASE_URL:-http://nginx}"

HDR="$(mktemp)"
BODY="$(mktemp)"
JAR="$(mktemp)"   # 쿠키 저장 파일 (비교함 bm_compare와 CI4 CSRF 쿠키: 브라우저 역할)
# 21~23단계(견적 담기)용 임시 회원: 가입 화면으로 만들고, 끝나면 장바구니·회원을 지운다 (로그인 토큰은 CASCADE)
TEST_EMAIL="builder-$(date +%s)-$$@buildmate.local"
TEST_PW='builder-pass-1234'
cleanup() {
    sql_one "DELETE c FROM cart_items c JOIN members m ON m.id = c.member_id WHERE m.email = ?" "$TEST_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM members WHERE email = ?" "$TEST_EMAIL" >/dev/null 2>&1 || true
    rm -f "$HDR" "$BODY" "$JAR"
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

# GET 요청. 결과: $STATUS, $HDR, $BODY  (-g: 주소의 [ ]를 curl 패턴으로 해석하지 않음 = spec[...] 주소를 그대로 보냄)
get() { STATUS=$(curl -s -g -o "$BODY" -D "$HDR" -w '%{http_code}' "${BASE}$1"); }

# 쿠키 파일을 쓰는 요청 (curl 옵션을 그대로 받음). 결과: $STATUS, $HDR, $BODY
jreq() { STATUS=$(curl -s -g -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" "$@"); }
# 쿠키 파일의 값 (CI4 CSRF는 regenerate=true라 POST마다 바뀌므로 매번 쿠키에서 읽는다. 다른 검증 스크립트와 같은 방법)
jar_cookie() { awk -v name="$1" '$6 == name { v = $7 } END { print v }' "$JAR"; }
# 쿠키에는 가리지 않은 값이 있다. 폼 토큰은 "가린 값 + 무작위 값"이라(14단계), 무작위 값을 0 32개로 두면 쿠키 값 그대로 만들 수 있다
jar_csrf() { printf '%s%032d' "$(jar_cookie csrf_cookie_name)" 0; }
location() { grep -i '^location:' "$HDR" | tr -d '\r' | sed 's/^[Ll]ocation: //'; }
# 비교함에 담기·빼기. 사용: compare_post add 상품번호 [돌아갈 주소]
compare_post() {
    jreq -X POST --data-urlencode "csrf_test_name=$(jar_csrf)" --data-urlencode "product=$2" \
        --data-urlencode "return=${3:-/products?category=gpu}" "${BASE}/compare/$1"
}

# 바인딩한 SQL 한 값 (다른 검증 스크립트와 같은 방식: 공용 Db 연결 + prepared statement)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

# 목록 화면의 "상품 N개"의 N, 고른 조건 칩 수
total() { grep -oE '<span class="total">상품 [0-9]+개' "$BODY" | sed 's/[^0-9]//g'; }
chips() { grep -c 'class="filter-chip"' "$BODY"; }

# ---- 기준 값: DB에서 직접 센다 (화면 결과와 비교) ----
GPU=$(sql_one "SELECT id FROM categories WHERE slug = 'gpu'")
LENGTH_ATTR=$(sql_one "SELECT id FROM spec_attributes WHERE code = 'gpu.length'")
CHIPSET_ATTR=$(sql_one "SELECT id FROM spec_attributes WHERE code = 'gpu.chipset'")
if [ -z "$GPU" ] || [ -z "$LENGTH_ATTR" ] || [ -z "$CHIPSET_ATTR" ]; then
    echo "FAIL 0. 샘플 데이터 없음 (CatalogSeeder·SpecSeeder 먼저)"
    exit 1
fi
option_id() { sql_one "SELECT id FROM spec_options WHERE attribute_id = ? AND name = ?" "$CHIPSET_ATTR" "$1"; }
# 판매 중 그래픽카드 중 길이 ≤ N 개수
db_length_max() {
    sql_one "SELECT COUNT(*) FROM products p JOIN product_spec_numbers n ON n.product_id = p.id AND n.attribute_id = ?
             WHERE p.category_id = ? AND p.status = 'on_sale' AND n.value <= ?" "$LENGTH_ATTR" "$GPU" "$1"
}
# 판매 중 그래픽카드 중 칩셋이 두 선택지 중 하나인 개수 (같은 번호 두 번이면 하나만 고른 것)
db_chipset() {
    sql_one "SELECT COUNT(DISTINCT p.id) FROM products p JOIN product_spec_options o ON o.product_id = p.id
             WHERE p.category_id = ? AND p.status = 'on_sale' AND o.option_id IN (?, ?)" "$GPU" "$1" "$2"
}
RTX4060=$(option_id 'RTX 4060')
RTX4060TI=$(option_id 'RTX 4060 Ti')
GPU_TOTAL=$(sql_one "SELECT COUNT(*) FROM products WHERE category_id = ? AND status = 'on_sale'" "$GPU")

# ---- 1. 필터 칸 ----
next; get '/products?category=gpu'
[ "$STATUS" = 200 ] || fail "그래픽카드 목록이 200이 아님"
grep -q '<form class="filter-form" method="get" action="/products">' "$BODY" || fail "필터 폼이 없음"
grep -q "name=\"spec\[gpu.chipset\]\[\]\" value=\"${RTX4060}\"" "$BODY" || fail "칩셋 체크 상자가 없음"
grep -q 'name="spec\[gpu.length\]" value="300"' "$BODY" || fail "길이 구간 라디오가 없음"
[ "$(total)" = "$GPU_TOTAL" ] || fail "조건 없는 그래픽카드 수 $(total) ≠ DB ${GPU_TOTAL}"
pass "그래픽카드 목록에 필터 칸(칩셋 체크 상자·길이 구간), 상품 ${GPU_TOTAL}개"

# ---- 2. 카테고리 없으면 필터 칸 없음, spec은 무시 ----
next; get "/products?spec[gpu.length]=250"
ALL=$(sql_one "SELECT COUNT(*) FROM products WHERE status = 'on_sale'")
[ "$STATUS" = 200 ] || fail "카테고리 없는 spec 주소가 200이 아님"
! grep -q 'class="filter-form"' "$BODY" || fail "카테고리 없는데 필터 칸이 나옴"
[ "$(total)" = "$ALL" ] || fail "카테고리 없으면 spec을 무시해야 함 ($(total) ≠ 전체 ${ALL})"
pass "카테고리 없이 spec만 → 필터 칸 없음, 전체 ${ALL}개 그대로"

# ---- 3. 숫자 구간: 길이 이하 ----
next
SUMMARY=''
for bound in 250 300 330; do
    get "/products?category=gpu&spec[gpu.length]=${bound}"
    want=$(db_length_max "$bound")
    [ "$STATUS" = 200 ] && [ "$(total)" = "$want" ] || fail "길이 ${bound}mm 이하: 화면 $(total) ≠ DB ${want}"
    [ "$(chips)" = 1 ] || fail "길이 구간 칩이 1개가 아님 ($(chips))"
    SUMMARY="${SUMMARY} ≤${bound}:${want}"
done
pass "길이 구간 →${SUMMARY} (DB 직접 계산과 같음, 칩 1개)"

# ---- 4. 숨김 상품 제외 (길이 값이 있는 숨김 그래픽카드가 있을 때) ----
next
HIDDEN_ID=$(sql_one "SELECT p.id FROM products p JOIN product_spec_numbers n ON n.product_id = p.id AND n.attribute_id = ?
    WHERE p.category_id = ? AND p.status = 'hidden' ORDER BY p.id LIMIT 1" "$LENGTH_ATTR" "$GPU")
if [ -z "$HIDDEN_ID" ]; then
    pass "숨김 그래픽카드에 길이 값이 없어 건너뜀 (3단계의 DB 계산이 판매 중만 셈)"
else
    get "/products?category=gpu&spec[gpu.length]=330"
    ! grep -q "href=\"/products/${HIDDEN_ID}\"" "$BODY" || fail "숨김 상품 #${HIDDEN_ID}이 필터 결과에 나옴"
    pass "숨김 그래픽카드 #${HIDDEN_ID}(길이 값 있음)는 330mm 이하 결과에 없음"
fi

# ---- 5. 선택지: 한 항목 안은 OR ----
next
get "/products?category=gpu&spec[gpu.chipset][]=${RTX4060}"
ONE=$(total); WANT_ONE=$(db_chipset "$RTX4060" "$RTX4060")
get "/products?category=gpu&spec[gpu.chipset][]=${RTX4060}&spec[gpu.chipset][]=${RTX4060TI}"
TWO=$(total); WANT_TWO=$(db_chipset "$RTX4060" "$RTX4060TI")
[ "$ONE" = "$WANT_ONE" ] && [ "$TWO" = "$WANT_TWO" ] || fail "칩셋 OR: 화면 ${ONE}/${TWO} ≠ DB ${WANT_ONE}/${WANT_TWO}"
[ "$(chips)" = 2 ] || fail "칩셋 2개 골랐는데 칩이 $(chips)개"
grep -q "value=\"${RTX4060TI}\" checked" "$BODY" || fail "고른 칩셋이 체크되어 있지 않음"
pass "칩셋 RTX 4060 → ${ONE}개, RTX 4060 + 4060 Ti(OR) → ${TWO}개, 칩 2개"

# ---- 6. 항목끼리는 AND ----
next
get "/products?category=gpu&spec[gpu.chipset][]=${RTX4060}&spec[gpu.chipset][]=${RTX4060TI}&spec[gpu.length]=250"
WANT=$(sql_one "SELECT COUNT(DISTINCT p.id) FROM products p
    JOIN product_spec_options o ON o.product_id = p.id AND o.option_id IN (?, ?)
    JOIN product_spec_numbers n ON n.product_id = p.id AND n.attribute_id = ? AND n.value <= 250
    WHERE p.category_id = ? AND p.status = 'on_sale'" "$RTX4060" "$RTX4060TI" "$LENGTH_ATTR" "$GPU")
[ "$STATUS" = 200 ] && [ "$(total)" = "$WANT" ] || fail "칩셋 OR × 길이 AND: 화면 $(total) ≠ DB ${WANT}"
pass "(RTX 4060 또는 4060 Ti) 그리고 길이 250mm 이하 → ${WANT}개"

# ---- 7. 정렬 링크와 필터 초기화가 조건을 지킴 ----
next; get "/products?category=gpu&spec[gpu.length]=300"
grep -q 'href="/products?category=gpu&amp;sort=price_asc&amp;spec%5Bgpu.length%5D=300"' "$BODY" || fail "정렬 링크가 필터 조건을 유지하지 않음"
grep -q '<a class="filter-reset" href="/products?category=gpu">필터 초기화</a>' "$BODY" || fail "필터 초기화가 카테고리만 남기지 않음"
pass "정렬 링크는 필터 유지, 필터 초기화는 카테고리만 남김"

# ---- 8. 이상한 값은 오류 없이 무시 (없는 항목·선택지·구간, 배열/글자 뒤바뀜, 필터 아닌 항목, 스크립트 글자) ----
next
for query in \
    'spec[gpu.length]=999' 'spec[gpu.length][]=300' 'spec[gpu.chipset]=abc' 'spec[gpu.chipset][]=99999999' \
    'spec[gpu.chipset][]=%3Cscript%3E' 'spec[nope][]=1' 'spec=x' 'spec[gpu.power]=250' 'spec[gpu.chipset][x][]=1'; do
    get "/products?category=gpu&${query}"
    [ "$STATUS" = 200 ] || fail "이상한 값(${query})에 200이 아님"
    [ "$(total)" = "$GPU_TOTAL" ] || fail "이상한 값(${query})은 무시해야 함 ($(total) ≠ ${GPU_TOTAL})"
    [ "$(chips)" = 0 ] || fail "이상한 값(${query})으로 칩이 생김"
    ! grep -q '<script>' "$BODY" || fail "스크립트 글자가 그대로 출력됨 (${query})"
done
pass "이상한 spec 값 9가지 → 모두 200, 무시(전체 ${GPU_TOTAL}개, 칩 없음)"

# ---- 9. 조건에 맞는 상품이 없으면 안내 + 필터 초기화 ----
next
EMPTY=''
for name in 'RTX 4060' 'RTX 4060 Ti' 'RTX 4070 SUPER' 'RTX 4070 Ti SUPER' 'RX 7600' 'RX 7800 XT'; do
    id=$(option_id "$name")
    n=$(sql_one "SELECT COUNT(*) FROM products p JOIN product_spec_options o ON o.product_id = p.id AND o.option_id = ?
        JOIN product_spec_numbers l ON l.product_id = p.id AND l.attribute_id = ? AND l.value <= 250
        WHERE p.status = 'on_sale'" "$id" "$LENGTH_ATTR")
    if [ "$n" = 0 ]; then EMPTY=$id; EMPTY_NAME=$name; break; fi
done
[ -n "$EMPTY" ] || fail "결과 0개가 되는 칩셋 × 250mm 이하 조합이 샘플에 없음"
get "/products?category=gpu&spec[gpu.chipset][]=${EMPTY}&spec[gpu.length]=250"
[ "$STATUS" = 200 ] && [ "$(total)" = 0 ] || fail "결과 0개 조합인데 $(total)개"
grep -q '고른 조건에 맞는 상품이 없습니다' "$BODY" || fail "결과 없음 안내가 없음"
grep -q '<a class="btn ghost" href="/products?category=gpu">필터 초기화</a>' "$BODY" || fail "결과 없음 화면에 필터 초기화가 없음"
pass "${EMPTY_NAME} + 250mm 이하 → 0개, 안내와 필터 초기화"

# ---- 10. 비교: 빈 비교함 ----
next; jreq "${BASE}/compare"
[ "$STATUS" = 200 ] && grep -q '비교할 상품이 없습니다' "$BODY" || fail "빈 비교 화면이 200 + 안내가 아님"
! grep -q 'compare-table' "$BODY" || fail "빈 비교함인데 비교표가 나옴"
pass "빈 비교함 → 200, 안내와 상품 보러 가기"

# 판매 중 그래픽카드 5개(칩셋이 서로 다른 것부터)와 CPU 하나
GPU_IDS=$(sql_one "SELECT GROUP_CONCAT(id ORDER BY id) FROM (SELECT id FROM products WHERE category_id = ? AND status = 'on_sale' ORDER BY id LIMIT 5) t" "$GPU")
IFS=, read -r G1 G2 G3 G4 G5 <<< "$GPU_IDS"
CPU_ID=$(sql_one "SELECT p.id FROM products p JOIN categories c ON c.id = p.category_id WHERE c.slug = 'cpu' AND p.status = 'on_sale' ORDER BY p.id LIMIT 1")
[ -n "${G5:-}" ] && [ -n "$CPU_ID" ] || fail "판매 중 그래픽카드 5개·CPU 1개가 샘플에 없음"

# ---- 11. 담기 2개 → 비교표 ----
next
jreq "${BASE}/products?category=gpu"   # CSRF 쿠키 받기
compare_post add "$G1"
[ "$STATUS" = 303 ] && [[ "$(location)" == *"/products?category=gpu&compare=added" ]] || fail "비교 담기가 303 + compare=added가 아님 ($(location))"
grep -qi '^set-cookie: bm_compare=.*HttpOnly' "$HDR" && grep -qi '^set-cookie: bm_compare=.*SameSite=Lax' "$HDR" || fail "비교함 쿠키가 HttpOnly·SameSite=Lax가 아님"
compare_post add "$G2"
[ "$(jar_cookie bm_compare)" = "${G1}.${G2}" ] || fail "비교함 쿠키가 ${G1}.${G2}가 아님 ($(jar_cookie bm_compare))"
jreq "${BASE}/compare"
[ "$STATUS" = 200 ] && grep -q "href=\"/products/${G1}\"" "$BODY" && grep -q "href=\"/products/${G2}\"" "$BODY" || fail "비교 화면에 담은 두 상품이 없음"
grep -q 'class="compare-table"' "$BODY" || fail "비교표가 없음"
DIFF_ROWS=$(grep -c '<tr class="is-diff">' "$BODY")
pass "그래픽카드 2개 담기 → 쿠키 ${G1}.${G2}(HttpOnly·Lax), 비교표, 값이 다른 줄 ${DIFF_ROWS}개 강조"

# ---- 12. 다른 카테고리·이미 있음·숨김은 거절, 쿠키 그대로 ----
next
compare_post add "$CPU_ID"
[[ "$(location)" == *"compare=category" ]] || fail "CPU 담기가 category 거절이 아님 ($(location))"
compare_post add "$G1"
[[ "$(location)" == *"compare=already" ]] || fail "같은 상품 다시 담기가 already가 아님"
compare_post add 'abc'
[[ "$(location)" == *"compare=unavailable" ]] || fail "이상한 번호가 unavailable이 아님"
[ "$(jar_cookie bm_compare)" = "${G1}.${G2}" ] || fail "거절 뒤 쿠키가 바뀜 ($(jar_cookie bm_compare))"
jreq "${BASE}/products?category=cpu&compare=category"
grep -q '비교함에는 같은 카테고리 상품만 담을 수 있습니다 (지금: 그래픽카드)' "$BODY" || fail "다른 카테고리 거절 안내가 없음"
pass "CPU → category(안내에 지금 카테고리), 같은 상품 → already, abc → unavailable, 쿠키 그대로"

# ---- 13. 4개까지, 5개째 거절 ----
next
compare_post add "$G3"; compare_post add "$G4"; compare_post add "$G5"
[[ "$(location)" == *"compare=full" ]] || fail "5개째가 full 거절이 아님 ($(location))"
[ "$(jar_cookie bm_compare)" = "${G1}.${G2}.${G3}.${G4}" ] || fail "비교함이 4개가 아님 ($(jar_cookie bm_compare))"
jreq "${BASE}/products?category=gpu"
grep -q '<span class="compare-bar-count">비교함 4/4</span>' "$BODY" || fail "목록에 비교함 막대 4/4가 없음"
pass "4개까지 담기, 5개째 → full, 목록 비교함 막대 4/4"

# ---- 14. CSRF 없으면 403 ----
next
jreq -X POST --data-urlencode "product=${G5}" "${BASE}/compare/add"
[ "$STATUS" = 403 ] || fail "CSRF 없는 비교 담기가 403이 아님"
pass "CSRF 토큰 없는 비교 담기 → 403"

# ---- 15. 조작한 쿠키: 글자·중복·다른 카테고리·숨김은 버리고 고친 값을 다시 씀 ----
next
TAMPER="x.${G3}.${G3}.${CPU_ID}.0.${HIDDEN_ID:-999999999}.${G4}"
STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "bm_compare=${TAMPER}" "${BASE}/compare")
[ "$STATUS" = 200 ] || fail "조작한 쿠키로 비교 화면이 200이 아님"
grep -qi "^set-cookie: bm_compare=${G3}\.${G4};" "$HDR" || fail "정리한 쿠키(${G3}.${G4})를 다시 쓰지 않음"
grep -q "href=\"/products/${CPU_ID}\"" "$BODY" && fail "다른 카테고리 상품이 비교표에 나옴"
pass "조작한 쿠키(${TAMPER}) → 200, ${G3}.${G4}만 남기고 다시 씀"

# ---- 16. 빼기·비우기 ----
next
jreq "${BASE}/compare"
compare_post remove "$G1" /compare
[[ "$(location)" == *"/compare?compare=removed" ]] && [ "$(jar_cookie bm_compare)" = "${G2}.${G3}.${G4}" ] || fail "빼기 뒤 쿠키가 ${G2}.${G3}.${G4}가 아님"
jreq -X POST --data-urlencode "csrf_test_name=$(jar_csrf)" "${BASE}/compare/clear"
[[ "$(location)" == *"/compare?compare=cleared" ]] && [ -z "$(jar_cookie bm_compare)" ] || fail "비우기 뒤 쿠키가 남음"
jreq "${BASE}/compare"
grep -q '비교할 상품이 없습니다' "$BODY" || fail "비운 뒤 비교 화면이 비어 있지 않음"
pass "빼기 → ${G2}.${G3}.${G4}, 비우기 → 쿠키 삭제·빈 비교함"

# ==== PC 견적 (Task 9): 화면·즉시 검사 API·추천 적용. 견적은 주소에만 있어 쿠키·DB 변경 없음 ====
product_like() { sql_one "SELECT id FROM products WHERE name LIKE ? ORDER BY id LIMIT 1" "$1"; }
B_CPU=$(product_like '코어 i5-14400F%')
B_BOARD=$(product_like 'TUF GAMING B650-PLUS%')
B_MEMORY=$(product_like '%DDR4-3200%')
B_HIDDEN=$(sql_one "SELECT p.id FROM products p JOIN categories c ON c.id = p.category_id WHERE c.slug = 'psu' AND p.status <> 'on_sale' ORDER BY p.id LIMIT 1")
BUILD="cpu=${B_CPU}&mainboard=${B_BOARD}&memory=${B_MEMORY}"
# 견적 화면에서 버튼 글자가 $1인 링크의 주소들. &amp; → & (칸마다 바꾸기·빼기 링크도 있어 글자로 고른다)
# 사용: build_links '이걸로 바꾸기' = 추천, build_links '고르기' = 고르기 목록의 상품과 빈 칸의 "고르기"
build_links() { grep -o "href=\"/builder?[^\"]*\"[^>]*>$1</a>" "$BODY" | sed 's/^href="//; s/".*$//; s/&amp;/\&/g'; }
# API 응답(JSON)에서 값 하나 꺼내기. 사용: json_get 'PHP 식($j가 디코드한 배열)'
json_get() { php -r '$j = json_decode(file_get_contents($argv[1]), true); echo eval("return " . $argv[2] . ";");' -- "$BODY" "$1"; }

# ---- 17. 빈 견적 화면과 부품 고르기 목록 (6단계 Task 7) ----
next; get '/builder'
[ "$STATUS" = 200 ] || fail "/builder가 200이 아님"
for slot in cpu mainboard memory gpu storage psu case; do
    grep -q "href=\"/builder?pick=${slot}#slot-${slot}\"" "$BODY" || fail "칸 ${slot} 고르기 링크가 없음"
done
grep -q 'href="/builder" aria-current="page"' "$BODY" || fail "머리글 PC 견적이 지금 화면으로 표시되지 않음"
! grep -q 'class="picker"' "$BODY" || fail "고르기를 누르지 않았는데 상품 목록이 실림"
get "/builder?cpu=${B_CPU}&pick=psu"
PICK=$(build_links '고르기' | grep -v 'pick=' | head -1)
[[ "$PICK" == "/builder?cpu=${B_CPU}&psu="* ]] || fail "파워 고르기 주소가 CPU를 유지하지 않음 (${PICK})"
if [ -n "$B_HIDDEN" ]; then
    ! grep -q "psu=${B_HIDDEN}[\"&]" "$BODY" || fail "판매 중지 파워 #${B_HIDDEN}을 고를 수 있음"
fi
get "$PICK"
[ "$STATUS" = 200 ] && grep -q '견적 부품 2개 장바구니에 담기' "$BODY" || fail "파워를 고른 견적이 부품 2개가 아님"
get '/builder?pick=cpu&page=99999999999999999999'
[ "$STATUS" = 200 ] && grep -q '첫 쪽으로' "$BODY" || fail "아주 큰 쪽 번호가 빈 목록이 아님 (${STATUS})"
pass "로그인 없이 /builder 200, 칸 7개 고르기, 파워를 고르면 CPU는 그대로, 판매 중지 상품은 못 고름, 아주 큰 쪽은 빈 목록"

# ---- 18. 문제 2건 견적 → 추천 두 번 적용 → 문제 없음 ----
next; get "/builder?${BUILD}"
grep -q '문제 2건' "$BODY" && grep -q 'CPU 소켓 LGA1700 · 메인보드 소켓 AM5' "$BODY" || fail "인텔 CPU + AM5 보드 + DDR4가 문제 2건이 아님"
FIRST=$(build_links '이걸로 바꾸기' | head -1)
[[ "$FIRST" == "/builder?cpu=${B_CPU}&mainboard="*"&memory=${B_MEMORY}" ]] || fail "첫 추천 주소가 메인보드 칸만 바꾼 주소가 아님 (${FIRST})"
get "$FIRST"
grep -q '문제 1건' "$BODY" || fail "메인보드 추천을 적용해도 문제 1건이 아님"
SECOND=$(build_links '이걸로 바꾸기' | head -1)
get "$SECOND"
grep -q '문제 없음' "$BODY" || fail "메모리 추천까지 적용해도 문제가 남음 (${SECOND})"
pass "문제 2건 → 메인보드 추천(${FIRST#/builder?}) → 1건 → 메모리 추천 → 문제 없음"

# ---- 19. 즉시 검사 API ----
next; get "/api/builder/check?${BUILD}"
[ "$STATUS" = 200 ] && grep -qi '^content-type: application/json' "$HDR" || fail "API가 200 JSON이 아님"
[ "$(json_get 'count($j["problems"])')" = 2 ] || fail "API 문제 수가 2가 아님"
[ "$(json_get '$j["slots"]["mainboard"]["state"]')" = problem ] || fail "API 메인보드 칸 상태가 problem이 아님"
ALTS=$(json_get 'count($j["alternatives"]["mainboard"])')
[ "$ALTS" -ge 1 ] && [ "$ALTS" -le 3 ] || fail "API 메인보드 추천이 1~3개가 아님 (${ALTS})"
[ "$(json_get 'implode(",", $j["missing"])')" = '파워,케이스' ] || fail "API 빠진 필수 부품이 파워,케이스가 아님"
[ "$(json_get 'array_key_exists("candidates", $j) ? "y" : "n"')" = n ] || fail "API에 고르기 목록이 실림"
pass "API: 200 JSON, 문제 2·메인보드 problem·추천 ${ALTS}개·빠진 부품 파워,케이스, 고르기 목록 없음"

# ---- 20. 이상한 주소 값: 오류 없이 무시, 판매 중지 부품은 빼고 안내 (이름은 안 보임) ----
next; get "/builder?cpu=abc&gpu[]=1&storage=99999999999999999999&psu=${B_HIDDEN:-999999999}&foo=1"
[ "$STATUS" = 200 ] || fail "이상한 값에 200이 아님"
grep -q '고른 파워는 지금 판매하지 않는 상품이라 뺐습니다' "$BODY" || fail "판매 중지 파워 안내가 없음"
get "/api/builder/check?cpu=abc&gpu[]=1&psu=${B_HIDDEN:-999999999}"
[ "$STATUS" = 200 ] && [ "$(json_get 'count($j["query"])')" = 0 ] || fail "API가 이상한 값을 무시하지 않음"
pass "글자·배열·아주 큰 번호·모르는 칸은 무시, 판매 중지 파워는 빼고 안내 (화면·API 200)"

# ==== 견적 전체 장바구니 담기 (Task 9, 사용자 요청): 비로그인 → 로그인 → 돌아오며 담김 ====
extract_csrf() { sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1; }   # 레거시 폼 토큰
member_cart() { sql_one "SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(c.quantity), 0)) FROM cart_items c JOIN members m ON m.id = c.member_id WHERE m.email = ?" "$TEST_EMAIL"; }
build_post() { jreq -X POST --data-urlencode "csrf_test_name=$(jar_csrf)" "$@" "${BASE}/builder/cart"; }
BUILD_FIELDS=(--data-urlencode "cpu=${B_CPU}" --data-urlencode "mainboard=${B_BOARD}" --data-urlencode "memory=${B_MEMORY}")

# ---- 21. 비로그인 담기 → 로그인 화면(돌아올 곳 = 같은 견적 + resume), 담을 견적은 쿠키에. CSRF 없으면 403 ----
next; : > "$JAR"
jreq "${BASE}/register.php"
jreq -X POST "${BASE}/register.php" --data-urlencode "_csrf=$(extract_csrf)" --data-urlencode "email=${TEST_EMAIL}" \
    --data-urlencode "password=${TEST_PW}" --data-urlencode "password_confirm=${TEST_PW}" --data-urlencode "name=견적검증"
[ "$(member_cart)" = '0:0' ] && [ -n "$(sql_one "SELECT id FROM members WHERE email = ?" "$TEST_EMAIL")" ] || fail "임시 회원 가입 실패"
: > "$JAR"   # 가입하면 로그인되므로 쿠키를 비워 비로그인으로
jreq "${BASE}/builder?${BUILD}"
grep -q '견적 부품 3개 장바구니에 담기' "$BODY" || fail "담기 버튼이 없음"
jreq -X POST "${BUILD_FIELDS[@]}" "${BASE}/builder/cart"
[ "$STATUS" = 403 ] || fail "CSRF 없는 견적 담기가 403이 아님 (${STATUS})"
build_post "${BUILD_FIELDS[@]}"
RESUME="/builder?${BUILD}&cart=resume"
[ "$STATUS" = 303 ] && [[ "$(location)" == *"/login.php?return=$(php -r 'echo rawurlencode($argv[1]);' -- "$RESUME")&reason=cart" ]] || fail "비로그인 담기가 로그인 화면으로 가지 않음 ($(location))"
grep -qi '^set-cookie: bm_build_cart=.*path=/builder.*HttpOnly' "$HDR" || fail "담을 견적 쿠키(HttpOnly, 경로 /builder)가 없음"
pass "비로그인 담기 → /login.php?return=…cart=resume&reason=cart + 쿠키 bm_build_cart, CSRF 없으면 403"

# ---- 22. 로그인 → 견적으로 돌아오며 3개 담김 → 결과 안내, 쿠키 지움, 새로고침해도 두 번 안 담김 ----
next; jreq "${BASE}/login.php?return=$(php -r 'echo rawurlencode($argv[1]);' -- "$RESUME")&reason=cart"
jreq -X POST "${BASE}/login.php" --data-urlencode "_csrf=$(extract_csrf)" --data-urlencode "email=${TEST_EMAIL}" \
    --data-urlencode "password=${TEST_PW}" --data-urlencode "return=${RESUME}"
[ "$(location)" = "$RESUME" ] || fail "로그인 뒤 견적(resume)으로 돌아오지 않음 ($(location))"
jreq "${BASE}${RESUME}"
[ "$STATUS" = 303 ] && [[ "$(location)" == *"/builder?${BUILD}&cart=done&added=3" ]] || fail "돌아온 견적이 담기 결과로 가지 않음 (${STATUS} $(location))"
[ "$(member_cart)" = '3:3' ] || fail "장바구니가 3줄·3개가 아님 ($(member_cart))"
[ -z "$(jar_cookie bm_build_cart)" ] || fail "담은 뒤에도 bm_build_cart 쿠키가 남음"
jreq "${BASE}/builder?${BUILD}&cart=done&added=3"
grep -q '견적 부품 3개를 장바구니에 담았습니다.' "$BODY" && grep -q 'href="/cart.php"' "$BODY" || fail "담기 결과 안내가 없음"
jreq "${BASE}${RESUME}"
[ "$STATUS" = 200 ] && [ "$(member_cart)" = '3:3' ] || fail "resume을 다시 열었더니 또 담김 ($(member_cart))"
pass "로그인 → 견적으로 복귀 → 3개 담김·안내·쿠키 삭제, 다시 열어도 그대로 3개"

# ---- 23. 로그인 상태 담기: 품절 케이스는 거부, 나머지는 수량 +1 ----
next; SOLD_OUT_CASE=$(sql_one "SELECT p.id FROM products p JOIN categories c ON c.id = p.category_id WHERE c.slug = 'case' AND p.status = 'on_sale' AND p.stock = 0 ORDER BY p.id LIMIT 1")
if [ -n "$SOLD_OUT_CASE" ]; then
    build_post "${BUILD_FIELDS[@]}" --data-urlencode "case=${SOLD_OUT_CASE}"
    [ "$STATUS" = 303 ] && [[ "$(location)" == *"cart=done&added=3&skip%5Bcase%5D=sold_out" ]] || fail "품절 케이스 거부가 결과에 없음 ($(location))"
    [ "$(member_cart)" = '3:6' ] || fail "나머지 3개가 하나씩 더 담기지 않음 ($(member_cart))"
    jreq "${BASE}$(location | sed 's#^https\?://[^/]*##')"   # 결과 주소의 경로만 (Location은 APP_URL 절대 주소)
    grep -q '담지 못한 부품: 케이스(품절)' "$BODY" || fail "담지 못한 부품 안내가 없음"
    pass "품절 케이스 #${SOLD_OUT_CASE} → 거부·안내, 나머지 3개는 수량 2개씩"
else
    build_post "${BUILD_FIELDS[@]}"
    [ "$STATUS" = 303 ] && [ "$(member_cart)" = '3:6' ] || fail "로그인 상태 담기가 수량을 늘리지 않음 ($(member_cart))"
    pass "품절 케이스가 없어 일반 담기만 확인: 수량 2개씩"
fi

# ==== 견적 저장·공유·바로 주문 (Task 10). 22단계에서 로그인한 임시 회원 그대로 ====
MEMBER_ID=$(sql_one "SELECT id FROM members WHERE email = ?" "$TEST_EMAIL")
member_builds() { sql_one "SELECT COUNT(*) FROM builds WHERE member_id = ?" "$MEMBER_ID"; }
save_post() { jreq -X POST --data-urlencode "csrf_test_name=$(jar_csrf)" "$@" "${BASE}/builder/save"; }

# ---- 24. 저장 → 공유 화면, 공유 화면은 로그인 없이 열리고 이름은 이스케이프, 번호 주소·없는 토큰은 404, CSRF 없으면 403 ----
next; jreq "${BASE}/builder?${BUILD}"
grep -q 'action="/builder/save"' "$BODY" || fail "로그인 회원 견적 화면에 저장 폼이 없음"
jreq -X POST "${BUILD_FIELDS[@]}" --data-urlencode "name=x" "${BASE}/builder/save"
[ "$STATUS" = 403 ] && [ "$(member_builds)" = 0 ] || fail "CSRF 없는 저장이 403이 아님 (${STATUS})"
save_post "${BUILD_FIELDS[@]}" --data-urlencode "name=검증 <견적>"
TOKEN=$(sql_one "SELECT share_token FROM builds WHERE member_id = ? ORDER BY id DESC LIMIT 1" "$MEMBER_ID")
BUILD_ID=$(sql_one "SELECT id FROM builds WHERE member_id = ? ORDER BY id DESC LIMIT 1" "$MEMBER_ID")
[ "$STATUS" = 303 ] && [[ "$(location)" == *"/builder/s/${TOKEN}?saved=1" ]] && [ "${#TOKEN}" = 22 ] || fail "저장이 공유 화면으로 가지 않음 (${STATUS} $(location))"
[ "$(sql_one "SELECT COUNT(*) FROM build_items WHERE build_id = ?" "$BUILD_ID")" = 3 ] || fail "저장한 부품이 3개가 아님"
get "/builder/s/${TOKEN}"   # 쿠키 없이 = 비로그인
[ "$STATUS" = 200 ] && grep -q '검증 &lt;견적&gt;' "$BODY" && ! grep -q '검증 <견적>' "$BODY" || fail "비로그인 공유 화면이 안 열리거나 이름이 이스케이프되지 않음 (${STATUS})"
grep -q 'name="then" value="checkout"' "$BODY" && grep -qF "href=\"/builder?${BUILD//&/&amp;}\"" "$BODY" || fail "공유 화면에 바로 주문·이 견적으로 시작이 없음"
for path in "/builder/s/${BUILD_ID}" "/builder/s/${TOKEN}x" "/builder/s/AAAAAAAAAAAAAAAAAAAAAA"; do
    get "$path"
    [ "$STATUS" = 404 ] || fail "${path}가 404가 아님 (${STATUS})"
done
pass "저장 → /builder/s/{22자 토큰}, 비로그인 열람·이름 이스케이프, 번호·틀린 토큰 404, CSRF 없으면 403"

# ---- 25. 바로 주문: 장바구니를 비우고 같은 견적으로 → 3개 담기고 /checkout으로 ----
next; sql_one "DELETE FROM cart_items WHERE member_id = ?" "$MEMBER_ID" >/dev/null
build_post "${BUILD_FIELDS[@]}" --data-urlencode "then=checkout"
[ "$STATUS" = 303 ] && [[ "$(location)" == */checkout ]] && [ "$(member_cart)" = '3:3' ] || fail "바로 주문이 주문서로 가지 않음 (${STATUS} $(location) $(member_cart))"
pass "바로 주문 → 3개 담김 → 303 /checkout (주문서는 열지 않음: 재고 선점을 남기지 않으려고)"

# ---- 26. 내 견적: 목록 1/50, 없는 번호 삭제 404, 내 견적 삭제 → 공유 주소 404 ----
next; jreq "${BASE}/builder/saved"
[ "$STATUS" = 200 ] && grep -q '1/50' "$BODY" && grep -q "/builder/s/${TOKEN}" "$BODY" || fail "내 견적 목록에 저장한 견적이 없음 (${STATUS})"
jreq -X POST --data-urlencode "csrf_test_name=$(jar_csrf)" "${BASE}/builder/saved/999999999/delete"
[ "$STATUS" = 404 ] || fail "없는 견적 삭제가 404가 아님 (${STATUS})"
jreq -X POST --data-urlencode "csrf_test_name=$(jar_csrf)" "${BASE}/builder/saved/${BUILD_ID}/delete"
[ "$STATUS" = 303 ] && [[ "$(location)" == */builder/saved?deleted=1 ]] && [ "$(member_builds)" = 0 ] || fail "내 견적 삭제 실패 (${STATUS} $(location))"
get "/builder/s/${TOKEN}"
[ "$STATUS" = 404 ] || fail "지운 견적의 공유 주소가 아직 열림 (${STATUS})"
pass "내 견적 1/50 → 없는 번호 404 → 삭제 303 → 공유 주소 404"

# ---- 27. 한도: 49개 저장된 상태에서 10개 세션이 동시에 저장 → 1개만 성공(50개), 나머지는 save=limit ----
next; NOW_AT="$(date '+%Y-%m-%d %H:%M:%S')"
sql_one "INSERT INTO builds (member_id, name, share_token, created_at, updated_at)
    SELECT ?, CONCAT('채우기 ', n * 10 + m), LEFT(REPLACE(UUID(), '-', ''), 22), ?, ?
      FROM (SELECT 1 n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7) a
      CROSS JOIN (SELECT 1 m UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7) b" "$MEMBER_ID" "$NOW_AT" "$NOW_AT" >/dev/null
[ "$(member_builds)" = 49 ] || fail "49개 채우기 실패 ($(member_builds))"
jreq "${BASE}/builder?${BUILD}"   # CSRF 쿠키 새로 받기
CSRF=$(jar_csrf)
BURST="$(mktemp -d)"
for i in $(seq 1 10); do
    curl -s -o /dev/null -D "${BURST}/h${i}" -b "$JAR" -X POST --data-urlencode "csrf_test_name=${CSRF}" \
        "${BUILD_FIELDS[@]}" --data-urlencode "name=동시 ${i}" "${BASE}/builder/save" &
done
wait
SAVED_OK=$(grep -li '^location: .*/builder/s/' "$BURST"/h* | wc -l)
SAVED_LIMIT=$(grep -li '^location: .*save=limit' "$BURST"/h* | wc -l)
rm -rf "$BURST"
[ "$SAVED_OK" = 1 ] && [ "$SAVED_LIMIT" = 9 ] && [ "$(member_builds)" = 50 ] || fail "동시 저장 결과가 1·9·50이 아님 (${SAVED_OK}·${SAVED_LIMIT}·$(member_builds))"
pass "49개 + 동시 저장 10번 → 성공 1·한도 거부 9, 저장 견적 50개 (회원 줄 FOR UPDATE)"

echo "ALL CHECKS PASSED"
