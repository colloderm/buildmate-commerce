<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use App\Services\ProductSpecs;
use RuntimeException;

/**
 * 샘플 상품 스펙 (5단계 Task 1). 실행: php spark db:seed SpecSeeder (CatalogSeeder 다음에)
 *
 * - 카테고리별 스펙 항목·선택지를 만들고, CatalogSeeder의 샘플 상품(브랜드+이름으로 찾음)에 값을 채운다.
 * - 값은 시뮬레이션이다. 실제 제품 사양과 다를 수 있다 (화면·README에도 샘플 데이터로 표기).
 * - 두 번 실행해도 안전하다: 있는 항목·선택지는 건너뛰고, 값은 ProductSpecs::save가 바뀐 것만 고친다.
 * - 관리자 화면 확인용으로 만든 상품(샘플 목록에 없는 상품)에는 넣지 않는다.
 *
 * 항목은 설계 5.1의 호환성 규칙 5개(소켓, 메모리 규격, 파워 용량, 폼팩터, 그래픽카드 길이)를 검사할 수 있는 최소한이다.
 * 샘플 안에 이미 호환성 확인용 조합이 있다: AM5 CPU + B650 보드(맞음), DDR4 메모리 + DDR5 보드(안 맞음),
 * 코어 울트라5 245K(LGA1851, 맞는 보드 없음), 앱코 G30(그래픽카드 300mm까지) + RTX 4070 Ti SUPER(307mm, 안 맞음).
 */
class SpecSeeder extends Seeder
{
    /**
     * 카테고리 slug => [항목 코드, 이름, 종류, 단위, 여러 값?, 필터?, 숫자 구간, 선택지 목록]
     * 숫자 구간(필터, Task 6): ['op' => 'max'|'min', 'values' => […]] = "N 이하" / "N 이상"
     */
    private const ATTRIBUTES = [
        'cpu' => [
            ['cpu.socket', '소켓', 'option', null, false, true, null, ['AM5', 'LGA1700', 'LGA1851']],
            ['cpu.memory', '지원 메모리', 'option', null, true, true, null, ['DDR4', 'DDR5']],
            ['cpu.cores', '코어 수', 'number', '개', false, true, ['op' => 'min', 'values' => [8, 12]], []],
            ['cpu.tdp', 'TDP', 'number', 'W', false, false, null, []],
        ],
        'mainboard' => [
            ['mainboard.socket', '소켓', 'option', null, false, true, null, ['AM5', 'LGA1700', 'LGA1851']],
            ['mainboard.chipset', '칩셋', 'option', null, false, true, null, ['B650', 'B760', 'Z790']],
            ['mainboard.memory', '메모리 규격', 'option', null, false, true, null, ['DDR4', 'DDR5']],
            ['mainboard.form_factor', '폼팩터', 'option', null, false, true, null, ['ATX', 'Micro-ATX', 'Mini-ITX']],
        ],
        'memory' => [
            ['memory.type', '규격', 'option', null, false, true, null, ['DDR4', 'DDR5']],
            ['memory.capacity', '용량', 'number', 'GB', false, true, ['op' => 'min', 'values' => [16, 32]], []],
            ['memory.modules', '개수', 'number', '개', false, false, null, []],
        ],
        'gpu' => [
            ['gpu.chipset', '칩셋', 'option', null, false, true, null,
                ['RTX 4060', 'RTX 4060 Ti', 'RTX 4070 SUPER', 'RTX 4070 Ti SUPER', 'RX 7600', 'RX 7800 XT']],
            ['gpu.memory', '메모리', 'option', null, false, true, null, ['8GB', '12GB', '16GB']],
            ['gpu.length', '길이', 'number', 'mm', false, true, ['op' => 'max', 'values' => [250, 300, 330]], []],
            ['gpu.power', '소비전력', 'number', 'W', false, false, null, []],
        ],
        'storage' => [
            ['storage.type', '종류', 'option', null, false, true, null, ['NVMe SSD', 'SATA SSD', 'HDD']],
            ['storage.capacity', '용량', 'number', 'GB', false, true, ['op' => 'min', 'values' => [1000, 2000]], []],
        ],
        'psu' => [
            ['psu.watt', '정격 출력', 'number', 'W', false, true, ['op' => 'min', 'values' => [650, 750, 850]], []],
            ['psu.efficiency', '효율 등급', 'option', null, false, true, null, ['80PLUS 스탠다드', '80PLUS 브론즈', '80PLUS 골드']],
        ],
        'case' => [
            ['case.form_factor', '지원 폼팩터', 'option', null, true, true, null, ['ATX', 'Micro-ATX', 'Mini-ITX']],
            ['case.gpu_max', '그래픽카드 최대 길이', 'number', 'mm', false, true, ['op' => 'min', 'values' => [330, 360]], []],
        ],
    ];

