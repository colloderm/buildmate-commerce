<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * 상품 스펙 저장 구조 (5단계 Task 1). 왜 이 모양인지는 docs/decisions/005-product-specs.md.
 *
 * - spec_attributes: 카테고리마다 다른 스펙 항목. 코드(cpu.socket)는 호환성 규칙(Task 8)·필터 주소(Task 6)가 가리키는 이름이라 유일.
 *   종류 option(정해 둔 선택지 중에서) / number(정수). 항목 정의는 시더·마이그레이션으로만 만든다(관리자는 값만 입력).
 * - spec_options: 선택지(AM5, DDR5, ATX …). 글자를 상품마다 적지 않고 번호로 가리켜 "DDR5"/"ddr5" 같은 오타가 생기지 않는다.
 * - product_spec_options: 상품이 고른 선택지. 여러 값 항목(케이스 지원 폼팩터)은 줄이 여러 개.
 * - product_spec_numbers: 상품의 숫자 값. 상품+항목마다 한 줄(기본 키).
 *
 * 값 표를 둘로 나눈 이유: 한 표에 "선택지 번호 또는 숫자"를 두면 둘 중 하나가 늘 NULL이고, MySQL 유일 조건은 NULL 줄끼리를
 * 겹친다고 보지 않아 "항목당 숫자 하나"를 DB가 지킬 수 없다. 나누면 기본 키만으로 지켜진다.
 *
 * 외래 키:
 * - 항목·선택지는 RESTRICT: 상품이 쓰는 선택지를 지우면 값이 사라지므로 막는다.
 * - 상품 쪽은 CASCADE: 스펙 값은 상품의 일부다. 상품은 화면에서 지우지 않고 숨기지만(4단계), 검증 스크립트가 만든 상품을 지울 때 함께 지워진다.
 * - (option_id, attribute_id) → spec_options(id, attribute_id): 선택지 줄에 적힌 항목이 그 선택지의 진짜 항목과 같아야 한다.
 *   서비스가 검사하지만, 다른 길(직접 SQL)로 넣어도 DB가 막는다.
 * 숫자를 정수(INT)로 둔 이유: 지금 항목(W, mm, GB, 코어 수)에 소수가 없다. 소수가 필요한 항목이 생기면 그때 칸을 바꾼다.
 */
class CreateProductSpecs extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'category_id' => ['type' => 'INT', 'unsigned' => true, 'null' => false],   // categories.id와 같은 INT
            'code'        => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => false],
            'name'        => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => false],
            'type'        => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => false],   // option | number
            'unit'        => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],    // W, mm, GB (숫자 항목)
            'is_multiple' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0],
            'is_filterable' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0],
            // 숫자 필터 구간 (Task 6): {"op": "max", "values": [300, 330, 360]} = "300 이하, 330 이하, 360 이하"
            'filter_ranges' => ['type' => 'JSON', 'null' => true],
            'sort_order'  => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => false, 'default' => 0],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('code');
        $this->forge->addKey(['category_id', 'sort_order']);
        $this->forge->addForeignKey('category_id', 'categories', 'id', '', 'RESTRICT');
        $this->forge->createTable('spec_attributes');

        $this->forge->addField([
            'id'           => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'attribute_id' => ['type' => 'INT', 'unsigned' => true, 'null' => false],
            'name'         => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => false],
            'sort_order'   => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => false, 'default' => 0],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['attribute_id', 'name']);
        $this->forge->addUniqueKey(['id', 'attribute_id']);   // 아래 복합 외래 키가 가리킬 자리
        $this->forge->addForeignKey('attribute_id', 'spec_attributes', 'id', '', 'RESTRICT');
        $this->forge->createTable('spec_options');

        $this->forge->addField([
            'product_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],   // products.id와 같은 BIGINT
            'attribute_id' => ['type' => 'INT', 'unsigned' => true, 'null' => false],
            'option_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['product_id', 'option_id']);
        // 패싯·필터(Task 6): "이 항목에서 이 선택지를 가진 상품" 순서로 찾는다
        $this->forge->addKey(['attribute_id', 'option_id', 'product_id']);
        $this->forge->addKey(['option_id', 'attribute_id']);
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('attribute_id', 'spec_attributes', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey(['option_id', 'attribute_id'], 'spec_options', ['id', 'attribute_id'], '', 'RESTRICT', 'product_spec_options_option_foreign');
        $this->forge->createTable('product_spec_options');

        $this->forge->addField([
            'product_id'   => ['type' => 'BIGINT', 'unsigned' => true, 'null' => false],
            'attribute_id' => ['type' => 'INT', 'unsigned' => true, 'null' => false],
            'value'        => ['type' => 'INT', 'unsigned' => true, 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['product_id', 'attribute_id']);
        // 숫자 구간 필터(Task 6): "이 항목 값이 330 이하인 상품"
        $this->forge->addKey(['attribute_id', 'value', 'product_id']);
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('attribute_id', 'spec_attributes', 'id', '', 'RESTRICT');
        $this->forge->createTable('product_spec_numbers');
    }

    public function down()
    {
        // 자식 → 부모 순서
        $this->forge->dropTable('product_spec_numbers', true);
        $this->forge->dropTable('product_spec_options', true);
        $this->forge->dropTable('spec_options', true);
        $this->forge->dropTable('spec_attributes', true);
    }
}
