<?php
/**
 * 레거시 상품 목록·검색 (2단계 Task 3). 주소: /products (nginx가 이 파일로 연결)
 *
 *   /products?category=gpu&q=삼성 990&sort=price_asc&page=2
 *   - category: 카테고리 slug (없는 값이면 404)
 *   - q:        검색어. 브랜드+상품명에서 찾고, 여러 단어는 모두 포함(AND). 최대 50자·5단어
 *   - sort:     정렬 (허용 목록 SORTS 중 하나, 그 밖의 값은 신상품순)
 *   - page:     페이지 (20개씩, 잘못된 값은 1페이지)
 *
 * 5단계에서 CI4로 이관할 대상이다. 지금 동작은 scripts/check-legacy-shop.sh에 기록해 두고,
 * 이관 후 같은 주소로 같은 결과가 나오는지 비교한다.
 */
require_once __DIR__ . '/../inc/bootstrap.php';

const PER_PAGE = 20;

/**
 * 정렬 허용 목록: 주소 값 → [화면 이름, ORDER BY 절].
 * ORDER BY 뒤의 컬럼 이름은 바인딩(?)으로 넣을 수 없다. 그래서 사용자 값을 SQL에 직접 넣지 않고,
 * 이 목록에 있는 고정 문자열만 고르게 한다. 목록에 없는 값(예: "id;DROP TABLE")은 신상품순이 된다.
 * 같은 값끼리는 번호로 한 번 더 정렬해서, 페이지를 넘길 때 순서가 흔들리지 않게 한다.
 */
const SORTS = [
    'new'        => ['신상품순', 'p.created_at DESC, p.id DESC'],
    'price_asc'  => ['낮은 가격순', 'p.price ASC, p.id DESC'],
    'price_desc' => ['높은 가격순', 'p.price DESC, p.id DESC'],
    'name'       => ['이름순', 'p.name ASC, p.id ASC'],
];

// ----- 입력: 입구 함수로만 꺼낸다 (배열·형식 오류는 기본값) -----
$category_slug = get_string('category');
$query         = mb_substr(get_string('q'), 0, 50);
$sort          = get_string('sort', 'new');
$sort          = isset(SORTS[$sort]) ? $sort : 'new';
$page          = max(1, get_int('page', 1));

// 카테고리는 머리글이 이미 불러온 목록(categories())에서 찾는다. 없는 slug면 404
$category = null;
if ($category_slug !== '') {
    foreach (categories() as $item) {
        if ($item['slug'] === $category_slug) {
            $category = $item;
        }
    }
    if ($category === null) {
        not_found('찾는 카테고리가 없습니다.');
    }
}

// ----- 조건 만들기 -----
// SQL 문장에는 아래의 고정 조각만 들어가고, 사용자가 입력한 값은 전부 ? 자리에 바인딩한다
$where  = ["p.status = 'on_sale'"];   // 숨김 상품은 목록·검색 어디에도 나오지 않는다
$params = [];

if ($category !== null) {
    $where[]  = 'c.slug = ?';
    $params[] = $category['slug'];
}

// 검색어를 공백으로 나눠 단어마다 "브랜드 + 상품명"에 포함되는지 본다 (최대 5단어)
$terms = array_slice(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY), 0, 5);
foreach ($terms as $term) {
    $where[] = "CONCAT(p.brand, ' ', p.name) LIKE ?";
    // LIKE에서 %는 "아무 글자들", _는 "아무 글자 하나"라는 특수문자다.
    // 사용자가 입력한 %, _ 는 글자 그대로 찾도록 앞에 \를 붙인다 (\ 자신도 함께)
    $params[] = '%' . addcslashes($term, '%_\\') . '%';
}

$from_where = 'FROM products p JOIN categories c ON c.id = p.category_id WHERE ' . implode(' AND ', $where);

// ----- 전체 개수 -----
$stmt = db()->prepare("SELECT COUNT(*) {$from_where}");
$stmt->execute($params);
$total       = (int) $stmt->fetchColumn();
$total_pages = max(1, (int) ceil($total / PER_PAGE));

// ----- 이번 페이지 상품 -----
$stmt = db()->prepare(
    "SELECT p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug
     {$from_where}
     ORDER BY " . SORTS[$sort][1] . '
     LIMIT ? OFFSET ?'
);
foreach ($params as $i => $value) {
    $stmt->bindValue($i + 1, $value);
}
// LIMIT·OFFSET은 정수로 바인딩해야 MySQL이 받아들인다
$stmt->bindValue(count($params) + 1, PER_PAGE, PDO::PARAM_INT);
$stmt->bindValue(count($params) + 2, ($page - 1) * PER_PAGE, PDO::PARAM_INT);
$stmt->execute();
$products = $stmt->fetchAll();

// 이 페이지 상품 중 특가 중인 것 (3단계 Task 6). 정렬·가격 필터는 정가 기준이다 (결과 문서에 한계로 적음)
$page_deals = deals()->active(array_map('intval', array_column($products, 'id')));

