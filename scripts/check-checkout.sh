#!/usr/bin/env bash
#
# CI4 주문 흐름 끝-끝 검증 (3단계, Task마다 단계를 늘려 간다)
#
# 무엇을: 실제 HTTP 요청으로 장바구니 → 주문서(/checkout) → 모의 결제 흐름을 확인한다.
#         로그인 공유(bm_auth), 재고 선점·재사용, 주문할 수 없는 상품 제외, CI4 공통 레이아웃 (Task 4)
#         주문 거부, 같은 주문서 동시 제출 → 주문 1건, 동시 승인 → 한 번만 처리, 결제 실패 → 재고 반환 (Task 5)
#         주문 내역, 부분 취소(환불·재고 반환, 연타해도 한 번), 배송 진행 → 구매 확정 → 적립, 마이페이지 적립금 (Task 7)
#         오래된 주문의 결제 거절, 멈춘 결제 정리 (14단계)
#         배송 진행은 임시 운영자가 관리자 주문 목록에서 일괄 진행 (4단계 Task 4, 끝나면 운영자·작업 로그 정리)
# 전제:   CatalogSeeder 샘플 데이터 기준 (spark db:seed CatalogSeeder)
# 실행:   docker compose exec php bash /var/www/scripts/check-checkout.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 하나라도 실패하면 이유를 출력하고 종료 코드 1
#
# 정리: 실행마다 새 테스트 회원을 만들고, 끝나면(실패해도) 그 회원이 잡은·산 재고를 되돌린 뒤 지운다.
#       주문·결제·선점은 회원·상품을 삭제 금지(RESTRICT)로 가리키므로, 자식 기록부터 지워야 회원을 지울 수 있다.
#
set -u

BASE="${BASE_URL:-http://nginx}"

HDR="$(mktemp)"
BODY="$(mktemp)"
JAR="$(mktemp)"   # 쿠키 저장 파일 (브라우저 역할: 레거시 세션 + bm_auth + CI4 CSRF 쿠키)
PAR="$(mktemp)"   # 동시 요청 결과 파일 이름의 앞부분 (요청마다 $PAR.1, $PAR.2 …)

TEST_EMAIL="checkout-$(date +%s)-$$@buildmate.local"
TEST_PW='check-pass-1234'
ADMIN_JAR="$(mktemp)"   # 관리자 브라우저 쿠키 (4단계 Task 4: 21단계 일괄 진행)
ADMIN_EMAIL="checkout-admin-$(date +%s)-$$@buildmate.test"
ADMIN_PW="check-$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')"   # 실행마다 새 임시 운영자 비밀번호
MAIL_DIR=/var/www/app-ci4/writable/mail   # 안내 메일 보관함 (FileMailer, 시뮬레이션)
PHOTO_DIR=/var/www/legacy/storage/review-photos   # 리뷰 사진 저장 폴더 (웹 루트 밖)
IMG_DIR="$(mktemp -d)"   # 시험용 사진 파일

# DB에서 값 하나를 조회·변경한다 (check-legacy-shop.sh와 같은 방식: 공유 Db 클래스 + 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

