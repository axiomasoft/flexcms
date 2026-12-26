FROM php:8.5-fpm-trixie@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9
RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev libsodium-dev unzip git \
 && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
 && docker-php-ext-install -j4 intl pdo_pgsql zip bcmath gd \
 && rm -rf /var/lib/apt/lists/*
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN curl -fsSL https://getcomposer.org/download/2.11.4/composer.phar -o /usr/local/bin/composer \
 && echo "564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de  /usr/local/bin/composer" | sha256sum -c - \
 && chmod +x /usr/local/bin/composer
