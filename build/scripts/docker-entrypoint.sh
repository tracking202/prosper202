#!/bin/bash
set -e

cd /var/www/html

# Install composer dependencies if vendor directory is missing or empty: the
# base image with the checkout bind-mounted (the app image bakes vendor/ in).
# Only from composer.lock, as the app image and the release zip install: with
# no lock composer resolves whatever matches composer.json that day, and with
# a lock that has drifted from composer.json install only warns and installs
# the old set, so validate stops the container first (set -e).
if [ ! -d "vendor" ] || [ ! -f "vendor/autoload.php" ]; then
    if [ ! -f composer.lock ]; then
        echo "composer.lock is missing from $(pwd); restore it (git checkout composer.lock) so the install is the locked set." >&2
        exit 1
    fi
    composer validate --no-check-publish --no-check-all
    echo "Installing Composer dependencies..."

    if [ "$APP_ENV" = "development" ] || [ "$APP_ENV" = "dev" ]; then
        composer install --no-interaction
    else
        composer install --no-dev --no-interaction --optimize-autoloader
    fi

    echo "Composer dependencies installed."
fi

# Write 202-config.php from the environment docker-compose passes, make the
# database user it names, and print the owner's invitation until there is an
# account. An existing 202-config.php is left alone, so this is safe on every
# start. A real failure would otherwise boot the container with a broken
# config, so `set -e` surfaces it. The image keeps the script outside the
# docroot, where no request can run it.
if [ -n "${MYSQL_ROOT_PASSWORD:-}" ] || [ -n "${DB_USER:-}" ]; then
    php /usr/local/lib/prosper202/write-config.php "$(pwd)"
fi
# Nothing the site runs needs the database's root password.
unset MYSQL_ROOT_PASSWORD

# Under a base path (P202_BASE_PATH), answer with the prefix, for a proxy that
# passes it on, and without it, for one that strips it and for this container's
# own cron and health check. A path Prosper202 would not use stops the start.
PATH_CONF="${P202_PATH_CONF:-/etc/apache2/conf-enabled/prosper202-path.conf}"
rm -f "$PATH_CONF"
if [ -n "${P202_BASE_PATH:-}" ]; then
    BASE_PATH=$(php -r 'require $argv[1]; try { echo Prosper202\Click\TrackingBaseUrl::parsePath($argv[2]); } catch (InvalidArgumentException $e) { fwrite(STDERR, "P202_BASE_PATH: " . $e->getMessage() . "\n"); exit(1); }' \
        "$(pwd)/202-config/Click/TrackingBaseUrl.php" "$P202_BASE_PATH")
    if [ "$BASE_PATH" != "/" ]; then
        printf 'Alias "%s" "%s"\n' "${BASE_PATH%/}" "$(pwd)" > "$PATH_CONF"
    fi
fi

# A platform with one container and one volume for the whole site (build/one-click):
# the volume starts empty and root-owned, and the scheduled jobs run here.
if [ "${P202_ONE_CONTAINER:-}" = "1" ]; then
    for directory in "${P202_SERVER_STATE_DIR:-}" "${P202_GEO_DIR:-}" "${P202_EXPORT_DIR:-}"; do
        if [ -n "$directory" ]; then
            install -d -o www-data -g www-data -m 0750 "$directory"
        fi
    done
    setpriv --reuid=www-data --regid=www-data --init-groups \
        bash /usr/local/lib/prosper202/cron-loop.sh "$(pwd)" &
fi

# Execute the main command (Apache)
exec "$@"
