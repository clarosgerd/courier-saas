# API de StageCARGO para desarrollo local (frontend): PHP 8.4 con las extensiones del proyecto.
# Lo usa docker-compose.dev.yml; el código se monta desde el repositorio (no se copia a la imagen).
FROM php:8.4-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libpq-dev libzip-dev libicu-dev libpng-dev libjpeg-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_pgsql pgsql zip intl gd bcmath pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/dev/php.ini /usr/local/etc/php/conf.d/stagecargo.ini

WORKDIR /app