cleanup() {
    rm -f "$HDR" "$BODY" "$JAR" "$ADMIN_JAR" "$PAR"*
    grep -l -F "To: ${TEST_EMAIL}" "$MAIL_DIR"/*.txt 2>/dev/null | xargs -r rm -f   # 이 확인이 만든 안내 메일만 지운다
    rm -rf "$IMG_DIR"
    # 이 회원의 리뷰 사진 파일을 지운다 (리뷰 줄은 아래에서 주문 상품보다 먼저 지운다. 사진 줄은 CASCADE)
    local photo
    for photo in $(sql_one "SELECT GROUP_CONCAT(p.file_name SEPARATOR ' ') FROM review_photos p JOIN reviews r ON r.id = p.review_id
                             JOIN members m ON m.id = r.member_id WHERE m.email = ?" "$TEST_EMAIL" 2>/dev/null); do
        rm -f "${PHOTO_DIR}/${photo}"
    done
    # 1) 잡고 있거나(active) 결제로 팔린(consumed) 재고를 상품에 되돌린다 (개발 DB 재고를 원래대로. released는 이미 돌아옴)
    #    상품별 합계로 더한다: JOIN UPDATE는 같은 상품 줄을 한 번만 바꾸므로, 한 상품에 선점이 둘 이상이면(Task 7: 두 번째 주문 +
    #    주문서 선점) 하나만 되돌려져 재고가 샌다 (2026-12-03 실제로 79 → 78)
    sql_one "UPDATE products p JOIN (SELECT r.product_id, SUM(r.quantity) AS qty FROM stock_reservations r JOIN members m ON m.id = r.member_id
                WHERE m.email = ? AND r.status IN ('active', 'consumed') GROUP BY r.product_id) t ON t.product_id = p.id
                SET p.stock = p.stock + t.qty" "$TEST_EMAIL" >/dev/null 2>&1 || true
    # 2) 자식 기록부터 지운다: 결제 취소 → 결제 → 상태 이력 → 주문 상품 → 선점 → 주문  3) 회원 (로그인 토큰·장바구니는 CASCADE)
    local q
    for q in \
        "DELETE c FROM payment_cancels c JOIN payments y ON y.id = c.payment_id JOIN orders o ON o.id = y.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE y FROM payments y JOIN orders o ON o.id = y.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE u FROM point_usages u JOIN orders o ON o.id = u.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE e FROM point_entries e JOIN members m ON m.id = e.member_id WHERE m.email = ? AND e.earn_entry_id IS NOT NULL" \
        "DELETE e FROM point_entries e JOIN members m ON m.id = e.member_id WHERE m.email = ?" \
        "DELETE r FROM reviews r JOIN members m ON m.id = r.member_id WHERE m.email = ?" \
        "DELETE q FROM product_questions q JOIN members m ON m.id = q.member_id WHERE m.email = ?" \
        "DELETE l FROM order_item_status_logs l JOIN order_items i ON i.id = l.order_item_id JOIN orders o ON o.id = i.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE i FROM order_items i JOIN orders o ON o.id = i.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE r FROM stock_reservations r JOIN members m ON m.id = r.member_id WHERE m.email = ?" \
        "DELETE o FROM orders o JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE FROM members WHERE email = ?"; do
        sql_one "$q" "$TEST_EMAIL" >/dev/null 2>&1 || true
    done
    # 4) 임시 운영자: 작업 로그가 관리자를 RESTRICT로 가리키므로 로그 → 관리자 순서 (로그인 기록도 지운다)
    sql_one "DELETE l FROM admin_action_logs l JOIN admins a ON a.id = l.admin_id WHERE a.email = ?" "$ADMIN_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM admins WHERE email = ?" "$ADMIN_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM login_attempts WHERE email_hash = SHA2(LOWER(?), 256)" "$ADMIN_EMAIL" >/dev/null 2>&1 || true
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
areq() {   # jreq와 같지만 관리자 쿠키 파일을 쓴다 (고객 로그인과 섞이지 않게)
    local method=$1 path=$2
    shift 2
    STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$ADMIN_JAR" -c "$ADMIN_JAR" -X "$method" "$@" "${BASE}${path}")
}
extract_csrf() { sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1; }
location() { grep -i '^location:' "$HDR" | head -n 1 | tr -d '\r' | sed 's/^[Ll]ocation: //'; }

member_id()   { sql_one "SELECT id FROM members WHERE email = ?" "$TEST_EMAIL"; }
stock()       { sql_one "SELECT stock FROM products WHERE id = ?" "$1"; }
active_res()  { sql_one "SELECT GROUP_CONCAT(id ORDER BY id) FROM stock_reservations WHERE member_id = ? AND status = 'active'" "$(member_id)"; }
# CI4 CSRF는 쿠키 방식이라 지금 쿠키 값으로 토큰을 만든다 (POST마다 새 토큰으로 바뀐다)
# 쿠키에는 가리지 않은 값이 있다. 폼 토큰은 "가린 값 + 무작위 값"이라(14단계), 무작위 값을 0 32개로 두면 쿠키 값 그대로 만들 수 있다
jar_csrf()    { awk '$6 == "csrf_cookie_name" { v = $7 } END { printf "%s%032d", v, 0 }' "$JAR"; }
add_to_cart() {   # 상품 상세(5단계 Task 5부터 CI4)에서 담기. 상세를 열면 CI4 토큰 쿠키가 생긴다
    jreq GET "/products/$1"
    jreq POST "/products/$1/cart" --data-urlencode "csrf_test_name=$(jar_csrf)" --data-urlencode "quantity=$2"
}

PID=$(sql_one "SELECT id FROM products WHERE brand = ? AND name = ?" "삼성전자" "DDR5-5600 16GB")   # 62,000원, 재고 넉넉
HIDDEN=$(sql_one "SELECT id FROM products WHERE name = ?" "MAXWELL PRO 600W 80PLUS 스탠다드")     # 숨김(판매 중지) 상품
[ -n "$PID" ] && [ -n "$HIDDEN" ] || { echo "샘플 데이터가 없습니다. spark db:seed CatalogSeeder 후 다시 실행하세요."; exit 1; }

# 다른 회원(예: 화면 확인 때 데모 회원)이 남긴 만료 선점을 먼저 푼다. 안 그러면 주문서를 여는 순간 그 재고가 함께
# 돌아와 "재고가 2 줄었나" 계산이 어긋난다 (2026-12-03 실제로 79 → 78로 보임). www-data로 실행: root로 돌리면 로그 파일 권한이 꼬인다
su -s /bin/sh www-data -c 'cd /var/www/app-ci4 && php spark reservations:release' >/dev/null || { echo "만료 선점 정리 실패"; exit 1; }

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

# 6. 주문서 폼: CI4 CSRF 토큰, 주문 키(64글자), 상품 합계(숨은 칸), 결제하기 버튼(Task 5에서 연결), 시뮬레이션 안내
next
grep -qE 'name="csrf_test_name" value="[0-9a-f]+"' "$BODY" || fail "CI4 CSRF 토큰 칸이 없음"
grep -qE 'name="order_key" value="[0-9a-f]{64}"' "$BODY" || fail "주문 키(64글자)가 없음"
grep -qF 'name="items_total" value="124000"' "$BODY" || fail "상품 합계(124,000원) 숨은 칸이 없음"
grep -qF '<button class="btn pay" type="submit">결제하기</button>' "$BODY" || fail "결제하기 버튼이 없음"
grep -qF '시뮬레이션 주문입니다' "$BODY" || fail "배송지 시뮬레이션 안내가 없음"
pass "CSRF 토큰, 주문 키, 상품 합계, 결제하기, 시뮬레이션 안내"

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

# ===== 3단계 Task 5: 주문 생성과 모의 결제 =====

field()       { sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" "$BODY" | head -n 1; }   # 지금 화면($BODY)의 칸 값
orders()      { sql_one "SELECT COUNT(*) FROM orders WHERE member_id = ?" "$(member_id)"; }
last_order()  { sql_one "SELECT order_no FROM orders WHERE member_id = ? ORDER BY id DESC LIMIT 1" "$(member_id)"; }
cart_rows()   { sql_one "SELECT COUNT(*) FROM cart_items WHERE member_id = ?" "$(member_id)"; }
pay_status()  { sql_one "SELECT y.status FROM payments y JOIN orders o ON o.id = y.order_id WHERE o.order_no = ?" "$1"; }
# 지금 화면이 주문서일 때, 그 폼의 숨은 칸(CSRF 토큰·주문 키·상품 합계) 그대로 제출할 값
order_args() {
    ORDER_ARGS=(--data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "order_key=$(field order_key)"
        --data-urlencode "items_total=$(field items_total)" --data-urlencode "receiver_name=주문검증"
        --data-urlencode "receiver_phone=010-0000-0000" --data-urlencode "address=가상시 부품구 1 (시뮬레이션)" --data-urlencode "points_used=0")
}
# 같은 POST를 동시에 N번 보낸다 (연타·여러 탭 흉내). 쿠키는 읽기만 해서(-b) 요청끼리 쿠키 파일을 다투지 않는다.
# 결과: 요청마다 "$PAR.i"에 "HTTP상태 이동주소" 한 줄
burst() {
    local n=$1 path=$2 i
    shift 2
    rm -f "${PAR}".[0-9]*   # 앞 단계의 결과 파일이 남아 섞이지 않게 (요청 수가 다를 수 있다)
    for i in $(seq 1 "$n"); do
        curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' -b "$JAR" -X POST "$@" "${BASE}${path}" > "${PAR}.${i}" &
    done
    wait
}
# POST 뒤 이동은 303 (CI4가 HTTP/1.1 POST 응답의 이동에 303 See Other를 쓴다: 브라우저가 GET으로 따라간다)
burst_results() { cat "${PAR}".[0-9]* | sed 's#http://[^/]*##' | sort | uniq -c | sed 's/^ *//'; }

# 10. 장바구니에 판매 중지 상품이 남아 있으면 주문을 거부한다 (주문서를 다시 보여 주며 이유, 주문 0건)
next; order_args
jreq POST /checkout "${ORDER_ARGS[@]}"
[ "$STATUS" = 422 ] && grep -qF '판매 중지된 상품입니다' "$BODY" || fail "판매 중지 상품이 있으면 422 + 이유여야 함"
[ "$(orders)" = 0 ] || fail "거부된 주문이 생기면 안 됨: $(orders)건"
sql_one "DELETE FROM cart_items WHERE member_id = ? AND product_id = ?" "$(member_id)" "$HIDDEN" >/dev/null
pass "판매 중지 상품이 남은 장바구니 → 422 + 이유, 주문 0건 (이후 장바구니에서 뺌)"

# 11. 같은 주문서를 동시에 10번 제출 (연타·새로고침) → 주문은 1건, 10개 응답 모두 같은 결제창으로
next; jreq GET /checkout; order_args
burst 10 /checkout "${ORDER_ARGS[@]}"
RESULTS=$(burst_results)
ORDER_NO=$(last_order)
[ "$(orders)" = 1 ] || fail "주문은 1건이어야 함: $(orders)건 / 응답: ${RESULTS}"
[ "$RESULTS" = "10 303 /checkout/pay/${ORDER_NO}" ] || fail "10개 모두 같은 결제창으로 가야 함: ${RESULTS}"
[ "$(stock "$PID")" = $((BEFORE - 2)) ] || fail "재고는 주문서에서 잡은 2개만 빠져 있어야 함: $(stock "$PID")"
pass "동시 제출 10번 → 주문 1건(${ORDER_NO}), 모두 303 같은 결제창, 재고 그대로"

# 12. 모의 결제창: 쇼핑몰 머리글 없이 주문 번호·금액, 결제 버튼, 시뮬레이션 안내
next; jreq GET "/checkout/pay/${ORDER_NO}"
[ "$STATUS" = 200 ] && grep -qF "$ORDER_NO" "$BODY" && grep -qF '124,000원 결제하기' "$BODY" || fail "결제창에 주문 번호·금액 버튼이 없음"
grep -qF '시뮬레이션' "$BODY" && ! grep -q 'class="site-head"' "$BODY" || fail "결제창은 시뮬레이션 표기 + 쇼핑몰 머리글 없음이어야 함"
pass "결제창 200, 주문 번호, 124,000원 결제하기, 시뮬레이션 표기"

# 13. 결제를 동시에 10번 누름 → 승인 1번: 상태 이력 1줄, 재고 확정 1건(재고 더 안 빠짐), 장바구니 비움
next; PAY_CSRF=$(field csrf_test_name)
burst 10 "/checkout/pay/${ORDER_NO}" --data-urlencode "csrf_test_name=${PAY_CSRF}" --data-urlencode "outcome=approve"
RESULTS=$(burst_results)
[ "$RESULTS" = "10 303 /checkout/complete/${ORDER_NO}" ] || fail "10개 모두 결과 화면으로 가야 함: ${RESULTS}"
[ "$(pay_status "$ORDER_NO")" = approved ] || fail "결제가 승인되어야 함: $(pay_status "$ORDER_NO")"
PAID_LOGS=$(sql_one "SELECT COUNT(*) FROM order_item_status_logs l JOIN order_items i ON i.id = l.order_item_id JOIN orders o ON o.id = i.order_id WHERE o.order_no = ? AND l.to_status = 'paid'" "$ORDER_NO")
[ "$PAID_LOGS" = 1 ] || fail "결제완료 이력은 1줄이어야 함: ${PAID_LOGS}"
[ "$(stock "$PID")" = $((BEFORE - 2)) ] || fail "재고가 더 빠지면 안 됨: $(stock "$PID")"
[ "$(sql_one "SELECT status FROM stock_reservations WHERE id = ?" "$RES")" = consumed ] || fail "선점 #${RES}가 확정(consumed)되어야 함"
[ "$(cart_rows)" = 0 ] || fail "산 상품은 장바구니에서 빠져야 함: $(cart_rows)줄"
pass "동시 승인 10번 → 승인 1번, 결제완료 이력 1줄, 선점 확정, 재고 그대로, 장바구니 비움"

# 14. 결과 화면 = 결제 완료. 결제창을 다시 열면(뒤로 가기) 결과 화면으로
next; jreq GET "/checkout/complete/${ORDER_NO}"
[ "$STATUS" = 200 ] && grep -qF '결제가 완료되었습니다' "$BODY" && grep -qF '결제완료' "$BODY" || fail "결과 화면에 결제 완료가 없음"
jreq GET "/checkout/pay/${ORDER_NO}"
[ "$STATUS" = 302 ] && [[ "$(location)" == */checkout/complete/${ORDER_NO} ]] || fail "끝난 결제의 결제창은 결과 화면으로 가야 함: $(location)"
pass "결과 화면 결제 완료, 끝난 결제창 → 결과 화면"

# 15. 결제창에서 실패 → 결과 화면에 이유, 잡았던 재고는 돌아오고 장바구니는 그대로
next; add_to_cart "$PID" 1
jreq GET /checkout; order_args
[ "$(stock "$PID")" = $((BEFORE - 3)) ] || fail "새 주문서에서 1개를 잡아야 함: $(stock "$PID")"
jreq POST /checkout "${ORDER_ARGS[@]}"
FAIL_NO=$(last_order)
jreq GET "/checkout/pay/${FAIL_NO}"
jreq POST "/checkout/pay/${FAIL_NO}" --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "outcome=fail"
jreq GET "/checkout/complete/${FAIL_NO}"
grep -qF '결제하지 못했습니다' "$BODY" && grep -qF '잔액 부족' "$BODY" || fail "결과 화면에 실패와 이유가 없음"
[ "$(pay_status "$FAIL_NO")" = failed ] && [ "$(stock "$PID")" = $((BEFORE - 2)) ] && [ "$(cart_rows)" = 1 ] \
    || fail "실패 뒤: 결제 failed, 재고 $((BEFORE - 2)), 장바구니 1줄이어야 함 ($(pay_status "$FAIL_NO"), $(stock "$PID"), $(cart_rows))"
pass "결제 실패 → 이유 표시, 재고 반환(${BEFORE}-2), 장바구니 그대로"

# 16. 없는 주문 번호의 결제창 → 404 (남의 주문도 같은 404, 단위 테스트에서 확인)
next; jreq GET /checkout/pay/BM00000000-000000
[ "$STATUS" = 404 ] || fail "없는 주문은 404여야 함"
pass "없는 주문 번호 → 404"

# ===== 3단계 Task 7: 주문 내역·부분 취소·구매 확정 =====

spark()       { su -s /bin/sh www-data -c "cd /var/www/app-ci4 && php spark $*"; }   # www-data로 (root면 로그 권한이 꼬인다)
item_of()     { sql_one "SELECT i.id FROM order_items i JOIN orders o ON o.id = i.order_id WHERE o.order_no = ? ORDER BY i.id LIMIT 1" "$1"; }
item_status() { sql_one "SELECT status FROM order_items WHERE id = ?" "$1"; }
cancels()     { sql_one "SELECT COUNT(*) FROM payment_cancels c JOIN payments y ON y.id = c.payment_id JOIN orders o ON o.id = y.order_id WHERE o.member_id = ? AND c.order_item_id IS NOT NULL" "$(member_id)"; }

# 17. 남은 장바구니(1개)로 두 번째 주문을 결제한다 → 주문 내역에는 결제한 두 주문만 (15의 결제 실패 주문은 없음)
next; jreq GET /checkout; order_args
jreq POST /checkout "${ORDER_ARGS[@]}"
SECOND_NO=$(last_order)
jreq GET "/checkout/pay/${SECOND_NO}"
jreq POST "/checkout/pay/${SECOND_NO}" --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "outcome=approve"
[ "$(pay_status "$SECOND_NO")" = approved ] && [ "$(stock "$PID")" = $((BEFORE - 3)) ] || fail "두 번째 주문 결제 실패: $(pay_status "$SECOND_NO"), 재고 $(stock "$PID")"
jreq GET /orders
[ "$STATUS" = 200 ] && grep -qF "$ORDER_NO" "$BODY" && grep -qF "$SECOND_NO" "$BODY" || fail "주문 내역에 결제한 두 주문이 있어야 함"
! grep -qF "$FAIL_NO" "$BODY" || fail "결제 실패 주문(${FAIL_NO})은 주문 내역에 없어야 함"
pass "주문 내역 200: 결제한 ${ORDER_NO}·${SECOND_NO}, 실패한 ${FAIL_NO}는 없음"

# 18. 첫 주문(2개, 124,000원) 취소 → 303으로 상세, 환불 안내, 재고 2개 반환, 줄 취소 기록 1건
next; ITEM1=$(item_of "$ORDER_NO")
jreq GET "/orders/${ORDER_NO}"
grep -qF "action=\"/orders/${ORDER_NO}/items/${ITEM1}/cancel\"" "$BODY" || fail "상세에 취소 폼이 없음"
jreq POST "/orders/${ORDER_NO}/items/${ITEM1}/cancel" --data-urlencode "csrf_test_name=$(field csrf_test_name)"
[ "$STATUS" = 303 ] && [[ "$(location)" == */orders/${ORDER_NO}\?cancelled=${ITEM1} ]] || fail "취소 뒤 303으로 상세에 가야 함: ${STATUS} $(location)"
jreq GET "/orders/${ORDER_NO}?cancelled=${ITEM1}"
grep -qF '124,000원 환불' "$BODY" || fail "취소 안내에 124,000원 환불이 없음"
[ "$(item_status "$ITEM1")" = cancelled ] && [ "$(stock "$PID")" = $((BEFORE - 1)) ] && [ "$(cancels)" = 1 ] \
    || fail "취소 뒤: cancelled, 재고 $((BEFORE - 1)), 취소 기록 1건이어야 함 ($(item_status "$ITEM1"), $(stock "$PID"), $(cancels))"
pass "취소 → 303, 124,000원 환불 안내, 재고 반환(${BEFORE}-1), 취소 기록 1건"

# 19. 예전 화면에서 같은 취소를 동시에 5번 (연타) → 모두 422(이미 취소), 환불 기록·재고 그대로
next; burst 5 "/orders/${ORDER_NO}/items/${ITEM1}/cancel" --data-urlencode "csrf_test_name=$(jar_csrf)"
RESULTS=$(burst_results)
[ "$(echo "$RESULTS" | awk '{ print $1, $2 }')" = "5 422" ] || fail "5개 모두 422여야 함: ${RESULTS}"
[ "$(cancels)" = 1 ] && [ "$(stock "$PID")" = $((BEFORE - 1)) ] || fail "연타 뒤 취소 기록 1건·재고 그대로여야 함 ($(cancels), $(stock "$PID"))"
pass "취소 연타 5번 → 모두 422, 환불 1번, 재고 그대로"

# 20. CSRF 토큰 없는 취소 → 403, 두 번째 주문은 그대로 결제완료
next; ITEM2=$(item_of "$SECOND_NO")
jreq POST "/orders/${SECOND_NO}/items/${ITEM2}/cancel"
[ "$STATUS" = 403 ] && [ "$(item_status "$ITEM2")" = paid ] || fail "토큰 없는 취소는 403이고 상태 그대로여야 함: ${STATUS} $(item_status "$ITEM2")"
pass "토큰 없는 취소 → 403, 상태 그대로"

# 21. 운영자가 관리자 주문 목록에서 일괄 진행 3번(결제완료 → 상품준비중 → 배송중 → 배송완료, 4단계 Task 4)
#     첫 진행은 같은 POST를 동시에 5번(연타) → 상품준비중 이력은 1줄. 그다음 고객이 구매 확정 → 62,000원의 1% = 620원 적립
#     관리자 요청은 따로 쿠키 파일(ADMIN_JAR)을 쓴다: 고객 쿠키($JAR)와 섞이면 안 된다 (관리자 세션 bm_admin은 /admin 경로 전용)
next
printf '%s\n' "$ADMIN_PW" | spark admin:create --email "$ADMIN_EMAIL" --name "'주문검증 운영자'" --role operator >/dev/null || fail "임시 운영자 만들기 실패"
areq GET /admin/login
areq POST /admin/login --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "email=${ADMIN_EMAIL}" --data-urlencode "password=${ADMIN_PW}"
[ "$STATUS" = 303 ] || fail "임시 운영자 로그인 실패: ${STATUS} $(location)"
SECOND_ID=$(sql_one "SELECT id FROM orders WHERE order_no = ?" "$SECOND_NO")
areq GET /admin/orders
grep -qF "name=\"order_ids[]\" value=\"${SECOND_ID}\"" "$BODY" || fail "관리자 주문 목록에 두 번째 주문의 체크 칸이 없음"
ADVANCE_ARGS=(--data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "order_ids[]=${SECOND_ID}" --data-urlencode "return=/admin/orders")
rm -f "${PAR}".[0-9]*
for i in 1 2 3 4 5; do   # burst()는 고객 쿠키를 쓰므로 여기서는 관리자 쿠키로 같은 일을 한다
    curl -s -o /dev/null -w '%{http_code} %{redirect_url}\n' -b "$ADMIN_JAR" -X POST "${ADVANCE_ARGS[@]}" --data-urlencode "from=paid" \
        "${BASE}/admin/orders/advance" > "${PAR}.${i}" &
done
wait
RESULTS=$(burst_results)
[ "$RESULTS" = "5 303 /admin/orders" ] || fail "5개 모두 303으로 목록에 돌아가야 함: ${RESULTS}"
PREP_LOGS=$(sql_one "SELECT COUNT(*) FROM order_item_status_logs WHERE order_item_id = ? AND to_status = 'preparing'" "$ITEM2")
[ "$PREP_LOGS" = 1 ] && [ "$(item_status "$ITEM2")" = preparing ] || fail "연타해도 상품준비중 이력은 1줄이어야 함: ${PREP_LOGS}줄, $(item_status "$ITEM2")"
for from in preparing shipping; do   # 나머지 두 단계는 화면에서 새 토큰을 받아 한 번씩
    areq GET /admin/orders
    areq POST /admin/orders/advance --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "order_ids[]=${SECOND_ID}" \
        --data-urlencode "from=${from}" --data-urlencode "return=/admin/orders"
    [ "$STATUS" = 303 ] || fail "${from} 진행이 303이어야 함: ${STATUS}"
done
[ "$(item_status "$ITEM2")" = delivered ] || fail "배송완료여야 함: $(item_status "$ITEM2")"
ADV_LOGS=$(sql_one "SELECT COUNT(*) FROM admin_action_logs l JOIN admins a ON a.id = l.admin_id WHERE a.email = ? AND l.action = 'order_item.advance'" "$ADMIN_EMAIL")
[ "$ADV_LOGS" = 3 ] || fail "작업 로그 '주문 상태 변경'은 3줄이어야 함: ${ADV_LOGS}"
jreq GET "/orders/${SECOND_NO}"
grep -qF "action=\"/orders/${SECOND_NO}/items/${ITEM2}/confirm\"" "$BODY" && grep -qF '적립금 620원이 쌓입니다' "$BODY" || fail "배송완료 상품에 구매 확정 폼·적립 예정액이 없음"
jreq POST "/orders/${SECOND_NO}/items/${ITEM2}/confirm" --data-urlencode "csrf_test_name=$(field csrf_test_name)"
[ "$STATUS" = 303 ] && [[ "$(location)" == */orders/${SECOND_NO}\?confirmed=${ITEM2} ]] || fail "확정 뒤 303으로 상세에 가야 함: ${STATUS} $(location)"
jreq GET "/orders/${SECOND_NO}?confirmed=${ITEM2}"
grep -qF '적립금 620원 적립' "$BODY" && [ "$(item_status "$ITEM2")" = confirmed ] || fail "확정 안내·상태가 맞지 않음: $(item_status "$ITEM2")"
pass "관리자 일괄 진행(첫 진행 연타 5번 → 이력 1줄) ×3 → 배송완료, 작업 로그 3줄 → 구매 확정 303, 620원 적립"

# 22. 레거시 마이페이지 적립금 = CI4 주문서의 보유 적립금 = 620원 (같은 계산을 두 쪽에 썼으므로 값이 같은지 확인), 최근 주문
next; jreq GET /mypage.php
grep -qF '쓸 수 있는 적립금 <strong>620</strong>원' "$BODY" || fail "마이페이지 적립금이 620원이어야 함"
grep -qF "href=\"/orders/${SECOND_NO}\"" "$BODY" && grep -qF 'href="/orders"' "$BODY" || fail "마이페이지에 최근 주문·주문 내역 링크가 없음"
add_to_cart "$PID" 1; jreq GET /checkout
grep -qF '보유 적립금 <strong>620원</strong>' "$BODY" || fail "CI4 주문서 보유 적립금이 620원이어야 함 (마이페이지와 같아야 함)"
pass "마이페이지 적립금 620원 = CI4 주문서 보유 적립금, 최근 주문 링크"

# ===== 3단계 Task 7 추가 (2026-12-03 사용자 요청): 적립금 내역 화면, 소멸 30일 전 안내 메일 =====

# 이 회원에게 간 안내 메일 수 (FileMailer 보관함: 메일 한 통 = 파일 하나)
mails() { grep -l -F "To: ${TEST_EMAIL}" "$MAIL_DIR"/*.txt 2>/dev/null | wc -l; }

# 23. 적립금 내역: 21의 구매 확정 적립(620원, 주문 번호·상품), 남은 금액·소멸일, 정책. 마이페이지에서 링크
next; jreq GET /mypage.php
grep -qF 'href="/points.php"' "$BODY" || fail "마이페이지에 적립금 내역 링크가 없음"
jreq GET /points.php
[ "$STATUS" = 200 ] && grep -qF '구매 확정 적립' "$BODY" && grep -qF "$SECOND_NO" "$BODY" && grep -qF '+620원' "$BODY" \
    && grep -qF '사용 가능: 남은 620원' "$BODY" && grep -qF '받은 날부터 1년 동안만' "$BODY" || fail "적립금 내역에 620원 적립 줄·정책이 없음"
pass "적립금 내역 200: 구매 확정 적립 +620원(${SECOND_NO}), 남은 620원, 정책"

# 24. 소멸일을 10일 뒤로 당기고 안내 메일 실행 → 이 회원에게 1통, 다시 실행해도 그대로 1통(같은 건은 한 번만), 화면에 "소멸 예정"
#     (개발 DB의 다른 회원도 30일 안에 소멸할 적립금이 있으면 함께 안내된다: 시뮬레이션 보관함이라 문제없음)
next; SOON=$(php -r 'echo date("Y-m-d H:i:s", strtotime("+10 days"));')
sql_one "UPDATE point_entries SET expires_at = ? WHERE member_id = ? AND type = 'earn'" "$SOON" "$(member_id)" >/dev/null
spark points:notify-expiring >/dev/null || fail "points:notify-expiring 실패"
spark points:notify-expiring >/dev/null || fail "points:notify-expiring 두 번째 실행 실패"
[ "$(mails)" = 1 ] || fail "안내 메일이 1통이어야 함: $(mails)통"
grep -h -A 20 -F "To: ${TEST_EMAIL}" "$MAIL_DIR"/*.txt | grep -qF '소멸 예정 적립금 620원 안내' || fail "메일 제목에 620원이 없음"
jreq GET /points.php
grep -qF '소멸 예정: 남은 620원' "$BODY" && grep -qF 'class="panel-figure is-expiring"' "$BODY" || fail "적립금 내역에 소멸 예정 표시가 없음"
pass "소멸 10일 전 → 안내 메일 1통(두 번 실행해도 1통), 화면에 소멸 예정 620원"

# 25. 로그인 안 한 사람 → 로그인 화면으로, 로그인 뒤 적립금 내역으로 돌아오게
next; STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' "${BASE}/points.php")
[ "$STATUS" = 302 ] && [[ "$(location)" == */login.php\?return=%2Fpoints.php* ]] || fail "비회원은 로그인으로 가야 함: ${STATUS} $(location)"
pass "비회원 /points.php → 로그인(return=/points.php)"

