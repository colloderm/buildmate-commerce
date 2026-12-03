# 003. 관리자 로그인: 고객 로그인과 분리한 CI4 세션 + 코드에 고정한 역할 권한 표

- 상태: 채택 (4단계 Task 1, 2026-12-03)
- 관련 코드: `app-ci4/app/Services/AdminAuth.php`, `app-ci4/app/Libraries/AdminSession.php`, `app-ci4/app/Config/Services.php`(session·adminAuth),
  `app-ci4/app/Config/Session.php`, `app-ci4/app/Config/AdminPermissions.php`, `app-ci4/app/Filters/AdminFilter.php`, `app-ci4/app/Config/Routes.php`(admin 묶음),
  `shared/src/LoginThrottle.php`, `app-ci4/app/Commands/CreateAdmin.php`
- 검증: `app-ci4/tests/Services/{AdminAuthTest,AdminPermissionsTest}.php`, `app-ci4/tests/Feature/Admin/AdminAccessTest.php`, `scripts/check-admin.sh`

## 상황

4단계에서 관리자 화면(주문·상품·회원·리뷰 관리)을 CI4로 만든다. 관리자는 고객보다 할 수 있는 일이 훨씬 크다
(환불, 재고, 적립금 지급, 개인정보가 든 엑셀). 정해야 할 것:

1. **어떤 로그인을 쓰나**: 1단계의 공유 로그인(`SharedAuth`, `auth_tokens` + `bm_auth` 쿠키, ADR 001)을 그대로 쓸지.
2. **누가 무엇을 할 수 있나**: 대표·운영자·조회 전용(7단계 배포의 체험 계정)을 어떻게 나누고, 빠뜨림 없이 검사할지.
3. **실패 제한**: 고객 로그인의 "10분 안에 5번 → 잠금"(2단계 Task 8)을 관리자에게도 어떻게 적용할지.

## 검토한 방법

| | 방법 | 장점 | 단점 |
|---|---|---|---|
| A | 고객 `members`에 `is_admin`·역할 칸을 더하고 `SharedAuth` 재사용 | 코드가 가장 적다 | 고객 쿠키 하나가 털리면 관리자 권한까지 넘어간다. 쿠키가 쇼핑몰 모든 요청에 실리고(`Path=/`, `SameSite=Lax`) 12시간 고정이라 관리자 기준으로는 느슨하다. 관리자가 쇼핑몰 회원이 되어 버린다 |
| B | 관리자 계정은 따로(`admins`), 로그인은 `SharedAuth` 같은 토큰 방식을 하나 더 | 레거시에서도 관리자 확인 가능 | 관리자 화면은 전부 CI4라서 레거시가 관리자를 알아볼 일이 없다. 토큰 테이블·만료 처리를 다시 만드는 셈 |
| C | 관리자 계정은 따로, 로그인은 **CI4 세션** (관리자 화면에서만 시작) | 프레임워크 기능(세션 번호 재발급, 파일 저장)을 그대로 쓰고, 쿠키를 `/admin`에만 묶을 수 있다 | CI4 세션 쿠키 설정이 사이트 전체 쿠키 설정을 따라서 그대로는 `Path=/admin`을 줄 수 없다 (아래 "세션 쿠키") |

권한은 "역할을 화면에서 만들고 권한을 체크박스로 고르는" 범용 방식도 검토했지만, 역할이 3개로 정해져 있고 설계 13-12(호환성 규칙)와 같은
원칙(규칙 종류는 코드로 고정, 관리자는 값만 바꿈)에 따라 쓰지 않았다.

## 결정

**C**를 쓰고, 권한은 코드의 표 하나로 정한다.

- **계정**: `admins` 테이블(이메일 UNIQUE, 이름, 비밀번호 해시, 역할, 활성 여부, 마지막 로그인). 고객 `members`와 섞지 않는다.
  첫 계정은 `spark admin:create`로만 만든다(비밀번호는 입력받고 옵션·시더·저장소에 두지 않음). 비밀번호 12자 이상.
