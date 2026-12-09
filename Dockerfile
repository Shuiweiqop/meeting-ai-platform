FROM php:8.3-cli

# FFmpeg extracts audio from video; git and unzip are for Composer
RUN apt-get update && apt-get install -y --no-install-recommends \
        ffmpeg git unzip \
    && rm -rf /var/lib/apt/lists/*

# PHP extensions
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis pcntl bcmath intl zip gd opcache

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN git config --global --add safe.directory /var/www/html

WORKDIR /var/www/html
