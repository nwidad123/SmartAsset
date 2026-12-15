FROM php:8.4-apache-bookworm AS build
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev python3-venv \
    && docker-php-ext-install pdo_pgsql
RUN python3 -m venv /opt/search && /opt/search/bin/pip install --no-cache-dir google-genai==2.34.0
COPY www/ /src/
RUN find /src -name '*.php' -exec php -l {} \; > /tmp/lint && ! grep -q 'Errors parsing' /tmp/lint

FROM php:8.4-apache-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends libpq5 python3 ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/*:80>/*:8080>/' /etc/apache2/sites-available/000-default.conf \
    && mkdir -p /var/run/apache2 /var/lock/apache2 \
    && chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/docker-php-ext-pdo_pgsql.ini /usr/local/etc/php/conf.d/
COPY --from=build /src/ /var/www/html/
COPY --from=build /opt/search /opt/search
COPY cloud/worker/ai_errors.py /opt/search/ai_errors.py
COPY cloud/search/query.py /opt/search/query.py
COPY worker/ /var/worker/
RUN install -d -m 0750 -o www-data -g www-data /data/uploads \
    && printf 'upload_max_filesize=20M\npost_max_size=22M\n' > /usr/local/etc/php/conf.d/uploads.ini
USER www-data
EXPOSE 8080
CMD ["apache2-foreground"]
