#!/usr/bin/env bash
#
# 공개 시연 전 보안 점검 (7단계 Task 3)
#
# 무엇을: 누구나 여는 시연 주소에서 내부 정보가 드러나거나, 체험 관리자(조회 전용)로 데이터를 바꿀 수 있는지 확인한다.
#   [공개 주소, 로그인 없이 GET만]
#   1. 숨길 파일·폴더(.env, .git, 스크립트, 설정, 저장 폴더 …)는 404 (../로 루트 위를 가리키면 nginx가 400)
#   2. 이상한 입력(값 자리에 배열, 아주 큰 번호 …)에도 500 없음, 응답에 서버 안 경로·SQL·PHP 오류 문구 없음
#   3. 보안 머리글: nosniff, 프레임 막기, Referrer-Policy, 검색 노출 막기(noindex). 서버 머리글에 버전 없음
#   4. 쿠키는 전부 Secure·HttpOnly (시연은 HTTPS)
#   5. 화면·CSS·JS는 압축해서 보내고, 버전이 붙은 CSS·JS만 브라우저가 1년 보관 (14단계, 보안이 아니라 속도)
#   [관리자, 개발 주소에서]
#   6~7. 조회 전용 관리자로 관리자 POST 주소 전부(spark routes에서 뽑음) → 403. 비밀번호 변경은 허용된 화면이라 422(입력 거부)
#      권한 검사 코드는 시연 문과 같다. 로그인은 이 실행이 만든 임시 viewer로 하고, 끝나면 지운다
# 왜:     개발 중에는 나만 봐서 드러나지 않던 것(서버 정보, 쿠키 설정, 권한 구멍)을 공개 전에 한 번에 확인한다.
#         관리자 POST는 목록을 스크립트에 적지 않고 라우트에서 읽으므로, 새 관리자 기능이 생겨도 자동으로 검사된다.
# 실행:   docker compose exec -e PUBLIC_URL=https://buildmate.<tailnet>.ts.net php bash /var/www/scripts/check-public.sh
#         (PUBLIC_URL은 .env의 DEMO_URL과 같은 값. ADMIN_URL은 기본 http://nginx = 개발 문)
# 결과:   전부 통과하면 마지막 줄 "ALL CHECKS PASSED", 실패하면 이유와 응답 일부를 보여 주고 종료 코드 1
#
set -u

PUBLIC="${PUBLIC_URL:-}"
ADMIN="${ADMIN_URL:-http://nginx}"
[ -n "$PUBLIC" ] || { echo "PUBLIC_URL을 주세요 (예: -e PUBLIC_URL=https://buildmate.<tailnet>.ts.net)"; exit 1; }

RUN="$(date +%s)-$$"
VIEWER_EMAIL="check-public-${RUN}@buildmate.test"
PASSWORD="check-$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n')"   # 실행마다 새로 만드는 비밀번호
JAR="$(mktemp)"
HDR="$(mktemp)"
BODY="$(mktemp)"
# 응답에 있으면 안 되는 글자: 서버 안 경로, SQL 오류, PHP 오류·경고, 프레임워크 내부 이름
LEAK='/var/www|SQLSTATE|Stack trace|mysqli|PDOException|Fatal error|Warning:|Notice:|Deprecated:|\.php on line|CodeIgniter\\|vendor/'

sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}
spark() { su -s /bin/sh www-data -c "cd /var/www/app-ci4 && php spark $*"; }

