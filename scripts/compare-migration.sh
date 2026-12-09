#!/usr/bin/env bash
#
# 레거시 → CI4 이관 전후 비교 (5단계 Task 4~5, 기준 고정은 Task 11)
#
# 무엇을: 정해 둔 주소 목록을 열고, 화면에서 의미 있는 값만 뽑아 한 파일로 남긴다.
#         상태 코드, 제목, 선택한 카테고리·검색어, 개수, 상품 번호·이름·재고 문구·가격 글자, 정렬·페이지 링크,
#         빈 화면·404 문구, 담기 후 돌아올 주소. HTML 들여쓰기·줄바꿈처럼 의미 없는 차이는 보지 않는다.
# 왜:     주소를 바꾸지 않고 처리하는 쪽만 바꾸므로(이관 원칙 1·2), "옮기기 전과 같은 결과"를 사람 눈이 아니라 파일 차이로 확인한다.
#         이관 전에 레거시 상태를 먼저 기록해 두고, 옮긴 뒤 같은 스크립트로 차이가 0줄인지 본다.
# 실행:   docker compose exec php bash /var/www/scripts/compare-migration.sh record /var/www/docs/results/<파일> [list|detail]   (기준 기록)
#         docker compose exec php bash /var/www/scripts/compare-migration.sh check  /var/www/docs/results/<파일> [list|detail]   (기준과 비교, 차이 있으면 종료 코드 1)
#         list = 상품 목록 주소(Task 4, 기본값), detail = 상품 상세 주소(Task 5)
# 전제:   CatalogSeeder 샘플 데이터. 비로그인으로 본다 (로그인 머리글의 로그아웃 버튼은 예상된 차이: ADR 002)
# 일부러 보지 않는 것 (예상된 차이, docs/migration.md에 기록):
#   - 담기 폼의 주소(action)와 CSRF 칸: 이관한 화면의 POST는 CI4가 받는다 (ADR 002)
#   - 특가 남은 시간(초 단위로 줄어드는 숫자): 실행 시각마다 다르다. 끝나는 시각 글자는 본다
#   - 상세의 스펙표: 이관하면서 새로 붙인 것 (Task 5). 내용은 phpunit이 확인한다
#   - 목록 줄·상세의 "비교 담기" 폼과 비교함 막대: 새로 붙인 것 (Task 7). 돌아갈 주소는 담기 폼 안의 것만 본다
# 기준 고정 (Task 11): 기준 파일에는 DealSeeder 특가(RTX 4060 Ti, "12월 10일 12:44까지")가 들어 있다. 레거시 화면을 지워 기준을
#   다시 기록할 수 없으므로, 실행하는 동안만 그 특가를 "다음에 오는 12월 10일 12:44:30"까지로 맞추고 끝나면 원래 값으로 되돌린다
#   (화면 글자는 연도 없이 "n월 j일 H:i"라 같은 글자가 나온다). 특가가 이미 끝났어도 언제든 "차이 0줄"을 다시 확인할 수 있다
#
set -u

MODE="${1:-}"
FILE="${2:-}"
SET="${3:-list}"
if { [ "$MODE" != record ] && [ "$MODE" != check ]; } || [ -z "$FILE" ] || { [ "$SET" != list ] && [ "$SET" != detail ]; }; then
    echo "사용: compare-migration.sh record|check <결과 파일> [list|detail]" >&2
    exit 2
fi

BASE="${BASE_URL:-http://nginx}"
BODY="$(mktemp)"
OUT="$(mktemp)"
EXTRACT="$(mktemp --suffix=.php)"

# 값 조회·임시 특가용 (check-legacy-shop.sh와 같은 방식: 공유 클래스 Db로 개발 DB, 값은 바인딩)
sql_one() {
    php -r 'require "/var/www/shared/src/Db.php";
        $stmt = BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare($argv[1]);
        $stmt->execute(array_slice($argv, 2));
        echo $stmt->fetchColumn();' -- "$@"
}

