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

# The official PHP image ships without php.ini, so the defaults apply:
# upload_max_filesize=2M would reject the 5 MB chunks sent by Upload.jsx.
RUN { \
        echo 'upload_max_filesize=10M'; \
        echo 'post_max_size=12M'; \
        echo 'memory_limit=256M'; \
    } > /usr/local/etc/php/conf.d/meeting-ai.ini

WORKDIR /var/www/html
