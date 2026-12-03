#!/usr/bin/env bash
#
# 특가 동시성 증명 (3단계 Task 6, 설계 5.3 "그래픽카드 특가 100개, 오전 10시 오픈")
#
# 무엇을: 회원 1,000명이 재고 100개 특가 상품에 동시에 몰리는 상황을 실제 HTTP 요청으로 만든다.
#   측정 1. 1,000명이 동시에 주문서(GET /checkout)를 연다 → 재고를 잡은 사람은 정확히 100명, 재고 0, 음수 없음
#   측정 2. 그중 일부의 선점을 만료시킨 뒤(주문서만 열고 떠난 고객 흉내) 1,000명이 동시에 끝까지 산다
#           (주문서 → 주문 → 결제 승인). 앞의 50명은 두 탭에서 동시에 산다(1인 1개 우회 시도).
#           → 승인 ≤ 100, 한 사람당 승인 1건 이하, "남은 재고 + 잡는 중 + 팔림 = 100" (재고가 새거나 늘지 않음)
#
# 실행: docker compose exec php bash /var/www/scripts/load-deal.sh
#       조절: MEMBERS=1000 DEAL_STOCK=100 PARALLEL=1000 TWO_TABS=50 EXPIRE=50 (환경 변수)
# 결과: 측정 숫자를 출력하고, 규칙이 하나라도 깨지면 "FAIL ..." + 종료 코드 1. 모두 지키면 "ALL INVARIANTS HELD"
#
# 정리: 실행마다 임시 상품·특가·회원 1,000명을 만들고, 끝나면(실패해도) 그것과 그것이 만든 주문·결제·선점을 모두 지운다.
#       시뮬레이션 데이터이며 개발 DB의 다른 상품·회원은 건드리지 않는다.
#
set -u

BASE="${BASE_URL:-http://nginx}"
MEMBERS="${MEMBERS:-1000}"
DEAL_STOCK="${DEAL_STOCK:-100}"
PARALLEL="${PARALLEL:-1000}"
TWO_TABS="${TWO_TABS:-50}"
EXPIRE="${EXPIRE:-50}"
RUN="$(date +%s)$$"
WORK="$(mktemp -d)"
export BASE WORK

# DB에서 값 하나를 조회·변경한다 (다른 검증 스크립트와 같은 방식: 공유 Db 클래스 + 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

EMAIL_LIKE="load-${RUN}-%@buildmate.local"

cleanup() {
    # 자식 기록부터: 결제 취소 → 결제 → 상태 이력 → 주문 상품 → 선점 → 주문 → 장바구니 → 회원(로그인 토큰은 CASCADE) → 특가 → 상품
    local q
    for q in \
        "DELETE c FROM payment_cancels c JOIN payments y ON y.id = c.payment_id JOIN orders o ON o.id = y.order_id JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?" \
        "DELETE y FROM payments y JOIN orders o ON o.id = y.order_id JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?" \
        "DELETE l FROM order_item_status_logs l JOIN order_items i ON i.id = l.order_item_id JOIN orders o ON o.id = i.order_id JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?" \
        "DELETE i FROM order_items i JOIN orders o ON o.id = i.order_id JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?" \
        "DELETE r FROM stock_reservations r JOIN members m ON m.id = r.member_id WHERE m.email LIKE ?" \
        "DELETE o FROM orders o JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?" \
        "DELETE c FROM cart_items c JOIN members m ON m.id = c.member_id WHERE m.email LIKE ?" \
        "DELETE FROM members WHERE email LIKE ?"; do
        sql_one "$q" "$EMAIL_LIKE" >/dev/null 2>&1 || true
    done
    if [ -n "${PRODUCT:-}" ]; then
        sql_one "DELETE FROM special_deals WHERE product_id = ?" "$PRODUCT" >/dev/null 2>&1 || true
        sql_one "DELETE FROM products WHERE id = ?" "$PRODUCT" >/dev/null 2>&1 || true
    fi
    rm -rf "$WORK"
}
trap cleanup EXIT

fail() { echo "FAIL $1"; exit 1; }
now_ms() { echo $(( $(date +%s%N) / 1000000 )); }

