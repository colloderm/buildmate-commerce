<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

/**
 * 개발·체험용 특가 한 건 (3단계 Task 6). 시뮬레이션 데이터: 실제 판매 행사가 아니다.
 *
 * 실행: php spark db:seed DealSeeder
 * 그래픽카드 RTX 4060 Ti 한 상품을 지금부터 7일 동안 469,000원(정가 549,000원)에 판다.
 * 특가 등록 화면은 4단계(관리자)에서 만든다. 그 전까지 메인·목록·상세·장바구니·주문서의 특가 표시를 이것으로 확인한다.
 */
class DealSeeder extends Seeder
{
    public function run()
    {
        $product = $this->db->table('products')->select('id')->like('name', 'RTX 4060 Ti WINDFORCE')->get()->getRowArray();
        if ($product === null) {
            echo "CatalogSeeder를 먼저 실행해 주세요 (특가를 걸 상품이 없습니다).\n";

            return;
        }

        // 두 번 실행해도 특가가 겹치지 않게: 이 상품에 아직 끝나지 않은 특가가 있으면 건너뛴다
        $now = date('Y-m-d H:i:s');   // 시간은 PHP에서 계산 (프로젝트 규칙)
        if ($this->db->table('special_deals')->where('product_id', $product['id'])->where('ends_at >', $now)->countAllResults() > 0) {
            return;
        }

        $this->db->table('special_deals')->insert([
            'product_id' => $product['id'],
            'deal_price' => 469000,
            'starts_at'  => $now,
            'ends_at'    => date('Y-m-d H:i:s', strtotime('+7 days')),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
