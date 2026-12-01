<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * 카테고리 7개와 샘플 상품을 넣는다 (2단계 Task 1).
 *
 * 실행: php spark db:seed CatalogSeeder
 * - 상품명은 실제와 비슷하게, 가격·재고·설명은 샘플이다 (화면 바닥글에 "샘플 데이터"로 표시).
 * - 화면·검증에 필요한 경우를 일부러 넣는다: 숨김 1개, 품절(재고 0), 재고 5개 이하.
 * - 두 번 실행해도 안전하다: 이미 있는 카테고리(slug)·상품(카테고리+브랜드+이름)은 건너뛴다.
 */
class CatalogSeeder extends Seeder
{
    /** [slug, 이름, 상품 설명에 쓸 한 줄 소개] — 배열 순서가 메뉴 순서(sort_order) */
    private const CATEGORIES = [
        ['cpu', 'CPU', '데스크톱용 프로세서입니다.'],
        ['mainboard', '메인보드', '데스크톱용 메인보드입니다.'],
        ['memory', '메모리', '데스크톱용 메모리(RAM)입니다.'],
        ['gpu', '그래픽카드', '데스크톱용 그래픽카드입니다.'],
        ['storage', '저장장치', '데스크톱용 저장장치입니다.'],
        ['psu', '파워', '데스크톱용 파워서플라이입니다.'],
        ['case', '케이스', '데스크톱용 PC 케이스입니다.'],
    ];

    /**
     * 카테고리별 샘플 상품 [브랜드, 이름, 가격(원), 재고, 상태]
     * 재고 0 = 품절, 1~5 = 얼마 안 남음, 'hidden' = 판매 중지(어디에도 안 보여야 함)
     */
    private const PRODUCTS = [
        'cpu' => [
            ['AMD', '라이젠7 7800X3D 정품 멀티팩', 489000, 24, 'on_sale'],
            ['AMD', '라이젠5 7600 정품 멀티팩', 239000, 40, 'on_sale'],
            ['AMD', '라이젠9 9900X 정품 박스', 579000, 8, 'on_sale'],
            ['인텔', '코어 i5-14400F 정품', 219000, 35, 'on_sale'],
            ['인텔', '코어 i7-14700K 정품', 539000, 4, 'on_sale'],
            ['인텔', '코어 울트라5 245K 정품', 389000, 12, 'on_sale'],
        ],
        'mainboard' => [
            ['ASUS', 'TUF GAMING B650-PLUS WIFI', 259000, 15, 'on_sale'],
            ['MSI', 'MAG B650 토마호크 WIFI', 279000, 9, 'on_sale'],
            ['GIGABYTE', 'B650M AORUS ELITE AX', 229000, 20, 'on_sale'],
            ['ASRock', 'B760M Pro RS D5', 159000, 18, 'on_sale'],
            ['ASUS', 'PRIME Z790-P D5', 289000, 3, 'on_sale'],
            ['MSI', 'PRO B760M-A WIFI DDR5', 199000, 14, 'on_sale'],
        ],
        'memory' => [
            ['삼성전자', 'DDR5-5600 32GB (16GB×2)', 129000, 50, 'on_sale'],
            ['삼성전자', 'DDR5-5600 16GB', 62000, 80, 'on_sale'],
            ['SK하이닉스', 'DDR5-5600 32GB (16GB×2)', 132000, 30, 'on_sale'],
            ['G.SKILL', 'DDR5-6000 CL30 TRIDENT Z5 RGB 32GB (16GB×2)', 189000, 5, 'on_sale'],
            ['TeamGroup', 'DDR4-3200 T-FORCE VULCAN Z 16GB (8GB×2)', 49000, 25, 'on_sale'],
        ],
        'gpu' => [
            ['MSI', '지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB', 899000, 3, 'on_sale'],
            ['GIGABYTE', '지포스 RTX 4060 Ti WINDFORCE OC 8GB', 549000, 11, 'on_sale'],
            ['SAPPHIRE', '라데온 RX 7800 XT PULSE 16GB', 729000, 7, 'on_sale'],
            ['ZOTAC', '지포스 RTX 4070 Ti SUPER Trinity Black 16GB', 1189000, 0, 'on_sale'],
            ['ASUS', 'DUAL 지포스 RTX 4060 OC 8GB', 419000, 16, 'on_sale'],
            ['PowerColor', '라데온 RX 7600 Fighter 8GB', 339000, 13, 'on_sale'],
        ],
        'storage' => [
            ['삼성전자', '990 PRO M.2 NVMe 2TB', 239000, 22, 'on_sale'],
            ['삼성전자', '870 EVO SATA SSD 1TB', 119000, 27, 'on_sale'],
            ['SK하이닉스', 'Platinum P41 M.2 NVMe 1TB', 129000, 19, 'on_sale'],
            ['WD', 'WD_BLACK SN850X M.2 NVMe 1TB', 139000, 10, 'on_sale'],
            ['마이크론', 'Crucial P3 Plus M.2 NVMe 1TB', 89000, 33, 'on_sale'],
            ['씨게이트', '바라쿠다 HDD 2TB (ST2000DM008)', 85000, 14, 'on_sale'],
        ],
        'psu' => [
            ['시소닉', 'FOCUS GX-850 GOLD 풀모듈러', 179000, 2, 'on_sale'],
            ['마이크로닉스', 'Classic II 700W 80PLUS 브론즈', 79000, 28, 'on_sale'],
            ['시소닉', 'VERTEX GX-1000 GOLD ATX 3.0', 289000, 6, 'on_sale'],
            ['슈퍼플라워', 'LEADEX III GOLD 750W', 139000, 9, 'on_sale'],
            ['맥스엘리트', 'MAXWELL PRO 600W 80PLUS 스탠다드', 49000, 10, 'hidden'],
        ],
        'case' => [
            ['리안리', 'LANCOOL 216 블랙', 129000, 0, 'on_sale'],
            ['프랙탈디자인', 'North 차콜 블랙', 199000, 7, 'on_sale'],
            ['NZXT', 'H5 Flow 블랙', 119000, 12, 'on_sale'],
            ['앱코', 'G30 트루포스 미들타워 블랙', 59000, 30, 'on_sale'],
            ['쿨러마스터', 'MasterBox Q300L', 69000, 4, 'on_sale'],
        ],
    ];