    /** [브랜드, 이름, [항목 코드 => 선택지 이름 | 선택지 이름 목록 | 숫자]] (시뮬레이션 값) */
    private const VALUES = [
        // CPU
        ['AMD', '라이젠7 7800X3D 정품 멀티팩', ['cpu.socket' => 'AM5', 'cpu.memory' => ['DDR5'], 'cpu.cores' => 8, 'cpu.tdp' => 120]],
        ['AMD', '라이젠5 7600 정품 멀티팩', ['cpu.socket' => 'AM5', 'cpu.memory' => ['DDR5'], 'cpu.cores' => 6, 'cpu.tdp' => 65]],
        ['AMD', '라이젠9 9900X 정품 박스', ['cpu.socket' => 'AM5', 'cpu.memory' => ['DDR5'], 'cpu.cores' => 12, 'cpu.tdp' => 120]],
        ['인텔', '코어 i5-14400F 정품', ['cpu.socket' => 'LGA1700', 'cpu.memory' => ['DDR4', 'DDR5'], 'cpu.cores' => 10, 'cpu.tdp' => 65]],
        ['인텔', '코어 i7-14700K 정품', ['cpu.socket' => 'LGA1700', 'cpu.memory' => ['DDR4', 'DDR5'], 'cpu.cores' => 20, 'cpu.tdp' => 125]],
        ['인텔', '코어 울트라5 245K 정품', ['cpu.socket' => 'LGA1851', 'cpu.memory' => ['DDR5'], 'cpu.cores' => 14, 'cpu.tdp' => 125]],
        // 메인보드
        ['ASUS', 'TUF GAMING B650-PLUS WIFI', ['mainboard.socket' => 'AM5', 'mainboard.chipset' => 'B650', 'mainboard.memory' => 'DDR5', 'mainboard.form_factor' => 'ATX']],
        ['MSI', 'MAG B650 토마호크 WIFI', ['mainboard.socket' => 'AM5', 'mainboard.chipset' => 'B650', 'mainboard.memory' => 'DDR5', 'mainboard.form_factor' => 'ATX']],
        ['GIGABYTE', 'B650M AORUS ELITE AX', ['mainboard.socket' => 'AM5', 'mainboard.chipset' => 'B650', 'mainboard.memory' => 'DDR5', 'mainboard.form_factor' => 'Micro-ATX']],
        ['ASRock', 'B760M Pro RS D5', ['mainboard.socket' => 'LGA1700', 'mainboard.chipset' => 'B760', 'mainboard.memory' => 'DDR5', 'mainboard.form_factor' => 'Micro-ATX']],
        ['ASUS', 'PRIME Z790-P D5', ['mainboard.socket' => 'LGA1700', 'mainboard.chipset' => 'Z790', 'mainboard.memory' => 'DDR5', 'mainboard.form_factor' => 'ATX']],
        ['MSI', 'PRO B760M-A WIFI DDR5', ['mainboard.socket' => 'LGA1700', 'mainboard.chipset' => 'B760', 'mainboard.memory' => 'DDR5', 'mainboard.form_factor' => 'Micro-ATX']],
        // 메모리
        ['삼성전자', 'DDR5-5600 32GB (16GB×2)', ['memory.type' => 'DDR5', 'memory.capacity' => 32, 'memory.modules' => 2]],
        ['삼성전자', 'DDR5-5600 16GB', ['memory.type' => 'DDR5', 'memory.capacity' => 16, 'memory.modules' => 1]],
        ['SK하이닉스', 'DDR5-5600 32GB (16GB×2)', ['memory.type' => 'DDR5', 'memory.capacity' => 32, 'memory.modules' => 2]],
        ['G.SKILL', 'DDR5-6000 CL30 TRIDENT Z5 RGB 32GB (16GB×2)', ['memory.type' => 'DDR5', 'memory.capacity' => 32, 'memory.modules' => 2]],
        ['TeamGroup', 'DDR4-3200 T-FORCE VULCAN Z 16GB (8GB×2)', ['memory.type' => 'DDR4', 'memory.capacity' => 16, 'memory.modules' => 2]],
        // 그래픽카드
        ['MSI', '지포스 RTX 4070 SUPER 벤투스 2X OC D6X 12GB', ['gpu.chipset' => 'RTX 4070 SUPER', 'gpu.memory' => '12GB', 'gpu.length' => 242, 'gpu.power' => 220]],
        ['GIGABYTE', '지포스 RTX 4060 Ti WINDFORCE OC 8GB', ['gpu.chipset' => 'RTX 4060 Ti', 'gpu.memory' => '8GB', 'gpu.length' => 281, 'gpu.power' => 160]],
        ['SAPPHIRE', '라데온 RX 7800 XT PULSE 16GB', ['gpu.chipset' => 'RX 7800 XT', 'gpu.memory' => '16GB', 'gpu.length' => 280, 'gpu.power' => 263]],
        ['ZOTAC', '지포스 RTX 4070 Ti SUPER Trinity Black 16GB', ['gpu.chipset' => 'RTX 4070 Ti SUPER', 'gpu.memory' => '16GB', 'gpu.length' => 307, 'gpu.power' => 285]],
        ['ASUS', 'DUAL 지포스 RTX 4060 OC 8GB', ['gpu.chipset' => 'RTX 4060', 'gpu.memory' => '8GB', 'gpu.length' => 227, 'gpu.power' => 115]],
        ['PowerColor', '라데온 RX 7600 Fighter 8GB', ['gpu.chipset' => 'RX 7600', 'gpu.memory' => '8GB', 'gpu.length' => 200, 'gpu.power' => 165]],
        // 저장장치
        ['삼성전자', '990 PRO M.2 NVMe 2TB', ['storage.type' => 'NVMe SSD', 'storage.capacity' => 2000]],
        ['삼성전자', '870 EVO SATA SSD 1TB', ['storage.type' => 'SATA SSD', 'storage.capacity' => 1000]],
        ['SK하이닉스', 'Platinum P41 M.2 NVMe 1TB', ['storage.type' => 'NVMe SSD', 'storage.capacity' => 1000]],
        ['WD', 'WD_BLACK SN850X M.2 NVMe 1TB', ['storage.type' => 'NVMe SSD', 'storage.capacity' => 1000]],
        ['마이크론', 'Crucial P3 Plus M.2 NVMe 1TB', ['storage.type' => 'NVMe SSD', 'storage.capacity' => 1000]],
        ['씨게이트', '바라쿠다 HDD 2TB (ST2000DM008)', ['storage.type' => 'HDD', 'storage.capacity' => 2000]],
        // 파워
        ['시소닉', 'FOCUS GX-850 GOLD 풀모듈러', ['psu.watt' => 850, 'psu.efficiency' => '80PLUS 골드']],
        ['마이크로닉스', 'Classic II 700W 80PLUS 브론즈', ['psu.watt' => 700, 'psu.efficiency' => '80PLUS 브론즈']],
        ['시소닉', 'VERTEX GX-1000 GOLD ATX 3.0', ['psu.watt' => 1000, 'psu.efficiency' => '80PLUS 골드']],
        ['슈퍼플라워', 'LEADEX III GOLD 750W', ['psu.watt' => 750, 'psu.efficiency' => '80PLUS 골드']],
        ['맥스엘리트', 'MAXWELL PRO 600W 80PLUS 스탠다드', ['psu.watt' => 600, 'psu.efficiency' => '80PLUS 스탠다드']],
        // 케이스
        ['리안리', 'LANCOOL 216 블랙', ['case.form_factor' => ['ATX', 'Micro-ATX', 'Mini-ITX'], 'case.gpu_max' => 392]],
        ['프랙탈디자인', 'North 차콜 블랙', ['case.form_factor' => ['ATX', 'Micro-ATX', 'Mini-ITX'], 'case.gpu_max' => 355]],
        ['NZXT', 'H5 Flow 블랙', ['case.form_factor' => ['ATX', 'Micro-ATX', 'Mini-ITX'], 'case.gpu_max' => 365]],
        ['앱코', 'G30 트루포스 미들타워 블랙', ['case.form_factor' => ['ATX', 'Micro-ATX', 'Mini-ITX'], 'case.gpu_max' => 300]],
        ['쿨러마스터', 'MasterBox Q300L', ['case.form_factor' => ['Micro-ATX', 'Mini-ITX'], 'case.gpu_max' => 360]],
    ];

