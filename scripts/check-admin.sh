#!/usr/bin/env bash
#
# 관리자 로그인·권한·계정 관리·주문 조회·상품 등록 끝-끝 검증 (4단계 Task 1, Task 2에서 13~16단계, Task 3에서 17~19단계, Task 5에서 20~22단계, Task 6에서 23~25단계, Task 7에서 26~28단계, Task 8에서 29~30단계, Task 9에서 31~32단계, Task 10에서 33~34단계, 5단계 Task 2에서 35단계 추가)
#
# 무엇을: 실제 HTTP 요청으로 관리자 로그인 흐름과 경계를 확인한다.
#   - 비로그인·고객 쿠키만 있는 요청은 관리자 로그인으로
#   - 관리자 세션 쿠키 bm_admin 속성(Path=/admin, HttpOnly, SameSite=Strict), 로그인하면 세션 번호가 바뀜(세션 고정 방지)
#   - 역할별 메뉴와 403 (viewer → 관리자 계정 화면), 로그아웃 후 옛 쿠키로 못 들어옴, 5번 실패 → 잠김 문구
#   - (Task 2) viewer의 계정 만들기 POST → 403, owner가 만든 계정·끈 계정이 작업 로그에 남음, 꺼진 계정의 열린 세션이 끊김,
#     자기 계정 끄기 → 422
#   - (Task 3) owner 주문 목록·엑셀(진짜 xlsx, 파일 종류·이름·캐시 금지 머리글, 작업 로그), viewer는 이메일 가림·엑셀 403
#     (검증 고객의 주문 1건을 넣고 읽는다, 끝나면 지움)
#   - (Task 5) viewer 상품 등록 POST → 403, owner가 등록한 상품이 레거시 쇼핑몰 상세에 200으로 보이고,
#     숨김으로 바꾸면 상세 404·검색 목록에서 빠짐 (CI4 관리자와 레거시 쇼핑몰이 같은 products 줄을 쓰는지)
#   - (Task 6) 재고 증감: viewer 403, +10, "-3" 동시 10번 → 정확히 3번만 성공(음수 없음), 초과 감소 422
#   - (Task 7) 상품 엑셀 등록(진짜 multipart 업로드): viewer 403, 가짜 xlsx·틀린 줄·2MB 초과 422(0건),
#     맞는 파일 → 미리보기 → 확인 → 등록·로그 1줄·쇼핑몰 상세, 취소 → 0건, 기다리던 파일은 등록·취소 뒤 지워짐
#   - (Task 8) 특가: viewer 403, 만들면 레거시 쇼핑몰 상세에 바로 특가 가격, 겹치는 특가 422, 지금 끝내기 → 바로 정가, 끝난 특가 수정 422
#   - (Task 9) 적립금: viewer 폼 없음·POST 403, 1,000원 지급 → 고객 레거시 /points.php에 "관리자 지급"과 사유,
#     300원 회수를 동시에 10번 → 정확히 3번만 성공(잔액 100원, 음수 없음), 고객 화면에 "관리자 회수"
#   - (Task 10) 리뷰: viewer 폼 없음·POST 403, 숨김 → 레거시 상품 상세·개수·사진에서 빠짐(쇼핑몰 사진 404, 관리자 사진 200·nosniff),
#     다시 보이기 → 돌아옴, 답변 → 상세에 "BuildMate 답변"(태그는 글자로), 사유 없는 숨김 422
# 왜:     phpunit은 MockSession을 써서 실제 세션 쿠키 머리글·nginx 경로 분기를 못 본다. 그건 실제 요청으로만 확인된다.
# 실행:   docker compose exec php bash /var/www/scripts/check-admin.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 실패하면 이유와 응답 일부를 보여 주고 종료 코드 1
# 정리:   이 실행이 만든 임시 관리자 3명·그들의 작업 로그·고객 1명과 그 적립금 원장·검증 주문·리뷰·사진 파일·실패 기록·검증 상품 1개·엑셀 검증 상품 2개·그 상품의 검증 특가를 끝날 때 지운다 (데모·테스트 계정은 건드리지 않음)
#
set -u

BASE="${BASE_URL:-http://nginx}"
RUN="$(date +%s)-$$"
OWNER_EMAIL="check-owner-${RUN}@buildmate.test"
VIEWER_EMAIL="check-viewer-${RUN}@buildmate.test"
STAFF_EMAIL="check-staff-${RUN}@buildmate.test"   # Task 2: owner가 화면에서 만드는 계정
CUSTOMER_EMAIL="check-customer-${RUN}@buildmate.test"
BURST_EMAIL="check-burst-${RUN}@buildmate.test" # 38번: 동시 로그인 확인용 (없는 이메일)
LOCK_EMAIL="check-lock-${RUN}@buildmate.test"   # 없는 관리자 이메일: 잠김 확인용 (진짜 계정을 잠그지 않으려고)
PRODUCT_BRAND='검증브랜드'
PRODUCT_NAME="검증 상품 ${RUN}"   # Task 5: 실행마다 다른 이름 (브랜드+이름 UNIQUE)
IMPORT_NAME="검증 엑셀 ${RUN}"    # Task 7: 엑셀로 등록하는 상품 이름 앞부분 (끝날 때 이것으로 찾아 지운다)
PASSWORD="check-$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')"   # 실행마다 새로 만드는 24자 비밀번호
FAIL_MSG='이메일 또는 비밀번호가 맞지 않습니다.'
REVIEW_PHOTO_DIR='/var/www/legacy/storage/review-photos'   # Task 10: 레거시 REVIEW_PHOTO_DIR과 같은 곳 (검증 사진 1장을 넣었다가 지운다)

JAR="$(mktemp)"
STAFF_JAR="$(mktemp)"   # 두 번째 브라우저 (만든 계정으로 로그인)
HDR="$(mktemp)"
BODY="$(mktemp)"

# DB 값 하나 조회·변경 (다른 검증 스크립트와 같은 방식: 공유 Db 클래스 + 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

# spark는 www-data로 실행한다 (root로 돌리면 writable/ 로그 파일 권한이 꼬인다)
spark() { su -s /bin/sh www-data -c "cd /var/www/app-ci4 && php spark $*"; }