cleanup() {
    rm -f "$JAR" "$HDR" "$BODY"
    sql_one "DELETE FROM login_attempts WHERE email_hash = SHA2(LOWER(?), 256)" "$VIEWER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM admin_action_logs WHERE admin_id IN (SELECT id FROM admins WHERE email = ?)" "$VIEWER_EMAIL" >/dev/null 2>&1 || true
    sql_one "DELETE FROM admins WHERE email = ?" "$VIEWER_EMAIL" >/dev/null 2>&1 || true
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

# $1 전체 주소. 쿠키 파일을 읽고 쓰며 요청하고 리다이렉트는 따라가지 않는다. --path-as-is: ../ 를 curl이 지우지 않고 그대로 보냄
req() {
    local method=$1 url=$2
    shift 2
    STATUS=$(curl -s -g --path-as-is -m 30 -o "$BODY" -D "$HDR" -w '%{http_code}' -b "$JAR" -c "$JAR" -X "$method" "$@" "$url")
}
header() { grep -i "^$1:" "$HDR" | head -n 1 | sed 's/^[^:]*: *//' | tr -d '\r'; }
# CI4는 POST마다 새 값을 쿠키로 준다. 쿠키에는 가리지 않은 값이 있다. 폼 토큰은 "가린 값 + 무작위 값"이라(14단계), 무작위 값을 0 32개로 두면 쿠키 값 그대로 만들 수 있다
csrf_cookie() { awk '$6 == "csrf_cookie_name" { v = $7 } END { printf "%s%032d", v, 0 }' "$JAR"; }

# ---------- 공개 주소 ----------
next
for path in /.env /.env.example /.git/config /.git/HEAD /.gitattributes /scripts/check-admin.sh /docker-compose.yml \
            /docker/nginx/php.conf /README.md /CLAUDE.md /composer.json /app-ci4/.env /app-ci4/composer.json /app-ci4/spark \
            /app-ci4/writable/logs/ /writable/ /legacy/inc/bootstrap.php /inc/bootstrap.php /storage/ /storage/review-photos/ \
            /shared/src/Db.php /phpinfo.php /info.php /index.php/admin /admin/../.env /assets/../../.env /server-status; do
    req GET "${PUBLIC}${path}"
    # 루트 위로 올라가는 주소(../)는 nginx가 400으로 먼저 거절한다. 둘 다 내용 없이 막힌 것
    [ "$STATUS" = 404 ] || [ "$STATUS" = 400 ] || fail "${path} 는 404(또는 400)여야 함"
    grep -qE "$LEAK" "$BODY" && fail "${path} 404 화면에 내부 정보"
done
pass "숨길 파일·폴더 27개 모두 404(../ 주소는 400), 내부 정보 없음"

next
for path in "/products?page[]=1" "/products?q[]=a" "/products?category[]=gpu" "/products?sort[]=x" "/products?spec[1]=abc" \
            "/products?page=99999999999999999999" "/products/99999999999999999999" "/products/abc" "/products/1?x[]=1" \
            "/builder?cpu[]=1" "/builder?pick[]=cpu" "/builder/s/%27%22" "/compare?x[]=1" "/api/builder/check?cpu[]=1" \
            "/login.php?return[]=x" "/login.php?return=//evil.example" "/register.php?email[]=1" "/cart.php?id[]=1" \
            "/mypage.php?x[]=1" "/review_photo.php?id[]=1" "/admin/login?return[]=x" "/admin/login?return=//evil.example" \
            "/checkout?x[]=1" "/orders/%27"; do
    req GET "${PUBLIC}${path}"
    [ "$STATUS" -lt 500 ] || fail "${path} 가 ${STATUS}"
    grep -qE "$LEAK" "$BODY" && fail "${path} 응답에 내부 정보"
done
pass "이상한 입력 24가지: 500 없음, 서버 경로·SQL·PHP 오류 문구 없음"

next
for path in / /products /admin/login /assets/css/shop.css /no-such-page; do
    req GET "${PUBLIC}${path}"
    [ "$(header X-Content-Type-Options)" = nosniff ] || fail "${path} X-Content-Type-Options: nosniff 없음"
    [ "$(header X-Frame-Options)" = DENY ] || fail "${path} X-Frame-Options: DENY 없음"
    [ "$(header Referrer-Policy)" = strict-origin-when-cross-origin ] || fail "${path} Referrer-Policy 없음"
    [[ "$(header X-Robots-Tag)" == *noindex* ]] || fail "${path} X-Robots-Tag: noindex 없음 (시뮬레이션 쇼핑몰이 검색에 올라가지 않게)"
    server="$(header Server)"
    [[ "$server" =~ [0-9] ]] && fail "${path} Server 머리글에 버전: ${server}"
    [ -z "$(header X-Powered-By)" ] || fail "${path} X-Powered-By 머리글이 보임"
done
pass "보안 머리글 4개 (메인·CI4 목록·관리자 로그인·CSS·없는 주소), 서버 버전 숨김"

next
: > "$JAR"
cookies=0
for path in / /products /products/1 /admin/login; do
    req GET "${PUBLIC}${path}"
    while IFS= read -r line; do
        cookies=$((cookies + 1))
        name="${line%%=*}"
        [[ "${line,,}" == *"; secure"* ]] || fail "${path} 쿠키 ${name} 에 Secure 없음: ${line}"
        [[ "${line,,}" == *"; httponly"* ]] || fail "${path} 쿠키 ${name} 에 HttpOnly 없음: ${line}"
    done < <(grep -i '^set-cookie:' "$HDR" | sed 's/^[^:]*: *//' | tr -d '\r')
done
[ "$cookies" -ge 3 ] || fail "검사한 쿠키가 ${cookies}개뿐 (레거시 세션·CI4 CSRF·방문자 쿠키가 나와야 함)"
pass "공개 화면 쿠키 ${cookies}개 모두 Secure·HttpOnly"

next
assets=0
for path in / /products "/products?category=gpu" /products/1 /builder /admin/login /login.php; do
    req GET "${PUBLIC}${path}" --compressed   # gzip을 받을 수 있다고 알리고, 받은 뒤 풀어서 $BODY에 둔다
    [ "$(header Content-Encoding)" = gzip ] || fail "${path} 가 압축되지 않음"
    [[ "$(header Cache-Control)" == *no-store* ]] || fail "${path} 화면을 브라우저가 보관하면 안 됨 (로그인한 사람마다 다른 내용)"
    # 화면이 부르는 우리 CSS·JS는 모두 버전이 붙어 있어야 한다: 없으면 고친 뒤에도 옛 파일이 쓰일 수 있다
    while IFS= read -r asset; do
        assets=$((assets + 1))
        [[ "$asset" == *'?v='* ]] || fail "${path} 의 ${asset} 에 버전(?v=)이 없음"
    done < <(grep -oE '(href|src)="/assets/[^"]+"' "$BODY" | sed 's/^[^"]*"//;s/"$//')
done
[ "$assets" -ge 10 ] || fail "화면에서 찾은 CSS·JS가 ${assets}개뿐"
for path in /assets/css/shop.css /assets/js/admin-charts.js; do
    req GET "${PUBLIC}${path}?v=1" --compressed
    [ "$STATUS" = 200 ] && [ "$(header Content-Encoding)" = gzip ] || fail "${path} 가 압축되지 않음"
    [ "$(header Cache-Control)" = max-age=31536000 ] || fail "${path}?v=1 은 1년 보관이어야 함"
    [ "$(header X-Content-Type-Options)" = nosniff ] || fail "${path}?v=1 에 보안 머리글이 없음"
    req GET "${PUBLIC}${path}"
    [ -z "$(header Cache-Control)" ] || fail "버전 없는 ${path} 에 보관 기간이 붙음"
    [ -z "$(header Content-Encoding)" ] || fail "압축을 못 받는 브라우저에 압축해서 보냄"
done
req GET "${PUBLIC}/products?v=1"
[[ "$(header Cache-Control)" == *no-store* ]] || fail "화면 주소에 ?v=1을 붙이면 보관됨"
pass "화면 7개와 CSS·JS 압축, 버전 붙은 CSS·JS만 1년 보관"

# ---------- 관리자 권한 (개발 문) ----------
next
printf '%s\n' "$PASSWORD" | spark admin:create --email "$VIEWER_EMAIL" --name "'공개 점검 조회'" --role viewer >/dev/null || { echo "viewer 만들기 실패"; exit 1; }
: > "$JAR"
req GET "${ADMIN}/admin/login"
req POST "${ADMIN}/admin/login" --data-urlencode "csrf_test_name=$(csrf_cookie)" \
    --data-urlencode "email=${VIEWER_EMAIL}" --data-urlencode "password=${PASSWORD}"
[ "$STATUS" = 303 ] || fail "임시 viewer 로그인 실패"
req GET "${ADMIN}/admin"
[ "$STATUS" = 200 ] || fail "viewer가 관리자 첫 화면을 못 엶"
pass "임시 조회 전용 관리자로 로그인"

next
# spark routes 표에서 POST admin/… 주소를 뽑고, 번호 자리는 1, 글자 자리는 X로 채운다 (권한 검사는 대상을 읽기 전에 거절한다)
mapfile -t routes < <(spark routes 2>/dev/null | awk -F'|' '$2 ~ /POST/ { gsub(/ /, "", $3); if ($3 ~ /^admin\//) print $3 }' \
    | sed -e 's#(\[0-9\]+)#1#g' -e 's#(\[^/\]+)#X#g')
checked=0
for route in "${routes[@]}"; do
    case "$route" in admin/login|admin/logout) continue ;; esac
    req POST "${ADMIN}/${route}" --data-urlencode "csrf_test_name=$(csrf_cookie)"
    if [ "$route" = admin/password ]; then
        # 누구나 자기 비밀번호는 바꿀 수 있는 화면 → 빈 입력은 422로 거부되고 아무것도 바뀌지 않아야 한다
        [ "$STATUS" = 422 ] || fail "POST /${route} (빈 입력) 은 422여야 함"
    else
        [ "$STATUS" = 403 ] || fail "조회 전용 관리자의 POST /${route} 가 403이 아님"
    fi
    checked=$((checked + 1))
done
[ "$checked" -ge 20 ] || fail "관리자 POST 주소가 ${checked}개만 나옴 (spark routes 읽기 실패?)"
logs=$(sql_one "SELECT COUNT(*) FROM admin_action_logs WHERE admin_id = (SELECT id FROM admins WHERE email = ?)" "$VIEWER_EMAIL")
[ "$logs" = 0 ] || fail "조회 전용 관리자의 작업 로그가 ${logs}줄 생김 (무언가 바뀜)"
pass "관리자 POST ${checked}개: 바꾸는 요청은 전부 403, 비밀번호 빈 입력 422, 작업 로그 0줄"

echo "ALL CHECKS PASSED"
