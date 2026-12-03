<?php

namespace App\Services;

use RuntimeException;

/**
 * 관리자 동작을 할 수 없다 (4단계 Task 2). 메시지 = 관리자 화면·명령에 그대로 보여 줄 이유.
 * 예: 짧은 비밀번호, 이미 있는 이메일, 자기 계정 끄기, 마지막 대표 낮추기. 이때 아무것도 바뀌지 않고 작업 로그도 없다.
 * (고객용 OrderActionRejected와 나눈 이유: 컨트롤러가 이 예외만 골라 422로 그리고, DB 오류 같은 다른 예외는 500으로 둔다)
 */
final class AdminActionRejected extends RuntimeException
{
}
