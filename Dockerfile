# Stage layout:
#   composer-bin — the Composer image, only for its binary.
#   base — runtime (PHP extensions, Apache config, entrypoint) with no app
#          code; the dev compose stack builds this target and bind-mounts the
#          checkout over /var/www/html.
#   fpm-bin — the PHP-FPM image of the same PHP, only for its binary.
#   app  — (default) base plus the application and its composer dependencies
#          baked in, for deployments that build straight from git with no bind
#          mount (Coolify, any production docker compose host), and tuned for
#          click traffic: the event MPM with PHP-FPM in place of mod_php.

# Composer writes the app stage's autoloader, so it is pinned by digest. Dependabot
# reads only FROM lines, so the pin is a stage of its own rather than COPY --from.
FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer-bin

# The apache image has no php-fpm. The same release from the same build runs on
# the base stage's libraries and extensions; the two tags move together
# (ProductionImageTuningTest).
FROM php:8.3.38-fpm AS fpm-bin

# Pinned to a patch release, not php:8.3-apache: without --pull, a host with
# the moving tag cached keeps building on the PHP it pulled first. Dependabot
# proposes each 8.3 patch (.github/dependabot.yml).
FROM php:8.3.38-apache AS base

# git/unzip for Composer; libmemcached for the optional memcached extension
# used by 202-config/connect.php. Dev libs stay installed because the built
# extensions link against their runtime counterparts.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libmemcached-dev \
        zlib1g-dev \
        libssl-dev \
    && pecl install memcached \
    && docker-php-ext-enable memcached \
    && docker-php-ext-install -j"$(nproc)" mysqli pdo_mysql opcache \
    && rm -rf /var/lib/apt/lists/*

# mod_rewrite plus the minimal override set the shipped .htaccess files need
# (see the Apache notes in README.md). The dotfile deny matters here: the
# compose bind mount puts the whole checkout — including .env and .git — in
# the document root, and Apache only blocks .ht* by default.
COPY build/docker/apache-common.conf /etc/apache2/conf-available/prosper202-common.conf
COPY build/docker/apache-development.conf /etc/apache2/conf-available/prosper202-development.conf
RUN a2enmod rewrite headers deflate && a2enconf prosper202-common prosper202-development

COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer

# The entrypoint runs composer as root inside the container
ENV COMPOSER_ALLOW_SUPERUSER=1

# The entrypoint and the config writer it runs live outside the docroot: under
# /var/www/html, write-config.php answers a request by writing 202-config.php
# from the container's environment before the setup wizard has run. The app
# stage leaves build/ out of the docroot (.dockerignore sends only the files
# these COPY lines name).
COPY build/scripts/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY build/scripts/write-config.php /usr/local/lib/prosper202/write-config.php
COPY build/scripts/cron-loop.sh /usr/local/lib/prosper202/cron-loop.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

WORKDIR /var/www/html

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]

# Default stage: self-contained image with the app baked in. www-data owns the
# tree because the app writes inside the docroot at runtime (202-config.php,
# the cron locks in 202-cronjobs/, attribution exports, auto-upgrade). vendor/ is
# installed afterwards as root on purpose — the web user only needs to read it.
# The entrypoint sees vendor/autoload.php and skips its runtime composer
# install, so container start stays fast.
FROM base AS app
# The server first: it changes less often than the app. mod_php needs the
# prefork MPM, so both go, with the php image's own Apache settings.
COPY --from=fpm-bin /usr/local/sbin/php-fpm /usr/local/sbin/php-fpm
COPY build/docker/apache-production.conf /etc/apache2/conf-available/prosper202-production.conf
COPY build/docker/php-fpm.conf /usr/local/etc/prosper202-fpm.conf
COPY build/docker/php-production.ini /usr/local/etc/php/conf.d/prosper202-production.ini
COPY build/scripts/docker-serve.sh /usr/local/bin/docker-serve.sh
RUN a2dismod php mpm_prefork \
    && a2enmod mpm_event proxy_fcgi \
    && a2disconf docker-php prosper202-development \
    && a2enconf prosper202-production \
    && chmod +x /usr/local/bin/docker-serve.sh \
    && apache2ctl configtest
ENV P202_PHP_WORKERS=150
CMD ["docker-serve.sh"]
# Dependencies first, in their own layer keyed on composer.json and
# composer.lock: a code change then reuses the cached vendor layer. The install
# is the locked set, the one the release zip ships; without the lock composer
# resolves whatever matches composer.json that day. validate stops the build
# when the lock has drifted from composer.json, where install would only warn
# and install the old set. ImageInstallsTheLockedSetTest holds this shape.
COPY composer.json composer.lock /var/www/html/
RUN composer validate --no-check-publish --no-check-all \
    && composer install --no-dev --no-interaction --no-scripts --no-autoloader --no-progress
COPY --chown=www-data:www-data . /var/www/html
RUN composer dump-autoload --optimize --no-dev
# The build/ files .dockerignore lets through are for the COPY lines above;
# nothing under build/ is the app's (TestScriptsAreNotServedTest).
RUN rm -rf /var/www/html/build
# Pre-create the volume mount points owned by the web user: a named volume
# copies the image directory's ownership on first use, and without this the
# volumes initialize root-owned, which would break API/state writes running as
# www-data. The API v3 state dir and the uploaded-geo-database dir live
# OUTSIDE the docroot on purpose — sync jobs, idempotency records, and
# purchased databases must never be servable.
RUN install -d -o www-data -g www-data \
        /var/www/html/202-config/temp/attribution-exports \
        /var/lib/prosper202/api-v3-state \
        /var/lib/prosper202/geo
