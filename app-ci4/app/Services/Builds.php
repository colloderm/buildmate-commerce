<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * 저장한 PC 견적 (5단계 Task 10, 설계 5.1 "저장·링크 공유"). 사용: service('builds').
 * 부르는 곳: Controllers\Builder(저장·공유·목록·삭제), Admin\Rules(견적 통계). 레거시 마이페이지는 같은 표를 직접 읽기만 한다.
 *
 * - 저장은 견적 화면과 같은 PcBuilder::review로 다시 읽은 부품만 (숨김·없는 상품·이상한 값은 빠진다). 부품 번호만 기억하고,
 *   가격·호환성은 열 때마다 지금 기준으로 다시 계산한다 (부르는 쪽이 query를 review에 넣는다)
 * - 공유 토큰: 22자 영문·숫자 무작위(random_int, 약 131비트) → 추측할 수 없다. 번호로 여는 길은 만들지 않는다 (리뷰 포인트 10)
 * - 회원당 MAX_PER_MEMBER개: 회원 줄을 FOR UPDATE로 잠그고 센다 → 같은 회원이 동시에 저장해도 한도를 넘지 않는다
 */
final class Builds
{
    public const MAX_PER_MEMBER = 50;
    public const NAME_MAX       = 50;
    private const TOKEN_LENGTH  = 22;
    private const TOKEN_CHARS   = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly PcBuilder $builder,
    ) {
    }

    /**
     * @param array<string, mixed> $query 폼 값 그대로 (칸 => 상품 번호 글자)
     * @return array{id: int, token: string, name: string}
     * @throws BuildRejected name(50자 초과) | parts(저장할 부품 없음) | limit(50개 다 참)
     */
    public function save(int $memberId, string $name, array $query): array
    {
        $name = trim($name);
        if ($name === '') {
            $name = '내 견적 ' . date('n월 j일');
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new BuildRejected('name', self::message('name'));
        }
        $parts = $this->builder->review($query, false)['query'];
        if ($parts === []) {
            throw new BuildRejected('parts', self::message('parts'));
        }

        $this->db->transBegin();
        try {
            // 같은 회원의 동시 저장을 한 줄로 세운다 (세는 것과 넣는 것 사이에 다른 저장이 끼지 못하게)
            $this->db->query('SELECT id FROM members WHERE id = ? FOR UPDATE', [$memberId]);
            if ($this->db->table('builds')->where('member_id', $memberId)->countAllResults() >= self::MAX_PER_MEMBER) {
                throw new BuildRejected('limit', self::message('limit'));
            }
            $now   = date('Y-m-d H:i:s');
            $token = self::token();
            $this->db->table('builds')->insert(['member_id' => $memberId, 'name' => $name, 'share_token' => $token, 'created_at' => $now, 'updated_at' => $now]);
            $id = (int) $this->db->insertID();
            $this->db->table('build_items')->insertBatch(array_map(
                static fn (string $slot, int $productId): array => ['build_id' => $id, 'slot' => $slot, 'product_id' => $productId],
                array_keys($parts),
                $parts,
            ));
            $this->db->transCommit();
        } catch (Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['id' => $id, 'token' => $token, 'name' => $name];
    }

    /** 거부 이유 코드 → 고객에게 보일 문장 (저장 결과 주소 ?save=이유를 화면이 다시 문장으로 바꿀 때도 쓴다). 모르는 코드는 null */
    public static function message(string $reason): ?string
    {
        return match ($reason) {
            'name'  => '견적 이름은 ' . self::NAME_MAX . '자까지 쓸 수 있습니다.',
            'parts' => '저장할 부품이 없습니다. 먼저 부품을 고르세요.',
            'limit' => '견적은 ' . self::MAX_PER_MEMBER . '개까지 저장할 수 있습니다. 내 견적에서 쓰지 않는 견적을 지운 뒤 다시 저장하세요.',
            default => null,
        };
    }

    /** 공유 토큰으로 찾기. 형식이 틀리거나 없으면 null. @return ?array{id, member_id, name, token, created_at, query} */
    public function byToken(string $token): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{' . self::TOKEN_LENGTH . '}$/', $token) !== 1) {
            return null;
        }
        $row = $this->db->table('builds')->where('share_token', $token)->get()->getRowArray();
        // DB 비교는 대소문자를 가리지 않으므로(기본 정렬 규칙) 글자 그대로 한 번 더 비교한다
        if ($row === null || $row['share_token'] !== $token) {
            return null;
        }

        return $this->withParts([$row])[0];
    }

    /** 내 견적 (최근 저장 순, 최대 MAX_PER_MEMBER개) */
    public function forMember(int $memberId, int $limit = self::MAX_PER_MEMBER): array
    {
        $rows = $this->db->table('builds')->where('member_id', $memberId)->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();

        return $this->withParts($rows);
    }

    /** 내 견적이면 지우고 true. 남의 견적·없는 견적은 false (아무것도 안 바뀜). 부품 줄은 CASCADE */
    public function delete(int $memberId, int $buildId): bool
    {
        $this->db->table('builds')->where(['id' => $buildId, 'member_id' => $memberId])->delete();

        return $this->db->affectedRows() === 1;
    }

    /** 저장된 견적 수 (관리자 견적 통계) */
    public function count(): int
    {
        return $this->db->table('builds')->countAllResults();
    }

    /** 최근 저장한 견적들의 부품 (관리자 규칙별 걸린 횟수). @return list<array<string, int>> */
    public function recentQueries(int $limit): array
    {
        $rows = $this->db->table('builds')->select('id')->orderBy('id', 'DESC')->limit($limit)->get()->getResultArray();

        return array_column($this->withParts($rows), 'query');
    }

    // ----- 내부 -----

    /** 견적 줄들에 부품(query: 칸 => 상품 번호, 견적 칸 순서)을 붙여 바깥 모양으로 */
    private function withParts(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $items = [];
        foreach ($this->db->table('build_items')->whereIn('build_id', array_column($rows, 'id'))->get()->getResultArray() as $item) {
            $items[(int) $item['build_id']][$item['slot']] = (int) $item['product_id'];
        }
        $order = array_flip(array_keys(PcBuilder::SLOTS));

        return array_map(static function (array $row) use ($items, $order): array {
            $query = $items[(int) $row['id']] ?? [];
            uksort($query, static fn (string $a, string $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

            return [
                'id'         => (int) $row['id'],
                'member_id'  => isset($row['member_id']) ? (int) $row['member_id'] : null,
                'name'       => $row['name'] ?? null,
                'token'      => $row['share_token'] ?? null,
                'created_at' => $row['created_at'] ?? null,
                'query'      => $query,
            ];
        }, $rows);
    }

    private static function token(): string
    {
        $token = '';
        for ($i = 0; $i < self::TOKEN_LENGTH; $i++) {
            $token .= self::TOKEN_CHARS[random_int(0, strlen(self::TOKEN_CHARS) - 1)];
        }

        return $token;
    }
}
