FROM composer:2 AS composer-bin
FROM wordpress:7.1.4-php8.3-apache
COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends \
    libonig-dev tesseract-ocr tesseract-ocr-ben poppler-utils fonts-noto-core \
    && (php -m | grep -q '^mbstring$' || docker-php-ext-install mbstring) \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/mhs-vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --classmap-authoritative \
    && composer clear-cache
ENV XDG_CACHE_HOME=/tmp/.cache
WORKDIR /var/www/html
