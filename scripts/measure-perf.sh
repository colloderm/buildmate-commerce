#!/usr/bin/env bash
# 측정 문(8082 = 운영 모드 + 측정 DB buildmate_perf)에서 주소마다 응답 시간을 잰다 (6단계 측정 원칙).
# 주소마다 첫 요청 1번은 버리고(캐시 데우기) RUNS번(기본 5) 재서 중앙값과 범위(최소~최대), 응답 크기를 적는다.
#
# 실행 (PHP 컨테이너 안, 다른 확인 스크립트와 같이):
#   docker compose exec -e PERF_ADMIN_EMAIL=… -e PERF_ADMIN_PASSWORD=… php bash /var/www/scripts/measure-perf.sh '/admin/api/stats/sales?from=2026-11-09&to=2026-12-08' …
# - /admin 주소가 있으면 측정 DB 관리자(spark admin:create, README "성능 측정 데이터")로 먼저 로그인한다. 비밀번호는 환경 변수로만 받는다(저장소에 없음)
# - 출력: 상태  중앙값 (최소~최대)  크기  주소
set -euo pipefail

BASE="${PERF_BASE:-http://nginx:8082}"
RUNS="${RUNS:-5}"
JAR="$(mktemp)"
BODY="$(mktemp)"
trap 'rm -f "$JAR" "$BODY"' EXIT

[ "$#" -gt 0 ] || { echo "사용: measure-perf.sh <주소> [주소 …]" >&2; exit 2; }

# 관리자 주소가 하나라도 있으면 로그인 (CI4 CSRF 값은 로그인 화면 HTML에서 꺼냄)
if printf '%s\n' "$@" | grep -q '^/admin'; then
    : "${PERF_ADMIN_EMAIL:?PERF_ADMIN_EMAIL이 필요합니다}" "${PERF_ADMIN_PASSWORD:?PERF_ADMIN_PASSWORD가 필요합니다}"
    curl -s -c "$JAR" -b "$JAR" -o "$BODY" "${BASE}/admin/login"
    CSRF="$(sed -n 's/.*name="csrf_test_name" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1)"
    STATUS="$(curl -s -c "$JAR" -b "$JAR" -o /dev/null -w '%{http_code}' "${BASE}/admin/login" \
        --data-urlencode "csrf_test_name=${CSRF}" --data-urlencode "email=${PERF_ADMIN_EMAIL}" --data-urlencode "password=${PERF_ADMIN_PASSWORD}")"
    [ "$STATUS" = 303 ] || [ "$STATUS" = 302 ] || { echo "관리자 로그인 실패 (HTTP ${STATUS})" >&2; exit 1; }
fi

for URL in "$@"; do
    curl -s -b "$JAR" -o /dev/null -m 300 "${BASE}${URL}"   # 버리는 첫 요청
    TIMES=()
    for _ in $(seq "$RUNS"); do
        read -r CODE TIME SIZE < <(curl -s -b "$JAR" -o /dev/null -m 300 -w '%{http_code} %{time_total} %{size_download}\n' "${BASE}${URL}")
        TIMES+=("$TIME")
    done
    SORTED="$(printf '%s\n' "${TIMES[@]}" | sort -n)"
    MEDIAN="$(sed -n "$(( (RUNS + 1) / 2 ))p" <<<"$SORTED")"
    printf '%s  %.3fs (%.3f~%.3f)  %sKB  %s\n' "$CODE" "$MEDIAN" "$(head -n1 <<<"$SORTED")" "$(tail -n1 <<<"$SORTED")" "$(( SIZE / 1024 ))" "$URL"
done
