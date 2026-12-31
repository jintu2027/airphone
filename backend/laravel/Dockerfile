FROM composer:2 AS composer-bin

FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev unzip
RUN docker-php-ext-install pdo_mysql bcmath opcache mbstring
RUN a2enmod rewrite headers
RUN rm -rf /var/lib/apt/lists/*
COPY --from=composer-bin /usr/bin/composer /usr/bin/composer
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!$APACHE_DOCUMENT_ROOT!g' /etc/apache2/sites-available/000-default.conf
RUN printf '<Directory /var/www/html/public>\nAllowOverride All\nRequire all granted\n</Directory>\n' > /etc/apache2/conf-available/airphone-laravel.conf && a2enconf airphone-laravel
WORKDIR /var/www/html
COPY backend/laravel/ ./
COPY backend/src/ /var/www/src/
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --optimize-autoloader
RUN chown -R www-data:www-data storage bootstrap/cache
EXPOSE 80
