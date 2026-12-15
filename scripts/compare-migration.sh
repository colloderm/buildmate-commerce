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
#         list = 상품 목록 주소(Task 4, 기본값), detail = 상품 상세 주소(Task 5), cart = 장바구니(10단계 Task 1)
# 전제:   CatalogSeeder 샘플 데이터. list·detail은 비로그인으로 본다 (로그인 머리글의 로그아웃 버튼은 예상된 차이: ADR 002)
# 장바구니(cart, 10단계 Task 1): 로그인과 POST가 필요해 주소 목록 대신 정해 둔 순서로 진행한다 (아래 cart_flow).
#   임시 회원 2명·임시 상품 7개(브랜드 "이관비교랩", 재고·가격 고정)·임시 특가 3개를 만들어 쓰고 끝나면 지운다.
#   개발 DB 상품·재고를 쓰지 않으므로 어느 DB에서 돌려도 같은 결과가 나온다 (빈 DB인 CI에서도).
#   POST는 응답 코드 숫자(레거시 302·400 → CI4 303·403)와 이동 주소의 쿼리를 보지 않는다(예상된 차이).
#   "이동했는지·거부됐는지", 이동한 경로, 이동 뒤 안내 글, DB 수량을 본다.
# 일부러 보지 않는 것 (예상된 차이, docs/migration.md에 기록):
#   - 담기 폼의 주소(action)와 CSRF 칸: 이관한 화면의 POST는 CI4가 받는다 (ADR 002)
#   - 특가 남은 시간(초 단위로 줄어드는 숫자): 실행 시각마다 다르다. 끝나는 시각 글자는 본다
#   - 상세의 스펙표: 이관하면서 새로 붙인 것 (Task 5). 내용은 phpunit이 확인한다
#   - 목록 줄·상세의 "비교 담기" 폼과 비교함 막대: 새로 붙인 것 (Task 7). 돌아갈 주소는 담기 폼 안의 것만 본다
# 기준 고정 (Task 11): 기준 파일에는 DealSeeder 특가(RTX 4060 Ti, "12월 10일 12:44까지")가 들어 있다. 레거시 화면을 지워 기준을
#   다시 기록할 수 없으므로, 실행하는 동안만 그 특가를 "다음에 오는 12월 10일 12:44:30"까지로 맞추고 끝나면 원래 값으로 되돌린다
#   (화면 글자는 연도 없이 "n월 j일 H:i"라 같은 글자가 나온다). 특가가 이미 끝났어도 언제든 "차이 0줄"을 다시 확인할 수 있다
# 기준 파일 두 벌 (10단계 Task 3): 목록·상세는 DB에 든 재고·리뷰·상품 번호가 그대로 화면에 나온다.
#   <파일>.txt       = 레거시 화면에서 기록, 로컬 개발 DB용 (이관이 같다는 근거)
#   <파일>-fresh.txt = 막 시드한 DB용, GitHub Actions가 PR마다 쓴다. 레거시를 지운 뒤라 CI4 화면에서 기록했다
#   목록·상세 화면을 일부러 바꿨으면 -fresh 기준을 다시 기록한다: 비어 있는 측정 DB(buildmate_perf, 주소 8082)에
#   .github/workflows/ci.yml "개발 DB 준비"와 같은 순서로 migrate·시더를 돌리고(-e DB_NAME=buildmate_perf),
#   docker compose exec -e DB_NAME=buildmate_perf -e BASE_URL=http://nginx:8082 php bash /var/www/scripts/compare-migration.sh record <파일>-fresh.txt list|detail
#
set -u

MODE="${1:-}"
FILE="${2:-}"
SET="${3:-list}"
if { [ "$MODE" != record ] && [ "$MODE" != check ]; } || [ -z "$FILE" ] || { [ "$SET" != list ] && [ "$SET" != detail ] && [ "$SET" != cart ]; }; then
    echo "사용: compare-migration.sh record|check <결과 파일> [list|detail|cart]" >&2
    exit 2
fi

