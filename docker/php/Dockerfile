FROM php:8.4-fpm

# intl: CI4 필수 / pdo_mysql: 레거시·SharedAuth / mysqli: CI4 DB 드라이버
# unzip: composer가 패키지(zip)를 풀 때 필요 (Task 2 create-project)
# zip(libzip-dev): xlsx 파일은 zip 묶음이라 엑셀 읽기·쓰기(OpenSpout)에 필요 (4단계 Task 3)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev unzip libzip-dev \
    && docker-php-ext-install intl pdo_mysql mysqli zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# supercronic: 컨테이너용 cron (7단계 Task 1, scheduler 서비스가 씀).
# 리눅스 cron과 달리 환경 변수(DB 접속 값)를 그대로 넘기고, 실행 기록을 docker 로그로 보내고,
# 같은 작업이 아직 돌고 있으면 다음 실행을 건너뛴다. 공식 릴리스를 받아 SHA1이 맞을 때만 설치(올릴 때는 두 값만 바꾼다)
ARG SUPERCRONIC_VERSION=v0.2.52
ARG SUPERCRONIC_SHA1=ceb24d8f00dd413eae87e7ff0b3b10d065acbf98
RUN curl -fsSLo /usr/local/bin/supercronic \
        "https://github.com/aptible/supercronic/releases/download/${SUPERCRONIC_VERSION}/supercronic-linux-amd64" \
    && echo "${SUPERCRONIC_SHA1}  /usr/local/bin/supercronic" | sha1sum -c - \
    && chmod +x /usr/local/bin/supercronic
COPY php.ini /usr/local/etc/php/conf.d/buildmate.ini
# 작업자 50개 (3단계 Task 6 동시성 측정). 이유는 파일 안 설명
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/zz-buildmate.conf

# 볼륨이 붙을 자리를 미리 만든다 (ADR 004). 빈 볼륨은 처음 붙을 때 이 폴더의 소유자를 이어받으므로
# 웹 요청(www-data)이 쓰는 writable 세 폴더는 www-data 소유로. vendor는 composer(root)가 채우므로 root 그대로
RUN mkdir -p /var/www/app-ci4/vendor /var/www/app-ci4/writable/debugbar /var/www/app-ci4/writable/session /var/www/app-ci4/writable/cache \
    && chown www-data:www-data /var/www/app-ci4/writable/debugbar /var/www/app-ci4/writable/session /var/www/app-ci4/writable/cache

# docker compose exec 명령이 저장소 루트에서 시작하도록
WORKDIR /var/www