# ===== 3단계 Task 8: 상품 리뷰 (레거시) =====
# 21에서 구매 확정한 두 번째 주문 상품(ITEM2, DDR5)에 리뷰를 쓴다. 취소한 ITEM1에는 못 쓴다

reviews()      { sql_one "SELECT COUNT(*) FROM reviews WHERE member_id = ?" "$(member_id)"; }
photo_files()  { find "$PHOTO_DIR" -type f 2>/dev/null | wc -l; }   # 저장 폴더의 파일 수 (실패한 업로드가 파일을 남기지 않는지)
review_form()  { jreq GET "/review_write.php?item=$1"; }
REVIEW_TEXT='XMP 프로필을 켜니 바로 5600MHz로 잡히고 발열도 낮습니다.'
# 시험용 사진: 진짜 1×1 PNG, PNG처럼 이름만 바꾼 PHP 코드, 6MB 파일
printf '%s' 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' | base64 -d > "$IMG_DIR/ok.png"
printf '%s' '<?php echo "uploaded code runs"; ?>' > "$IMG_DIR/fake.jpg"
head -c 6291456 /dev/zero > "$IMG_DIR/big.jpg"
review_post() {   # $1 = 주문 상품 번호, 나머지 = 사진 등 추가 필드. 결과: $STATUS, $BODY
    local item=$1
    shift
    jreq POST "/review_write.php?item=${item}" --form-string "_csrf=${REVIEW_CSRF}" --form-string "rating=4" \
        --form-string "content=${REVIEW_TEXT}" "$@"
}

