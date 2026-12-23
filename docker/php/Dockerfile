FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends cron unzip && rm -rf /var/lib/apt/lists/* && docker-php-ext-install mysqli && a2enmod rewrite && sed -i 's|/var/www/html|/var/www/html/public|g' /etc/apache2/sites-enabled/000-default.conf
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/
COPY docker/apache/site.conf /etc/apache2/conf-enabled/site.conf
COPY docker/php/local.ini /usr/local/etc/php/conf.d/local.ini
COPY docker/cron/schedule /etc/cron.d/stockbridge
RUN chmod 644 /etc/cron.d/stockbridge
