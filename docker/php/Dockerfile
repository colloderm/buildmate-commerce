FROM php:8.4-fpm

# intl: CI4 필수 / pdo_mysql: 레거시·SharedAuth / mysqli: CI4 DB 드라이버
# unzip: composer가 패키지(zip)를 풀 때 필요 (Task 2 create-project)
# zip(libzip-dev): xlsx 파일은 zip 묶음이라 엑셀 읽기·쓰기(OpenSpout)에 필요 (4단계 Task 3)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev unzip libzip-dev \
    && docker-php-ext-install intl pdo_mysql mysqli zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/buildmate.ini
# 작업자 50개 (3단계 Task 6 동시성 측정). 이유는 파일 안 설명
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/zz-buildmate.conf

# 볼륨이 붙을 자리를 미리 만든다 (ADR 004). 빈 볼륨은 처음 붙을 때 이 폴더의 소유자를 이어받으므로
# 웹 요청(www-data)이 쓰는 writable 세 폴더는 www-data 소유로. vendor는 composer(root)가 채우므로 root 그대로
RUN mkdir -p /var/www/app-ci4/vendor /var/www/app-ci4/writable/debugbar /var/www/app-ci4/writable/session /var/www/app-ci4/writable/cache \
    && chown www-data:www-data /var/www/app-ci4/writable/debugbar /var/www/app-ci4/writable/session /var/www/app-ci4/writable/cache

# docker compose exec 명령이 저장소 루트에서 시작하도록
WORKDIR /var/www