# 26. 구매 확정한 줄에 "리뷰 쓰기" → 레거시 리뷰 쓰기 화면 (상품 이름, 별점, 사진 칸)
next; jreq GET "/orders/${SECOND_NO}"
grep -qF "href=\"/review_write.php?item=${ITEM2}\"" "$BODY" || fail "구매 확정한 줄에 리뷰 쓰기 링크가 없음"
review_form "$ITEM2"; REVIEW_CSRF=$(extract_csrf)
[ "$STATUS" = 200 ] && grep -qF 'DDR5-5600 16GB' "$BODY" && grep -qF 'name="rating"' "$BODY" && grep -qF 'name="photos[]"' "$BODY" \
    && grep -qF 'enctype="multipart/form-data"' "$BODY" && [ -n "$REVIEW_CSRF" ] || fail "리뷰 쓰기 화면에 상품·별점·사진 칸이 없음"
pass "구매 확정 줄 → 리뷰 쓰기 화면 200 (상품, 별점, 사진 칸)"

# 27. 남의 주문 상품·없는 번호 → 404, 취소한 주문 상품 → 422 + 이유 (폼 없음)
next; OTHER_ITEM=$(sql_one "SELECT i.id FROM order_items i JOIN orders o ON o.id = i.order_id WHERE o.member_id <> ? ORDER BY i.id LIMIT 1" "$(member_id)")
for item in ${OTHER_ITEM:-} 999999999; do
    review_form "$item"; [ "$STATUS" = 404 ] || fail "남의·없는 주문 상품(${item})은 404여야 함: ${STATUS}"
