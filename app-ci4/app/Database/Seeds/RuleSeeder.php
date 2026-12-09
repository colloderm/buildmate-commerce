<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;
use RuntimeException;

/**
 * 첫 호환성 규칙 5개 (5단계 Task 8, 설계 5.1의 다섯 규칙). 실행: php spark db:seed RuleSeeder
 * SpecSeeder(스펙 항목)를 먼저 실행해야 한다: 규칙은 항목 코드를 가리킨다.
 *
 * 두 번 실행해도 안전하다: 같은 종류·같은 대상 항목의 규칙이 이미 있으면 건너뛴다(관리자가 고친 값도 그대로 둔다).
 * 관리자 화면 대신 시더로 넣는 이유: 새 환경(테스트 DB, 시연)에서도 같은 규칙으로 시작하게.
 */
class RuleSeeder extends Seeder
{
    /** [종류, 앞 항목, 뒤 항목, 파워 값, 추천할 쪽, 안내 문구] — 순서 = 화면 순서 */
    private const RULES = [
        ['option_match', 'cpu.socket', 'mainboard.socket', null, 'right', 'CPU와 메인보드의 소켓이 다릅니다. CPU와 같은 소켓의 메인보드를 고르세요.'],
        ['option_match', 'memory.type', 'mainboard.memory', null, 'left', '메인보드가 지원하지 않는 메모리 규격입니다. 메인보드에 맞는 메모리를 고르세요.'],
        ['power_capacity', 'psu.watt', null, [['cpu.tdp', 'gpu.power'], 100, 130], 'left', '파워 용량이 부족합니다. 정격 출력이 더 큰 파워를 고르세요.'],
        ['option_match', 'mainboard.form_factor', 'case.form_factor', null, 'right', '케이스에 메인보드가 들어가지 않습니다. 메인보드 크기를 지원하는 케이스를 고르세요.'],
        ['size_fit', 'gpu.length', 'case.gpu_max', null, 'right', '그래픽카드가 케이스보다 깁니다. 더 긴 그래픽카드를 넣을 수 있는 케이스를 고르세요.'],
    ];

    public function run(): void
    {
        $ids = [];   // 항목 코드 => 번호
        foreach ($this->db->table('spec_attributes')->select('id, code')->get()->getResultArray() as $row) {
            $ids[$row['code']] = (int) $row['id'];
        }
        $id = static function (string $code) use ($ids): int {
            return $ids[$code] ?? throw new RuntimeException("스펙 항목 {$code}이 없습니다. SpecSeeder를 먼저 실행하세요.");
        };
        $now = date('Y-m-d H:i:s');

        foreach (self::RULES as [$kind, $left, $right, $power, $suggest, $message]) {
            $exists = $this->db->table('compatibility_rules')
                ->where('kind', $kind)->where('left_attribute_id', $id($left))
                ->where('right_attribute_id', $right === null ? null : $id($right))
                ->countAllResults();
            if ($exists > 0) {
                continue;
            }

            $this->db->table('compatibility_rules')->insert([
                'kind'               => $kind,
                'left_attribute_id'  => $id($left),
                'right_attribute_id' => $right === null ? null : $id($right),
                // 파워 규칙만: 소비 항목, 기본 W, 여유율(백분율 정수, 130 = 1.3배)
                'params'             => $power === null ? null : json_encode([
                    'consumers'      => array_map($id, $power[0]),
                    'base_watt'      => $power[1],
                    'margin_percent' => $power[2],
                ]),
                'suggest'            => $suggest,
                'is_enabled'         => 1,
                'message'            => $message,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
        }
    }
}
