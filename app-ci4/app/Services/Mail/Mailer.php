<?php

namespace App\Services\Mail;

/**
 * 메일 보내기 (3단계 Task 7 추가: 적립금 소멸 예정 안내).
 *
 * 결제의 PaymentGateway처럼 "보내는 방법"을 바꿔 끼울 수 있게 인터페이스로 둔다.
 * 지금은 실제 메일 서버가 없으므로 FileMailer(보관함 폴더에 파일로 남김)만 있다. 실제 발송(SMTP 등)은 범위 밖.
 * 보내지 못하면 예외를 던진다: 호출한 쪽이 "보냄" 표시를 되돌려 다음에 다시 보내게.
 */
interface Mailer
{
    public function send(string $to, string $subject, string $body): void;
}
