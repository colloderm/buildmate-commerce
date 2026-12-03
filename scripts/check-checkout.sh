#!/usr/bin/env bash
#
# CI4 주문 흐름 끝-끝 검증 (3단계, Task마다 단계를 늘려 간다)
#
# 무엇을: 실제 HTTP 요청으로 레거시 장바구니 → CI4 주문서(/checkout) 흐름을 확인한다.
#         로그인 공유(bm_auth), 재고 선점·재사용, 주문할 수 없는 상품 제외, CI4 공통 레이아웃.
# 전제:   CatalogSeeder 샘플 데이터 기준 (spark db:seed CatalogSeeder)
# 실행:   docker compose exec php bash /var/www/scripts/check-checkout.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 하나라도 실패하면 이유를 출력하고 종료 코드 1
#
# 정리: 실행마다 새 테스트 회원을 만들고, 끝나면(실패해도) 그 회원이 잡은 재고를 되돌린 뒤 지운다.
#       선점은 회원·상품을 삭제 금지(RESTRICT)로 가리키므로, 선점을 먼저 풀고 지워야 회원을 지울 수 있다.
#
set -u

BASE="${BASE_URL:-http://nginx}"

HDR="$(mktemp)"
BODY="$(mktemp)"
JAR="$(mktemp)"   # 쿠키 저장 파일 (브라우저 역할: 레거시 세션 + bm_auth + CI4 CSRF 쿠키)

TEST_EMAIL="checkout-$(date +%s)-$$@buildmate.local"
TEST_PW='check-pass-1234'

# DB에서 값 하나를 조회·변경한다 (check-legacy-shop.sh와 같은 방식: 공유 Db 클래스 + 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