done
review_form "$ITEM1"
[ "$STATUS" = 422 ] && grep -qF '구매를 확정한 상품만 리뷰를 쓸 수 있습니다' "$BODY" && ! grep -qF 'name="rating"' "$BODY" || fail "취소한 상품은 422 + 이유, 폼 없음이어야 함: ${STATUS}"
review_post "$ITEM1"
[ "$STATUS" = 422 ] && [ "$(reviews)" = 0 ] || fail "취소한 상품에 POST해도 422, 리뷰 0건이어야 함: ${STATUS} $(reviews)"
pass "남의·없는 주문 상품 → 404, 취소한 상품 → 422 + 이유 (GET·POST 모두)"

# 28. 확장자만 .jpg인 PHP 코드 → 422, 리뷰 0건, 저장 폴더에 파일 안 생김
next; FILES_BEFORE=$(photo_files)
review_post "$ITEM2" -F "photos[]=@${IMG_DIR}/fake.jpg;type=image/jpeg"
[ "$STATUS" = 422 ] && grep -qF 'jpg·png·webp 사진만 올릴 수 있습니다' "$BODY" || fail "가짜 jpg는 422 + 이유여야 함: ${STATUS}"
[ "$(reviews)" = 0 ] && [ "$(photo_files)" = "$FILES_BEFORE" ] || fail "가짜 jpg로 리뷰·파일이 생기면 안 됨 ($(reviews), 파일 $(photo_files))"
grep -qF "$REVIEW_TEXT" "$BODY" || fail "거부해도 쓴 글은 다시 채워 보여 줘야 함"
pass "PHP 코드를 .jpg로 → 422, 리뷰·파일 안 생김, 쓴 글 유지"

