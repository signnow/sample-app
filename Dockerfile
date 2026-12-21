FROM php:8.4-fpm

COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer
COPY . /app

RUN apt-get update && apt-get install -y \
        git \
        nginx \
        supervisor \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libtidy-dev \
        libzip-dev \
        && docker-php-ext-configure gd --with-freetype --with-jpeg \
        && docker-php-ext-install -j$(nproc) gd pdo_mysql exif tidy zip \
        && cp -R /app/docker/nginx/* /etc/nginx/ \
        && cp /app/docker/php/app.ini /usr/local/etc/php/conf.d/php.ini \
        && cp /app/docker/supervisor/supervisor.conf /etc/supervisor/conf.d/supervisor.conf \
        && cp /app/docker/provision/entrypoint.sh /entrypoint.sh

RUN bash /app/docker/provision/after-build.sh

EXPOSE 80 9000

WORKDIR /app

ENTRYPOINT ["/entrypoint.sh"]

CMD ["/usr/bin/supervisord"]