    public function run()
    {
        // 시더가 받은 연결로 만든다: 공유 서비스는 기본 DB(개발)에 붙어, 측정 DB에 시드할 때 다른 DB를 건드린다 (6단계 Task 2에서 발견)
        $specs = new ProductSpecs($this->db);

        // 정의와 값을 한 덩어리로: 중간에 멈추면 아무것도 들어가지 않는다
        $this->db->transBegin();
        try {
            foreach (self::ATTRIBUTES as $slug => $attributes) {
                $category = $this->db->table('categories')->select('id')->where('slug', $slug)->get()->getRow();
                if ($category === null) {
                    throw new RuntimeException("카테고리 {$slug}가 없습니다. CatalogSeeder를 먼저 실행하세요.");
                }
                foreach ($attributes as $order => $attribute) {
                    $this->seedAttribute((int) $category->id, $order + 1, $attribute);
                }
            }

            foreach (self::VALUES as [$brand, $name, $values]) {
                $product = $this->db->table('products')->select('id, category_id')->where('brand', $brand)->where('name', $name)->get()->getRow();
                if ($product === null) {
                    continue;   // 샘플 상품이 없는 DB(이름을 바꿨거나 CatalogSeeder 전)는 건너뛴다
                }
                $specs->save((int) $product->id, $this->toInput($specs->definitions((int) $product->category_id), $values));
            }

            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }
    }

