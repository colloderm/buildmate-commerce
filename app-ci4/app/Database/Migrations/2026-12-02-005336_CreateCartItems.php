<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 장바구니 테이블 (2단계 Task 6). 로그인 회원만 쓰고, 세션이 아니라 DB에 저장한다.
 *
 * 왜 DB인가: 장바구니는 레거시 화면에서 담고, 3단계의 CI4 주문서가 읽는다.
 * 두 시스템은 세션을 공유하지 않으므로(ADR 001) 둘 다 볼 수 있는 DB에 둔다.
 */
class CreateCartItems extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'         => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'member_id'  => ['type' => 'BIGINT', 'unsigned' => true],
            'product_id' => ['type' => 'BIGINT', 'unsigned' => true],
            // 한 상품 최대 99개 (코드에서 1~99 검사). SMALLINT UNSIGNED라 음수는 DB도 거부한다
            'quantity'   => ['type' => 'SMALLINT', 'unsigned' => true],
            // 시간 값은 PHP에서 계산해 넣는다 (프로젝트 규칙: NOW() 미사용)
            'created_at' => ['type' => 'DATETIME'],
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');

        // 한 회원이 같은 상품을 두 줄로 갖지 못하게 한다. 다시 담으면 줄이 아니라 수량이 늘어난다.
        // 회원별 장바구니 조회(member_id = ?)도 이 인덱스의 앞부분을 쓴다
        $this->forge->addUniqueKey(['member_id', 'product_id']);

        // 회원이 삭제되면 그 회원의 장바구니도 함께 삭제
        $this->forge->addForeignKey('member_id', 'members', 'id', '', 'CASCADE');
        // 상품이 삭제되면 장바구니 항목도 함께 삭제 (장바구니는 임시 데이터. 주문은 3단계에서 상품 정보를 따로 복사해 둔다).
        // 보통은 삭제 대신 숨김(status = 'hidden')을 쓰고, 그때는 장바구니 화면이 "판매 중지"로 안내한다
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');

        $this->forge->createTable('cart_items');
    }

    public function down()
    {
        $this->forge->dropTable('cart_items');
    }
}
