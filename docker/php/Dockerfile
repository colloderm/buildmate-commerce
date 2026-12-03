FROM php:8.4-fpm

# intl: CI4 필수 / pdo_mysql: 레거시·SharedAuth / mysqli: CI4 DB 드라이버
# unzip: composer가 패키지(zip)를 풀 때 필요 (Task 2 create-project)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev unzip \
    && docker-php-ext-install intl pdo_mysql mysqli \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/buildmate.ini
# 작업자 50개 (3단계 Task 6 동시성 측정). 이유는 파일 안 설명
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/zz-buildmate.conf

# docker compose exec 명령이 저장소 루트에서 시작하도록
WORKDIR /var/www