cleanup() {
    rm -f "$JAR" "$STAFF_JAR" "$HDR" "$BODY"
    local email
    for email in "$OWNER_EMAIL" "$VIEWER_EMAIL" "$STAFF_EMAIL" "$LOCK_EMAIL" "$BURST_EMAIL" "$CUSTOMER_EMAIL"; do
        sql_one "DELETE FROM login_attempts WHERE email_hash = SHA2(LOWER(?), 256)" "$email" >/dev/null 2>&1 || true
    done
    # 작업 로그가 관리자를 RESTRICT로 가리키므로 임시 관리자가 남긴·받은 로그를 먼저 지운다 (화면에는 로그 지우기가 없다, 검증용 정리만)
    sql_one "DELETE FROM admin_action_logs
              WHERE admin_id IN (SELECT id FROM admins WHERE email IN (?, ?, ?))
                 OR (target_type = 'admin' AND target_id IN (SELECT id FROM admins WHERE email IN (?, ?, ?)))" \
        "$OWNER_EMAIL" "$VIEWER_EMAIL" "$STAFF_EMAIL" "$OWNER_EMAIL" "$VIEWER_EMAIL" "$STAFF_EMAIL" >/dev/null 2>&1 || true
    # Task 9 검증 고객의 적립금 원장: 임시 관리자(admin_id)와 고객을 RESTRICT로 가리키므로 둘보다 먼저 지운다
    sql_one "DELETE FROM point_entries WHERE member_id IN (SELECT id FROM members WHERE email = ?)" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true
    # Task 10 검증 리뷰: 사진 파일 → 사진 줄 → 리뷰(답변한 임시 관리자를 RESTRICT로 가리킴) → 주문 상품 → 주문 (관리자·상품·고객보다 먼저)
    php -r 'require "/var/www/shared/src/Db.php";
        $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME"));
        $stmt = $pdo->prepare("SELECT p.file_name FROM review_photos p JOIN reviews r ON r.id = p.review_id JOIN members m ON m.id = r.member_id WHERE m.email = ?");
        $stmt->execute([$argv[1]]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $file) { @unlink($argv[2] . "/" . basename($file)); }' -- "$CUSTOMER_EMAIL" "$REVIEW_PHOTO_DIR" >/dev/null 2>&1 || true
    sql_one "DELETE p FROM review_photos p JOIN reviews r ON r.id = p.review_id JOIN members m ON m.id = r.member_id WHERE m.email = ?" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE r FROM reviews r JOIN members m ON m.id = r.member_id WHERE m.email = ?" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE oi FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN members m ON m.id = o.member_id WHERE m.email = ?" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE o FROM orders o JOIN members m ON m.id = o.member_id WHERE m.email = ?" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM admins WHERE email IN (?, ?, ?)" "$OWNER_EMAIL" "$VIEWER_EMAIL" "$STAFF_EMAIL" >/dev/null 2>&1 || true
    # 검증 상품: 그 상품의 작업 로그는 위에서 임시 owner 로그와 함께 지워졌고, 주문·장바구니에 쓰이지 않은 새 상품이라 바로 지울 수 있다
    sql_one "DELETE FROM products WHERE brand = ? AND name = ?" "$PRODUCT_BRAND" "$PRODUCT_NAME" >/dev/null 2>&1 || true
    # Task 8 검증 특가: 상품을 RESTRICT로 가리키므로 상품보다 먼저 지운다 (로그는 위에서 임시 owner 로그와 함께 지워졌다)
    sql_one "DELETE FROM special_deals WHERE product_id IN (SELECT id FROM products WHERE brand = ? AND name LIKE CONCAT(?, '%'))" \
        "$PRODUCT_BRAND" "$IMPORT_NAME" >/dev/null 2>&1 || true
    # Task 7 엑셀로 등록한 검증 상품 (작업 로그는 위에서 임시 owner 로그와 함께 지워졌다)
    sql_one "DELETE FROM products WHERE brand = ? AND name LIKE CONCAT(?, '%')" "$PRODUCT_BRAND" "$IMPORT_NAME" >/dev/null 2>&1 || true
    [ -n "${XDIR:-}" ] && rm -rf "$XDIR"
    sql_one "DELETE FROM members WHERE email = ?" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true   # 로그인 토큰은 CASCADE
    # 5단계 Task 8: 36단계가 바꾼 파워 규칙 여유율을 처음 값으로 (로그는 위에서 임시 owner 로그와 함께 지워졌다)
    [ -n "${RULE_ID:-}" ] && [ -n "${RULE_MARGIN:-}" ] && sql_one "UPDATE compatibility_rules SET params = JSON_SET(params, '$.margin_percent', CAST(? AS UNSIGNED)) WHERE id = ?"         "$RULE_MARGIN" "$RULE_ID" >/dev/null 2>&1 || true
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

# 쿠키 저장 파일을 읽고 쓰며 요청한다(브라우저 역할). 리다이렉트는 따라가지 않는다. 결과: $STATUS, $HDR, $BODY
req() {
    local method=$1 path=$2
    shift 2
    STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" -X "$method" "$@" "${BASE}${path}")
}
location() { sed -n 's/^[Ll]ocation: *//p' "$HDR" | tr -d '\r' | sed 's#^https\?://[^/]*##'; }
# 방금 받은 HTML의 CI4 CSRF 값 (csrf_field: name="csrf_test_name" value="…"). CI4는 POST마다 새 값을 주므로 매번 다시 꺼낸다
csrf() { sed -n 's/.*name="csrf_test_name" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1; }
admin_cookie() { awk '$6 == "bm_admin" { print $7 }' "$JAR"; }
login_as() {   # $1 이메일 → 로그인 화면에서 CSRF를 받아 로그인 POST
    req GET /admin/login
    req POST /admin/login --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "email=$1" --data-urlencode "password=${PASSWORD}"
}

# 준비: 임시 관리자 2명 (비밀번호는 파이프로 넣는다. 옵션으로 받지 않는 명령이라서)
printf '%s\n' "$PASSWORD" | spark admin:create --email "$OWNER_EMAIL" --name "'검증 대표'" --role owner >/dev/null || { echo "owner 만들기 실패"; exit 1; }
printf '%s\n' "$PASSWORD" | spark admin:create --email "$VIEWER_EMAIL" --name "'검증 조회'" --role viewer >/dev/null || { echo "viewer 만들기 실패"; exit 1; }

# 1. 비로그인 → 관리자 로그인 화면으로, 돌아올 주소를 담아서
next; req GET /admin
[ "$STATUS" = 302 ] && [ "$(location)" = "/admin/login?return=%2Fadmin" ] || fail "/admin → /admin/login?return=%2Fadmin 이어야 함 (Location: $(location))"
pass "비로그인 /admin → 관리자 로그인 (return=/admin)"

# 2. 고객 로그인 쿠키(bm_auth)만으로는 못 들어온다 (임시 고객을 만들고 공유 로그인으로 진짜 토큰을 받아서)
next
# 고객 로그인 토큰: Task 9(31~32단계)가 이 고객으로 레거시 /points.php를 다시 연다 (TOKEN은 Task 7이 엑셀 확인 값으로 쓰므로 이름을 나눈다)
CUSTOMER_TOKEN=$(php -r 'require "/var/www/shared/src/Db.php"; require "/var/www/shared/src/LoginThrottle.php"; require "/var/www/shared/src/SharedAuth.php";
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME")); $now = date("Y-m-d H:i:s");
    $pdo->prepare("INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)")
        ->execute([$argv[1], password_hash($argv[2], PASSWORD_DEFAULT), "검증고객", $now, $now]);
    echo (new BuildMate\Shared\SharedAuth($pdo))->attempt($argv[1], $argv[2]);' -- "$CUSTOMER_EMAIL" "$PASSWORD")
[ ${#CUSTOMER_TOKEN} -eq 64 ] || fail "고객 로그인 토큰을 만들지 못함"
STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "bm_auth=${CUSTOMER_TOKEN}" "${BASE}/admin")
[ "$STATUS" = 302 ] && [[ "$(location)" == /admin/login* ]] || fail "고객 쿠키로 /admin이 열림"
pass "고객 쿠키 bm_auth만 있음 → 관리자 로그인으로"

# 3. 로그인 화면 + CSRF 없이 로그인 → 거부
next; req GET /admin/login
[ "$STATUS" = 200 ] && [ -n "$(csrf)" ] || fail "로그인 화면에 CSRF 값이 없음"
req POST /admin/login --data-urlencode "email=${OWNER_EMAIL}" --data-urlencode "password=${PASSWORD}"
[ "$STATUS" = 403 ] || fail "CSRF 없는 로그인은 403이어야 함"
# 1번에서 /admin을 열 때 빈 세션(로그인 안 된)은 이미 생겼다. 확인할 것은 "로그인되지 않았다"
req GET /admin
[ "$STATUS" = 302 ] || fail "CSRF 없는 로그인 뒤 /admin이 열림"
pass "CSRF 없는 로그인 → 403, 로그인 안 됨"

# 4. 틀린 비밀번호 → 422 + 한 가지 문구
next; req GET /admin/login
req POST /admin/login --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "email=${OWNER_EMAIL}" --data-urlencode "password=wrong-password-1"
[ "$STATUS" = 422 ] && grep -qF "$FAIL_MSG" "$BODY" || fail "틀린 비밀번호는 422 + '${FAIL_MSG}'"
pass "틀린 비밀번호 → 422, '${FAIL_MSG}'"

# 5. 세션 고정 방지: 미리 심어 둔 세션 번호로 로그인해도 로그인 뒤 번호가 바뀐다
next
FIXED='fixedsessionid0123456789abcdefgh'
printf '%s\tFALSE\t/admin\tFALSE\t0\tbm_admin\t%s\n' nginx "$FIXED" >> "$JAR"
login_as "$OWNER_EMAIL"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin" ] || fail "owner 로그인은 303 → /admin 이어야 함 (Location: $(location))"
[ -n "$(admin_cookie)" ] && [ "$(admin_cookie)" != "$FIXED" ] || fail "로그인 뒤 세션 번호가 바뀌지 않음"
pass "owner 로그인 → 303 /admin, 심어 둔 세션 번호 대신 새 번호"

# 6. 세션 쿠키 속성
next
COOKIE_LINE=$(grep -i '^set-cookie: bm_admin=' "$HDR" | tail -n 1)
for attr in 'path=/admin' 'httponly' 'samesite=strict'; do
    echo "$COOKIE_LINE" | tr 'A-Z' 'a-z' | grep -qF "$attr" || fail "bm_admin 쿠키에 ${attr}가 없음: ${COOKIE_LINE}"
done
pass "bm_admin 쿠키: Path=/admin, HttpOnly, SameSite=Strict"

# 7. owner 첫 화면: 이름·오늘 할 일·관리자 계정 메뉴
next; req GET /admin
[ "$STATUS" = 200 ] || fail "로그인 뒤 /admin이 200이 아님"
for text in '검증 대표' 'data-count="awaiting-shipment"' 'data-count="low-stock"' 'href="/admin/admins"'; do
    grep -qF "$text" "$BODY" || fail "owner 첫 화면에 '${text}'가 없음"
done
pass "owner 첫 화면: 이름, 오늘 할 일 숫자 2개, 관리자 계정 메뉴"

# 8. 쇼핑몰 화면 요청에는 관리자 쿠키가 실리지 않는다: 쿠키 저장 파일의 경로 칸이 /admin
next
[ "$(awk '$6 == "bm_admin" { print $3 }' "$JAR")" = "/admin" ] || fail "bm_admin 쿠키 경로가 /admin이 아님"
pass "브라우저(curl)가 bm_admin을 /admin 경로에만 보냄"

# 9. owner는 관리자 계정 목록을 본다
next; req GET /admin/admins
[ "$STATUS" = 200 ] && grep -qF "$VIEWER_EMAIL" "$BODY" || fail "owner가 관리자 계정 목록을 못 봄"
pass "owner /admin/admins → 200, 계정 목록"

# 10. 로그아웃 → 로그인 화면, 옛 세션 쿠키로는 못 들어옴
next; OLD_SID=$(admin_cookie)
req POST /admin/logout --data-urlencode "csrf_test_name=$(csrf)"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/login" ] || fail "로그아웃은 303 → /admin/login"
STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "bm_admin=${OLD_SID}" "${BASE}/admin")
[ "$STATUS" = 302 ] || fail "로그아웃 뒤 옛 세션 쿠키로 /admin이 열림"
pass "로그아웃 → 303, 옛 세션 쿠키로 /admin → 로그인으로"

# 11. viewer: '조회 전용' 표시, 메뉴에 관리자 계정 없음, 주소로 직접 열면 403
next; : > "$JAR"
login_as "$VIEWER_EMAIL"
[ "$STATUS" = 303 ] || fail "viewer 로그인 실패"
req GET /admin
grep -qF '조회 전용' "$BODY" && ! grep -qF 'href="/admin/admins"' "$BODY" || fail "viewer 화면에 '조회 전용'이 없거나 관리자 계정 메뉴가 보임"
req GET /admin/admins
[ "$STATUS" = 403 ] && grep -qF '이 화면을 열 권한이 없습니다' "$BODY" || fail "viewer /admin/admins는 403이어야 함"
pass "viewer: 관리자 계정 메뉴 없음, 주소로 열면 403"

# 12. 같은 이메일 5번 실패 → 잠김 문구 (없는 관리자 이메일로: 진짜 계정을 잠그지 않으려고), 기록은 scope=admin
next
for _ in 1 2 3 4 5; do
    req GET /admin/login
    req POST /admin/login --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "email=${LOCK_EMAIL}" --data-urlencode "password=wrong-password-1"
done
[ "$STATUS" = 422 ] && grep -qF '10분' "$BODY" || fail "5번 실패 뒤 잠김 문구가 없음"
[ "$(sql_one "SELECT COUNT(*) FROM login_attempts WHERE scope = 'admin' AND email_hash = SHA2(LOWER(?), 256)" "$LOCK_EMAIL")" = 5 ] || fail "관리자 실패 기록이 scope=admin으로 5줄이 아님"
pass "5번 실패 → 잠김 문구, 기록은 scope=admin"

# ----- Task 2: 계정 관리와 작업 로그 -----

# 13. viewer는 계정을 못 만든다: 403, 계정·로그 그대로
next; : > "$JAR"
login_as "$VIEWER_EMAIL"
req GET /admin
req POST /admin/admins --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "email=${STAFF_EMAIL}" \
    --data-urlencode "name=몰래" --data-urlencode "role=owner" --data-urlencode "password=${PASSWORD}"
[ "$STATUS" = 403 ] || fail "viewer의 계정 만들기 POST는 403이어야 함"
[ "$(sql_one "SELECT COUNT(*) FROM admins WHERE email = ?" "$STAFF_EMAIL")" = 0 ] || fail "viewer POST로 계정이 생김"
pass "viewer 계정 만들기 POST → 403, 계정 안 생김"

# 14. owner가 화면에서 운영자를 만든다 → 303, 작업 로그 1줄(누가 = 검증 대표, 비밀번호 없음)
next; : > "$JAR"
login_as "$OWNER_EMAIL"
OWNER_ID=$(sql_one "SELECT id FROM admins WHERE email = ?" "$OWNER_EMAIL")
req GET /admin/admins
req POST /admin/admins --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "email=${STAFF_EMAIL}" \
    --data-urlencode "name=검증 운영자" --data-urlencode "role=operator" --data-urlencode "password=${PASSWORD}"
STAFF_ID=$(sql_one "SELECT id FROM admins WHERE email = ?" "$STAFF_EMAIL")
[ "$STATUS" = 303 ] && [ -n "$STAFF_ID" ] && [ "$(location)" = "/admin/admins?created=${STAFF_ID}" ] || fail "owner 계정 만들기는 303 → ?created= 이어야 함 (Location: $(location))"
[ "$(sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE admin_id = ? AND action = 'admin.create' AND target_id = ?" "$OWNER_ID" "$STAFF_ID")" = 1 ] || fail "만들기 작업 로그가 1줄이 아님"
[ "$(sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE target_id = ? AND (after_data LIKE ? OR after_data LIKE '%\$2y\$%')" "$STAFF_ID" "%${PASSWORD}%")" = 0 ] || fail "작업 로그에 비밀번호가 들어감"
pass "owner 화면에서 계정 만들기 → 303, 작업 로그 1줄(비밀번호 없음)"

# 15. 만든 계정으로 다른 브라우저에서 로그인 → owner가 끄면 그 세션은 다음 요청에서 로그인 화면으로
next; OWNER_JAR="$JAR"; JAR="$STAFF_JAR"
login_as "$STAFF_EMAIL"
[ "$STATUS" = 303 ] || fail "새 운영자 로그인 실패"
req GET /admin
[ "$STATUS" = 200 ] || fail "새 운영자 /admin이 200이 아님"
JAR="$OWNER_JAR"
req GET "/admin/admins/${STAFF_ID}"
req POST "/admin/admins/${STAFF_ID}" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "role=viewer"   # 사용 중 상자 안 보냄 = 끄기
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/admins?updated=${STAFF_ID}" ] || fail "owner 계정 수정은 303 → ?updated= 이어야 함"
JAR="$STAFF_JAR"
req GET /admin
[ "$STATUS" = 302 ] && [[ "$(location)" == /admin/login* ]] || fail "꺼진 계정의 세션으로 /admin이 열림"
JAR="$OWNER_JAR"
pass "owner가 끈 계정: 열려 있던 세션이 다음 요청에서 로그인 화면으로"

# 16. 작업 로그 화면에 수정 내용이 사람 말로 보이고, 자기 계정 끄기는 422
next; req GET /admin/logs
[ "$STATUS" = 200 ] || fail "owner /admin/logs가 200이 아님"
for text in '계정 만들기' '계정 수정' '역할: 운영자 → 조회 전용' '상태: 사용 중 → 꺼짐' '검증 운영자'; do
    grep -qF "$text" "$BODY" || fail "작업 로그 화면에 '${text}'가 없음"
done
req GET "/admin/admins/${OWNER_ID}"
req POST "/admin/admins/${OWNER_ID}" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "role=owner"
[ "$STATUS" = 422 ] && grep -qF '자기 계정' "$BODY" || fail "자기 계정 끄기는 422 + '자기 계정'이어야 함"
[ "$(sql_one "SELECT is_active FROM admins WHERE id = ?" "$OWNER_ID")" = 1 ] || fail "자기 계정 끄기가 실제로 적용됨"
pass "작업 로그: '역할: 운영자 → 조회 전용', '상태: 사용 중 → 꺼짐' / 자기 계정 끄기 → 422"

# ----- Task 3: 주문 조회와 엑셀 -----
# 검증 고객의 결제완료 주문 1건을 DB에 직접 넣고 읽는다 (끝날 때 cleanup이 이 고객 주문을 지움).
# 예전에는 개발 DB에 이미 있는 주문을 읽었는데, 빈 DB(GitHub Actions, 7단계 Task 4)에서는 주문이 없어 실패했다
SINCE=$(date -d '-1 year' +%Y-%m-%d)
php -r 'require "/var/www/shared/src/Db.php";
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME")); $now = date("Y-m-d H:i:s");
    $member = $pdo->prepare("SELECT id FROM members WHERE email = ?"); $member->execute([$argv[1]]);
    $productId = $pdo->query("SELECT MIN(id) FROM products")->fetchColumn();
    $pdo->prepare("INSERT INTO orders (order_no, member_id, order_key, items_total, points_used, paid_total, receiver_name, receiver_phone, address, created_at, updated_at)
                   VALUES (?, ?, ?, 10000, 0, 10000, ?, ?, ?, ?, ?)")
        ->execute(["CHK" . bin2hex(random_bytes(6)), $member->fetchColumn(), bin2hex(random_bytes(32)), "검증고객", "010-0000-0000", "시뮬레이션", $now, $now]);
    $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total, points_used, paid_amount, status, created_at, updated_at)
                   VALUES (?, ?, ?, 10000, 1, 10000, 0, 10000, ?, ?, ?)")
        ->execute([$pdo->lastInsertId(), $productId, "검증 상품", "paid", $now, $now]);' -- "$CUSTOMER_EMAIL" \
    || { STEP=17; fail "검증 주문을 넣지 못함"; }
ORDER_EMAIL=$CUSTOMER_EMAIL

# 17. owner 목록: 회원 이메일이 그대로 보이고 엑셀 링크가 있다
next; req GET "/admin/orders?from=${SINCE}"
[ "$STATUS" = 200 ] || fail "owner /admin/orders가 200이 아님"
grep -qF "$ORDER_EMAIL" "$BODY" && grep -qF '/admin/orders/export?' "$BODY" || fail "owner 목록에 회원 이메일 또는 엑셀 링크가 없음"
pass "owner 주문 목록: 이메일 그대로, 엑셀 링크 있음"

# 18. owner 엑셀: 진짜 xlsx(zip은 'PK'로 시작), 파일 종류·이름·캐시 금지 머리글, 작업 로그 1줄
next; BEFORE=$(sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE admin_id = ? AND action = 'order.export'" "$OWNER_ID")
req GET "/admin/orders/export?from=${SINCE}"
[ "$STATUS" = 200 ] && [ "$(head -c 2 "$BODY")" = PK ] || fail "엑셀 응답이 200 + xlsx(zip)가 아님"
grep -qi '^Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' "$HDR" || fail "Content-Type이 xlsx가 아님"
grep -qi '^Content-Disposition: attachment; filename="orders-.*\.xlsx"' "$HDR" || fail "내려받을 파일 이름이 orders-….xlsx가 아님"
grep -qi '^Cache-Control:.*no-store' "$HDR" || fail "개인정보 파일인데 캐시 금지(no-store)가 없음"
[ "$(sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE admin_id = ? AND action = 'order.export'" "$OWNER_ID")" = $((BEFORE + 1)) ] || fail "엑셀 작업 로그가 1줄 늘지 않음"
pass "owner 엑셀: xlsx(PK), Content-Type·파일 이름·no-store, 작업 로그 1줄"

# 19. viewer: 목록에서 이메일이 가려지고 엑셀 링크가 없으며, 주소로 열어도 403
next; : > "$JAR"
login_as "$VIEWER_EMAIL"
req GET "/admin/orders?from=${SINCE}"
[ "$STATUS" = 200 ] || fail "viewer /admin/orders가 200이 아님"
grep -qF "$ORDER_EMAIL" "$BODY" && fail "viewer 목록에 회원 이메일이 그대로 보임"
grep -qF "${ORDER_EMAIL:0:1}***@" "$BODY" || fail "viewer 목록에 가린 이메일(첫 글자***@)이 없음"
grep -qF '/admin/orders/export' "$BODY" && fail "viewer 목록에 엑셀 링크가 있음"
req GET "/admin/orders/export?from=${SINCE}"
[ "$STATUS" = 403 ] || fail "viewer 엑셀 주소는 403이어야 함"
pass "viewer: 이메일 가림, 엑셀 링크 없음, 엑셀 주소 403"

# ----- Task 5: 상품 등록·수정 -----
CATEGORY_ID=$(sql_one "SELECT id FROM categories ORDER BY id LIMIT 1")
post_product() {   # $1 경로, $2 판매 상태, $3 정가(없으면 12345) → 등록·수정 폼 POST (CSRF는 방금 받은 화면에서)
    req POST "$1" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "category_id=${CATEGORY_ID}" \
        --data-urlencode "brand=${PRODUCT_BRAND}" --data-urlencode "name=${PRODUCT_NAME}" --data-urlencode "price=${3:-12345}" \
        --data-urlencode "status=$2" --data-urlencode "description=검증 스크립트가 만든 시뮬레이션 상품"
}

# 20. viewer(19단계에서 로그인한 그대로)는 상품을 못 등록한다: 등록 링크 없음, POST 403, 상품 안 생김
next; req GET /admin/products
[ "$STATUS" = 200 ] && ! grep -qF 'href="/admin/products/new"' "$BODY" || fail "viewer 상품 목록이 200이 아니거나 등록 링크가 보임"
post_product /admin/products on_sale
[ "$STATUS" = 403 ] || fail "viewer 상품 등록 POST는 403이어야 함"
[ "$(sql_one "SELECT COUNT(*) FROM products WHERE brand = ? AND name = ?" "$PRODUCT_BRAND" "$PRODUCT_NAME")" = 0 ] || fail "viewer POST로 상품이 생김"
pass "viewer: 등록 링크 없음, 상품 등록 POST → 403"

# 21. owner가 등록 → 303 수정 화면, 재고 0, 작업 로그 1줄, 레거시 쇼핑몰 상세가 200
next; : > "$JAR"
login_as "$OWNER_EMAIL"
req GET /admin/products/new
post_product /admin/products on_sale
PRODUCT_ID=$(sql_one "SELECT id FROM products WHERE brand = ? AND name = ?" "$PRODUCT_BRAND" "$PRODUCT_NAME")
[ "$STATUS" = 303 ] && [ -n "$PRODUCT_ID" ] && [ "$(location)" = "/admin/products/${PRODUCT_ID}" ] || fail "상품 등록은 303 → /admin/products/번호 이어야 함 (Location: $(location))"
[ "$(sql_one "SELECT stock FROM products WHERE id = ?" "$PRODUCT_ID")" = 0 ] || fail "새 상품 재고가 0이 아님"
[ "$(sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE admin_id = ? AND action = 'product.create' AND target_id = ?" "$OWNER_ID" "$PRODUCT_ID")" = 1 ] || fail "상품 등록 작업 로그가 1줄이 아님"
req GET "/products/${PRODUCT_ID}"
[ "$STATUS" = 200 ] && grep -qF "$PRODUCT_NAME" "$BODY" || fail "등록한 상품이 쇼핑몰 상세에 안 보임"
req GET /products -G --data-urlencode "q=${PRODUCT_NAME}"
[ "$STATUS" = 200 ] && grep -qF "href=\"/products/${PRODUCT_ID}\"" "$BODY" || fail "등록한 상품이 쇼핑몰 검색 목록에 안 보임"
pass "owner 상품 등록 → 303, 재고 0, 작업 로그 1줄, 쇼핑몰 상세 200·검색 목록에 보임"

# 22. 숨김으로 바꾸면 쇼핑몰 상세 404·검색 목록에서 빠지고, 작업 로그에 '상태: 판매중 → 숨김'
next; req GET "/admin/products/${PRODUCT_ID}"
post_product "/admin/products/${PRODUCT_ID}" hidden
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/products/${PRODUCT_ID}" ] || fail "상품 저장은 303 → 같은 상품 화면이어야 함"
req GET "/products/${PRODUCT_ID}"
[ "$STATUS" = 404 ] || fail "숨긴 상품의 쇼핑몰 상세가 404가 아님"
req GET /products -G --data-urlencode "q=${PRODUCT_NAME}"
# 검색 결과 화면은 검색어를 되풀이해 보여 주므로 이름이 아니라 그 상품으로 가는 링크가 없는지 본다
[ "$STATUS" = 200 ] && ! grep -qF "href=\"/products/${PRODUCT_ID}\"" "$BODY" || fail "숨긴 상품이 쇼핑몰 검색 목록에 보임"
req GET "/admin/logs?action=product.update"
grep -qF '상태: 판매중 → 숨김' "$BODY" && grep -qF "${PRODUCT_BRAND} ${PRODUCT_NAME}" "$BODY" || fail "작업 로그에 '상태: 판매중 → 숨김'과 상품 이름이 없음"
pass "숨김 → 쇼핑몰 상세 404, 검색 목록에서 빠짐, 작업 로그 '상태: 판매중 → 숨김'"

# ----- Task 6: 재고 증감 (22단계에서 숨긴 검증 상품, 재고 0) -----
stock_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = 'product.stock' AND target_id = ?" "$PRODUCT_ID"; }
stock_of() { sql_one "SELECT stock FROM products WHERE id = ?" "$PRODUCT_ID"; }

# 23. viewer는 재고 폼이 없고 POST는 403 / owner가 +10 → 303, 재고 10, 로그 1줄
next; : > "$JAR"
login_as "$VIEWER_EMAIL"
req GET "/admin/products/${PRODUCT_ID}"
[ "$STATUS" = 200 ] && ! grep -qF "/admin/products/${PRODUCT_ID}/stock" "$BODY" || fail "viewer 상품 화면에 재고 폼이 보임"
req POST "/admin/products/${PRODUCT_ID}/stock" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "delta=+10" --data-urlencode "reason=몰래"
[ "$STATUS" = 403 ] && [ "$(stock_of)" = 0 ] || fail "viewer 재고 POST는 403이고 재고 그대로여야 함 (${STATUS}, 재고 $(stock_of))"
: > "$JAR"
login_as "$OWNER_EMAIL"
req GET "/admin/products/${PRODUCT_ID}"
req POST "/admin/products/${PRODUCT_ID}/stock" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "delta=+10" --data-urlencode "reason=검증 입고"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/products/${PRODUCT_ID}" ] || fail "재고 +10은 303 → 같은 상품 화면이어야 함"
[ "$(stock_of)" = 10 ] && [ "$(stock_logs)" = 1 ] || fail "재고 +10 뒤 재고 10·로그 1줄이어야 함 (재고 $(stock_of), 로그 $(stock_logs))"
pass "viewer 재고 폼 없음·POST 403 / owner +10 → 303, 재고 10, 작업 로그 1줄"

# 24. "-3"을 동시에 10번: 재고 10에서 정확히 3번만 성공(303), 나머지 7번은 거부(422), 최종 1개, 로그 3줄 더, 음수 없음
#     (조건부 UPDATE "stock >= 3"을 DB가 하나씩 판단한다.)
#     요청마다 따로 로그인한 세션을 쓴다: 한 세션이면 CI4 파일 세션의 잠금 때문에 요청이 차례로 처리되어 DB 동시성을 확인하지 못한다
next; OWNER_JAR="$JAR"; PAR="$(mktemp -d)"
for i in $(seq 1 10); do
    JAR="${PAR}/jar${i}"; : > "$JAR"
    login_as "$OWNER_EMAIL"
    req GET "/admin/products/${PRODUCT_ID}"
    echo "$(csrf)" > "${PAR}/token${i}"
done
JAR="$OWNER_JAR"
for i in $(seq 1 10); do
    curl -s -o /dev/null -w '%{http_code}\n' -b "${PAR}/jar${i}" -X POST --data-urlencode "csrf_test_name=$(cat "${PAR}/token${i}")" \
        --data-urlencode "delta=-3" --data-urlencode "reason=검증 동시 감소" "${BASE}/admin/products/${PRODUCT_ID}/stock" > "${PAR}/code${i}" &
done
wait
CODES=$(cat "${PAR}"/code* | sort | uniq -c | awk '{ print $2 "x" $1 }' | tr '\n' ' ')
rm -rf "$PAR"
[ "$CODES" = "303x3 422x7 " ] || fail "동시 10번 중 303 3번·422 7번이어야 함: ${CODES}"
[ "$(stock_of)" = 1 ] && [ "$(stock_logs)" = 4 ] || fail "동시 감소 뒤 재고 1·로그 4줄이어야 함 (재고 $(stock_of), 로그 $(stock_logs))"
pass "\"-3\" 동시 10번 → 3번 성공·7번 거부, 재고 10 → 1, 로그 3줄"

# 25. 남은 1개에서 -2 → 422 + 지금 재고를 알려 주는 이유, 재고·로그 그대로
next; req GET "/admin/products/${PRODUCT_ID}"
req POST "/admin/products/${PRODUCT_ID}/stock" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "delta=-2" --data-urlencode "reason=검증 초과 감소"
[ "$STATUS" = 422 ] && grep -qF '지금 재고(1개)보다 많이 뺄 수 없습니다' "$BODY" || fail "초과 감소는 422 + '지금 재고(1개)…'여야 함 (${STATUS})"
[ "$(stock_of)" = 1 ] && [ "$(stock_logs)" = 4 ] || fail "거부된 감소가 재고나 로그를 바꿈"
pass "재고 1개에서 -2 → 422 '지금 재고(1개)보다 많이 뺄 수 없습니다', 재고·로그 그대로"

# ----- Task 7: 상품 엑셀 일괄 등록 (실제 파일 업로드: phpunit은 is_uploaded_file 때문에 흉내 낼 수 없는 부분) -----
XDIR="$(mktemp -d)"
IMPORT_DIR=/var/www/app-ci4/writable/uploads/product-imports
SLUG=$(sql_one "SELECT slug FROM categories ORDER BY sort_order, id LIMIT 1")
# xlsx 만들기: $1 파일, 나머지 = 줄마다 "칸|칸|…" (첫 줄은 양식 칸 이름을 자동으로). 앱의 XlsxWriter를 그대로 쓴다
make_xlsx() {
    php -r 'require "/var/www/app-ci4/vendor/autoload.php"; require "/var/www/app-ci4/app/Services/Spreadsheet/XlsxWriter.php";
        $w = new App\Services\Spreadsheet\XlsxWriter($argv[1]);
        $w->addRow(["카테고리 코드", "상품명", "브랜드", "가격", "재고", "판매 상태", "설명"]);
        foreach (array_slice($argv, 2) as $line) { $w->addRow(explode("|", $line)); }
        $w->close();' -- "$@"
}
upload() {   # $1 파일, $2 보낼 이름 → 업로드 화면의 CSRF로 POST (multipart)
    req GET /admin/products/import
    req POST /admin/products/import --form-string "csrf_test_name=$(csrf)" \
        -F "file=@$1;filename=$2;type=application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
}
imported() { sql_one "SELECT COUNT(*) FROM products WHERE brand = ? AND name LIKE CONCAT(?, '%')" "$PRODUCT_BRAND" "$IMPORT_NAME"; }
import_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = 'product.import' AND admin_id = ?" "$OWNER_ID"; }
pending_files() { find "$IMPORT_DIR" -name '*.xlsx' 2>/dev/null | wc -l; }

# 26. viewer: 링크 없음·업로드 403 / owner: 확장자만 바꾼 글자 파일 → 422, 틀린 줄 하나 → 422 + 줄·칸 표, 0건
next; make_xlsx "${XDIR}/bad.xlsx" "${SLUG}|${IMPORT_NAME} 1|${PRODUCT_BRAND}|129000|3|판매중|" "${SLUG}|${IMPORT_NAME} 2|${PRODUCT_BRAND}|1,000|3|판매중|"
printf '카테고리 코드,상품명\n%s,몰래\n' "$SLUG" > "${XDIR}/fake.xlsx"
: > "$JAR"; login_as "$VIEWER_EMAIL"
req GET /admin/products
! grep -qF 'href="/admin/products/import"' "$BODY" || fail "viewer 상품 목록에 '엑셀로 등록' 링크가 보임"
req POST /admin/products/import --form-string "csrf_test_name=$(csrf)" -F "file=@${XDIR}/bad.xlsx;filename=bad.xlsx"
[ "$STATUS" = 403 ] || fail "viewer 엑셀 업로드는 403이어야 함 (${STATUS})"
: > "$JAR"; login_as "$OWNER_EMAIL"
upload "${XDIR}/fake.xlsx" fake.xlsx
[ "$STATUS" = 422 ] && grep -qF 'xlsx 파일만 올릴 수 있습니다' "$BODY" || fail "글자 파일은 422 + 'xlsx 파일만'이어야 함 (${STATUS})"
upload "${XDIR}/bad.xlsx" bad.xlsx
[ "$STATUS" = 422 ] && grep -qF '고칠 곳이 1곳 있습니다' "$BODY" && grep -qF '<td class="row-no">3</td>' "$BODY" && grep -qF '쉼표 없이' "$BODY" \
    || fail "틀린 줄 하나는 422 + '고칠 곳이 1곳' + 3번째 줄·가격 이유여야 함 (${STATUS})"
[ "$(imported)" = 0 ] && [ "$(import_logs)" = 0 ] || fail "거부된 파일로 상품이나 로그가 생김"
pass "viewer 링크 없음·업로드 403 / 가짜 xlsx 422 / 틀린 줄 1개 → 422 + 줄 3·가격 이유, 0건"

# 27. 맞는 2줄 → 200 미리보기 → 확인 → 303 상품 목록, 2개 등록·로그 1줄·쇼핑몰 상세 200, 기다리던 파일은 지워짐
next; make_xlsx "${XDIR}/good.xlsx" "${SLUG}|${IMPORT_NAME} 1|${PRODUCT_BRAND}|129000|3|판매중|검증 스크립트가 만든 시뮬레이션 상품" \
    "${SLUG}|${IMPORT_NAME} 2|${PRODUCT_BRAND}|59000|0|숨김|"
upload "${XDIR}/good.xlsx" '검증 신상품.xlsx'
[ "$STATUS" = 200 ] && grep -qF '2개 상품을 등록합니다' "$BODY" && [ "$(imported)" = 0 ] || fail "맞는 파일은 200 미리보기('2개 상품을 등록합니다')이고 아직 0건이어야 함 (${STATUS})"
[ "$(pending_files)" -ge 1 ] || fail "미리보기 동안 기다리는 파일이 업로드 폴더에 없음"
TOKEN=$(sed -n 's/.*name="token" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1)
BEFORE_PENDING=$(pending_files)
req POST /admin/products/import/confirm --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "token=${TOKEN}"
[ "$STATUS" = 303 ] && [ "$(location)" = /admin/products ] || fail "확인은 303 → /admin/products여야 함 (${STATUS}, $(location))"
[ "$(imported)" = 2 ] && [ "$(import_logs)" = 1 ] || fail "확인 뒤 2개 등록·로그 1줄이어야 함 (상품 $(imported), 로그 $(import_logs))"
[ "$(pending_files)" -lt "$BEFORE_PENDING" ] || fail "등록 뒤 기다리던 파일이 지워지지 않음"
FIRST_ID=$(sql_one "SELECT id FROM products WHERE brand = ? AND name = ?" "$PRODUCT_BRAND" "${IMPORT_NAME} 1")
req GET "/products/${FIRST_ID}"
[ "$STATUS" = 200 ] || fail "엑셀로 등록한 판매중 상품의 쇼핑몰 상세가 200이 아님 (${STATUS})"
req GET /admin/products
grep -qF '2개 상품을 등록했습니다 (검증 신상품.xlsx)' "$BODY" || fail "상품 목록에 등록 결과 안내가 없음"
pass "맞는 2줄 → 미리보기 → 확인 303, 2개 등록·로그 1줄·쇼핑몰 상세 200, 기다리던 파일 삭제"

# 28. 2MB 넘는 파일 → 422 / 다시 올려 미리보기 뒤 취소 → 303 업로드 화면, 0건 더, 기다리던 파일 삭제
next; head -c $((2 * 1024 * 1024 + 1)) /dev/zero > "${XDIR}/big.xlsx"
upload "${XDIR}/big.xlsx" big.xlsx
[ "$STATUS" = 422 ] && grep -qF '2MB보다 큽니다' "$BODY" || fail "2MB 넘는 파일은 422 + '2MB보다 큽니다'여야 함 (${STATUS})"
make_xlsx "${XDIR}/cancel.xlsx" "${SLUG}|${IMPORT_NAME} 3|${PRODUCT_BRAND}|1000|1|판매중|"
upload "${XDIR}/cancel.xlsx" cancel.xlsx
TOKEN=$(sed -n 's/.*name="token" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1)
BEFORE_PENDING=$(pending_files)
req POST /admin/products/import/confirm --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "token=${TOKEN}" --data-urlencode "cancel=1"
[ "$STATUS" = 303 ] && [ "$(location)" = /admin/products/import ] || fail "취소는 303 → 업로드 화면이어야 함 (${STATUS})"
[ "$(imported)" = 2 ] && [ "$(pending_files)" -lt "$BEFORE_PENDING" ] || fail "취소 뒤 상품이 늘었거나 파일이 남음 (상품 $(imported))"
rm -rf "$XDIR"
pass "2MB 넘는 파일 422 / 미리보기 뒤 취소 → 303, 0건 더, 기다리던 파일 삭제"

# ----- Task 8: 특가 관리 (27단계에서 엑셀로 등록한 판매중 상품 FIRST_ID, 정가 129,000원에 건다) -----
# 시각은 PHP(Asia/Seoul)로 만든다: 컨테이너 셸의 date는 UTC일 수 있다
in_an_hour() { php -r 'date_default_timezone_set("Asia/Seoul"); echo date("Y-m-d\TH:i", time() + 3600);'; }
deal_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = ? AND admin_id = ?" "$1" "$OWNER_ID"; }

# 29. viewer 만들기 화면 403 / owner가 시작 칸을 비워 만들면 → 303 특가 화면, 로그 1줄, 쇼핑몰 상세에 특가 가격 / 겹치는 특가 422
next; : > "$JAR"; login_as "$VIEWER_EMAIL"
req GET "/admin/deals/new?product=${FIRST_ID}"
[ "$STATUS" = 403 ] || fail "viewer 특가 만들기 화면은 403이어야 함 (${STATUS})"
: > "$JAR"; login_as "$OWNER_EMAIL"
req GET "/admin/deals/new?product=${FIRST_ID}"
req POST /admin/deals --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "product_id=${FIRST_ID}" \
    --data-urlencode "deal_price=99000" --data-urlencode "starts_at=" --data-urlencode "ends_at=$(in_an_hour)"
DEAL_ID=$(sql_one "SELECT id FROM special_deals WHERE product_id = ?" "$FIRST_ID")
[ "$STATUS" = 303 ] && [ -n "$DEAL_ID" ] && [ "$(location)" = "/admin/deals/${DEAL_ID}" ] || fail "특가 만들기는 303 → /admin/deals/번호여야 함 (${STATUS}, $(location))"
[ "$(deal_logs deal.create)" = 1 ] || fail "특가 만들기 작업 로그가 1줄이 아님"
req GET "/products/${FIRST_ID}"
[ "$STATUS" = 200 ] && grep -qF '99,000' "$BODY" || fail "쇼핑몰 상세에 특가 가격 99,000원이 안 보임 (${STATUS})"
req GET "/admin/deals/new?product=${FIRST_ID}"
req POST /admin/deals --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "product_id=${FIRST_ID}" \
    --data-urlencode "deal_price=89000" --data-urlencode "starts_at=" --data-urlencode "ends_at=$(in_an_hour)"
[ "$STATUS" = 422 ] && grep -qF '기간이 겹치는 특가' "$BODY" || fail "겹치는 특가는 422 + '기간이 겹치는 특가'여야 함 (${STATUS})"
[ "$(sql_one "SELECT COUNT(*) FROM special_deals WHERE product_id = ?" "$FIRST_ID")" = 1 ] || fail "겹치는 특가가 저장됨"
pass "viewer 403 / 시작 빈칸 → 지금 시작, 303·로그 1줄·쇼핑몰 99,000원 / 겹치는 특가 422"

# 30. 지금 끝내기 → 303, 쇼핑몰 상세는 바로 정가(129,000원), 끝난 특가 수정 → 422, 로그 1줄
next; req GET "/admin/deals/${DEAL_ID}"
grep -qF '지금 끝내기' "$BODY" || fail "진행 중 특가 화면에 '지금 끝내기'가 없음"
req POST "/admin/deals/${DEAL_ID}/end" --data-urlencode "csrf_test_name=$(csrf)"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/deals/${DEAL_ID}" ] || fail "지금 끝내기는 303 → 같은 특가 화면이어야 함 (${STATUS})"
req GET "/products/${FIRST_ID}"
# 구매 상자(가격 변동 구역 위)만 본다: 8단계부터 가격 변동 구역에는 지난 특가 가격(99,000원)이 이력으로 남는 것이 맞다
BUY_AREA=$(sed '/class="price-history"/,$d' "$BODY")
[ "$STATUS" = 200 ] && grep -qF '129,000' <<< "$BUY_AREA" && ! grep -qF '99,000' <<< "$BUY_AREA" || fail "끝낸 뒤 쇼핑몰 상세가 정가 129,000원이 아님"
req GET "/admin/deals/${DEAL_ID}"
req POST "/admin/deals/${DEAL_ID}" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "ends_at=$(in_an_hour)"
[ "$STATUS" = 422 ] && grep -qF '끝난 특가는 바꿀 수 없습니다' "$BODY" || fail "끝난 특가 수정은 422여야 함 (${STATUS})"
[ "$(deal_logs deal.end)" = 1 ] && [ "$(deal_logs deal.update)" = 0 ] || fail "끝내기 로그 1줄·수정 로그 0줄이어야 함"
pass "지금 끝내기 303 → 쇼핑몰 바로 정가 129,000원, 끝난 특가 수정 422, 로그 1줄"

# ----- Task 9: 회원·적립금 (2단계에서 만든 검증 고객, 그 고객의 로그인 토큰 CUSTOMER_TOKEN으로 레거시 /points.php도 본다) -----
CUSTOMER_ID=$(sql_one "SELECT id FROM members WHERE email = ?" "$CUSTOMER_EMAIL")
balance_of() { sql_one "SELECT COALESCE(SUM(remaining), 0) FROM point_entries WHERE member_id = ? AND type = 'earn'" "$CUSTOMER_ID"; }   # 방금 준 1년짜리라 만료 조건은 생략
point_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = ? AND target_id = ?" "$1" "$CUSTOMER_ID"; }
customer_points() { STATUS=$(curl -s -o "$BODY" -w '%{http_code}' -b "bm_auth=${CUSTOMER_TOKEN}" "${BASE}/points.php"); }

# 31. viewer: 회원 화면에 지급 폼 없음·POST 403 / owner가 1,000원 지급 → 303, 잔액 1,000, 로그 1줄, 고객 적립금 내역에 "관리자 지급"과 사유
next; : > "$JAR"; login_as "$VIEWER_EMAIL"
req GET "/admin/members/${CUSTOMER_ID}"
[ "$STATUS" = 200 ] && ! grep -qF '/points/grant' "$BODY" || fail "viewer 회원 화면에 지급 폼이 보임 (${STATUS})"
req POST "/admin/members/${CUSTOMER_ID}/points/grant" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "amount=1000" --data-urlencode "reason=몰래"
[ "$STATUS" = 403 ] && [ "$(balance_of)" = 0 ] || fail "viewer 지급 POST는 403이고 잔액 그대로여야 함 (${STATUS}, 잔액 $(balance_of))"
: > "$JAR"; login_as "$OWNER_EMAIL"
req GET "/admin/members/${CUSTOMER_ID}"
req POST "/admin/members/${CUSTOMER_ID}/points/grant" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "amount=1000" --data-urlencode "reason=검증 배송 지연 보상"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/members/${CUSTOMER_ID}" ] || fail "지급은 303 → 같은 회원 화면이어야 함 (${STATUS})"
[ "$(balance_of)" = 1000 ] && [ "$(point_logs point.grant)" = 1 ] || fail "지급 뒤 잔액 1000·로그 1줄이어야 함 (잔액 $(balance_of), 로그 $(point_logs point.grant))"
customer_points
[ "$STATUS" = 200 ] && grep -qF '관리자 지급' "$BODY" && grep -qF '검증 배송 지연 보상' "$BODY" || fail "고객 /points.php에 '관리자 지급'과 사유가 안 보임 (${STATUS})"
pass "viewer 폼 없음·POST 403 / 1,000원 지급 303·로그 1줄 → 고객 적립금 내역에 '관리자 지급'과 사유"

# 32. 300원 회수를 동시에 10번: 잔액 1,000에서 정확히 3번만 성공(303), 7번 거부(422), 잔액 100, 회수 줄·로그 3줄, 고객 화면에 "관리자 회수"
#     (회수는 고객 결제 사용과 같은 FOR UPDATE 잠금을 거친다. 세션 잠금을 피하려고 24단계처럼 요청마다 따로 로그인)
next; OWNER_JAR="$JAR"; PAR="$(mktemp -d)"
for i in $(seq 1 10); do
    JAR="${PAR}/jar${i}"; : > "$JAR"
    login_as "$OWNER_EMAIL"
    req GET "/admin/members/${CUSTOMER_ID}"
    echo "$(csrf)" > "${PAR}/token${i}"
done
JAR="$OWNER_JAR"
for i in $(seq 1 10); do
    curl -s -o /dev/null -w '%{http_code}\n' -b "${PAR}/jar${i}" -X POST --data-urlencode "csrf_test_name=$(cat "${PAR}/token${i}")" \
        --data-urlencode "amount=300" --data-urlencode "reason=검증 동시 회수" "${BASE}/admin/members/${CUSTOMER_ID}/points/revoke" > "${PAR}/code${i}" &
done
wait
CODES=$(cat "${PAR}"/code* | sort | uniq -c | awk '{ print $2 "x" $1 }' | tr '\n' ' ')
rm -rf "$PAR"
[ "$CODES" = "303x3 422x7 " ] || fail "동시 회수 10번 중 303 3번·422 7번이어야 함: ${CODES}"
REVOKES=$(sql_one "SELECT COUNT(*) FROM point_entries WHERE member_id = ? AND type = 'revoke'" "$CUSTOMER_ID")
[ "$(balance_of)" = 100 ] && [ "$REVOKES" = 3 ] && [ "$(point_logs point.revoke)" = 3 ] \
    || fail "동시 회수 뒤 잔액 100·회수 줄 3·로그 3줄이어야 함 (잔액 $(balance_of), 회수 ${REVOKES}, 로그 $(point_logs point.revoke))"
customer_points
grep -qF '관리자 회수' "$BODY" || fail "고객 /points.php에 '관리자 회수'가 안 보임"
pass "300원 회수 동시 10번 → 3번 성공·7번 거부, 잔액 1,000 → 100, 고객 화면에 '관리자 회수'"

# ----- Task 10: 리뷰 (검증 고객이 Task 7 검증 상품(FIRST_ID)을 산 것으로 주문·주문 상품·리뷰·사진 1장을 DB에 직접 넣는다) -----
# 리뷰 쓰기 화면 자체는 check-checkout.sh가 본다. 여기서는 관리자 숨김·답변이 쇼핑몰 상세·사진 주소에 바로 반영되는지만.
REVIEW_TEXT="검증 리뷰 ${RUN}"
read -r REVIEW_ID PHOTO_ID < <(php -r 'require "/var/www/shared/src/Db.php";
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME")); $now = date("Y-m-d H:i:s");
    [, $memberId, $productId, $text, $dir] = $argv;
    $pdo->prepare("INSERT INTO orders (order_no, member_id, order_key, items_total, points_used, paid_total, receiver_name, receiver_phone, address, created_at, updated_at)
                   VALUES (?, ?, ?, 129000, 0, 129000, ?, ?, ?, ?, ?)")
        ->execute(["CHK" . bin2hex(random_bytes(6)), $memberId, bin2hex(random_bytes(32)), "검증고객", "010-0000-0000", "시뮬레이션", $now, $now]);
    $pdo->prepare("INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, line_total, points_used, paid_amount, status, created_at, updated_at)
                   VALUES (?, ?, ?, 129000, 1, 129000, 0, 129000, ?, ?, ?)")
        ->execute([$pdo->lastInsertId(), $productId, "검증 상품", "confirmed", $now, $now]);
    $pdo->prepare("INSERT INTO reviews (order_item_id, member_id, product_id, rating, content, is_hidden, created_at, updated_at) VALUES (?, ?, ?, 1, ?, 0, ?, ?)")
        ->execute([$pdo->lastInsertId(), $memberId, $productId, $text, $now, $now]);
    $reviewId = $pdo->lastInsertId();
    $file = "check-" . bin2hex(random_bytes(12)) . ".png";   // 1x1 PNG. 끝날 때 이 리뷰의 사진 이름으로 찾아 지운다
    file_put_contents("$dir/$file", base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII="));
    $pdo->prepare("INSERT INTO review_photos (review_id, file_name, mime, size, sort_order, created_at) VALUES (?, ?, ?, ?, 1, ?)")
        ->execute([$reviewId, $file, "image/png", filesize("$dir/$file"), $now]);
    echo $reviewId, " ", $pdo->lastInsertId();' -- "$CUSTOMER_ID" "$FIRST_ID" "$REVIEW_TEXT" "$REVIEW_PHOTO_DIR")
review_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = ? AND target_id = ?" "$1" "$REVIEW_ID"; }

# 33. viewer: 폼 없음·숨김 POST 403 / owner가 숨김 → 303·로그 1줄, 쇼핑몰 상세에서 리뷰가 빠지고(개수·평균 포함 → "아직 리뷰가 없습니다")
#     쇼핑몰 사진 주소 404, 관리자 사진 주소는 200 + nosniff / 다시 보이기 → 쇼핑몰 상세에 돌아옴
next; [ -n "${REVIEW_ID:-}" ] && [ -n "${PHOTO_ID:-}" ] || fail "검증 리뷰를 만들지 못함"
req GET "/products/${FIRST_ID}"
grep -qF "$REVIEW_TEXT" "$BODY" || fail "숨기기 전 쇼핑몰 상세에 검증 리뷰가 없음"
req GET "/review_photo.php?id=${PHOTO_ID}"
[ "$STATUS" = 200 ] || fail "숨기기 전 쇼핑몰 사진 주소가 200이 아님 (${STATUS})"
: > "$JAR"; login_as "$VIEWER_EMAIL"
req GET "/admin/reviews/${REVIEW_ID}"
[ "$STATUS" = 200 ] && ! grep -qF "/reviews/${REVIEW_ID}/hide" "$BODY" || fail "viewer 리뷰 화면에 숨김 폼이 보임 (${STATUS})"
req POST "/admin/reviews/${REVIEW_ID}/hide" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "reason=몰래"
[ "$STATUS" = 403 ] && [ "$(sql_one "SELECT is_hidden FROM reviews WHERE id = ?" "$REVIEW_ID")" = 0 ] || fail "viewer 숨김 POST는 403이고 그대로여야 함 (${STATUS})"
: > "$JAR"; login_as "$OWNER_EMAIL"
req GET "/admin/reviews/${REVIEW_ID}"
req POST "/admin/reviews/${REVIEW_ID}/hide" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "reason=검증 숨김"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/reviews/${REVIEW_ID}" ] && [ "$(review_logs review.hide)" = 1 ] || fail "숨김은 303 + 로그 1줄이어야 함 (${STATUS})"
req GET "/products/${FIRST_ID}"
[ "$STATUS" = 200 ] && ! grep -qF "$REVIEW_TEXT" "$BODY" && grep -qF '아직 리뷰가 없습니다' "$BODY" || fail "숨긴 리뷰가 쇼핑몰 상세에 남아 있음"
req GET "/review_photo.php?id=${PHOTO_ID}"
[ "$STATUS" = 404 ] || fail "숨긴 리뷰 사진이 쇼핑몰 주소로 보임 (${STATUS})"
req GET "/admin/reviews/photos/${PHOTO_ID}"
[ "$STATUS" = 200 ] && grep -qi '^x-content-type-options: nosniff' "$HDR" && grep -qi '^content-type: image/png' "$HDR" || fail "관리자 사진 주소는 200 + image/png + nosniff여야 함 (${STATUS})"
req GET "/admin/reviews/${REVIEW_ID}"
req POST "/admin/reviews/${REVIEW_ID}/show" --data-urlencode "csrf_test_name=$(csrf)"
[ "$STATUS" = 303 ] && [ "$(review_logs review.show)" = 1 ] || fail "다시 보이기는 303 + 로그 1줄이어야 함 (${STATUS})"
req GET "/products/${FIRST_ID}"
grep -qF "$REVIEW_TEXT" "$BODY" || fail "다시 보이게 한 리뷰가 쇼핑몰 상세에 안 돌아옴"
pass "viewer 403 / 숨김 303·로그 → 쇼핑몰 상세·개수·사진에서 빠짐(사진 404), 관리자 사진 200·nosniff / 다시 보이기 → 돌아옴"

# 34. 답변 → 303·로그 1줄, 쇼핑몰 상세에 "BuildMate 답변"과 글이 이스케이프되어(태그가 글자로) 보임. 사유 없는 숨김 → 422
next; req GET "/admin/reviews/${REVIEW_ID}"
req POST "/admin/reviews/${REVIEW_ID}/reply" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "reply=<b>검증 답변</b> 교환해 드렸습니다."
[ "$STATUS" = 303 ] && [ "$(review_logs review.reply)" = 1 ] || fail "답변은 303 + 로그 1줄이어야 함 (${STATUS})"
req GET "/products/${FIRST_ID}"
grep -qF 'BuildMate 답변' "$BODY" && grep -qF '&lt;b&gt;검증 답변&lt;/b&gt;' "$BODY" && ! grep -qF '<b>검증 답변</b>' "$BODY" \
    || fail "쇼핑몰 상세에 'BuildMate 답변'이 이스케이프되어 보여야 함"
req GET "/admin/reviews/${REVIEW_ID}"
req POST "/admin/reviews/${REVIEW_ID}/hide" --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "reason= "
[ "$STATUS" = 422 ] && grep -qF '사유를' "$BODY" && [ "$(review_logs review.hide)" = 1 ] || fail "사유 없는 숨김은 422 + 로그 그대로여야 함 (${STATUS})"
pass "답변 303·로그 → 쇼핑몰 상세에 'BuildMate 답변'(태그는 글자로), 사유 없는 숨김 422"

# ===== 5단계 Task 2: 상품 스펙 입력 (21단계에서 만든 검증 상품, 카테고리 = 첫 카테고리 CPU. 항목은 SpecSeeder가 만든 것) =====
spec_option() { sql_one "SELECT o.id FROM spec_options o JOIN spec_attributes a ON a.id = o.attribute_id WHERE a.code = ? AND o.name = ?" "$1" "$2"; }
spec_rows() { sql_one "SELECT (SELECT COUNT(*) FROM product_spec_options WHERE product_id = ?) + (SELECT COUNT(*) FROM product_spec_numbers WHERE product_id = ?)" "$PRODUCT_ID" "$PRODUCT_ID"; }
spec_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = 'product.specs' AND target_id = ?" "$PRODUCT_ID"; }
post_specs() {   # $1 코어 수 → 스펙 폼 POST (소켓 AM5, 지원 메모리 DDR5 고정)
    req POST "/admin/products/${PRODUCT_ID}/specs" --data-urlencode "csrf_test_name=$(csrf)"         --data-urlencode "spec[cpu.socket]=${AM5_ID}" --data-urlencode "spec[cpu.memory][]=${DDR5_ID}" --data-urlencode "spec[cpu.cores]=$1"
}

# 35. viewer: 스펙 칸은 잠겨 보이고 POST 403 / owner 저장 → 303·값 3줄·로그 1줄, 작업 로그 화면 "스펙 수정" /
#     틀린 숫자("8코어") → 422 + 이유, 값·로그 그대로
next; AM5_ID=$(spec_option cpu.socket AM5); DDR5_ID=$(spec_option cpu.memory DDR5)
[ -n "$AM5_ID" ] && [ -n "$DDR5_ID" ] || fail "CPU 스펙 항목이 없음: php spark db:seed SpecSeeder를 먼저 실행하세요"
: > "$JAR"; login_as "$VIEWER_EMAIL"
req GET "/admin/products/${PRODUCT_ID}"
[ "$STATUS" = 200 ] && grep -qF '<fieldset class="spec-fields" disabled>' "$BODY" && ! grep -qF '스펙 저장</button>' "$BODY" || fail "viewer 상품 화면의 스펙 칸이 잠겨 있지 않음 (${STATUS})"
post_specs 8
[ "$STATUS" = 403 ] && [ "$(spec_rows)" = 0 ] || fail "viewer 스펙 POST는 403이고 값이 없어야 함 (${STATUS})"
: > "$JAR"; login_as "$OWNER_EMAIL"
req GET "/admin/products/${PRODUCT_ID}"
grep -qF 'name="spec[cpu.cores]"' "$BODY" || fail "owner 상품 화면에 CPU 스펙 칸이 없음"
post_specs 8
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/products/${PRODUCT_ID}" ] && [ "$(spec_rows)" = 3 ] && [ "$(spec_logs)" = 1 ] || fail "스펙 저장은 303 + 값 3줄 + 로그 1줄이어야 함 (${STATUS})"
req GET /admin/logs
grep -qF '스펙 수정' "$BODY" && grep -qF '코어 수: (없음) → 8개' "$BODY" || fail "작업 로그 화면에 '스펙 수정'과 '코어 수: (없음) → 8개'가 없음"
req GET "/admin/products/${PRODUCT_ID}"
post_specs 8코어
[ "$STATUS" = 422 ] && grep -qF '정수로 적어 주세요' "$BODY" && [ "$(sql_one "SELECT n.value FROM product_spec_numbers n JOIN spec_attributes a ON a.id = n.attribute_id WHERE n.product_id = ? AND a.code = 'cpu.cores'" "$PRODUCT_ID")" = 8 ] && [ "$(spec_logs)" = 1 ]     || fail "틀린 숫자는 422 + 이유, 값·로그 그대로여야 함 (${STATUS})"
pass "viewer 잠금·403 / owner 스펙 저장 303·값 3줄·로그 '코어 수: (없음) → 8개' / '8코어' → 422, 그대로"

# ===== 5단계 Task 8: 호환성 규칙 (RuleSeeder가 넣은 파워 규칙. 바꾼 여유율은 끝날 때 cleanup이 되돌린다) =====
rule_margin() { sql_one "SELECT JSON_EXTRACT(params, '$.margin_percent') FROM compatibility_rules WHERE id = ?" "$RULE_ID"; }
rule_logs() { sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE action = 'rule.update' AND target_id = ?" "$RULE_ID"; }
post_rule() {   # $1 여유율 → 규칙 폼 POST (나머지 칸은 DB의 지금 값 그대로)
    local args=() id
    for id in $(sql_one "SELECT GROUP_CONCAT(j.c SEPARATOR ' ') FROM compatibility_rules r, JSON_TABLE(r.params, '$.consumers[*]' COLUMNS (c INT PATH '$')) j WHERE r.id = ?" "$RULE_ID"); do
        args+=(--data-urlencode "consumers[]=${id}")
    done
    req POST "/admin/rules/${RULE_ID}" --data-urlencode "csrf_test_name=$(csrf)" "${args[@]}"         --data-urlencode "left=$(sql_one "SELECT left_attribute_id FROM compatibility_rules WHERE id = ?" "$RULE_ID")"         --data-urlencode "base_watt=$(sql_one "SELECT JSON_EXTRACT(params, '$.base_watt') FROM compatibility_rules WHERE id = ?" "$RULE_ID")"         --data-urlencode "margin=$1" --data-urlencode "enabled=1"         --data-urlencode "message=$(sql_one "SELECT message FROM compatibility_rules WHERE id = ?" "$RULE_ID")"
}

# 36. viewer: 규칙 목록·화면은 보이되 추가 링크 없음·칸 잠김, 저장 POST 403 / owner 여유율 저장 → 303·값·로그 1줄,
#     작업 로그 화면 "호환성 규칙 수정"·"여유율: … → 1.5" / 범위 밖 여유율(9) → 422 + 이유, 값·로그 그대로
next; RULE_ID=$(sql_one "SELECT id FROM compatibility_rules WHERE kind = 'power_capacity' ORDER BY id LIMIT 1")
[ -n "$RULE_ID" ] || fail "파워 규칙이 없음: php spark db:seed RuleSeeder를 먼저 실행하세요"
RULE_MARGIN=$(rule_margin)
# 로그는 늘어난 수로 본다: 개발 DB에는 사람이 화면에서 바꾼 규칙 로그가 이미 있을 수 있다 (Task 9에서 고침)
RULE_LOGS_BEFORE=$(rule_logs)
if [ "$RULE_MARGIN" = 150 ]; then NEW_MARGIN=1.6; NEW_PERCENT=160; else NEW_MARGIN=1.5; NEW_PERCENT=150; fi
: > "$JAR"; login_as "$VIEWER_EMAIL"
req GET /admin/rules
[ "$STATUS" = 200 ] && grep -qF '소비전력 합계' "$BODY" && ! grep -qF 'href="/admin/rules/new' "$BODY" || fail "viewer 규칙 목록이 보이지 않거나 추가 링크가 있음 (${STATUS})"
req GET "/admin/rules/${RULE_ID}"
[ "$STATUS" = 200 ] && grep -qF '<fieldset disabled class="rule-fields">' "$BODY" && ! grep -qF '>저장</button>' "$BODY" || fail "viewer 규칙 화면이 잠겨 있지 않음 (${STATUS})"
post_rule "$NEW_MARGIN"
[ "$STATUS" = 403 ] && [ "$(rule_margin)" = "$RULE_MARGIN" ] || fail "viewer 규칙 POST는 403이고 값이 그대로여야 함 (${STATUS})"
: > "$JAR"; login_as "$OWNER_EMAIL"
req GET "/admin/rules/${RULE_ID}"
post_rule "$NEW_MARGIN"
[ "$STATUS" = 303 ] && [ "$(location)" = "/admin/rules/${RULE_ID}" ] && [ "$(rule_margin)" = "$NEW_PERCENT" ] && [ "$(rule_logs)" = "$((RULE_LOGS_BEFORE + 1))" ] || fail "여유율 저장은 303 + 값 ${NEW_PERCENT} + 로그 1줄이어야 함 (${STATUS})"
req GET /admin/logs
grep -qF '호환성 규칙 수정' "$BODY" && grep -qF "→ ${NEW_MARGIN}" "$BODY" || fail "작업 로그 화면에 '호환성 규칙 수정'과 '여유율: … → ${NEW_MARGIN}'이 없음"
req GET "/admin/rules/${RULE_ID}"
post_rule 9
[ "$STATUS" = 422 ] && grep -qF '여유율은 1.0 ~ 3.0' "$BODY" && [ "$(rule_margin)" = "$NEW_PERCENT" ] && [ "$(rule_logs)" = "$((RULE_LOGS_BEFORE + 1))" ] || fail "여유율 9는 422 + 이유, 값·로그 그대로여야 함 (${STATUS})"
pass "viewer 규칙 보기만·POST 403 / owner 여유율 ${NEW_MARGIN} 저장 303·로그 / 여유율 9 → 422, 그대로"

# ----- 8단계 Task 1: 정가 변동 이력 -----
price_rows() { sql_one "SELECT COUNT(*) FROM product_price_history WHERE product_id = ?" "$PRODUCT_ID"; }
last_price() { sql_one "SELECT price FROM product_price_history WHERE product_id = ? ORDER BY starts_at DESC, id DESC LIMIT 1" "$PRODUCT_ID"; }

# 37. 21단계에서 등록한 상품: 등록 때 이력 1줄(22단계 숨김·재고 증감은 정가가 아니라 그대로) / owner가 정가 12,000원으로 저장 → 2줄, 마지막 12000 /
#     같은 값으로 다시 저장 → 그대로 2줄 (상품을 지우면 CASCADE로 이력도 지워짐 = cleanup이 그대로 동작)
next; [ "$(price_rows)" = 1 ] && [ "$(last_price)" = 12345 ] || fail "등록한 상품의 가격 이력이 1줄(12345)이 아님 ($(price_rows)줄)"
req GET "/admin/products/${PRODUCT_ID}"
post_product "/admin/products/${PRODUCT_ID}" hidden 12000
[ "$STATUS" = 303 ] && [ "$(price_rows)" = 2 ] && [ "$(last_price)" = 12000 ] || fail "정가 저장은 303 + 이력 2줄(마지막 12000)이어야 함 (${STATUS}, $(price_rows)줄)"
req GET "/admin/products/${PRODUCT_ID}"
post_product "/admin/products/${PRODUCT_ID}" hidden 12000
[ "$STATUS" = 303 ] && [ "$(price_rows)" = 2 ] || fail "정가가 그대로인 저장은 이력을 늘리면 안 됨 ($(price_rows)줄)"
pass "등록 → 이력 1줄 / 정가 12,000원 저장 → 2줄 / 같은 값 저장 → 그대로"

# ===== 14단계: 로그인 제한과 비밀번호 변경 =====

# 38. 틀린 비밀번호를 동시에 15번 → 비밀번호 확인까지 간 것(= 실패 기록)은 5번뿐 (고객 쪽은 check-shared-login.sh 14번)
next; SAVED_JAR="$JAR"; PAR="$(mktemp -d)"
for i in $(seq 1 15); do
    JAR="${PAR}/jar${i}"; : > "$JAR"
    req GET /admin/login
    csrf > "${PAR}/token${i}"
done
JAR="$SAVED_JAR"
for i in $(seq 1 15); do
    curl -s -o /dev/null -w '%{http_code}\n' -b "${PAR}/jar${i}" --data-urlencode "csrf_test_name=$(cat "${PAR}/token${i}")" \
        --data-urlencode "email=${BURST_EMAIL}" --data-urlencode "password=wrong-password-1" "${BASE}/admin/login" > "${PAR}/code${i}" &
done
wait
CODES=$(cat "${PAR}"/code* | sort | uniq -c | awk '{ print $2 "x" $1 }' | tr '\n' ' ')
rm -rf "$PAR"
[ "$CODES" = "422x15 " ] || fail "동시 로그인 15번은 모두 422여야 함: ${CODES}"
CHECKED=$(sql_one "SELECT COUNT(*) FROM login_attempts WHERE scope = 'admin' AND email_hash = SHA2(LOWER(?), 256)" "$BURST_EMAIL")
[ "$CHECKED" = 5 ] || fail "동시 15번 중 비밀번호를 확인한 것은 5번이어야 함: ${CHECKED}번"
pass "틀린 비밀번호 동시 15번 → 확인은 5번만"

# 39. 두 브라우저로 로그인한 관리자가 한쪽에서 비밀번호를 바꾸면, 바꾼 쪽은 그대로이고 다른 쪽은 로그인 화면으로 간다
next; OTHER_JAR="$(mktemp)"; SAVED_JAR="$JAR"
JAR="$OTHER_JAR"; login_as "$VIEWER_EMAIL"; req GET /admin
[ "$STATUS" = 200 ] || { rm -f "$OTHER_JAR"; fail "두 번째 브라우저 로그인 실패"; }
JAR="$SAVED_JAR"; : > "$JAR"; login_as "$VIEWER_EMAIL"; req GET /admin/password
req POST /admin/password --data-urlencode "csrf_test_name=$(csrf)" --data-urlencode "current=${PASSWORD}" \
    --data-urlencode "password=new-${PASSWORD}" --data-urlencode "password_confirm=new-${PASSWORD}"
[ "$STATUS" = 303 ] || { rm -f "$OTHER_JAR"; fail "비밀번호 변경은 303이어야 함"; }
req GET /admin; MINE=$STATUS
JAR="$OTHER_JAR"; req GET /admin; OTHER="${STATUS} $(location)"
JAR="$SAVED_JAR"; rm -f "$OTHER_JAR"
[ "$MINE" = 200 ] || fail "비밀번호를 바꾼 브라우저는 로그인이 그대로여야 함: ${MINE}"
[[ "$OTHER" == "302 /admin/login"* ]] || fail "다른 브라우저는 로그인 화면으로 가야 함: ${OTHER}"
pass "관리자 비밀번호 변경 → 바꾼 브라우저는 그대로, 다른 브라우저는 로그아웃"

echo "ALL CHECKS PASSED"