/**
 * 지금 조건(카테고리·검색어·정렬·페이지)에서 일부만 바꾼 목록 주소를 만든다.
 * 기본값(정렬 new, 1페이지, 빈 값)은 주소에서 빼서 짧게 유지한다. 출력할 때는 e()로 이스케이프한다.
 */
function list_url(array $changes): string
{
    global $category, $query, $sort, $page;

    $state = array_merge(
        ['category' => $category['slug'] ?? '', 'q' => $query, 'sort' => $sort, 'page' => $page],
        $changes,
    );
    $state = array_filter($state, static fn ($value, $key) => ! (
        $value === '' || ($key === 'sort' && $value === 'new') || ($key === 'page' && (int) $value === 1)
    ), ARRAY_FILTER_USE_BOTH);

    return '/products' . ($state === [] ? '' : '?' . http_build_query($state));
}

// ----- 화면 -----
$heading          = $category['name'] ?? ($query !== '' ? '검색 결과' : '전체 상품');
$page_title       = $heading;
$current_category = $category['slug'] ?? null;
$search_query     = $query;
require __DIR__ . '/../inc/layout_header.php';
?>
<main class="wrap">
    <div class="crumb"><a href="/">홈</a> &gt; <?= e($category['name'] ?? '전체 상품') ?></div>

    <div class="list-head">
        <div>
            <h1><?= e($heading) ?> <span class="total">상품 <?= $total ?>개</span></h1>
            <?php if ($query !== ''): ?>
                <p class="search-note">'<?= e($query) ?>'(으)로 찾은 상품</p>
            <?php endif; ?>
        </div>
        <nav class="sort" aria-label="정렬">
            <?php foreach (SORTS as $key => [$label]): ?>
                <!-- 정렬을 바꾸면 1페이지부터 다시 본다 -->
                <a href="<?= e(list_url(['sort' => $key, 'page' => 1])) ?>"<?= $key === $sort ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>

    <?php if ($products === []): ?>
        <section class="empty">
            <?php if ($total === 0 && $query !== ''): ?>
                <p>'<?= e($query) ?>'에 맞는 상품이 없습니다. 검색어를 줄이거나 다른 카테고리를 골라 보세요.</p>
                <a class="btn ghost" href="/products">전체 상품 보기</a>
            <?php elseif ($total === 0): ?>
                <p>이 카테고리에는 아직 판매 중인 상품이 없습니다.</p>
                <a class="btn ghost" href="/products">전체 상품 보기</a>
            <?php else: ?>
                <p>이 페이지에는 상품이 없습니다.</p>
                <a class="btn ghost" href="<?= e(list_url(['page' => 1])) ?>">첫 페이지로</a>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <div class="rows">
            <?php foreach ($products as $product): ?>
                <?php [$stock_class, $stock_text] = stock_status((int) $product['stock']); ?>
                <div class="row">
                    <div class="thumb"><svg aria-hidden="true"><use href="#i-<?= e($product['category_slug']) ?>"/></svg></div>
                    <div>
                        <div class="brand"><?= e($product['brand']) ?></div>
                        <a class="name" href="/products/<?= (int) $product['id'] ?>"><?= e($product['name']) ?></a>
                        <div><span class="stock<?= $stock_class !== '' ? ' ' . $stock_class : '' ?>"><?= e($stock_text) ?></span></div>
                    </div>
                    <?= price_html((int) $product['price'], $page_deals[(int) $product['id']] ?? null, 'p') ?>
                    <?php if ((int) $product['stock'] > 0): ?>
                        <!-- 1개 담기 (2단계 Task 6). 담은 뒤 지금 보는 목록(같은 조건·페이지)으로 돌아온다 -->
                        <form method="post" action="/cart_add.php">
                            <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                            <input type="hidden" name="quantity" value="1">
                            <input type="hidden" name="return" value="<?= e(list_url([])) ?>">
                            <button class="btn ghost small" type="submit" aria-label="<?= e($product['name']) ?> 장바구니에 담기">담기</button>
                        </form>
                    <?php else: ?>
                        <button class="btn ghost small" type="button" disabled>품절</button>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($total_pages > 1): ?>
        <!-- 현재 페이지 앞뒤 2쪽까지만 번호를 보여 준다 -->
        <nav class="pager" aria-label="페이지">
            <?php if ($page > 1): ?>
                <a href="<?= e(list_url(['page' => $page - 1])) ?>">이전</a>
            <?php endif; ?>
            <?php for ($n = max(1, $page - 2); $n <= min($total_pages, $page + 2); $n++): ?>
                <a href="<?= e(list_url(['page' => $n])) ?>"<?= $n === $page ? ' aria-current="page"' : '' ?>><?= $n ?></a>
            <?php endfor; ?>
            <?php if ($page < $total_pages): ?>
                <a href="<?= e(list_url(['page' => $page + 1])) ?>">다음</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../inc/layout_footer.php'; ?>
