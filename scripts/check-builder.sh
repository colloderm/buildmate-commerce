#!/usr/bin/env bash
#
# 견적·비교·필터 HTTP 검증 (5단계, Task 6부터 단계를 늘려 간다: Task 7 비교, Task 9~10 견적)
#
# 무엇을: 실제 HTTP 요청으로 상품 목록 스펙 필터(Task 6)와 상품 비교(Task 7)가 규칙대로 동작하는지 확인한다.
#         필터: 항목 안 OR·항목끼리 AND, 숫자 구간, 숨김 상품 제외, 이상한 값은 오류 없이 무시
#         비교: 비교함 쿠키 담기·거절(다른 카테고리·5개째)·CSRF·조작한 쿠키 정리·비우기
#         기대 개수는 DB에서 직접 센 값과 비교한다 (샘플 데이터가 바뀌어도 규칙 확인은 그대로).
# 전제:   CatalogSeeder·SpecSeeder 샘플 데이터 (spark db:seed CatalogSeeder, SpecSeeder)
# 실행:   docker compose exec php bash /var/www/scripts/check-builder.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 하나라도 실패하면 이유를 출력하고 종료 코드 1
#         DB는 읽기만 한다 (정리할 것 없음). 비교함은 이 스크립트의 쿠키 파일에만 남고 끝나면 지운다
#
set -u

BASE="${BASE_URL:-http://nginx}"

HDR="$(mktemp)"
BODY="$(mktemp)"
JAR="$(mktemp)"   # 쿠키 저장 파일 (비교함 bm_compare와 CI4 CSRF 쿠키: 브라우저 역할)
trap 'rm -f "$HDR" "$BODY" "$JAR"' EXIT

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
location() { grep -i '^location:' "$HDR" | tr -d '\r' | sed 's/^[Ll]ocation: //'; }
# 비교함에 담기·빼기. 사용: compare_post add 상품번호 [돌아갈 주소]
compare_post() {
    jreq -X POST --data-urlencode "csrf_test_name=$(jar_cookie csrf_cookie_name)" --data-urlencode "product=$2" \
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
jreq -X POST --data-urlencode "csrf_test_name=$(jar_cookie csrf_cookie_name)" "${BASE}/compare/clear"
[[ "$(location)" == *"/compare?compare=cleared" ]] && [ -z "$(jar_cookie bm_compare)" ] || fail "비우기 뒤 쿠키가 남음"
jreq "${BASE}/compare"
grep -q '비교할 상품이 없습니다' "$BODY" || fail "비운 뒤 비교 화면이 비어 있지 않음"
pass "빼기 → ${G2}.${G3}.${G4}, 비우기 → 쿠키 삭제·빈 비교함"

echo "ALL CHECKS PASSED"
