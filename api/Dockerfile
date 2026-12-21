FROM php:8.3-apache

# Install system dependencies & PHP extensions required by Queen's Palace API
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates \
    libfreetype6-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libwebp-dev \
    libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) pdo_mysql mysqli gd zip opcache \
    && a2enmod rewrite headers deflate \
    && rm -rf /var/lib/apt/lists/*

# Enable .htaccess overrides in /var/www/html
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Production PHP tuning
RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.memory_consumption=128'; \
    echo 'opcache.max_accelerated_files=4000'; \
    echo 'upload_max_filesize=10M'; \
    echo 'post_max_size=12M'; \
    echo 'output_buffering=Off'; \
} > /usr/local/etc/php/conf.d/qep-prod.ini

WORKDIR /var/www/html
COPY . /var/www/html

RUN mkdir -p /var/www/html/uploads && chown -R www-data:www-data /var/www/html/uploads

# Support dynamic $PORT injected by Render, Koyeb, Railway, or Fly.io
# Run idempotent migrations on startup before launching Apache
EXPOSE 8080
CMD ["/bin/bash", "-c", "PORT=${PORT:-8080}; sed -i \"s/Listen 80/Listen ${PORT}/\" /etc/apache2/ports.conf && sed -i \"s/:80>/:${PORT}>/\" /etc/apache2/sites-available/000-default.conf && (php v2/migrations/add_bandwidth_phase_indexes.php || true) && (php v2/migrations/add_offline_sync_support.php || true) && apache2-foreground"]