cleanup() {
    rm -f "$HDR" "$BODY" "$JAR"
    # 1) 살아 있는 선점의 재고를 상품에 되돌린다 (StockReservation::release와 같은 효과, 개발 DB 재고를 원래대로)
    sql_one "UPDATE products p JOIN stock_reservations r ON r.product_id = p.id JOIN members m ON m.id = r.member_id
                SET p.stock = p.stock + r.quantity WHERE m.email = ? AND r.status = 'active'" "$TEST_EMAIL" >/dev/null 2>&1 || true
    # 2) 선점 기록을 지운다 (회원을 삭제 금지로 가리킴)  3) 회원을 지운다 (로그인 토큰·장바구니는 CASCADE로 함께)
    sql_one "DELETE r FROM stock_reservations r JOIN members m ON m.id = r.member_id WHERE m.email = ?" "$TEST_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM members WHERE email = ?" "$TEST_EMAIL" >/dev/null 2>&1 || true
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

# 쿠키 저장 파일을 쓰는 요청. 결과: $STATUS, $HDR, $BODY
jreq() {
    local method=$1 path=$2
    shift 2
    STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" -X "$method" "$@" "${BASE}${path}")
}
new_session() { : > "$JAR"; }
extract_csrf() { sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1; }
location() { grep -i '^location:' "$HDR" | head -n 1 | tr -d '\r' | sed 's/^[Ll]ocation: //'; }

member_id()   { sql_one "SELECT id FROM members WHERE email = ?" "$TEST_EMAIL"; }
stock()       { sql_one "SELECT stock FROM products WHERE id = ?" "$1"; }
active_res()  { sql_one "SELECT GROUP_CONCAT(id ORDER BY id) FROM stock_reservations WHERE member_id = ? AND status = 'active'" "$(member_id)"; }
add_to_cart() {   # 레거시 상세 화면에서 담기 (CSRF 토큰은 상세 화면에서 꺼낸다)
    jreq GET "/products/$1"
    jreq POST /cart_add.php --data-urlencode "_csrf=$(extract_csrf)" --data-urlencode "product_id=$1" \
        --data-urlencode "quantity=$2" --data-urlencode "return=/cart.php"
}

PID=$(sql_one "SELECT id FROM products WHERE brand = ? AND name = ?" "삼성전자" "DDR5-5600 16GB")   # 62,000원, 재고 넉넉
HIDDEN=$(sql_one "SELECT id FROM products WHERE name = ?" "MAXWELL PRO 600W 80PLUS 스탠다드")     # 숨김(판매 중지) 상품
[ -n "$PID" ] && [ -n "$HIDDEN" ] || { echo "샘플 데이터가 없습니다. spark db:seed CatalogSeeder 후 다시 실행하세요."; exit 1; }

# ===== 3단계 Task 4: 원페이지 주문서 =====

# 1. 비로그인으로 주문서 → 레거시 로그인 화면, 돌아올 주소(/checkout)를 담아서
next; new_session; jreq GET /checkout
[ "$STATUS" = 302 ] && [[ "$(location)" == */login.php?return=%2Fcheckout ]] || fail "비로그인은 /login.php?return=%2Fcheckout로 가야 함: $(location)"
pass "비로그인 → /login.php?return=%2Fcheckout"

# 2. 레거시에서 가입(바로 로그인)한 회원이 장바구니가 빈 채로 주문서 → 장바구니로
next; jreq GET /register.php
jreq POST /register.php --data-urlencode "_csrf=$(extract_csrf)" --data-urlencode "email=${TEST_EMAIL}" \
    --data-urlencode "password=${TEST_PW}" --data-urlencode "password_confirm=${TEST_PW}" --data-urlencode "name=주문검증"
[ -n "$(member_id)" ] || fail "테스트 회원 가입 실패"
jreq GET /checkout
[ "$STATUS" = 302 ] && [[ "$(location)" == */cart.php ]] || fail "빈 장바구니는 /cart.php로 가야 함: $(location)"
pass "빈 장바구니 → /cart.php"

# 3. 장바구니에 주문하기 링크가 생긴다 (레거시 → CI4는 GET 링크로만)
next; add_to_cart "$PID" 2
jreq GET /cart.php
grep -qF 'href="/checkout">주문하기</a>' "$BODY" || fail "장바구니에 주문하기 링크가 없음"
pass "장바구니 → 주문하기 링크(/checkout)"

# 4. 주문서를 열면 재고가 담은 수량만큼 잡힌다 (선점 1건)
next; BEFORE=$(stock "$PID")
jreq GET /checkout
[ "$STATUS" = 200 ] && grep -qF 'DDR5-5600 16GB' "$BODY" || fail "주문서에 담은 상품이 없음"
[ "$(stock "$PID")" = $((BEFORE - 2)) ] || fail "재고가 2 줄어야 함: ${BEFORE} → $(stock "$PID")"
RES=$(active_res); [[ "$RES" =~ ^[0-9]+$ ]] || fail "살아 있는 선점이 1건이어야 함: ${RES}"
grep -q 'class="hold-band"' "$BODY" && grep -qE '[0-9]{2}:[0-9]{2}까지 확보' "$BODY" || fail "재고 확보 시각 안내가 없음"
pass "주문서 200, 재고 ${BEFORE} → $((BEFORE - 2)), 선점 #${RES}, 확보 시각 표시"

# 5. 새로고침해도 같은 선점: 재고가 또 빠지지 않는다
next; jreq GET /checkout
[ "$(stock "$PID")" = $((BEFORE - 2)) ] && [ "$(active_res)" = "$RES" ] || fail "새로고침 뒤 재고·선점이 바뀌면 안 됨"
pass "새로고침 → 같은 선점 #${RES}, 재고 그대로"

# 6. 주문서 폼: CI4 CSRF 토큰, 주문 키(64글자), 결제하기는 아직 비활성(Task 5에서 연결), 시뮬레이션 안내
next
grep -qE 'name="csrf_test_name" value="[0-9a-f]+"' "$BODY" || fail "CI4 CSRF 토큰 칸이 없음"
grep -qE 'name="order_key" value="[0-9a-f]{64}"' "$BODY" || fail "주문 키(64글자)가 없음"
grep -qE '<button class="btn pay" type="submit" disabled>결제하기</button>' "$BODY" || fail "결제하기 버튼(비활성)이 없음"
grep -qF '시뮬레이션 주문입니다' "$BODY" || fail "배송지 시뮬레이션 안내가 없음"
pass "CSRF 토큰, 주문 키, 결제하기(비활성), 시뮬레이션 안내"

# 7. CI4 화면도 레거시와 같은 공통 레이아웃: 머리글·카테고리 줄·바닥글, 같은 shop.css, 회원 이름·장바구니 개수
next
grep -q 'class="site-head"' "$BODY" && grep -q 'class="cat-strip"' "$BODY" && grep -q 'class="site-foot"' "$BODY" || fail "공통 머리글·카테고리·바닥글이 없음"
grep -qE 'href="/assets/css/shop.css\?v=[0-9]+"' "$BODY" || fail "레거시와 같은 shop.css를 쓰지 않음"
grep -qF '주문검증님' "$BODY" && grep -qF '<span class="cart-count">1</span>' "$BODY" || fail "머리글에 회원 이름·장바구니 개수가 없음"
pass "공통 레이아웃, shop.css 공유, 회원 이름·장바구니 1"

# 8. 판매 중지된 상품은 주문서에서 빠지고 이유가 보이며, 선점하지 않는다
#    (레거시 담기는 숨김 상품을 거부하므로, 담은 뒤 판매 중지된 상황을 DB에 직접 만든다)
next; HIDDEN_BEFORE=$(stock "$HIDDEN")
sql_one "INSERT INTO cart_items (member_id, product_id, quantity, created_at, updated_at) VALUES (?, ?, 1, ?, ?)" \
    "$(member_id)" "$HIDDEN" "$(date '+%F %T')" "$(date '+%F %T')" >/dev/null
jreq GET /checkout
grep -qF '판매 중지된 상품입니다' "$BODY" || fail "판매 중지 상품의 이유가 없음"
[ "$(stock "$HIDDEN")" = "$HIDDEN_BEFORE" ] && [ "$(active_res)" = "$RES" ] || fail "판매 중지 상품은 선점하면 안 됨"
pass "판매 중지 상품 → 빠지고 이유 표시, 선점 안 함"

# 9. 다시 로그인하면 원래 보던 주문서로 돌아온다 (return=/checkout, 레거시 safe_return_path 통과)
next; new_session; jreq GET '/login.php?return=%2Fcheckout'
grep -q 'name="return" value="/checkout"' "$BODY" || fail "로그인 폼에 돌아갈 주소(/checkout)가 없음"
jreq POST /login.php --data-urlencode "_csrf=$(extract_csrf)" --data-urlencode "email=${TEST_EMAIL}" \
    --data-urlencode "password=${TEST_PW}" --data-urlencode "return=/checkout"
[ "$(location)" = /checkout ] || fail "로그인 뒤 /checkout으로 가야 함: $(location)"
jreq GET /checkout
[ "$STATUS" = 200 ] && [ "$(active_res)" = "$RES" ] || fail "다시 로그인해도 같은 선점을 써야 함"
pass "로그인 → /checkout으로 복귀, 같은 선점"

echo "ALL CHECKS PASSED"