BASE="${BASE_URL:-http://nginx}"
BODY="$(mktemp)"
OUT="$(mktemp)"
EXTRACT="$(mktemp --suffix=.php)"
CART_PHP="$(mktemp --suffix=.php)"   # 장바구니 묶음의 임시 데이터 만들기·지우기·조회 (아래 cart_flow)
JAR="$(mktemp)"                      # 장바구니 묶음의 로그인 쿠키
HDR="$(mktemp)"                      # 응답 머리글 (이동 주소)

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
    if [ "$SET" = cart ]; then
        php "$CART_PHP" clean >/dev/null 2>&1 || true   # 중간에 실패해도 임시 회원·상품·특가·선점을 지운다
    fi
    rm -f "$BODY" "$OUT" "$EXTRACT" "$CART_PHP" "$JAR" "$HDR"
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

// 장바구니 (10단계 Task 1). 두 번째 인자가 cart일 때만: list·detail 기준 파일은 그대로다
if (($argv[2] ?? '') === 'cart') {
    $badge   = $one("//a[@href='/cart.php']/span[{$cls('cart-count')}]");
    $lines[] = 'badge: ' . ($badge === null ? '없음' : $text($badge));
    foreach ($x->query("//p[{$cls('flash')}]") as $flash) {
        $link    = $x->query('.//a', $flash)->item(0);
        $lines[] = 'flash: ' . $flash->getAttribute('class') . ' | ' . $text($flash) . ($link !== null ? ' → ' . $link->getAttribute('href') : '');
    }
    foreach ($x->query("//div[{$cls('cart-row')}]") as $row) {
        $name  = $x->query(".//*[{$cls('name')}]", $row)->item(0);
        $qty   = $x->query(".//input[@name='quantity']", $row)->item(0);
        $forms = [];
        foreach ($x->query('.//form', $row) as $form) {
            $forms[] = $form->getAttribute('method') . ' ' . $form->getAttribute('action') . ' '
                . ($x->query(".//input[@name='action']", $form)->item(0)?->getAttribute('value') ?? '-') . ' ' . $text($x->query('.//button', $form)->item(0));
        }
        $lines[] = 'cart-row: ' . implode(' | ', [
            $x->query("self::*[{$cls('is-blocked')}]", $row)->length > 0 ? '막힘' : '주문 가능',
            $x->query(".//*[{$cls('thumb')}]//use", $row)->item(0)?->getAttribute('href') ?? '-',
            $text($x->query(".//*[{$cls('brand')}]", $row)->item(0)),
            $text($name),
            $name?->getAttribute('href') ?: '링크 없음',
            $text($x->query(".//*[{$cls('unit-price')} or {$cls('price')}]", $row)->item(0)),
            $text($x->query(".//*[{$cls('cart-issue')}]", $row)->item(0)),
            $qty === null ? '수량 칸 없음' : "수량 {$qty->getAttribute('value')} ({$qty->getAttribute('min')}~{$qty->getAttribute('max')})",
            $text($x->query(".//*[{$cls('line-total')}]", $row)->item(0)),
            implode(', ', $forms),
        ]);
    }
    if (($summary = $one("//aside[{$cls('cart-summary')}]")) !== null) {
        foreach ($x->query('./*', $summary) as $n) {
            $lines[] = 'summary: ' . $n->nodeName . ($n->getAttribute('href') !== '' ? ' ' . $n->getAttribute('href') : '') . ' ' . $text($n);
        }
    }
}
echo implode("\n", $lines), "\n";
PHP

# 장바구니 묶음의 임시 데이터 (10단계 Task 1). 사용: php "$CART_PHP" setup|fill|item|qty|clean [값...]
# 값은 모두 바인딩. 이름·가격·재고가 고정이라 기준 파일이 실행마다 같다(상품 번호는 아래에서 이름표로 바꾼다)
cat > "$CART_PHP" <<'PHP'
<?php
require '/var/www/shared/src/Db.php';
$pdo    = BuildMate\Shared\Db::connect(getenv('DB_NAME'));
$now    = date('Y-m-d H:i:s');
$brand  = '이관비교랩';
$emails = ['compare-cart-a@buildmate.local', 'compare-cart-b@buildmate.local'];
$one    = static function (string $sql, array $params) use ($pdo) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};

