#!/usr/bin/env bash
#
# 관리자 로그인·권한 끝-끝 검증 (4단계 Task 1)
#
# 무엇을: 실제 HTTP 요청으로 관리자 로그인 흐름과 경계를 확인한다.
#   - 비로그인·고객 쿠키만 있는 요청은 관리자 로그인으로
#   - 관리자 세션 쿠키 bm_admin 속성(Path=/admin, HttpOnly, SameSite=Strict), 로그인하면 세션 번호가 바뀜(세션 고정 방지)
#   - 역할별 메뉴와 403 (viewer → 관리자 계정 화면), 로그아웃 후 옛 쿠키로 못 들어옴, 5번 실패 → 잠김 문구
#   (로그인 없는 POST → 401은 아직 권한이 필요한 POST 화면이 없어 phpunit AdminAccessTest가 시험용 경로로 확인한다)
# 왜:     phpunit은 MockSession을 써서 실제 세션 쿠키 머리글·nginx 경로 분기를 못 본다. 그건 실제 요청으로만 확인된다.
# 실행:   docker compose exec php bash /var/www/scripts/check-admin.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 실패하면 이유와 응답 일부를 보여 주고 종료 코드 1
# 정리:   이 실행이 만든 임시 관리자 2명·고객 1명·실패 기록을 끝날 때 지운다 (데모·테스트 계정은 건드리지 않음)
#
set -u

BASE="${BASE_URL:-http://nginx}"
RUN="$(date +%s)-$$"
OWNER_EMAIL="check-owner-${RUN}@buildmate.test"
VIEWER_EMAIL="check-viewer-${RUN}@buildmate.test"
CUSTOMER_EMAIL="check-customer-${RUN}@buildmate.test"
LOCK_EMAIL="check-lock-${RUN}@buildmate.test"   # 없는 관리자 이메일: 잠김 확인용 (진짜 계정을 잠그지 않으려고)
PASSWORD="check-$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')"   # 실행마다 새로 만드는 24자 비밀번호
FAIL_MSG='이메일 또는 비밀번호가 맞지 않습니다.'

JAR="$(mktemp)"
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
    rm -f "$JAR" "$HDR" "$BODY"
    local email
    for email in "$OWNER_EMAIL" "$VIEWER_EMAIL" "$LOCK_EMAIL" "$CUSTOMER_EMAIL"; do
        sql_one "DELETE FROM login_attempts WHERE email_hash = SHA2(LOWER(?), 256)" "$email" >/dev/null 2>&1 || true
    done
    sql_one "DELETE FROM admins WHERE email IN (?, ?)" "$OWNER_EMAIL" "$VIEWER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM members WHERE email = ?" "$CUSTOMER_EMAIL" >/dev/null 2>&1 || true   # 로그인 토큰은 CASCADE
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
TOKEN=$(php -r 'require "/var/www/shared/src/Db.php"; require "/var/www/shared/src/LoginThrottle.php"; require "/var/www/shared/src/SharedAuth.php";
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME")); $now = date("Y-m-d H:i:s");
    $pdo->prepare("INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)")
        ->execute([$argv[1], password_hash($argv[2], PASSWORD_DEFAULT), "검증고객", $now, $now]);
    echo (new BuildMate\Shared\SharedAuth($pdo))->attempt($argv[1], $argv[2]);' -- "$CUSTOMER_EMAIL" "$PASSWORD")
[ ${#TOKEN} -eq 64 ] || fail "고객 로그인 토큰을 만들지 못함"
STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "bm_auth=${TOKEN}" "${BASE}/admin")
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

echo "ALL CHECKS PASSED"