    /** 항목과 선택지를 넣는다. 이미 있는 코드·선택지는 건너뛴다 */
    private function seedAttribute(int $categoryId, int $order, array $attribute): void
    {
        [$code, $name, $type, $unit, $multiple, $filterable, $ranges, $options] = $attribute;

        $row = $this->db->table('spec_attributes')->select('id')->where('code', $code)->get()->getRow();
        if ($row === null) {
            $this->db->table('spec_attributes')->insert([
                'category_id'   => $categoryId,
                'code'          => $code,
                'name'          => $name,
                'type'          => $type,
                'unit'          => $unit,
                'is_multiple'   => (int) $multiple,
                'is_filterable' => (int) $filterable,
                'filter_ranges' => $ranges === null ? null : json_encode($ranges),
                'sort_order'    => $order,
            ]);
            $attributeId = (int) $this->db->insertID();
        } else {
            $attributeId = (int) $row->id;
        }

        foreach ($options as $i => $option) {
            $exists = $this->db->table('spec_options')->where('attribute_id', $attributeId)->where('name', $option)->countAllResults();
            if ($exists === 0) {
                $this->db->table('spec_options')->insert(['attribute_id' => $attributeId, 'name' => $option, 'sort_order' => $i + 1]);
            }
        }
    }

    /** 선택지 이름으로 적은 샘플 값을 ProductSpecs::save 입력(선택지 번호)으로 바꾼다 */
    private function toInput(array $definitions, array $values): array
    {
        $byCode = array_column($definitions, null, 'code');
        $input  = [];
        foreach ($values as $code => $value) {
            if ($byCode[$code]['type'] === 'number') {
                $input[$code] = $value;

                continue;
            }
            $ids          = array_flip($byCode[$code]['options']);   // 이름 => 번호
            $input[$code] = is_array($value) ? array_map(static fn ($n) => $ids[$n], $value) : $ids[$value];
        }

        return $input;
    }
}
