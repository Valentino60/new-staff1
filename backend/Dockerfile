FROM php:8.4-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libonig-dev libsqlite3-dev \
    && docker-php-ext-install curl mbstring pdo_sqlite \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

COPY backend/apache-iceberry.conf /etc/apache2/conf-available/iceberry.conf
RUN a2enconf iceberry

WORKDIR /var/www/html
COPY . /var/www/html

RUN mkdir -p /var/data/uploads \
    && chown -R www-data:www-data /var/www/html/backend/storage /var/data \
    && chmod 750 /var/www/html/backend/storage

ENV APP_ENV=production
ENV DATABASE_PATH=/var/data/iceberry.sqlite
ENV UPLOADS_DIR=/var/data/uploads

EXPOSE 80
CMD ["sh", "-c", "mkdir -p /var/data/uploads && chown -R www-data:www-data /var/data && php backend/setup.php && apache2-foreground"]