- **세션**: CI4 세션, 쿠키 `bm_admin`, `Path=/admin`, `HttpOnly`, `SameSite=Strict`.
  - 로그인하면 세션 번호를 새로 발급한다(로그인 전에 심어 둔 번호를 못 쓰게, 세션 고정 공격 방지).
  - 30분 동안 요청이 없거나 로그인한 지 8시간이 지나면 로그아웃. 세션에는 관리자 번호와 두 시각만 두고, 역할·활성 여부는
    **요청마다 DB에서 다시 읽는다**: 계정을 끄거나 역할을 낮추면 다음 요청부터 바로 적용된다.
  - 세션은 `AdminAuth`가 처음 부를 때 시작되므로 고객 화면은 여전히 세션을 쓰지 않는다.
- **권한**: `Config\AdminPermissions`의 표(권한 → 역할 목록). 경로마다 `['filter' => 'admin:orders.view']`처럼 권한 이름을 붙인다.
  - 로그인 안 함: GET은 관리자 로그인으로(돌아올 주소 포함), 그 밖의 요청은 401. 권한 없음: 403. 컨트롤러는 실행되지 않는다.
  - 표에 없는 권한 이름은 예외(오타를 "아무도 못 씀"으로 조용히 넘기지 않음). 표에 없는 역할은 아무 권한도 없다.
  - **권한을 붙이지 않은 `/admin` 경로가 있으면 테스트가 실패한다**(`AdminAccessTest`가 경로 목록을 훑는다. 예외는 로그인·로그아웃뿐).
  - 메뉴는 그 역할이 가진 권한의 항목만 보이지만, 이는 편의일 뿐이고 검사는 필터가 한다.
- **실패 제한**: 고객 쪽 코드를 `shared/src/LoginThrottle.php`로 꺼내 고객(`SharedAuth`, scope `member`)과 관리자(`AdminAuth`, scope `admin`)가
  같은 규칙을 쓴다. `login_attempts`에 `scope` 칸을 더해 기록은 따로 센다(관리자 화면 실패가 같은 이메일의 고객을 잠그지 않음).
  없는 이메일도 같은 시간이 걸리고 실패로 센다(계정 여부가 드러나지 않음). 비활성 계정은 비밀번호가 맞아도 같은 실패 문구.

## 세션 쿠키를 `/admin`에 묶는 방법

CI4 `Session`은 쿠키 경로·SameSite를 사이트 전체 쿠키 설정(`Config\Cookie`)에서 가져온다. 그 설정을 `/admin`으로 바꾸면
주문서의 CSRF 쿠키(`csrf_cookie_name`)까지 `/admin`에만 보내져 주문이 깨진다. 그래서

- `App\Libraries\AdminSession`(기본 `Session`을 상속)이 세션 쿠키만 `Path=/admin`, `SameSite=Strict`로 바꾸고,
- `Config\Services::session()`이 기본 세션 대신 이것을 만든다(파일 저장만, 서버 여러 대가 되면 7단계에서 저장소와 함께 다시 본다).

테스트에서는 CI4가 세션을 `MockSession`으로 바꿔 끼우므로 쿠키 머리글은 phpunit으로 볼 수 없다. 그래서 `check-admin.sh`가
실제 요청으로 쿠키 속성·세션 번호 재발급·로그아웃 뒤 옛 쿠키 거부를 확인한다.

## 받아들이는 한계

- 로그인하지 않은 채 `/admin` 아래를 열기만 해도 빈 세션 파일이 생긴다. 8시간 뒤 PHP 세션 정리가 지운다.
- 같은 이메일로 관리자 계정을 동시에 두 개 만들면 둘째는 친절한 문구 대신 DB 오류로 끝난다(UNIQUE가 막음). owner만 하는 드문 일이라 둔다.
- IP 기준 제한은 고객과 마찬가지로 없다(7단계 배포에서 다시 본다).

## 결과

- 고객 쿠키로는 관리자 화면에 들어올 수 없고, 관리자 쿠키는 쇼핑몰 요청에 실리지 않는다.
- 새 관리자 화면을 만들 때 할 일: 경로에 `admin:권한`을 붙이고(빼먹으면 테스트 실패), 필요하면 표에 권한을 더하고(표 테스트도 함께),
  레이아웃 메뉴에 한 줄 더한다.
