# Registrierungsseite (WoWSimpleRegistration von masterking32): legt Accounts direkt in acore_auth.account an (SRP6).
FROM php:8.3-apache
ARG WSR_SHA=ee70f0b1df82998c9b3be89f979e4fda1a8aecd4
RUN echo 'Acquire::Retries "5"; Acquire::http::Timeout "30";' > /etc/apt/apt.conf.d/80-wiederholen   # Mirror-Aussetzer in der CI
RUN apt-get update && apt-get install -y --no-install-recommends \
      curl ca-certificates unzip libgmp-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libxml2-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" gmp gd pdo_mysql soap \
 && curl -fsSL https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer \
 && rm -rf /var/lib/apt/lists/* /var/www/html/* \
 && curl -fsSL "https://github.com/masterking32/WoWSimpleRegistration/archive/$WSR_SHA.tar.gz" \
      | tar xz --strip-components=1 -C /var/www/html \
 && cd /var/www/html/application && composer install --no-dev --no-interaction --no-progress --optimize-autoloader \
 && rm /usr/local/bin/composer
# Config = Vorlage + angehängte Werte aus der Umgebung (spätere Zuweisungen gewinnen)
COPY config.env.php /tmp/config.env.php
RUN cd /var/www/html/application/config \
 && cp config.php.sample config.php \
 && sed '1d' /tmp/config.env.php >> config.php \
 && php -l config.php \
 && chown -R www-data:www-data /var/www/html