# 29. 6MB 사진 → 422, 사진 4장 → 422, 글 9자 → 422 (모두 리뷰·파일 안 생김)
next; review_post "$ITEM2" -F "photos[]=@${IMG_DIR}/big.jpg;type=image/jpeg"
[ "$STATUS" = 422 ] && grep -qF '5MB보다 큰 사진은 올릴 수 없습니다' "$BODY" || fail "6MB 사진은 422 + 이유여야 함: ${STATUS}"
review_post "$ITEM2" -F "photos[]=@${IMG_DIR}/ok.png;type=image/png" -F "photos[]=@${IMG_DIR}/ok.png;type=image/png" \
    -F "photos[]=@${IMG_DIR}/ok.png;type=image/png" -F "photos[]=@${IMG_DIR}/ok.png;type=image/png"
[ "$STATUS" = 422 ] && grep -qF '사진은 3장까지 올릴 수 있습니다' "$BODY" || fail "사진 4장은 422 + 이유여야 함: ${STATUS}"
jreq POST "/review_write.php?item=${ITEM2}" --form-string "_csrf=${REVIEW_CSRF}" --form-string "rating=4" --form-string "content=아홉 글자 리뷰다"
[ "$STATUS" = 422 ] && grep -qF '10자 이상' "$BODY" || fail "9자 리뷰는 422 + 이유여야 함: ${STATUS}"
[ "$(reviews)" = 0 ] && [ "$(photo_files)" = "$FILES_BEFORE" ] || fail "거부된 리뷰·파일이 남으면 안 됨 ($(reviews), 파일 $(photo_files))"
pass "6MB 사진·사진 4장·9자 글 → 모두 422 + 이유, 리뷰·파일 안 생김"

# 30. CSRF 토큰 없는 리뷰 → 400. 정상 리뷰(별점 4, 사진 1장)를 동시에 5번 → 등록 1번(303 상품 상세), 나머지 422,
#     리뷰 1건·사진 1장, 진 요청이 옮겨 둔 파일은 지워져 폴더에는 1개만 늘어남
next; jreq POST "/review_write.php?item=${ITEM2}" --form-string "rating=4" --form-string "content=${REVIEW_TEXT}"
[ "$STATUS" = 400 ] && [ "$(reviews)" = 0 ] || fail "토큰 없는 리뷰는 400이어야 함: ${STATUS}"
burst 5 "/review_write.php?item=${ITEM2}" --form-string "_csrf=${REVIEW_CSRF}" --form-string "rating=4" \
    --form-string "content=${REVIEW_TEXT}" -F "photos[]=@${IMG_DIR}/ok.png;type=image/png"
RESULTS=$(burst_results)
[ "$(echo "$RESULTS" | awk '$2 == 303 { print $1, $3 }')" = "1 /products/${PID}?review=written#reviews" ] \
    && [ "$(echo "$RESULTS" | awk '$2 == 422 { print $1 }')" = 4 ] || fail "등록 1번(303)·나머지 422여야 함: ${RESULTS}"
REVIEW_PHOTOS=$(sql_one "SELECT COUNT(*) FROM review_photos p JOIN reviews r ON r.id = p.review_id WHERE r.member_id = ?" "$(member_id)")
[ "$(reviews)" = 1 ] && [ "$REVIEW_PHOTOS" = 1 ] && [ "$(photo_files)" = $((FILES_BEFORE + 1)) ] \
    || fail "리뷰 1건·사진 1장·파일 1개만 늘어야 함 ($(reviews), ${REVIEW_PHOTOS}, 파일 $(photo_files)-${FILES_BEFORE})"
pass "토큰 없음 → 400, 동시 5번 → 등록 1번(303 상품 상세), 4번 422, 리뷰·사진·파일 1개씩"

# 31. 상품 상세: 리뷰 1개, 평균 4.0, 가린 이름(주**), 글, 사진. 사진 주소는 형식 고정 + nosniff
next; jreq GET "/products/${PID}"
[ "$STATUS" = 200 ] && grep -qF 'id="reviews"' "$BODY" && grep -qF '평균 별점 5점 중 4.0점' "$BODY" && grep -qF '주**' "$BODY" \
    && grep -qF "$REVIEW_TEXT" "$BODY" || fail "상품 상세에 리뷰(평균 4.0, 주**, 글)가 없음"
# 머리글에는 로그인한 본인 이름("주문검증님")이 나오므로, 리뷰 영역 안에서만 이름이 가려졌는지 본다
! sed -n '/id="reviews"/,$p' "$BODY" | grep -qF '주문검증' || fail "리뷰 영역에 작성자 이름이 그대로 보임"
# 등록 안내는 돌아온 상세의 리뷰 구역에 바로 보이고, 다음에 여는 레거시 화면에 뒤늦게 뜨지 않는다 (10단계 Task 4)
jreq GET "/products/${PID}?review=written"
DETAIL_NOTICE=$(grep -cF '리뷰를 등록했습니다' "$BODY")
jreq GET /; LATE_NOTICE=$(grep -cF '리뷰를 등록했습니다' "$BODY")
[ "$DETAIL_NOTICE" = 1 ] && [ "$LATE_NOTICE" = 0 ] || fail "리뷰 등록 안내는 상세에만 나와야 함: 상세 ${DETAIL_NOTICE}번, 메인 ${LATE_NOTICE}번"
jreq GET "/products/${PID}"
PHOTO_ID=$(sql_one "SELECT p.id FROM review_photos p JOIN reviews r ON r.id = p.review_id WHERE r.member_id = ?" "$(member_id)")
grep -qF "src=\"/review_photo.php?id=${PHOTO_ID}\"" "$BODY" || fail "상품 상세에 리뷰 사진이 없음"
jreq GET "/review_photo.php?id=${PHOTO_ID}"
[ "$STATUS" = 200 ] && grep -qi '^content-type: image/png' "$HDR" && grep -qi '^x-content-type-options: nosniff' "$HDR" || fail "사진은 200 + image/png + nosniff여야 함: ${STATUS}"
pass "상품 상세 리뷰(평균 4.0, 주**, 글, 사진), 사진 200 image/png + nosniff"