switch ($argv[1] ?? '') {
    case 'setup':   // 회원 2명·상품 7개·특가 3개 → "회원A 회원B 상품1 … 상품7"
        $hash   = password_hash($argv[2], PASSWORD_DEFAULT);
        $member = $pdo->prepare('INSERT INTO members (email, password_hash, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
        $member->execute([$emails[0], $hash, '비교회원A', $now, $now]);
        $ids = [(int) $pdo->lastInsertId()];
        $member->execute([$emails[1], $hash, '비교회원B', $now, $now]);
        $ids[] = (int) $pdo->lastInsertId();

        $category = $one('SELECT id FROM categories WHERE slug = ?', ['gpu']);
        $product  = $pdo->prepare('INSERT INTO products (category_id, name, brand, price, stock, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $deal     = $pdo->prepare('INSERT INTO special_deals (product_id, deal_price, starts_at, ends_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
        // [이름, 정가, 재고, 상태, 특가 가격]: 레거시 cart.php의 판단 갈래를 하나씩 (특가 끝 시각은 고정해 화면 글자가 같게)
        $rows = [
            ['이관 비교 일반 상품', 100000, 10, 'on_sale', null],
            ['이관 비교 특가 상품', 200000, 5, 'on_sale', 150000],
            ['이관 비교 특가 두 개', 300000, 5, 'on_sale', 240000],
            ['이관 비교 이미 산 특가', 50000, 5, 'on_sale', 40000],
            ['이관 비교 품절 상품', 60000, 0, 'on_sale', null],
            ['이관 비교 재고 부족', 70000, 2, 'on_sale', null],
            ['이관 비교 판매 중지', 80000, 5, 'hidden', null],
        ];
        $dealIds = [];
        foreach ($rows as [$name, $price, $stock, $status, $dealPrice]) {
            $product->execute([$category, $name, $brand, $price, $stock, $status, $now, $now]);
            $ids[] = $productId = (int) $pdo->lastInsertId();
            if ($dealPrice !== null) {
                $deal->execute([$productId, $dealPrice, date('Y-m-d H:i:s', time() - 60), '2099-12-31 23:59:00', $now, $now]);
                $dealIds[$productId] = (int) $pdo->lastInsertId();
            }
        }
        // "이미 산 특가": 그 특가의 선점이 consumed(주문에 쓰임)로 남아 있으면 SpecialDeals::purchasedBy가 산 것으로 본다
        $pdo->prepare("INSERT INTO stock_reservations (member_id, product_id, quantity, deal_id, status, expires_at, created_at, updated_at) VALUES (?, ?, 1, ?, 'consumed', ?, ?, ?)")
            ->execute([$ids[0], $ids[5], $dealIds[$ids[5]], $now, $now, $now]);
        echo implode(' ', $ids), "\n";
        break;

    case 'fill':    // 장바구니 담기: 회원 A에 7종, 회원 B에 판매 중지 상품 하나 (같은 시각이라 화면 순서는 항목 번호 역순)
        [, , $a, $b] = $argv;
        $products = array_slice($argv, 4);
        $cart = $pdo->prepare('INSERT INTO cart_items (member_id, product_id, quantity, created_at, updated_at) VALUES (?, ?, ?, ?, ?)');
        foreach ([2, 1, 2, 1, 1, 3, 1] as $i => $quantity) {   // 특가 두 개 = 2, 재고 부족 = 재고 2보다 많은 3
            $cart->execute([$a, $products[$i], $quantity, $now, $now]);
        }
        $cart->execute([$b, $products[6], 1, $now, $now]);
        break;

    case 'item':    // 회원·상품 → 장바구니 항목 번호
        echo $one('SELECT id FROM cart_items WHERE member_id = ? AND product_id = ?', [$argv[2], $argv[3]]), "\n";
        break;

    case 'qty':     // 항목 번호 → 지금 수량 (없으면 "없음")
        $quantity = $one('SELECT quantity FROM cart_items WHERE id = ?', [$argv[2]]);
        echo $quantity === false ? '없음' : $quantity, "\n";
        break;

    case 'clean':   // 지난 실행이 남긴 것까지: 선점 → 특가 → 회원(장바구니·로그인 토큰은 CASCADE) → 상품
        foreach ([
            'DELETE sr FROM stock_reservations sr JOIN products p ON p.id = sr.product_id WHERE p.brand = ?' => [$brand],
            'DELETE sr FROM stock_reservations sr JOIN members m ON m.id = sr.member_id WHERE m.email IN (?, ?)' => $emails,
            'DELETE d FROM special_deals d JOIN products p ON p.id = d.product_id WHERE p.brand = ?' => [$brand],
            'DELETE FROM members WHERE email IN (?, ?)' => $emails,
            'DELETE FROM products WHERE brand = ?' => [$brand],
        ] as $sql => $params) {
            $pdo->prepare($sql)->execute($params);
        }
        break;

    default:
        fwrite(STDERR, "모르는 명령\n");
        exit(2);
}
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
    # 새로 시드한 DB(CI)에는 리뷰가 없다 → 기준 파일과 같은 특가 상품(RTX 4060 Ti)을 연다. 비워 두면 /products/(목록)가 열린다
    [ -n "$REVIEWED_PRODUCT" ] || REVIEWED_PRODUCT=$(sql_one "SELECT id FROM products WHERE name LIKE ?" "%RTX 4060 Ti WINDFORCE%")
    URLS=('/products/1' "/products/${REVIEWED_PRODUCT}" "/products/${DEAL_PRODUCT}")
    for id in $(sql_one "SELECT GROUP_CONCAT(id ORDER BY id) FROM products WHERE stock = 0 AND status = 'on_sale'" | tr ',' ' '); do
        URLS+=("/products/${id}")
    done
    URLS+=("/products/${HIDDEN_PRODUCT}" '/products/999999' '/products/0' '/products/0012' '/products/99999999999999999999' '/products/abc')
fi

: > "$OUT"
TIMES=()

# ----- 장바구니 묶음 (10단계 Task 1) -----
CART_PW='compare-cart-pass-1'   # 실행하는 동안만 있는 임시 회원의 비밀번호 (끝나면 회원째 지운다)

# 요청 하나: STATUS, TIME, BODY, HDR를 채운다. 값을 넘기면 POST (값은 curl이 URL 인코딩)
creq() {
    local path=$1 result
    shift
    result=$(curl -s -g -o "$BODY" -D "$HDR" -b "$JAR" -c "$JAR" -w '%{http_code} %{time_total}' "$@" "${BASE}${path}")
    STATUS=${result% *}
    TIME=${result#* }
}
# 이동 주소에서 앞의 http://호스트를 뗀다 (CI4는 절대 주소를 준다)
location_path() { grep -i '^location:' "$HDR" | head -n 1 | tr -d '\r' | sed -E 's/^[Ll]ocation: *//; s#^https?://[^/]+##'; }

cart_login() {   # 새 쿠키로 레거시 로그인 (로그인 화면은 이관 대상이 아니다)
    : > "$JAR"
    creq /login.php
    local csrf
    csrf=$(sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' "$BODY" | head -n 1)
    creq /login.php --data-urlencode "_csrf=${csrf}" --data-urlencode "email=$1" --data-urlencode "password=${CART_PW}" --data-urlencode "return=/cart.php"
    [ "$STATUS" = 302 ] || { echo "임시 회원 로그인 실패: $1 ($STATUS)" >&2; exit 1; }
}

cart_page() {    # 장바구니 화면을 열어 뽑은 값을 남긴다
    creq /cart.php
    { echo "== GET /cart.php (${1})"; echo "status: ${STATUS}"; php "$EXTRACT" "$BODY" cart; } >> "$OUT"
}

# POST 하나. 사용: cart_post "설명" yes|no 확인할항목번호 키=값...
# 매번 화면을 다시 열어 그 화면의 CSRF 칸(레거시 _csrf, CI4 csrf_test_name)을 그대로 보낸다 (CI4는 요청마다 토큰이 바뀐다)
cart_post() {
    local label=$1 token=$2 item=$3 field to args=()
    shift 3
    creq /cart.php
    field=$(sed -n 's/.*name="\(_csrf\|csrf_test_name\)" value="\([^"]*\)".*/\1=\2/p' "$BODY" | head -n 1)
    for kv in "$@"; do args+=(--data-urlencode "$kv"); done
    [ "$token" = yes ] && args+=(--data-urlencode "$field")
    creq /cart.php "${args[@]}"
    {
        echo "== POST /cart.php (${label})"
        case "$STATUS" in
            3??) to=$(location_path)
                 echo "result: 이동 ${to%%\?*}"
                 creq "$to"
                 php "$EXTRACT" "$BODY" cart | grep '^flash: ' || echo 'flash: 없음' ;;
            4??) echo 'result: 거부됨' ;;
            *)   echo "result: status ${STATUS}" ;;
        esac
        echo "qty: $(php "$CART_PHP" qty "$item")"
    } >> "$OUT"
}

cart_flow() {
    php "$CART_PHP" clean   # 지난 실행이 중간에 멈춰 남긴 것
    local MA MB P1 P2 P3 P4 P5 P6 P7 I1 I2 I5 I6 I7 IB k id
    read -r MA MB P1 P2 P3 P4 P5 P6 P7 <<< "$(php "$CART_PHP" setup "$CART_PW")"
    [ -n "${P7:-}" ] || { echo "임시 데이터를 만들지 못함" >&2; exit 1; }

    # 비로그인 → 로그인 화면 (돌아올 주소 포함)
    : > "$JAR"
    creq /cart.php
    { echo '== GET /cart.php (비로그인)'; echo "status: ${STATUS}"; echo "location: $(location_path)"; } >> "$OUT"

    cart_login compare-cart-a@buildmate.local
    cart_page '빈 장바구니'
    php "$CART_PHP" fill "$MA" "$MB" "$P1" "$P2" "$P3" "$P4" "$P5" "$P6" "$P7"
    cart_page '7종: 일반·특가·특가 두 개·이미 산 특가·품절·재고 부족·판매 중지'

    # 응답 시간 (파일에 넣지 않음): 7종 장바구니를 20번
    for _ in $(seq 1 20); do creq /cart.php; TIMES+=("$TIME"); done

    I1=$(php "$CART_PHP" item "$MA" "$P1"); I2=$(php "$CART_PHP" item "$MA" "$P2"); I5=$(php "$CART_PHP" item "$MA" "$P5")
    I6=$(php "$CART_PHP" item "$MA" "$P6"); I7=$(php "$CART_PHP" item "$MA" "$P7"); IB=$(php "$CART_PHP" item "$MB" "$P7")

    cart_post '수량 변경 성공: 일반 2 → 3' yes "$I1" action=update "item_id=${I1}" quantity=3
    cart_post '수량 0' yes "$I1" action=update "item_id=${I1}" quantity=0
    cart_post '수량이 한도(재고 10)보다 많음' yes "$I1" action=update "item_id=${I1}" quantity=11
    cart_post '수량이 숫자가 아님' yes "$I1" action=update "item_id=${I1}" quantity=abc
    cart_post '특가 상품 2개로' yes "$I2" action=update "item_id=${I2}" quantity=2
    cart_post '품절 상품 수량 변경' yes "$I5" action=update "item_id=${I5}" quantity=1
    cart_post '판매 중지 상품 수량 변경' yes "$I7" action=update "item_id=${I7}" quantity=1
    cart_post '남의 항목(회원 B) 수량 변경' yes "$IB" action=update "item_id=${IB}" quantity=5
    cart_post '남의 항목(회원 B) 빼기' yes "$IB" action=delete "item_id=${IB}"
    cart_post '없는 항목 번호' yes "$I1" action=update item_id=abc quantity=1
    cart_post '알 수 없는 요청' yes "$I1" action=empty "item_id=${I1}"
    cart_post 'CSRF 칸 없이 빼기' no "$I1" action=delete "item_id=${I1}"
    cart_post '빼기: 재고 부족 상품' yes "$I6" action=delete "item_id=${I6}"
    cart_page '변경·빼기 뒤'

    cart_login compare-cart-b@buildmate.local
    cart_page '회원 B: 주문할 수 있는 상품 없음'

    # 상품 번호는 실행마다 달라 이름표로 바꾼다 (링크가 맞는 상품을 가리키는지는 그대로 보인다)
    k=1
    for id in "$P1" "$P2" "$P3" "$P4" "$P5" "$P6" "$P7"; do
        sed -i -E "s#/products/${id}([^0-9]|\$)#/products/{상품${k}}\1#g" "$OUT"
        k=$((k + 1))
    done
}

if [ "$SET" = cart ]; then
    cart_flow
    URLS=()
fi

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
echo "요청 ${#TIMES[@]}번, 평균 응답 ${AVG}초"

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
