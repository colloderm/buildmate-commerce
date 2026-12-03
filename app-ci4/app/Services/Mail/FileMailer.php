<?php

namespace App\Services\Mail;

use RuntimeException;

/**
 * 개발용 메일 발송기: 실제로 보내지 않고 보관함 폴더에 메일 한 통 = 텍스트 파일 하나로 남긴다 (시뮬레이션).
 * 기본 폴더는 app-ci4/writable/mail/ (git에 올리지 않음). 브라우저 대신 파일을 열어 "보낸 메일"을 확인한다.
 */
final class FileMailer implements Mailer
{
    public function __construct(private readonly string $directory)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0775, true) && ! is_dir($this->directory)) {
            throw new RuntimeException("메일 보관함 폴더를 만들 수 없습니다: {$this->directory}");
        }

        $file    = sprintf('%s/%s-%s.txt', $this->directory, date('Ymd-His'), bin2hex(random_bytes(4)));
        $message = "To: {$to}\nSubject: {$subject}\nDate: " . date(DATE_RFC2822) . "\n\n{$body}\n";
        if (file_put_contents($file, $message) === false) {
            throw new RuntimeException("메일을 보관함에 쓰지 못했습니다: {$file}");
        }
    }
}
