#!/usr/bin/env bash
#
# 레거시 ↔ CI4 공유 로그인 끝-끝 검증 (1단계 Task 5)
#
# 무엇을: 실제 HTTP 요청으로 "레거시에서 로그인 → CI4 /api/me가 같은 회원을 알아봄"과
#         보안 처리(CSRF, 실패 메시지, 쿠키 속성, 로그아웃 후 재사용 차단, 내부 파일 차단)를 확인한다.
# 왜:     단위 테스트는 각 부품만 확인한다. 브라우저처럼 쿠키를 주고받는 전체 흐름은
#         실제 웹서버(nginx → 레거시/CI4)에 요청을 보내야만 확인할 수 있다.
# 실행:   docker compose exec php bash /var/www/scripts/check-shared-login.sh
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 하나라도 실패하면 이유를 출력하고 종료 코드 1
#
set -u

# php 컨테이너 안에서는 웹서버 주소가 nginx 서비스 이름이다 (다른 곳에서 돌릴 때는 BASE_URL로 바꾼다)
BASE="${BASE_URL:-http://nginx}"
EMAIL='demo@buildmate.local'
PASSWORD='demo1234!'
NAME='데모회원'
FAIL_MSG='이메일 또는 비밀번호가 올바르지 않습니다.'

# 쿠키 저장 파일(브라우저 역할), 응답 헤더, 응답 본문을 임시 파일에 담고 끝나면 지운다
JAR="$(mktemp)"
HDR="$(mktemp)"
BODY="$(mktemp)"
BURST_EMAIL="check-burst-$$@buildmate.test"   # 14번: 없는 이메일이라 진짜 회원을 잠그지 않는다
PAR="$(mktemp -d)"

# DB 값 하나 조회·정리 (다른 검증 스크립트와 같은 방식: 공유 Db 클래스 + 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}
cleanup() {
    rm -rf "$JAR" "$HDR" "$BODY" "$PAR"
    sql_one "DELETE FROM login_attempts WHERE email_hash = SHA2(?, 256)" "$BURST_EMAIL" >/dev/null 2>&1 || true
}
trap cleanup EXIT

STEP=0
STATUS=''

# 단계 번호를 올리며 통과/실패를 출력한다. 실패하면 응답 일부를 보여 주고 바로 종료한다.
pass() { echo "PASS ${STEP}. $1"; }
fail() {
    echo "FAIL ${STEP}. $1"
    echo "---- 응답 (HTTP ${STATUS}) ----"
    head -c 600 "$BODY"
    echo
    exit 1
}
next() { STEP=$((STEP + 1)); }

# 브라우저처럼 쿠키 저장 파일을 읽고 쓰며 요청한다. 결과: $STATUS, $HDR, $BODY
# (리다이렉트는 따라가지 않는다. 302 자체를 확인해야 하므로)
req() {
    local method=$1 path=$2
    shift 2
    STATUS=$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" -X "$method" "$@" "${BASE}${path}")
}

# 방금 받은 HTML에서 숨은 필드 _csrf의 값을 꺼낸다
extract_csrf() { sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1; }

# 쿠키 저장 파일에서 bm_auth 값을 꺼낸다 (Netscape 형식: 6번째 칸 이름, 7번째 칸 값)
auth_cookie() { awk '$6 == "bm_auth" { print $7 }' "$JAR"; }

# 1. 처음에는 로그인 안 된 상태
next; req GET /api/me
[ "$STATUS" = 401 ] || fail "/api/me가 401이어야 함"
pass "비로그인 상태에서 /api/me → 401"