# 32. 저장 폴더는 웹에서 열리지 않음. 숨긴 리뷰(4단계 관리자 기능 자리)는 목록·사진에서 빠짐
next; PHOTO_FILE=$(sql_one "SELECT file_name FROM review_photos WHERE id = ?" "$PHOTO_ID")
for path in "/storage/review-photos/${PHOTO_FILE}" "/../storage/review-photos/${PHOTO_FILE}"; do
    STATUS=$(curl -s -o /dev/null -w '%{http_code}' --path-as-is "${BASE}${path}")
    [ "$STATUS" = 404 ] || [ "$STATUS" = 400 ] || fail "저장 폴더(${path})가 웹에서 열리면 안 됨: ${STATUS}"
done
sql_one "UPDATE reviews SET is_hidden = 1 WHERE member_id = ?" "$(member_id)" >/dev/null
jreq GET "/review_photo.php?id=${PHOTO_ID}"; HIDDEN_PHOTO=$STATUS
jreq GET "/products/${PID}"
sql_one "UPDATE reviews SET is_hidden = 0 WHERE member_id = ?" "$(member_id)" >/dev/null
[ "$HIDDEN_PHOTO" = 404 ] && ! grep -qF "$REVIEW_TEXT" "$BODY" || fail "숨긴 리뷰는 사진 404, 목록에서 빠져야 함: 사진 ${HIDDEN_PHOTO}"
pass "저장 폴더 직접 접근 → 404, 숨긴 리뷰 → 사진 404·목록에서 빠짐"

# 33. 리뷰를 쓴 뒤: 주문 상세는 "리뷰를 썼습니다", 리뷰 쓰기 화면은 422 + 이유
next; jreq GET "/orders/${SECOND_NO}"
grep -qF '리뷰를 썼습니다' "$BODY" && ! grep -qF "/review_write.php?item=${ITEM2}" "$BODY" || fail "주문 상세에 리뷰를 썼습니다가 없음"
review_form "$ITEM2"
[ "$STATUS" = 422 ] && grep -qF '이미 리뷰를 쓴 상품입니다' "$BODY" || fail "두 번째 리뷰 쓰기는 422 + 이유여야 함: ${STATUS}"
pass "리뷰 쓴 뒤 → 주문 상세 \"리뷰를 썼습니다\", 다시 쓰기 422"

# ===== 8단계 Task 3: 상품 Q&A =====
# 33까지 이 회원은 DDR5(PID)를 구매 확정했다 = 질문할 수 있는 회원. 21의 임시 운영자(ADMIN_JAR)가 답한다
QNA_TEXT="검증용 비공개 질문 $$: 방열판 높이가 몇 mm인가요"
QNA_ANSWER="검증용 답변 $$: 방열판 높이는 34mm입니다"