    /** 상품끼리 "들어온 시각" 간격 (17시간). 39개면 약 27일에 걸쳐 나뉜다 */
    private const ARRIVAL_GAP_SECONDS = 17 * 3600;

    public function run()
    {
        // 시간은 PHP에서 한 번 계산해 쓴다 (프로젝트 규칙). 시간대는 Config\App::$appTimezone(Asia/Seoul)
        $nowTs = time();
        $now   = date('Y-m-d H:i:s', $nowTs);

        // 일부만 들어가고 멈추는 일이 없게 한 덩어리(트랜잭션)로 처리한다
        $this->db->transStart();

        $categoryIds = $this->seedCategories($now);
        $this->seedProducts($categoryIds, $nowTs);

        $this->db->transComplete();
    }

    /**
     * 카테고리를 넣고 [slug => id]를 돌려준다. 이미 있는 slug는 건너뛴다.
     *
     * @return array<string, int>
     */
    private function seedCategories(string $now): array
    {
        $ids = [];

        foreach (self::CATEGORIES as $order => [$slug, $name]) {
            $row = $this->db->table('categories')->select('id')->where('slug', $slug)->get()->getRow();

            if ($row === null) {
                $this->db->table('categories')->insert([
                    'slug'       => $slug,
                    'name'       => $name,
                    'sort_order' => $order + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $ids[$slug] = (int) $this->db->insertID();
            } else {
                $ids[$slug] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * 상품을 넣는다. 이미 있는 상품(같은 카테고리 + 브랜드 + 이름)은 건너뛴다.
     * 브랜드까지 보는 이유: 제조사가 달라도 상품명이 같을 수 있다
     * (예: 삼성전자·SK하이닉스 모두 "DDR5-5600 32GB (16GB×2)").
     *
     * "들어온 시각"은 카테고리를 번갈아 가며 하나씩 꺼낸 순서로 매긴다.
     * 그래야 신상품순 첫 화면에 여러 카테고리가 섞여 나온다 (한 카테고리만 몰리지 않게).
     *
     * @param array<string, int> $categoryIds
     */
    private function seedProducts(array $categoryIds, int $nowTs): void
    {
        $intro = array_column(self::CATEGORIES, 2, 0);   // [slug => 한 줄 소개]

        foreach ($this->roundRobin() as $position => [$slug, [$brand, $name, $price, $stock, $status]]) {
            $exists = $this->db->table('products')
                ->where('category_id', $categoryIds[$slug])
                ->where('brand', $brand)
                ->where('name', $name)
                ->countAllResults() > 0;

            if ($exists) {
                continue;
            }

            // 0번째가 가장 최근에 들어온 상품
            $arrivedAt = date('Y-m-d H:i:s', $nowTs - $position * self::ARRIVAL_GAP_SECONDS);

            $this->db->table('products')->insert([
                'category_id' => $categoryIds[$slug],
                'name'        => $name,
                'brand'       => $brand,
                'price'       => $price,
                'stock'       => $stock,
                'status'      => $status,
                'description' => "{$brand} {$name}. {$intro[$slug]} (샘플 데이터: 실제 판매 상품이 아닙니다)",
                'image_path'  => null,   // 사진 없음 → 화면에서 카테고리 아이콘 표시
                'created_at'  => $arrivedAt,
                'updated_at'  => $arrivedAt,
            ]);
        }
    }

    /**
     * 카테고리마다 하나씩 번갈아 꺼낸 [slug, 상품] 목록 (cpu1, mainboard1, …, case1, cpu2, …)
     *
     * @return list<array{0: string, 1: array}>
     */
    private function roundRobin(): array
    {
        $result = [];
        $max    = max(array_map('count', self::PRODUCTS));

        for ($i = 0; $i < $max; $i++) {
            foreach (self::PRODUCTS as $slug => $products) {
                if (isset($products[$i])) {
                    $result[] = [$slug, $products[$i]];
                }
            }
        }

        return $result;
    }
}
