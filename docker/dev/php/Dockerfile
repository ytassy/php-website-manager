FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git unzip curl libcurl4-openssl-dev libicu-dev libonig-dev libzip-dev \
        libxml2-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev util-linux \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" curl intl mbstring pdo_mysql zip dom xml xmlwriter gd \
    && sed -i 's/^Listen 80$/Listen 80\nListen 8088/' /etc/apache2/ports.conf \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY apache.conf /etc/apache2/sites-available/000-default.conf
COPY php.ini /usr/local/etc/php/conf.d/development.ini
COPY entrypoint.sh /usr/local/bin/dev-entrypoint
RUN chmod +x /usr/local/bin/dev-entrypoint

ENTRYPOINT ["dev-entrypoint"]
CMD ["apache2-foreground"]
WORKDIR /workspace
