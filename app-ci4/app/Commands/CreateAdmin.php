<?php

namespace App\Commands;

use App\Services\AdminActionRejected;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\AdminPermissions;

/**
 * 관리자 계정 만들기 (4단계 Task 1). 첫 owner는 화면이 아니라 이 명령으로만 만든다.
 *
 * 실행: php spark admin:create --email boss@example.com --name 대표 --role owner
 *   비밀번호는 옵션으로 받지 않고 물어본다(옵션이면 셸 기록·프로세스 목록에 남는다). 터미널이면 입력이 화면에 보이지 않고
 *   한 번 더 확인한다. 파이프로 넣을 수도 있다: printf '%s\n' "$PW" | php spark admin:create … (검증 스크립트용)
 *
 * 비밀번호를 시더·저장소에 넣지 않으려는 것이 이 명령을 두는 이유다. 규칙(12자 이상 등)은 AdminAccounts::create 한 곳에 있고,
 * 작업 로그에는 "서버 명령"(admin_id 없음)으로 남는다 (Task 2).
 */
class CreateAdmin extends BaseCommand
{
    protected $group       = 'BuildMate';
    protected $name        = 'admin:create';
    protected $description = '관리자 계정을 만듭니다 (비밀번호는 입력받음).';
    protected $usage       = 'admin:create --email <이메일> --name <이름> --role <owner|operator|viewer>';
    protected $options     = [
        '--email' => '로그인 이메일',
        '--name'  => '화면에 보일 이름',
        '--role'  => 'owner(대표) / operator(운영자) / viewer(조회 전용)',
    ];

    public function run(array $params)
    {
        $email = (string) (CLI::getOption('email') ?? CLI::prompt('이메일', null, 'required'));
        $name  = (string) (CLI::getOption('name') ?? CLI::prompt('이름', null, 'required'));
        $role  = (string) (CLI::getOption('role') ?? CLI::prompt('역할', array_keys(AdminPermissions::ROLES)));

        $password = $this->readPassword('비밀번호 (12자 이상): ');
        if (stream_isatty(STDIN) && $this->readPassword('비밀번호 확인: ') !== $password) {
            CLI::error('두 비밀번호가 다릅니다.');

            return EXIT_USER_INPUT;
        }

        try {
            $id = service('adminAccounts')->create(null, $email, $name, $role, $password);
        } catch (AdminActionRejected $e) {
            CLI::error($e->getMessage());

            return EXIT_USER_INPUT;
        }

        CLI::write(sprintf('관리자 #%d을 만들었습니다: %s (%s)', $id, $email, AdminPermissions::ROLES[$role]), 'green');

        return EXIT_SUCCESS;
    }

    /** 한 줄을 읽는다. 터미널이면 입력 글자를 화면에 보이지 않게 한다(stty) */
    private function readPassword(string $prompt): string
    {
        $tty = stream_isatty(STDIN);
        fwrite(STDOUT, $prompt);
        if ($tty) {
            shell_exec('stty -echo');
        }
        $line = fgets(STDIN);
        if ($tty) {
            shell_exec('stty echo');
            fwrite(STDOUT, PHP_EOL);
        }

        return rtrim((string) $line, "\r\n");
    }
}