# ----- 준비: 임시 상품(재고 100) + 진행 중 특가 + 회원 1,000명(장바구니에 특가 상품 1개) + 로그인 토큰 -----
echo "준비: 회원 ${MEMBERS}명, 특가 재고 ${DEAL_STOCK}개, 동시 ${PARALLEL}, 두 탭 ${TWO_TABS}명, 만료 ${EXPIRE}건"
read -r PRODUCT DEAL < <(php -r '
    require "/var/www/shared/src/Db.php";
    require "/var/www/shared/src/LoginThrottle.php";
    require "/var/www/shared/src/SharedAuth.php";
    [, $run, $members, $stock, $out] = $argv;
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME"));
    $now = date("Y-m-d H:i:s");

    $category = $pdo->query("SELECT id FROM categories WHERE slug = \"gpu\"")->fetchColumn();
    $pdo->prepare("INSERT INTO products (category_id, name, brand, price, stock, status, description, created_at, updated_at)
                   VALUES (?, ?, ?, ?, ?, \"on_sale\", ?, ?, ?)")
        ->execute([$category, "부하 시험용 그래픽카드 {$run} (시뮬레이션)", "LOADTEST", 549000, (int) $stock,
                   "load-deal.sh가 만들고 지우는 시뮬레이션 상품", $now, $now]);
    $product = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO special_deals (product_id, deal_price, starts_at, ends_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$product, 399000, date("Y-m-d H:i:s", time() - 60), date("Y-m-d H:i:s", time() + 3600), $now, $now]);
    $deal = (int) $pdo->lastInsertId();

    // 회원 1,000명이 같은 비밀번호 해시를 쓴다. 비용 4: 준비 시간 단축용 (측정 대상이 아님, 실제 가입은 기본 비용)
    $hash   = password_hash("load-pass-1234", PASSWORD_BCRYPT, ["cost" => 4]);
    $member = $pdo->prepare("INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)");
    $cart   = $pdo->prepare("INSERT INTO cart_items (member_id, product_id, quantity, created_at, updated_at) VALUES (?, ?, 1, ?, ?)");
    $pdo->beginTransaction();
    for ($i = 1; $i <= $members; $i++) {
        $member->execute(["load-{$run}-{$i}@buildmate.local", $hash, "부하{$i}", $now, $now]);
        $cart->execute([(int) $pdo->lastInsertId(), $product, $now, $now]);
    }
    $pdo->commit();

    // 로그인은 실제 화면과 같은 SharedAuth로 (토큰은 해시만 DB에 저장된다)
    $auth   = new BuildMate\Shared\SharedAuth($pdo);
    $tokens = [];
    for ($i = 1; $i <= $members; $i++) {
        $token = $auth->attempt("load-{$run}-{$i}@buildmate.local", "load-pass-1234");
        if ($token === null) {
            fwrite(STDERR, "로그인 실패: 회원 {$i}\n");
            exit(1);
        }
        $tokens[] = $token;
    }
    file_put_contents($out, implode("\n", $tokens) . "\n");
    echo "{$product} {$deal}\n";
' -- "$RUN" "$MEMBERS" "$DEAL_STOCK" "$WORK/tokens")
[ -n "${PRODUCT:-}" ] && [ -n "${DEAL:-}" ] || fail "준비 실패 (상품·특가·회원 만들기)"
echo "임시 상품 #${PRODUCT}, 특가 #${DEAL}"

# 회원 한 명(한 탭)의 행동. mode=open: 주문서만 연다 / buy: 주문서 → 주문 → 결제 승인까지
# 결과 한 줄: "회원 탭 단계 HTTP상태 [주문번호]"
flow() {
    local i=$1 tab=$2 mode=$3
    local jar="$WORK/jar.$i.$tab" body="$WORK/body.$i.$tab" code loc no total
    # 브라우저 역할: 이 회원의 로그인 쿠키(bm_auth)로 시작하고, CI4 CSRF 쿠키는 응답에서 받아 이어 쓴다
    printf 'nginx\tFALSE\t/\tFALSE\t0\tbm_auth\t%s\n' "$(sed -n "${i}p" "$WORK/tokens")" > "$jar"
    field() { sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" "$body" | head -n 1; }

    code=$(curl -s -o "$body" -w '%{http_code}' -b "$jar" -c "$jar" "$BASE/checkout")
    if [ "$mode" = open ] || [ "$code" != 200 ]; then echo "$i $tab open $code"; return; fi

    total=$(field items_total)
    if [ -z "$total" ] || [ "$total" = 0 ]; then echo "$i $tab soldout 200"; return; fi

    read -r code loc < <(curl -s -o "$body" -w '%{http_code} %{redirect_url}\n' -b "$jar" -c "$jar" -X POST \
        --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "order_key=$(field order_key)" \
        --data-urlencode "items_total=$total" --data-urlencode "receiver_name=부하시험" \
        --data-urlencode "receiver_phone=010-0000-0000" --data-urlencode "address=가상시 부품구 1 (시뮬레이션)" \
        --data-urlencode "points_used=0" "$BASE/checkout")
    if [ "$code" != 303 ]; then echo "$i $tab place $code"; return; fi
    no="${loc##*/}"

    curl -s -o "$body" -b "$jar" -c "$jar" "$BASE/checkout/pay/$no"
    code=$(curl -s -o /dev/null -w '%{http_code}' -b "$jar" -c "$jar" -X POST \
        --data-urlencode "csrf_test_name=$(field csrf_test_name)" --data-urlencode "outcome=approve" "$BASE/checkout/pay/$no")
    echo "$i $tab pay $code $no"
}
export -f flow

# 결과 줄 "회원 탭 단계 상태"에서 (단계 상태)별 개수
tally() { awk '{print $3, $4}' "$1" | sort | uniq -c | sed 's/^ */  /'; }

count()      { sql_one "SELECT COUNT(*) FROM stock_reservations WHERE deal_id = ? AND status = ?" "$DEAL" "$1"; }
stock_now()  { sql_one "SELECT stock FROM products WHERE id = ?" "$PRODUCT"; }

# ----- 측정 1: 1,000명이 동시에 주문서를 연다 -----
seq 1 "$MEMBERS" | sed 's/$/ a open/' > "$WORK/plan1"
START=$(now_ms)
xargs -P "$PARALLEL" -L 1 bash -c 'flow "$@"' _ < "$WORK/plan1" > "$WORK/result1"
ELAPSED1=$(( $(now_ms) - START ))

ACTIVE1=$(count active); STOCK1=$(stock_now)
echo
echo "측정 1. 동시 주문서 열기 ${MEMBERS}건: ${ELAPSED1}ms"
tally "$WORK/result1"
echo "  재고를 잡은 회원 ${ACTIVE1}명, 남은 재고 ${STOCK1}"
[ "$(wc -l < "$WORK/result1")" -eq "$MEMBERS" ] || fail "응답 줄 수가 회원 수와 다름"
[ "$ACTIVE1" -eq "$DEAL_STOCK" ] || fail "재고를 잡은 회원은 정확히 ${DEAL_STOCK}명이어야 함: ${ACTIVE1}"
[ "$STOCK1" -eq 0 ] || fail "남은 재고는 0이어야 함: ${STOCK1}"
DUP1=$(sql_one "SELECT COUNT(*) FROM (SELECT member_id FROM stock_reservations WHERE deal_id = ? AND status = 'active' GROUP BY member_id HAVING COUNT(*) > 1) d" "$DEAL")
[ "$DUP1" -eq 0 ] || fail "한 회원이 선점 2개 이상: ${DUP1}명"

# ----- 측정 2 준비: 잡은 사람 중 EXPIRE명은 주문서만 열고 떠났다 (선점 만료 시각을 지난 시각으로) -----
php -r 'require "/var/www/shared/src/Db.php";
    [, $deal, $n] = $argv;
    $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare(
        "UPDATE stock_reservations SET expires_at = ? WHERE deal_id = ? AND status = \"active\" ORDER BY id LIMIT ?");
    $stmt->bindValue(1, date("Y-m-d H:i:s", time() - 1));
    $stmt->bindValue(2, (int) $deal, PDO::PARAM_INT);
    $stmt->bindValue(3, (int) $n, PDO::PARAM_INT);   // LIMIT 값은 정수로 바인딩해야 한다
    $stmt->execute();' -- "$DEAL" "$EXPIRE"

# ----- 측정 2: 1,000명이 동시에 끝까지 산다. 앞의 TWO_TABS명은 두 탭에서 동시에 (두 탭 줄을 바로 붙여 같이 출발) -----
for i in $(seq 1 "$MEMBERS"); do
    echo "$i a buy"
    [ "$i" -le "$TWO_TABS" ] && echo "$i b buy"
done > "$WORK/plan2"
START=$(now_ms)
xargs -P "$PARALLEL" -L 1 bash -c 'flow "$@"' _ < "$WORK/plan2" > "$WORK/result2"
ELAPSED2=$(( $(now_ms) - START ))

PAID_SQL="FROM payments y JOIN orders o ON o.id = y.order_id JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?"
APPROVED=$(sql_one "SELECT COUNT(*) ${PAID_SQL} AND y.status = 'approved'" "$EMAIL_LIKE")
FAILED=$(sql_one "SELECT COUNT(*) ${PAID_SQL} AND y.status = 'failed'" "$EMAIL_LIKE")
CANCELS=$(sql_one "SELECT COUNT(*) FROM payment_cancels c JOIN payments y ON y.id = c.payment_id JOIN orders o ON o.id = y.order_id JOIN members m ON m.id = o.member_id WHERE m.email LIKE ?" "$EMAIL_LIKE")
CONSUMED=$(count consumed); ACTIVE2=$(count active); STOCK2=$(stock_now)
MAX_PER=$(sql_one "SELECT COALESCE(MAX(c), 0) FROM (SELECT COUNT(*) c FROM stock_reservations WHERE deal_id = ? AND status = 'consumed' GROUP BY member_id) d" "$DEAL")
MAX_APPROVED=$(sql_one "SELECT COALESCE(MAX(c), 0) FROM (SELECT COUNT(*) c ${PAID_SQL} AND y.status = 'approved' GROUP BY o.member_id) d" "$EMAIL_LIKE")
TWO_TAB_BUYERS=$(sql_one "SELECT COUNT(DISTINCT r.member_id) FROM stock_reservations r JOIN members m ON m.id = r.member_id WHERE r.deal_id = ? AND r.status = 'consumed' AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(m.email, '@', 1), '-', -1) AS UNSIGNED) <= ?" "$DEAL" "$TWO_TABS")

echo
echo "측정 2. 동시 구매 ${MEMBERS}명 + 두 탭 ${TWO_TABS}명 (흐름 $(wc -l < "$WORK/plan2")개): ${ELAPSED2}ms"
tally "$WORK/result2"
echo "  결제 승인 ${APPROVED}건, 결제 실패 ${FAILED}건(그중 망취소 ${CANCELS}건)"
echo "  팔림(consumed) ${CONSUMED}, 잡는 중 ${ACTIVE2}, 남은 재고 ${STOCK2}, 한 회원 최대 승인 ${MAX_APPROVED}건, 두 탭 회원 중 산 사람 ${TWO_TAB_BUYERS}명"
[ "$APPROVED" -le "$DEAL_STOCK" ] || fail "승인이 재고보다 많음: ${APPROVED}"
[ "$APPROVED" -eq "$CONSUMED" ] || fail "승인 수와 팔린 선점 수가 다름: ${APPROVED} / ${CONSUMED}"
[ "$MAX_PER" -le 1 ] && [ "$MAX_APPROVED" -le 1 ] || fail "한 회원이 특가를 2개 이상 삼: 선점 ${MAX_PER}, 승인 ${MAX_APPROVED}"
[ $((STOCK2 + ACTIVE2 + CONSUMED)) -eq "$DEAL_STOCK" ] || fail "재고가 새거나 늘었음: 남은 ${STOCK2} + 잡는 중 ${ACTIVE2} + 팔림 ${CONSUMED} ≠ ${DEAL_STOCK}"

echo
echo "ALL INVARIANTS HELD"