# 34. 산 회원이 상세에서 비공개 질문 → 303으로 상세 Q&A 구역(?qna=asked#qna), 1줄. 토큰 없으면 403.
#     쓴 사람에게는 내용과 "내 질문", 비로그인에게는 내용 대신 "비공개 질문입니다"
next; jreq GET "/products/${PID}"
grep -qF "action=\"/products/${PID}/questions\"" "$BODY" || fail "산 회원에게 질문 폼이 없음"
jreq POST "/products/${PID}/questions" --data-urlencode "content=${QNA_TEXT}" --data-urlencode "private=1"
[ "$STATUS" = 403 ] || fail "토큰 없는 질문은 403이어야 함: ${STATUS}"
jreq GET "/products/${PID}"
jreq POST "/products/${PID}/questions" --data-urlencode "csrf_test_name=$(jar_csrf)" --data-urlencode "content=${QNA_TEXT}" --data-urlencode "private=1"
[ "$STATUS" = 303 ] && [[ "$(location)" == */products/${PID}\?qna=asked#qna ]] || fail "질문 뒤 303으로 Q&A 구역에 가야 함: ${STATUS} $(location)"
QID=$(sql_one "SELECT q.id FROM product_questions q JOIN members m ON m.id = q.member_id WHERE m.email = ? AND q.is_private = 1" "$TEST_EMAIL")
[ -n "$QID" ] || fail "비공개 질문 1줄이 저장되지 않음"
jreq GET "/products/${PID}?qna=asked"
grep -qF '질문을 남겼습니다' "$BODY" && grep -qF "$QNA_TEXT" "$BODY" && grep -qF '내 질문' "$BODY" || fail "쓴 사람에게 안내·내 비공개 질문이 보여야 함"
STATUS=$(curl -s -o "$BODY" -w '%{http_code}' "${BASE}/products/${PID}")   # 쿠키 없이 = 비로그인
[ "$STATUS" = 200 ] && ! grep -qF "$QNA_TEXT" "$BODY" && grep -qF '비공개 질문입니다' "$BODY" || fail "비로그인에게 비공개 질문 내용이 보이면 안 됨"
pass "산 회원 비공개 질문 → 303 Q&A 구역(토큰 없음 403), 쓴 사람에게만 내용, 비로그인은 \"비공개 질문입니다\""

# 35. 운영자가 관리자 Q&A 목록에서 바로 답변 → 303으로 같은 목록, 작업 로그 1줄. 쓴 회원 상세에 답변, 비로그인에는 답변도 가림
next; areq GET "/admin/questions?days=0"
grep -qF "data-question=\"${QID}\"" "$BODY" || fail "관리자 Q&A 목록(답변 대기)에 질문이 없음"
MAILS_BEFORE=$(mails)   # 9단계 Task 4: 처음 답변하면 질문한 회원에게 안내 메일 1통
areq POST "/admin/questions/${QID}/answer" --data-urlencode "csrf_test_name=$(field csrf_test_name)" \
    --data-urlencode "answer=${QNA_ANSWER}" --data-urlencode "return=/admin/questions?days=0"
[ "$STATUS" = 303 ] && [[ "$(location)" == */admin/questions\?days=0 ]] || fail "답변 뒤 303으로 같은 목록에 가야 함: ${STATUS} $(location)"
QNA_LOGS=$(sql_one "SELECT COUNT(*) FROM admin_action_logs l JOIN admins a ON a.id = l.admin_id WHERE a.email = ? AND l.action = 'question.answer'" "$ADMIN_EMAIL")
[ "$QNA_LOGS" = 1 ] || fail "작업 로그 '상품 Q&A 답변'은 1줄이어야 함: ${QNA_LOGS}"
jreq GET "/products/${PID}"
grep -qF "$QNA_ANSWER" "$BODY" || fail "쓴 회원에게 답변이 보여야 함"
curl -s -o "$BODY" "${BASE}/products/${PID}"
! grep -qF "$QNA_ANSWER" "$BODY" || fail "비로그인에게 비공개 질문의 답변이 보이면 안 됨"
pass "관리자 목록에서 답변 → 303 같은 목록, 로그 1줄, 쓴 회원에게만 답변"

# 36. (9단계 Task 4) 처음 답변 → 질문한 회원에게 메일 1통(상품 주소만, 질문·답변 내용 없음). 답변을 고치면 메일이 늘지 않는다.
#     마이페이지 "내 질문"에 그 상품이 "답변 완료"로 보인다
next; [ "$(mails)" = $((MAILS_BEFORE + 1)) ] || fail "처음 답변 뒤 메일이 1통 늘어야 함: ${MAILS_BEFORE} → $(mails)"
QNA_MAIL=$(grep -l -F "To: ${TEST_EMAIL}" "$MAIL_DIR"/*.txt | xargs grep -l -F '상품 Q&A에 답변이 달렸습니다' | head -n 1)
[ -n "$QNA_MAIL" ] && grep -qF "/products/${PID}#qna" "$QNA_MAIL" || fail "답변 안내 메일에 상품 Q&A 주소가 없음"
! grep -qF "$QNA_TEXT" "$QNA_MAIL" && ! grep -qF "$QNA_ANSWER" "$QNA_MAIL" || fail "답변 안내 메일에 질문·답변 내용이 들어가면 안 됨"
areq GET "/admin/questions?days=0&state=all"
areq POST "/admin/questions/${QID}/answer" --data-urlencode "csrf_test_name=$(field csrf_test_name)" \
    --data-urlencode "answer=${QNA_ANSWER} (고침)" --data-urlencode "return=/admin/questions?days=0&state=all"
[ "$STATUS" = 303 ] && [ "$(mails)" = $((MAILS_BEFORE + 1)) ] || fail "답변을 고치면 메일이 늘지 않아야 함: ${STATUS} $(mails)"
jreq GET /mypage.php
grep -qF "/products/${PID}#qna" "$BODY" && grep -qF '답변 완료' "$BODY" || fail "마이페이지 내 질문에 상품 링크·답변 완료가 없음"
pass "처음 답변 메일 1통(주소만, 내용 없음), 고친 답변은 메일 없음, 마이페이지 내 질문 답변 완료"

# 37. (12단계 Task 2) 찜하기를 동시에 10번 → 1줄, 모두 303 그 상품 자리. 찜 목록·마이페이지에 보임. 빼기를 동시에 10번 → 0줄.
#     비로그인은 로그인 화면으로 (찜 목록·찜하기 모두), CSRF 없으면 403
wishes() { sql_one "SELECT COUNT(*) FROM wishlist_items WHERE member_id = ?" "$(member_id)"; }
next; jreq POST "/products/${PID}/wish" --data-urlencode "action=add"
[ "$STATUS" = 403 ] || fail "토큰 없는 찜하기는 403이어야 함: ${STATUS}"
jreq GET /products
burst 10 "/products/${PID}/wish" --data-urlencode "csrf_test_name=$(jar_csrf)" --data-urlencode "action=add" --data-urlencode "return=/products?sort=name"
RESULTS=$(burst_results)
[ "$RESULTS" = "10 303 /products?sort=name&wish=added#p${PID}" ] || fail "동시 찜하기 10번은 모두 그 상품 자리로 303이어야 함: ${RESULTS}"
[ "$(wishes)" = 1 ] || fail "동시에 10번 찜해도 1줄이어야 함: $(wishes)줄"
jreq GET /wishlist
[ "$STATUS" = 200 ] && grep -qF "href=\"/products/${PID}\"" "$BODY" && grep -qF '찜 빼기' "$BODY" || fail "찜 목록에 찜한 상품이 없음: ${STATUS}"
jreq GET /mypage.php
grep -qF 'href="/wishlist">전체 보기 (1개)' "$BODY" || fail "마이페이지에 찜한 상품 칸이 없음"
jreq GET /wishlist
burst 10 "/products/${PID}/wish" --data-urlencode "csrf_test_name=$(jar_csrf)" --data-urlencode "action=remove" --data-urlencode "return=/wishlist"
[ "$(burst_results)" = "10 303 /wishlist?wish=removed" ] && [ "$(wishes)" = 0 ] || fail "동시에 10번 빼면 모두 303, 0줄이어야 함: $(burst_results) / $(wishes)줄"
STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' "${BASE}/wishlist")
[[ "$STATUS" == 30[23] ]] && [[ "$(location)" == */login.php\?return=%2Fwishlist ]] || fail "비로그인 찜 목록은 로그인 화면으로: ${STATUS} $(location)"
pass "동시 찜하기 10번 → 1줄, 찜 목록·마이페이지에 보임, 동시 빼기 10번 → 0줄, 토큰 없음 403, 비로그인은 로그인 화면"

# ===== 14단계: 결제 시간 제한과 멈춘 결제 =====

# 상품 1개를 담아 주문하고 결제창까지 연다. 결과: $NEW_NO. $1 = 주문 시각을 몇 분 전으로 바꿀지 (0이면 그대로)
new_order() {
    add_to_cart "$PID" 1
    jreq GET /checkout; order_args
    jreq POST /checkout "${ORDER_ARGS[@]}"
    NEW_NO=$(last_order)
    sql_one "UPDATE orders SET created_at = created_at - INTERVAL ? MINUTE WHERE order_no = ?" "$1" "$NEW_NO" >/dev/null
    jreq GET "/checkout/pay/${NEW_NO}"
}

# 38. 주문한 지 30분이 지난 결제창에서 결제 → 거절, 재고 반환, 장바구니 그대로
next; sql_one "DELETE FROM cart_items WHERE member_id = ?" "$(member_id)" >/dev/null
new_order 31; HELD=$(stock "$PID")   # 결제창을 연 뒤 = 1개를 잡은 상태의 재고
jreq POST "/checkout/pay/${NEW_NO}" --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "outcome=approve"
jreq GET "/checkout/complete/${NEW_NO}"
grep -qF '결제 시간이 지났습니다' "$BODY" || fail "30분이 지난 결제는 이유와 함께 거절되어야 함"
[ "$(pay_status "$NEW_NO")" = failed ] && [ "$(stock "$PID")" = $((HELD + 1)) ] && [ "$(cart_rows)" = 1 ] \
    || fail "거절 뒤: failed, 재고 $((HELD + 1)), 장바구니 1줄이어야 함 ($(pay_status "$NEW_NO"), $(stock "$PID"), $(cart_rows))"
pass "주문 31분 뒤 결제 → '결제 시간이 지났습니다', 재고 반환, 장바구니 그대로"

# 39. "승인 중"에 멈춘 결제(처리 중 서버가 꺼진 상태를 DB로 만듦) → 정리 명령을 돌리면 실패로 끝나고 재고 반환·취소 기록 1건
next; sql_one "DELETE FROM cart_items WHERE member_id = ?" "$(member_id)" >/dev/null
new_order 0; HELD=$(stock "$PID")
sql_one "UPDATE payments y JOIN orders o ON o.id = y.order_id SET y.status = 'processing', y.updated_at = y.updated_at - INTERVAL 11 MINUTE WHERE o.order_no = ?" "$NEW_NO" >/dev/null
jreq GET "/checkout/complete/${NEW_NO}"
grep -qF '결제를 처리하고 있습니다' "$BODY" || fail "멈춘 결제는 처리 중 화면이어야 함"
spark payments:recover >/dev/null || fail "payments:recover 실행 실패"
jreq GET "/checkout/complete/${NEW_NO}"
grep -qF '결제가 끝까지 처리되지 않아 취소했습니다' "$BODY" || fail "정리 뒤 결과 화면에 이유가 없음"
RECOVERED=$(sql_one "SELECT COUNT(*) FROM payment_cancels c JOIN payments y ON y.id = c.payment_id JOIN orders o ON o.id = y.order_id WHERE o.order_no = ?" "$NEW_NO")
[ "$(pay_status "$NEW_NO")" = failed ] && [ "$(stock "$PID")" = $((HELD + 1)) ] && [ "$RECOVERED" = 1 ] \
    || fail "정리 뒤: failed, 재고 $((HELD + 1)), 취소 기록 1건이어야 함 ($(pay_status "$NEW_NO"), $(stock "$PID"), ${RECOVERED})"
pass "멈춘 결제 → payments:recover로 실패 처리, 재고 반환, 취소 기록 1건"

echo "ALL CHECKS PASSED"
