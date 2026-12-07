# UniPrint: PHP 8.2 + Apache. Used by docker-compose.yml for both the web app and the worker.
FROM php:8.2-apache

# pdo_mysql for the database, pcntl so the worker stops cleanly on "docker compose stop".
# .htaccess needs mod_rewrite and AllowOverride.
RUN docker-php-ext-install pdo_mysql pcntl \
 && a2enmod rewrite \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
 && echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf \
 && a2enconf servername

# Uploads up to 25 MB; no output buffering so live updates (Server-Sent Events) are sent immediately.
RUN { \
      echo 'upload_max_filesize = 26M'; \
      echo 'post_max_size = 28M'; \
      echo 'output_buffering = Off'; \
      echo 'date.timezone = Asia/Manila'; \
    } > /usr/local/etc/php/conf.d/uniprint.ini

WORKDIR /var/www/html
COPY . .
RUN mkdir -p storage/uploads \
 && chown -R www-data:www-data storage assets/samples \
 && install -m 0755 docker/entrypoint.sh /usr/local/bin/uniprint-entrypoint

ENTRYPOINT ["uniprint-entrypoint"]
CMD ["apache2-foreground"]
