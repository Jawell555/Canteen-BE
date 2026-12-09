FROM dunglas/frankenphp:1-php8.2-alpine

# Install PostgreSQL (Neon) and recommended Laravel extensions
RUN install-php-extensions \
    pdo_pgsql \
    pgsql \
    bcmath \
    intl \
    zip \
    opcache

WORKDIR /app

# Install Composer dependencies using cached layers
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader

# Copy application source code
COPY . .

# Ensure storage directories exist, have proper permissions, and remove file capabilities
# (Required on Render to prevent "frankenphp: Operation not permitted")
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache \
    && chmod +x docker-entrypoint.sh \
    && apk add --no-cache libcap \
    && setcap -r /usr/local/bin/frankenphp

# Production OPcache and upload size tuning
RUN { \
        echo "opcache.enable=1"; \
        echo "opcache.validate_timestamps=0"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=16"; \
        echo "opcache.max_accelerated_files=10000"; \
    } > /usr/local/etc/php/conf.d/opcache-prod.ini \
    && { \
        echo "upload_max_filesize=12M"; \
        echo "post_max_size=16M"; \
    } > /usr/local/etc/php/conf.d/uploads.ini

# Default environment settings
ENV APP_ENV=production
ENV APP_DEBUG=false

ENTRYPOINT ["/app/docker-entrypoint.sh"]
CMD ["frankenphp", "php-server", "--root=/app/public"]
