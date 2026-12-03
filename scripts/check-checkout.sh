#!/usr/bin/env bash
#
# CI4 주문 흐름 끝-끝 검증 (3단계, Task마다 단계를 늘려 간다)
#
# 무엇을: 실제 HTTP 요청으로 레거시 장바구니 → CI4 주문서(/checkout) → 모의 결제 흐름을 확인한다.
#         로그인 공유(bm_auth), 재고 선점·재사용, 주문할 수 없는 상품 제외, CI4 공통 레이아웃 (Task 4)
#         주문 거부, 같은 주문서 동시 제출 → 주문 1건, 동시 승인 → 한 번만 처리, 결제 실패 → 재고 반환 (Task 5)
#         주문 내역, 부분 취소(환불·재고 반환, 연타해도 한 번), 배송 진행 → 구매 확정 → 적립, 마이페이지 적립금 (Task 7)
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
MAIL_DIR=/var/www/app-ci4/writable/mail   # 안내 메일 보관함 (FileMailer, 시뮬레이션)

# DB에서 값 하나를 조회·변경한다 (check-legacy-shop.sh와 같은 방식: 공유 Db 클래스 + 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

cleanup() {
    rm -f "$HDR" "$BODY" "$JAR" "$PAR"*
    grep -l -F "To: ${TEST_EMAIL}" "$MAIL_DIR"/*.txt 2>/dev/null | xargs -r rm -f   # 이 확인이 만든 안내 메일만 지운다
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
        "DELETE l FROM order_item_status_logs l JOIN order_items i ON i.id = l.order_item_id JOIN orders o ON o.id = i.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE i FROM order_items i JOIN orders o ON o.id = i.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE r FROM stock_reservations r JOIN members m ON m.id = r.member_id WHERE m.email = ?" \
        "DELETE o FROM orders o JOIN members m ON m.id = o.member_id WHERE m.email = ?" \
        "DELETE FROM members WHERE email = ?"; do
        sql_one "$q" "$TEST_EMAIL" >/dev/null 2>&1 || true
    done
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
# CI4 CSRF는 쿠키 방식이라 지금 쿠키 값이 곧 토큰이다 (POST마다 새 토큰으로 바뀐다)
jar_csrf()    { awk '$6 == "csrf_cookie_name" { v = $7 } END { print v }' "$JAR"; }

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

# 21. 개발용 배송 진행 3번(결제완료 → 상품준비중 → 배송중 → 배송완료) → 구매 확정 → 62,000원의 1% = 620원 적립
next; for _ in 1 2 3; do spark orders:advance "$SECOND_NO" >/dev/null || fail "orders:advance 실패"; done
[ "$(item_status "$ITEM2")" = delivered ] || fail "배송완료여야 함: $(item_status "$ITEM2")"
jreq GET "/orders/${SECOND_NO}"
grep -qF "action=\"/orders/${SECOND_NO}/items/${ITEM2}/confirm\"" "$BODY" && grep -qF '적립금 620원이 쌓입니다' "$BODY" || fail "배송완료 상품에 구매 확정 폼·적립 예정액이 없음"
jreq POST "/orders/${SECOND_NO}/items/${ITEM2}/confirm" --data-urlencode "csrf_test_name=$(field csrf_test_name)"
[ "$STATUS" = 303 ] && [[ "$(location)" == */orders/${SECOND_NO}\?confirmed=${ITEM2} ]] || fail "확정 뒤 303으로 상세에 가야 함: ${STATUS} $(location)"
jreq GET "/orders/${SECOND_NO}?confirmed=${ITEM2}"
grep -qF '적립금 620원 적립' "$BODY" && [ "$(item_status "$ITEM2")" = confirmed ] || fail "확정 안내·상태가 맞지 않음: $(item_status "$ITEM2")"
pass "orders:advance ×3 → 배송완료 → 구매 확정 303, 620원 적립"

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

echo "ALL CHECKS PASSED"
