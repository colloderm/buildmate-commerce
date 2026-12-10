# 스펙 필터·패싯 쿼리 EXPLAIN (5단계 Task 6, 2026-12-08)

> 6단계 Task 6에서 쿼리와 `products` 인덱스를 바꿨다. 아래는 5단계 때의 기록이고, 지금 방식과 측정은 `2026-12-performance.md`의 "Task 6"에 있다.

상품 목록 스펙 필터(`App\Services\ProductSearch::search`·`facets`)가 값 표 인덱스를 타는지 확인한 기록.
측정은 개발 DB의 **샘플 데이터**(상품 43개, 선택지 값 81줄, 숫자 값 52줄) 기준이다.
대량 상품(수만 개)에서의 측정·튜닝은 6단계 일이다 (5단계 계획서 "성능" 줄, 설계 9.4).

## 쓰는 인덱스 (Task 1 마이그레이션 `CreateProductSpecs`)

| 표 | 인덱스 | 쓰는 곳 |
|---|---|---|
| `product_spec_options` | PK (product_id, option_id), (attribute_id, option_id, product_id), (option_id, attribute_id) | 선택지 필터 `p.id IN (…)`, 선택지 패싯 |
| `product_spec_numbers` | PK (product_id, attribute_id), (attribute_id, value, product_id) | 숫자 구간 필터 `value <= ?`, 숫자 패싯 |
| `products` | PK, (status, category_id, created_at) | 판매 중·카테고리 조건, 신상품순 |

## 쿼리와 결과

조건: `/products?category=gpu&spec[gpu.chipset][]=19&spec[gpu.chipset][]=20&spec[gpu.length]=300`
(칩셋 RTX 4060 또는 4060 Ti, 길이 300mm 이하). 쿼리는 쿼리 빌더가 만드는 모양 그대로 손으로 옮겼다.

### A. 목록 (신상품순 1페이지)

```sql
SELECT p.id, p.name, p.brand, p.price, p.stock, c.slug AS category_slug
FROM products p JOIN categories c ON c.id = p.category_id
WHERE p.status = 'on_sale' AND p.category_id = 4
  AND p.id IN (SELECT product_id FROM product_spec_options WHERE attribute_id = 12 AND option_id IN (19, 20))
  AND p.id IN (SELECT product_id FROM product_spec_numbers WHERE attribute_id = 14 AND value <= 300)
ORDER BY p.created_at DESC, p.id DESC LIMIT 20;
```

| table | type | key | rows | Extra |
|---|---|---|---|---|
| c | const | PRIMARY | 1 | Using temporary; Using filesort |
| product_spec_options | range | option_id_attribute_id | 2 | Using where; **Using index**; Start temporary |
| product_spec_numbers | eq_ref | PRIMARY | 1 | Using where |
| p | eq_ref | PRIMARY | 1 | Using where; End temporary |

MySQL이 `IN (서브쿼리)`를 세미조인으로 바꿔, 선택지 값 표에서 고른 칩셋의 상품 2개만 인덱스로 찾고
상품·숫자 값은 PK로 한 줄씩 확인한다. 정렬(filesort)은 걸러진 몇 줄에만 한다.

### B. 칩셋 패싯 (자기 조건은 빼고 길이 조건만)

```sql
SELECT v.option_id AS value, COUNT(*) AS n
FROM product_spec_options v JOIN products p ON p.id = v.product_id
WHERE v.attribute_id = 12 AND p.status = 'on_sale' AND p.category_id = 4
  AND p.id IN (SELECT product_id FROM product_spec_numbers WHERE attribute_id = 14 AND value <= 300)
GROUP BY v.option_id;
```

| table | type | key | rows | Extra |
|---|---|---|---|---|
| product_spec_numbers | range | attribute_id_value_product_id | 5 | Using where; **Using index**; Using temporary |
| p | eq_ref | PRIMARY | 1 | Using where |
| v | ref | PRIMARY | 2 | Using where |

### C. 길이 패싯 (자기 조건은 빼고 칩셋 조건만)

```sql
SELECT v.value AS value, COUNT(*) AS n
FROM product_spec_numbers v JOIN products p ON p.id = v.product_id
WHERE v.attribute_id = 14 AND p.status = 'on_sale' AND p.category_id = 4
  AND p.id IN (SELECT product_id FROM product_spec_options WHERE attribute_id = 12 AND option_id IN (19, 20))
GROUP BY v.value;
```

| table | type | key | rows | Extra |
|---|---|---|---|---|
| product_spec_options | range | option_id_attribute_id | 2 | Using where; **Using index**; Using temporary; Start temporary |
| p | eq_ref | PRIMARY | 1 | Using where; End temporary |
| v | eq_ref | PRIMARY | 1 | |

숫자 패싯은 구간마다 쿼리를 따로 보내지 않고 같은 값끼리 묶어 한 번에 받은 뒤 PHP에서 구간별로 더한다
(구간 3개 = 쿼리 1개).

## 정리

- 세 쿼리 모두 **전체 스캔(ALL) 없음**: 값 표는 `range`(인덱스만 읽음, Using index), 상품은 PK `eq_ref`.
- 한 화면의 쿼리 수 = 목록 2개(개수 + 목록) + 필터 항목마다 패싯 1개 (그래픽카드: 칩셋·메모리·길이 = 3개).
- 샘플 데이터는 작아서 옵티마이저 선택이 대량 데이터와 다를 수 있다. `Using temporary`(GROUP BY·세미조인 임시 표)가
  대량에서 비싼지는 6단계 대량 데이터 측정에서 다시 본다.
