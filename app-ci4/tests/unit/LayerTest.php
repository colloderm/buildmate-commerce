<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * 계층 규칙 지키기 (13단계 Task 1): 코드를 글자로 읽어 규칙을 어긴 파일을 찾는다.
 *
 * - 컨트롤러와 화면은 DB를 직접 부르지 않는다. 읽기는 app/Repositories, 규칙이 있는 변경은 app/Services가 한다
 * - Repository는 읽기만 한다
 * - 서비스는 다른 서비스를 안에서 만들지 않고 생성자로 받는다 (Task 3): 생성자만 보고 무엇에 기대는지 알 수 있게
 * - PDO 연결은 service('pdo') 한 곳에서만 연다: 클래스마다 열면 요청당 연결이 늘어 MySQL 한도에 닿는다
 *
 * 왜 테스트로 두나: 문서로만 정해 두면 급할 때 컨트롤러에 조회 한 줄이 다시 들어가고, 아무도 모른 채 쌓인다.
 * shortcut: 글자로만 찾아서 변수에 담아 돌려 부르는 DB 호출은 못 잡는다, 그런 일이 생기면 PHPStan 규칙으로 바꾼다.
 *
 * @internal
 */
final class LayerTest extends CIUnitTestCase
{
    private const DB_CALL = '/\bdb_connect\s*\(|\bDatabase::connect\b|->(?:table|query|transStart|transBegin)\s*\(/';
    private const WRITE   = '/->(?:insert|insertBatch|update|updateBatch|delete|replace|upsert|truncate|transStart|transBegin)\s*\(/';

    public function test_controllers_and_views_do_not_touch_the_database(): void
    {
        $this->assertSame([], [...$this->matching('Controllers', self::DB_CALL), ...$this->matching('Views', self::DB_CALL)]);
    }

    public function test_repositories_only_read(): void
    {
        $this->assertNotEmpty($this->files('Repositories'), '검사할 Repository가 없음: 폴더 이름이 바뀌었나?');
        $this->assertSame([], $this->matching('Repositories', self::WRITE));
    }

    /** 성능 측정 도구(Perf)는 제외: 다른 DB에 직접 붙으려고 부품을 스스로 만든다. 외부 라이브러리를 만드는 것(엑셀)은 해당 없음 */
    public function test_services_receive_other_services_through_the_constructor(): void
    {
        $files    = array_values(array_filter($this->files('Services'), static fn (string $file): bool => ! str_starts_with($file, 'Services/Perf/')));
        $services = array_map(static fn (string $file): string => basename($file, '.php'), $files);
        $made     = [];
        foreach ($files as $file) {
            preg_match_all('/\$this->\w+\s*=\s*new\s+(\w+)\s*\(/', (string) file_get_contents(APPPATH . $file), $found);
            foreach (array_intersect($found[1], $services) as $service) {
                $made[] = "{$file}: {$service}";
            }
        }

        $this->assertNotEmpty($files);
        $this->assertSame([], $made);
    }

    public function test_only_one_place_opens_a_pdo_connection(): void
    {
        $opened = [];
        foreach ($this->files('') as $file) {   // app/ 전체
            $count = preg_match_all('/\bDb::connect\s*\(|\bnew\s+\\\\?PDO\s*\(/', (string) file_get_contents(APPPATH . $file));
            if ($count > 0) {
                $opened[$file] = $count;
            }
        }

        $this->assertSame(['Config/Services.php' => 1], $opened);
    }

    /** @return list<string> $folder에서 $pattern이 나오는 파일 (app/ 기준, 이름순) */
    private function matching(string $folder, string $pattern): array
    {
        return array_values(array_filter($this->files($folder), static fn (string $file): bool => preg_match($pattern, (string) file_get_contents(APPPATH . $file)) === 1));
    }

    /** @return list<string> */
    private function files(string $folder): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APPPATH . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen(APPPATH)));
            }
        }
        sort($files);

        return $files;
    }
}