# 특가 표시도 비교하려고 임시 특가를 하나 둔다. 끝 시각을 고정해 "몇 월 며칠까지" 글자가 실행마다 같게 한다
DEAL_PRODUCT=$(sql_one "SELECT id FROM products WHERE name LIKE ?" "%RX 7600 Fighter%")
DEAL_ID=$(php -r 'require "/var/www/shared/src/Db.php";
    $pdo = BuildMate\Shared\Db::connect(getenv("DB_NAME"));
    $now = date("Y-m-d H:i:s");
    $pdo->prepare("INSERT INTO special_deals (product_id, deal_price, starts_at, ends_at, created_at, updated_at) VALUES (?, 299000, ?, ?, ?, ?)")
        ->execute([$argv[1], date("Y-m-d H:i:s", time() - 60), "2099-12-31 23:59:00", $now, $now]);
    echo $pdo->lastInsertId();' -- "$DEAL_PRODUCT")

# 기준 고정: DealSeeder 특가를 기록 당시 끝 시각 글자로 맞춘다 (위 "기준 고정"). 원래 시작·끝 시각은 끝날 때 되돌린다
SEED_DEAL_UNTIL='12-10 12:44:30'   # 기준 파일을 기록할 때의 끝 시각 (연도 없이 월-일 시각)
SEED_DEAL=$(sql_one "SELECT CONCAT(d.id, '|', d.starts_at, '|', d.ends_at) FROM special_deals d JOIN products p ON p.id = d.product_id
    WHERE p.name LIKE ? AND d.deal_price = 469000 ORDER BY d.id LIMIT 1" "%RTX 4060 Ti WINDFORCE%")
if [ -n "$SEED_DEAL" ]; then
    IFS='|' read -r SEED_DEAL_ID SEED_DEAL_STARTS SEED_DEAL_ENDS <<< "$SEED_DEAL"
    php -r 'require "/var/www/shared/src/Db.php";
        $now  = time();
        $ends = strtotime(date("Y", $now) . "-" . $argv[2]);
        if ($ends <= $now + 3600) {   // 올해 날짜가 지났거나 곧이면 내년의 같은 날짜·시각 (실행 중에 끝나지 않게 1시간 여유)
            $ends = strtotime((date("Y", $now) + 1) . "-" . $argv[2]);
        }
        BuildMate\Shared\Db::connect(getenv("DB_NAME"))->prepare("UPDATE special_deals SET starts_at = LEAST(starts_at, ?), ends_at = ? WHERE id = ?")
            ->execute([date("Y-m-d H:i:s", $now - 60), date("Y-m-d H:i:s", $ends), $argv[1]]);' -- "$SEED_DEAL_ID" "$SEED_DEAL_UNTIL"
else
    echo "참고: DealSeeder 특가가 없어 기준 고정을 건너뜀 (기준 파일의 RTX 4060 Ti 특가 줄이 차이로 나온다)" >&2
fi

cleanup() {
    rm -f "$BODY" "$OUT" "$EXTRACT"
    sql_one "DELETE FROM special_deals WHERE id = ?" "$DEAL_ID" >/dev/null 2>&1 || true
    if [ -n "$SEED_DEAL" ]; then
        sql_one "UPDATE special_deals SET starts_at = ?, ends_at = ? WHERE id = ?" "$SEED_DEAL_STARTS" "$SEED_DEAL_ENDS" "$SEED_DEAL_ID" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

# HTML에서 비교할 값만 뽑는 PHP (DOM으로 읽으므로 들여쓰기·속성 순서 차이는 보지 않는다)
cat > "$EXTRACT" <<'PHP'
<?php
libxml_use_internal_errors(true);
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="utf-8"?>' . file_get_contents($argv[1]));
$x = new DOMXPath($dom);
$cls = static fn (string $c): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$c} ')";
$text = static fn (?DOMNode $n): string => $n === null ? '' : trim(preg_replace('/\s+/u', ' ', $n->textContent));
$one = static fn (string $q): ?DOMNode => $x->query($q)->item(0);

// 실행 시각마다 달라지는 특가 남은 시간 숫자는 지운다
foreach (iterator_to_array($x->query("//*[{$cls('deal-clock')}]")) as $clock) {
    $clock->parentNode->removeChild($clock);
}

$lines   = [];
$lines[] = 'title: ' . $text($one('//title'));
$lines[] = 'category: ' . ($one("//nav[{$cls('cat-strip')}]//a[@aria-current]")?->getAttribute('href') ?? '-');
$lines[] = 'search: ' . ($one("//form[{$cls('search')}]//input[@name='q']")?->getAttribute('value') ?? '');
$lines[] = 'h1: ' . $text($one('//main//h1'));
if (($note = $one("//*[{$cls('search-note')}]")) !== null) {
    $lines[] = 'note: ' . $text($note);
}
foreach ($x->query("//nav[{$cls('sort')}]/a") as $a) {
    $lines[] = 'sort: ' . $text($a) . ' ' . $a->getAttribute('href') . ($a->hasAttribute('aria-current') ? ' [현재]' : '');
}
foreach ($x->query("//div[{$cls('row')}]") as $row) {
    $name   = $x->query(".//a[{$cls('name')}]", $row)->item(0);
    // 담기 폼 안의 돌아갈 주소만 (Task 7에서 줄마다 "비교 담기" 폼이 생겨, 품절 줄에서 그 폼 값을 읽지 않게 좁힘)
    $return = $x->query(".//form[contains(@action, '/cart')]//input[@name='return']", $row)->item(0);
    $lines[] = 'row: ' . implode(' | ', [
        $name?->getAttribute('href'),
        $text($x->query(".//*[{$cls('brand')}]", $row)->item(0)),
        $text($name),
        $text($x->query(".//*[{$cls('stock')}]", $row)->item(0)),
        $text($x->query(".//*[{$cls('price')}]", $row)->item(0)),
        $text($x->query('.//button', $row)->item(0)) . ($return !== null ? ' → ' . $return->getAttribute('value') : ''),
    ]);
}
if (($empty = $one("//main//*[{$cls('empty')}]")) !== null) {
    $lines[] = 'empty: ' . $text($empty);
    foreach ($x->query('.//a', $empty) as $a) {
        $lines[] = 'empty-link: ' . $a->getAttribute('href');
    }
}
foreach ($x->query("//nav[{$cls('pager')}]/a") as $a) {
    $lines[] = 'page: ' . $text($a) . ' ' . $a->getAttribute('href') . ($a->hasAttribute('aria-current') ? ' [현재]' : '');
}

// 상품 상세 (Task 5). 상세(.detail)가 있을 때만 뽑으므로 목록 기준 파일은 그대로다
if (($buy = $one("//div[{$cls('detail')}]")) !== null) {
    foreach ($x->query("//div[{$cls('crumb')}]/a") as $a) {
        $lines[] = 'crumb: ' . $text($a) . ' ' . $a->getAttribute('href');
    }
    $lines[] = 'icon: ' . ($x->query(".//div[{$cls('thumb')}]//use", $buy)->item(0)?->getAttribute('href') ?? '-');
    foreach (['brand', 'price', 'deal-rule', 'stock'] as $c) {
        $lines[] = "{$c}: " . $text($x->query(".//*[{$cls($c)}]", $buy)->item(0));
    }
    $qty    = $x->query(".//input[@name='quantity']", $buy)->item(0);
    $return = $x->query(".//*[{$cls('buy-box')}]//input[@name='return']", $buy)->item(0);   // 담기 칸 안만 (Task 7 비교 담기 폼 제외)
    $lines[] = 'buy: ' . $text($x->query(".//*[{$cls('buy-box')}]//button", $buy)->item(0))
        . ($x->query(".//*[{$cls('buy-box')}]//button[@disabled]", $buy)->length > 0 ? ' [비활성]' : '')
        . ($qty !== null ? " 수량 {$qty->getAttribute('value')}~{$qty->getAttribute('max')}" : '')
        . ($return !== null ? ' → ' . $return->getAttribute('value') : '');
}
if (($desc = $one("//section[{$cls('desc')}]")) !== null) {
    $lines[] = 'desc: ' . $text($desc);
}
if (($reviews = $one("//section[{$cls('reviews')}]")) !== null) {
    $lines[] = 'reviews: ' . $text($x->query('.//h2', $reviews)->item(0));
    $avg = $x->query(".//*[{$cls('reviews-average')}]", $reviews)->item(0);
    if ($avg !== null) {
        $lines[] = 'average: ' . $text($avg) . ' ' . ($x->query(".//*[@role='img']", $avg)->item(0)?->getAttribute('aria-label') ?? '');
    }
    foreach ($x->query(".//li[{$cls('review')}]", $reviews) as $li) {
        $pins   = $x->query(".//*[{$cls('pins')}]", $li)->item(0);
        $on     = $x->query(".//*[{$cls('pins')}]/span[{$cls('is-on')}]", $li)->length;
        $photos = [];
        foreach ($x->query(".//*[{$cls('review-photos')}]//img", $li) as $img) {
            $photos[] = $img->getAttribute('src') . ' ' . $img->getAttribute('alt');
        }
        $lines[] = 'review: ' . implode(' | ', [
            $text($x->query(".//*[{$cls('review-meta')}]", $li)->item(0)),
            ($pins?->getAttribute('aria-label') ?? '') . " 접점 {$on}",
            $text($x->query(".//*[{$cls('review-text')}]", $li)->item(0)),
            implode(', ', $photos),
            $text($x->query(".//*[{$cls('review-reply')}]", $li)->item(0)),
        ]);
    }
    foreach (['reviews-empty', 'reviews-note'] as $c) {
        if (($n = $x->query(".//*[{$cls($c)}]", $reviews)->item(0)) !== null) {
            $lines[] = "{$c}: " . $text($n);
        }
    }
}
echo implode("\n", $lines), "\n";
PHP

# 비교할 주소: "경로|쿼리 값1|쿼리 값2..." (쿼리 값은 curl이 URL 인코딩한다. 한글·공백·특수문자 그대로 적는다)
URLS=(
    '/products'
    '/products|category=cpu' '/products|category=mainboard' '/products|category=memory' '/products|category=gpu'
    '/products|category=storage' '/products|category=psu' '/products|category=case'
    '/products|category=gpu|sort=price_asc' '/products|category=gpu|sort=price_desc' '/products|category=gpu|sort=name'
    '/products|category=gpu|sort=new' '/products|category=gpu|sort=id;DROP TABLE products'
    '/products|page=2' '/products|page=0' '/products|page=abc' '/products|page=999' '/products|page[]=1'
    '/products|q=삼성 990' '/products|q=990' '/products|q=  RTX   4070  ' '/products|q=%' '/products|q=_' '/products|q=a_b'
    '/products|q=<script>alert(1)</script>' "/products|q=' OR 1=1 --"
    '/products|q=가나다라마바사아자차카타파하가나다라마바사아자차카타파하가나다라마바사아자차카타파하가나다라마바사아자차카타파하'
    '/products|q=RTX 4070 SUPER 벤투스 2X OC D6X 12GB' '/products|q=없는상품이름'
    '/products|q=RX 7600' '/products|category=gpu|q=RTX|sort=price_desc'
    '/products|category=nope' '/products|category[]=gpu' '/products|q[]=RTX' '/products|category=psu|q=없는상품이름'
)

# 상세 주소 (Task 5): 보통 상품, 특가 + 리뷰(숨긴 리뷰·관리자 답변 포함) 상품, 위 임시 특가 상품, 품절 2개,
# 숨긴 상품·없는 번호·0·앞에 0이 붙은 번호·아주 큰 번호(모두 같은 404 문구), 숫자가 아닌 번호(nginx 404 화면)
if [ "$SET" = detail ]; then
    HIDDEN_PRODUCT=$(sql_one "SELECT id FROM products WHERE status = 'hidden' ORDER BY id LIMIT 1")
    REVIEWED_PRODUCT=$(sql_one "SELECT product_id FROM reviews GROUP BY product_id ORDER BY COUNT(*) DESC, product_id LIMIT 1")
    URLS=('/products/1' "/products/${REVIEWED_PRODUCT}" "/products/${DEAL_PRODUCT}")
    for id in $(sql_one "SELECT GROUP_CONCAT(id ORDER BY id) FROM products WHERE stock = 0 AND status = 'on_sale'" | tr ',' ' '); do
        URLS+=("/products/${id}")
    done
    URLS+=("/products/${HIDDEN_PRODUCT}" '/products/999999' '/products/0' '/products/0012' '/products/99999999999999999999' '/products/abc')
fi

: > "$OUT"
TIMES=()
for entry in "${URLS[@]}"; do
    IFS='|' read -r -a parts <<< "$entry"
    path="${parts[0]}"
    args=()
    for kv in "${parts[@]:1}"; do args+=(--data-urlencode "$kv"); done
    # -g: page[]=1 같은 주소의 [ ]를 curl 패턴으로 해석하지 않음
    result=$(curl -s -g -G -o "$BODY" -w '%{http_code} %{time_total}' "${args[@]}" "${BASE}${path}")
    TIMES+=("${result#* }")
    {
        echo "== ${entry}"
        echo "status: ${result% *}"
        php "$EXTRACT" "$BODY"
    } >> "$OUT"
done

# 응답 시간은 참고용(파일에 넣지 않음): 개발 PC·Docker 상태에 따라 달라진다. 대량 데이터 측정은 6단계
AVG=$(printf '%s\n' "${TIMES[@]}" | awk '{ s += $1 } END { printf "%.3f", s / NR }')
echo "주소 ${#URLS[@]}개, 평균 응답 ${AVG}초"

if [ "$MODE" = record ]; then
    cp "$OUT" "$FILE"
    echo "기록함: ${FILE} ($(wc -l < "$FILE")줄)"
    exit 0
fi

if diff -u "$FILE" "$OUT"; then
    echo "차이 없음 (0줄): ${FILE}"
else
    echo "차이 있음: 위 diff (- 기준, + 지금)"
    exit 1
fi
