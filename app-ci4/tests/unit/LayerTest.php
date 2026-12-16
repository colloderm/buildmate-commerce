<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * 계층 규칙 지키기 (13단계 Task 1): 코드를 글자로 읽어 규칙을 어긴 파일을 찾는다.
 *
 * - 컨트롤러와 화면은 DB를 직접 부르지 않는다. 읽기는 app/Repositories, 규칙이 있는 변경은 app/Services가 한다
 * - Repository는 읽기만 한다
 *
 * 왜 테스트로 두나: 문서로만 정해 두면 급할 때 컨트롤러에 조회 한 줄이 다시 들어가고, 아무도 모른 채 쌓인다.
 * shortcut: 글자로만 찾아서 변수에 담아 돌려 부르는 DB 호출은 못 잡는다, 그런 일이 생기면 PHPStan 규칙으로 바꾼다.
 *
 * @internal
 */
final class LayerTest extends CIUnitTestCase
{
    /** 아직 옮기지 않은 파일 (app/ 기준). 옮길 때마다 지운다: 목록과 실제가 다르면 양쪽 모두 실패한다 */
    private const NOT_MOVED_YET = [
        'Controllers/Admin/Admins.php',
        'Controllers/Admin/Deals.php',
        'Controllers/Admin/Home.php',
        'Controllers/Admin/Logs.php',
        'Controllers/Admin/Members.php',
        'Controllers/Admin/ProductImports.php',
        'Controllers/Admin/Products.php',
        'Controllers/Admin/Questions.php',
        'Controllers/Admin/Reviews.php',
        'Controllers/BaseController.php',
        'Controllers/Cart.php',
        'Controllers/Checkout.php',
        'Controllers/Products.php',
    ];

    private const DB_CALL = '/\bdb_connect\s*\(|\bDatabase::connect\b|->(?:table|query|transStart|transBegin)\s*\(/';
    private const WRITE   = '/->(?:insert|insertBatch|update|updateBatch|delete|replace|upsert|truncate|transStart|transBegin)\s*\(/';

    public function test_controllers_and_views_do_not_touch_the_database(): void
    {
        $this->assertSame(self::NOT_MOVED_YET, [...$this->matching('Controllers', self::DB_CALL), ...$this->matching('Views', self::DB_CALL)]);
    }

    public function test_repositories_only_read(): void
    {
        $this->assertNotEmpty($this->files('Repositories'), '검사할 Repository가 없음: 폴더 이름이 바뀌었나?');
        $this->assertSame([], $this->matching('Repositories', self::WRITE));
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