# 2. 로그인 폼에서 CSRF 토큰 얻기 (이 요청으로 레거시 세션 쿠키 BMLEGACY도 생긴다)
#    같은 세션이라도 화면을 열 때마다 모양이 다르고, 먼저 연 화면의 토큰도 계속 쓸 수 있다 (14단계. 아래 단계들은 첫 토큰을 쓴다)
next; req GET /login.php
CSRF=$(extract_csrf)
[ "$STATUS" = 200 ] && [ ${#CSRF} -eq 128 ] || fail "/login.php에서 _csrf(128자)를 찾지 못함"
req GET /login.php
[ ${#CSRF} -eq "$(extract_csrf | tr -d '\n' | wc -c)" ] && [ "$CSRF" != "$(extract_csrf)" ] || fail "화면을 다시 열어도 _csrf가 같음"
pass "로그인 폼에서 _csrf 추출, 화면마다 다른 값"

# 3. CSRF 토큰 없이 로그인하면 거부 (다른 사이트가 몰래 로그인 요청을 보내는 공격 방지)
next; req POST /login.php --data-urlencode "email=${EMAIL}" --data-urlencode "password=${PASSWORD}"
[ "$STATUS" = 400 ] || fail "_csrf 없는 로그인은 400이어야 함"
[ -z "$(auth_cookie)" ] || fail "_csrf 없는 로그인인데 bm_auth 쿠키가 생김"
# 틀린 토큰도 거부: 첫 글자만 다름 / 반쪽 / 끝에 더 붙음 / 16진수가 아님
[ "${CSRF:0:1}" = 0 ] && OTHER=1 || OTHER=0
for bad in "${OTHER}${CSRF:1}" "${CSRF:0:64}" "${CSRF}00" "$(printf 'zz%.0s' {1..64})"; do
    req POST /login.php --data-urlencode "_csrf=${bad}" --data-urlencode "email=${EMAIL}" --data-urlencode "password=${PASSWORD}"
    [ "$STATUS" = 400 ] && [ -z "$(auth_cookie)" ] || fail "틀린 _csrf(${#bad}자)로 로그인은 400이어야 함"
done
pass "_csrf가 없거나 틀리면 로그인 → 400, 로그인 안 됨"

# 4. 틀린 비밀번호 → 고정 실패 메시지
next; req POST /login.php --data-urlencode "_csrf=${CSRF}" --data-urlencode "email=${EMAIL}" --data-urlencode "password=wrong-password"
grep -qF "$FAIL_MSG" "$BODY" || fail "틀린 비밀번호에 고정 실패 메시지가 없음"
pass "틀린 비밀번호 → 실패 메시지"

# 5. 없는 이메일 → 4번과 같은 메시지 (가입 여부를 드러내지 않음)
# 실행마다 다른 이메일: 고정 이메일이면 여러 번 실행할 때 실패가 쌓여 로그인 제한(2단계 Task 8)에 걸린다
next; req POST /login.php --data-urlencode "_csrf=${CSRF}" --data-urlencode "email=nobody-$(date +%s)-$$@buildmate.local" --data-urlencode "password=${PASSWORD}"
grep -qF "$FAIL_MSG" "$BODY" || fail "없는 이메일에 4번과 같은 실패 메시지가 없음"
pass "없는 이메일 → 4번과 같은 메시지"

# 6. 데모 회원 로그인 → 302 + bm_auth 쿠키에 HttpOnly, SameSite=Lax
next; req POST /login.php --data-urlencode "_csrf=${CSRF}" --data-urlencode "email=${EMAIL}" --data-urlencode "password=${PASSWORD}"
[ "$STATUS" = 302 ] || fail "로그인 성공은 302여야 함"
SETCOOKIE=$(grep -i '^set-cookie: bm_auth=' "$HDR" | head -n 1)
[ -n "$SETCOOKIE" ] || fail "Set-Cookie: bm_auth가 없음"
echo "$SETCOOKIE" | grep -qi 'httponly' || fail "bm_auth 쿠키에 HttpOnly가 없음: $SETCOOKIE"
echo "$SETCOOKIE" | grep -qi 'samesite=lax' || fail "bm_auth 쿠키에 SameSite=Lax가 없음: $SETCOOKIE"
pass "데모 회원 로그인 → 302, bm_auth에 HttpOnly·SameSite=Lax"

# 7. 핵심: 레거시에서 받은 쿠키로 CI4가 같은 회원을 알아본다
next; req GET /api/me
[ "$STATUS" = 200 ] && grep -qF "$NAME" "$BODY" || fail "/api/me가 200과 '${NAME}'을 돌려줘야 함"
pass "CI4 /api/me → 200 '${NAME}' (레거시 로그인을 CI4가 알아봄)"

# 8. 레거시 메인도 같은 회원을 알아본다 (다음 단계의 로그아웃 폼 CSRF도 여기서 얻는다)
next; req GET /
CSRF=$(extract_csrf)
[ "$STATUS" = 200 ] && grep -qF "$NAME" "$BODY" || fail "레거시 메인에 '${NAME}'이 보여야 함"
pass "레거시 메인 → '${NAME}'"

# 9. 로그아웃 전에 지금의 쿠키 값을 따로 저장 (12번에서 재사용 공격을 흉내 낸다)
next; OLD_TOKEN=$(auth_cookie)
[ ${#OLD_TOKEN} -eq 64 ] || fail "쿠키 저장 파일에서 bm_auth(64자)를 찾지 못함"
pass "로그아웃 전 bm_auth 값 저장"

# 10. 로그아웃 (POST + CSRF)
next; req POST /logout.php --data-urlencode "_csrf=${CSRF}"
[ "$STATUS" = 302 ] || fail "로그아웃은 302여야 함"
pass "로그아웃 → 302"

# 11. 로그아웃 뒤에는 CI4도 비로그인
next; req GET /api/me
[ "$STATUS" = 401 ] || fail "로그아웃 뒤 /api/me는 401이어야 함"
pass "로그아웃 뒤 /api/me → 401"

# 12. 저장해 둔 예전 쿠키를 직접 보내도 거부 (토큰이 DB에서 지워졌으므로)
next; STATUS=$(curl -s -o "$BODY" -w '%{http_code}' -H "Cookie: bm_auth=${OLD_TOKEN}" "${BASE}/api/me")
[ "$STATUS" = 401 ] || fail "로그아웃한 예전 쿠키로 /api/me가 401이어야 함"
pass "로그아웃한 예전 쿠키 재사용 → 401"

# 13. 레거시 내부 파일(웹 루트 밖)은 웹에서 열리지 않는다
next; req GET /inc/bootstrap.php
[ "$STATUS" = 404 ] || fail "/inc/bootstrap.php는 404여야 함"
pass "/inc/bootstrap.php → 404"

# 14. 틀린 비밀번호를 동시에 15번 (14단계): 비밀번호 확인까지 간 것(= 실패 기록)은 5번뿐이고 나머지는 확인 없이 거절된다.
#     비밀번호 확인은 0.2초쯤 걸려서, 끝난 뒤에만 세면 한꺼번에 온 요청이 모두 "아직 5번이 안 됨"으로 통과한다.
#     요청마다 세션을 따로 쓴다: 한 세션이면 PHP가 요청을 차례로 처리해 동시 상황이 안 된다
next
for i in $(seq 1 15); do
    curl -s -o "$BODY" -c "${PAR}/jar${i}" "${BASE}/login.php"
    extract_csrf > "${PAR}/csrf${i}"
done
for i in $(seq 1 15); do
    curl -s -o /dev/null -w '%{http_code}\n' -b "${PAR}/jar${i}" --data-urlencode "_csrf=$(cat "${PAR}/csrf${i}")" \
        --data-urlencode "email=${BURST_EMAIL}" --data-urlencode "password=wrong-password" "${BASE}/login.php" > "${PAR}/code${i}" &
done
wait
STATUS=$(cat "${PAR}"/code* | sort -u | paste -sd, -)
[ "$STATUS" = 200 ] || fail "동시 로그인 15번이 모두 200(실패 안내)이어야 함: ${STATUS}"
CHECKED=$(sql_one "SELECT COUNT(*) FROM login_attempts WHERE scope = 'member' AND email_hash = SHA2(?, 256)" "$BURST_EMAIL")
[ "$CHECKED" = 5 ] || fail "동시 15번 중 비밀번호를 확인한 것은 5번이어야 함: ${CHECKED}번"
pass "틀린 비밀번호 동시 15번 → 확인은 5번만"

echo "ALL CHECKS PASSED"
