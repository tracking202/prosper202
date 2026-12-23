# Stage layout:
#   composer-bin — the Composer image, only for its binary.
#   base — runtime (PHP extensions, Apache config, entrypoint) with no app
#          code; the dev compose stack builds this target and bind-mounts the
#          checkout over /var/www/html.
#   app  — (default) base plus the application and its composer dependencies
#          baked in, for deployments that build straight from git with no bind
#          mount (Coolify, any production docker compose host).

# Composer writes the app stage's autoloader, so it is pinned by digest. Dependabot
# reads only FROM lines, so the pin is a stage of its own rather than COPY --from.
FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer-bin

# Pinned to a patch release, not php:8.3-apache: without --pull, a host with
# the moving tag cached keeps building on the PHP it pulled first. Dependabot
# proposes each 8.3 patch (.github/dependabot.yml).
FROM php:8.3.36-apache AS base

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
RUN a2enmod rewrite \
    && { \
        echo '<Directory /var/www/html>'; \
        echo '    Options -Indexes +FollowSymLinks'; \
        echo '    AllowOverride FileInfo Options=FollowSymLinks'; \
        echo '    Require all granted'; \
        echo '</Directory>'; \
        echo '# 202-config/temp holds attribution export CSVs and upgrade zips,'; \
        echo '# served only through the authenticated download endpoints. Its'; \
        echo '# own .htaccess needs AllowOverride AuthConfig, which the block'; \
        echo '# above does not grant, so the deny is made here, where it holds'; \
        echo '# whatever the override set.'; \
        echo '<Directory /var/www/html/202-config/temp>'; \
        echo '    AllowOverride None'; \
        echo '    Require all denied'; \
        echo '</Directory>'; \
        echo '# The GeoIP databases are read, never served: a refreshed GeoLite2'; \
        echo '# file is licensed for this install alone.'; \
        echo '<Directory /var/www/html/202-config/geo>'; \
        echo '    AllowOverride None'; \
        echo '    Require all denied'; \
        echo '</Directory>'; \
        echo '# Deny dotfiles (.env, .git, ...) but keep /.well-known/ for ACME'; \
        echo '<LocationMatch "/\.(?!well-known/)">'; \
        echo '    Require all denied'; \
        echo '</LocationMatch>'; \
        echo '# Behind a TLS-terminating proxy (Coolify/Traefik, a load'; \
        echo '# balancer), PHP only sees plain HTTP. Surface the forwarded'; \
        echo '# scheme as HTTPS=on so secure cookies and generated URLs work.'; \
        echo 'SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on'; \
        echo '# Click throughput. An idle keep-alive connection holds a prefork'; \
        echo '# worker for KeepAliveTimeout; at the default 5 s the load test'; \
        echo '# had every worker held idle at 30-40 clicks/s. A worker answering a'; \
        echo '# click holds one MySQL connection, so the compose files give MySQL'; \
        echo '# 400 (max_connections) for these 150 and the cron and API besides,'; \
        echo '# with the binary log off: no point-in-time recovery from it'; \
        echo '# (documentation/deploying-on-coolify.md).'; \
        echo 'KeepAliveTimeout 2'; \
        echo '<IfModule mpm_prefork_module>'; \
        echo '    MaxRequestWorkers 150'; \
        echo '</IfModule>'; \
    } > /etc/apache2/conf-available/prosper202.conf \
    && a2enconf prosper202

COPY --from=composer-bin /usr/bin/composer /usr/local/bin/composer

# The entrypoint runs composer as root inside the container
ENV COMPOSER_ALLOW_SUPERUSER=1

# The entrypoint and the config writer it runs live outside the docroot: under
# /var/www/html, write-config.php answers a request by writing 202-config.php
# from the container's environment before the setup wizard has run. The app
# stage leaves build/ out of the docroot (.dockerignore sends only these two).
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
