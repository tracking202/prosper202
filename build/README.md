# `build/` — Developer & Contributor Reference

This directory holds the **Docker, CI, and release tooling** for Prosper202. It is
for people who hack on the project — running it locally, debugging the container,
spinning up extra environments, or cutting a release. **Nothing here is needed to
*use* a deployed Prosper202.** If you just want to install and run it, see the root
[`README.md`](../README.md) instead.

This file is self-contained: you should be able to work on the build system from
here without reading anything else first.

---

## TL;DR — get a dev environment running

From the repo root (not from `build/`):

```bash
./start.sh                 # generates .env, builds the image, brings the stack up
# ...or do it by hand:
echo "MYSQL_ROOT_PASSWORD=$(openssl rand -hex 16)" > .env
docker compose up -d
```

Then open <http://localhost:8000>. The container writes its own `202-config.php`
on first boot, so the setup wizard opens with the database step already done.

| Want to… | Command |
|----------|---------|
| Tail logs | `docker compose logs -f web` |
| Open a shell in the app container | `docker compose exec web bash` |
| Run the PHP test suite | `docker compose exec web composer test` |
| Re-install Composer deps | `docker compose exec web composer install` |
| phpMyAdmin (loopback only) | `docker compose --profile debug up -d` → <http://127.0.0.1:8080> |
| Rebuild after Dockerfile change | `docker compose build web` |
| Tear down (keep DB) | `docker compose down` |
| Tear down **and wipe DB** | `docker compose down -v` |

> The DB password is baked into the MySQL data volume on first start. Changing
> `.env` later does **not** change the running database password — `docker compose
> down -v` to wipe the volume and re-init, or `ALTER USER` inside MySQL.

---

## What each file does

### Image

| File | Purpose |
|------|---------|
| `../Dockerfile` (repo root) | The app image, `prosper202-web`, on `php:8.3.36-apache`: pinned to a patch release, since a host with the moving `php:8.3-apache` cached keeps building on the PHP it pulled first (Dependabot proposes each 8.3 patch; `.github/workflows/docker-image.yml` builds the image, refuses an unpinned base, and checks the image holds no `tests/` and that its `vendor/` is exactly `composer.lock`'s runtime set). This is the **only** Dockerfile the stacks build — the dev compose uses `build:` with context `.`, which resolves to the root `Dockerfile`, not anything under `build/`. Two stages: **`base`** installs `mysqli`, `pdo_mysql`, `opcache`, and the `memcached` extension (used by `202-config/connect.php`), copies Composer from the `composer-bin` stage, a `composer` image pinned by version and digest (Composer writes the image's autoloader; Dependabot bumps the pin, and reads only `FROM` lines, not `COPY --from`), and installs an Apache conf (`docker/apache-common.conf`, `docker/apache-development.conf`) that enables `mod_rewrite`, **denies dotfiles** (`.env`, `.git`, …) so a bind-mounted checkout can't leak them, and maps `X-Forwarded-Proto: https` to `HTTPS=on` for TLS-terminating proxies. `base` does **not** `COPY` the application in — the dev stack builds `target: base` and bind-mounts the source, with the entrypoint installing dependencies at boot. The default final stage (**`app`**) additionally bakes the checkout and a `--no-dev` Composer install into the image for deployments with no bind mount (Coolify / production compose), and runs Apache's event MPM with PHP-FPM in place of mod_php (`docker/`, below; the `php-fpm` binary comes from the `fpm-bin` stage, the same PHP release). The install is the locked set, the one the release zip ships: `composer.json` and `composer.lock` are copied first (the vendor layer is cached on both), and `composer validate` stops the build when the lock has drifted from `composer.json`, where `composer install` would only warn and install the old set (run `composer update <package>` and commit the lock); `tests/Release/ImageInstallsTheLockedSetTest.php` holds that shape, and the workflow checks the built image's `vendor/` against the lock with `build/scripts/release-tree.php vendor`. `.dockerignore` keeps `.git`, `.env*`, `202-config.php`, `vendor/` (a builder's own, with the dev set), the test suite (`tests/`, whose runner scripts act on a database with no sign-in) and `build/` out of it. Only the `build/` files the stages copy by name are sent: `docker/` to Apache's and PHP's configuration, the entrypoint and `docker-serve.sh` to `/usr/local/bin/` and `write-config.php` to `/usr/local/lib/prosper202/`, outside the docroot, since served from `/var/www/html` a request for it would write `202-config.php` before the setup wizard runs. The `app` stage removes `build/` from the docroot after its `COPY .`. `tests/Release/TestScriptsAreNotServedTest.php` holds all of that, and holds every runnable script under `tests/` and `build/` to refusing a web request first, for the dev stack's bind mount. |
| `php/conf.d/error-reporting.ini` | Dev-only PHP overrides — `display_errors = On`, `error_reporting = E_ALL`, errors to stderr (`/proc/self/fd/2`) so they land in `docker compose logs`. The dev compose mounts this read-only into the container; **never ship it to production**, where errors should be logged, not displayed. |
| `docker/apache-common.conf` | Both stages: what is never served, and the proxy's scheme. |
| `docker/apache-development.conf` | The `base` stage: mod_php, `.htaccess` overrides for a mounted checkout. |
| `docker/apache-production.conf` | The `app` stage: the README's "Apache tuned for click traffic". The shipped `.htaccess` rules are copied into it, since nothing reads those files there; `tests/Release/ProductionImageTuningTest.php` compares them. |
| `docker/php-fpm.conf`, `docker/php-production.ini` | The `app` stage's PHP-FPM pool (`P202_PHP_WORKERS` workers, 150) and PHP settings. |

### Scripts (`scripts/`)

| File | Purpose |
|------|---------|
| `docker-entrypoint.sh` | Container entrypoint. (1) Runs `composer install` if `vendor/` is missing (dev vs. `--no-dev` keyed off `APP_ENV`), from `composer.lock` only: a missing lock, or one `composer validate` finds has drifted from `composer.json`, stops the container instead of installing a set nothing tested. (2) Calls `write-config.php`, then drops `MYSQL_ROOT_PASSWORD` from the environment and `exec`s the server (Apache, or `docker-serve.sh`). `set -e` means a real config failure stops the container loudly instead of booting with broken DB settings. |
| `docker-serve.sh` | The `app` stage's command: PHP-FPM and Apache together. When either stops, the container stops. |
| `write-config.php` | The image runs it from `/usr/local/lib/prosper202/`, passed the app directory (`php write-config.php /var/www/html`); with no argument it writes into the checkout it sits in. A web request for it is a 404. Runs `Prosper202\Install\ContainerInstall`: writes `202-config.php` from the environment when there is none (`MYSQL_DATABASE`, `DB_HOST`, `DB_USER`, `DB_PASSWORD`, `MC_HOST`, …), and with only `MYSQL_ROOT_PASSWORD` makes a database user for that database alone rather than writing root's password. Waits `P202_DB_WAIT` seconds (30) for the database. Prints the owner's one-time link until there is an account, except with `P202_CONTAINER_ROLE=worker` |
| `package-release.sh` | Maintainer release builder. Produces `dist/prosper202-<version>.zip` bundling `vendor/` (`--no-dev`) and cross-built Go CLI binaries so end users need no Composer/Go toolchain. Version comes from `202-config/version.php` (single source of truth). See [`RELEASING.md`](../RELEASING.md) for the full process. |

### Environment configs

| File | Purpose |
|------|---------|
| `test-install-config.php` | Pre-baked `202-config.php` mounted into the **test-install** stack (`docker-compose.test-install.yml`). Points at the `db-test` service. Credentials (`root` / `root_password`) are throwaway container defaults reachable only inside the compose network — not secrets. Committed on purpose so the test stack is one command. |
| `staging-config.php` | Same idea for the **staging** stack (`docker-compose.staging.yml`), pointing at the `db2` service. *Gitignored* — `cp build/staging-config.sample.php build/staging-config.php` before bringing the staging stack up. |
| `staging-config.sample.php` | Committed template for the above; defaults already match the staging compose stack, so the copy works as-is. |
| `one-click/` | Templates for Docker, DigitalOcean, Hetzner, Render and Railway, filled in for a release by `one-click/make.py`; its README says what each was checked with and what listing needs. |
| `coolify-service-template/` | Ready-to-submit kit for listing Prosper202 in Coolify's one-click service catalog: the image-based service template, logo SVG, and submission checklist (see its README). Derived from `../docker-compose.coolify.yaml` — keep the two in sync. |
| `apache/my-tracking-proxy.conf` | Example **host-side** Apache reverse-proxy vhost (port 80/443 → the app container) so you can hit a real hostname like `my.tracking202.com` with TLS during local dev. Not part of any compose file; drop it into a host Apache and adjust the `ProxyPass` target port to whatever you bound the app to. |

---

## The three compose stacks

All three mount the working tree at `/var/www/html`, so source edits are live
without a rebuild. They live at the **repo root**, not in `build/`.

| Stack | Compose file | Tracked? | App port | DB | Use it for |
|-------|------|------|----------|----|------------|
| **Dev** (default) | `docker-compose.yaml` | ✅ committed | `8000` | `db` (volume `db_data`), memcached, cron, optional phpMyAdmin | Day-to-day development. Generates `202-config.php` from `.env`. |
| **Staging** | `docker-compose.staging.yml` | ⬇️ local (gitignored) | `8001` | `db2` on host `13307` | A second long-lived instance alongside dev (e.g. comparing behavior). Uses `staging-config.php` + `P202_URL_MAP`. |
| **Test-install** | `docker-compose.test-install.yml` | ⬇️ local (gitignored) | `8002` | `db-test` on host `13308` | Exercising the install/upgrade path against a clean DB. Uses `test-install-config.php`. |

There is also a fourth, production stack at the repo root:
`docker-compose.coolify.yaml` (✅ committed). Unlike the three above it does
**not** bind-mount the working tree — it builds the Dockerfile's default `app`
stage with the code baked in, and is designed for
[Coolify](https://coolify.io) deployments (see
[`documentation/deploying-on-coolify.md`](../documentation/deploying-on-coolify.md)).

Only the **dev** stack ships in the repo — `docker compose up -d` just works.
The staging and test-install compose files are intentionally gitignored
(`.gitignore`: "local overrides only"), so a fresh clone won't have them. Both
reference the `prosper202-web:dev` image, so build it once from the dev stack
(`docker compose build web`) before bringing either up. To use a stack, save its
YAML at the repo root and run `docker compose -f <file> up -d`.

<details>
<summary><strong>docker-compose.test-install.yml</strong> → http://localhost:8002</summary>

```yaml
services:
  db-test:
    image: mysql:8.1.0
    restart: unless-stopped
    command:
      - --innodb-buffer-pool-size=192M
      - --innodb-log-buffer-size=16M
      - --max-connections=50
      - --table-open-cache=192
      - --performance-schema=OFF
    ports:
      - "13308:3306"
    environment:
      MYSQL_ROOT_PASSWORD: root_password
      MYSQL_DATABASE: prosper202_test_install
    volumes:
      - ./mysql_data_test_install:/var/lib/mysql
  web-test:
    image: prosper202-web:dev
    restart: unless-stopped
    ports:
      - "8002:80"
    depends_on:
      - db-test
    volumes:
      - ./:/var/www/html
      - ./build/test-install-config.php:/var/www/html/202-config.php
    extra_hosts:
      - "host.docker.internal:host-gateway"
    environment:
      - APACHE_DOCUMENT_ROOT=/var/www/html
      - APP_ENV=development
```

`build/test-install-config.php` is committed, so this stack works as soon as you
save the YAML above.
</details>

<details>
<summary><strong>docker-compose.staging.yml</strong> → http://localhost:8001</summary>

```yaml
services:
  db2:
    image: mysql:8.1.0
    restart: unless-stopped
    command:
      - --innodb-buffer-pool-size=192M
      - --innodb-log-buffer-size=16M
      - --max-connections=50
      - --table-open-cache=192
      - --performance-schema=OFF
    ports:
      - "13307:3306"
    environment:
      MYSQL_ROOT_PASSWORD: root_password
      MYSQL_DATABASE: prosper202_staging
    volumes:
      - ./mysql_data_staging:/var/lib/mysql
  web2:
    image: prosper202-web:dev
    restart: unless-stopped
    ports:
      - "8001:80"
    depends_on:
      - db2
    volumes:
      - ./:/var/www/html
      - ./build/staging-config.php:/var/www/html/202-config.php
    extra_hosts:
      - "host.docker.internal:host-gateway"
    environment:
      - APACHE_DOCUMENT_ROOT=/var/www/html
      - P202_URL_MAP=localhost:8000=web:80,localhost:8001=web2:80
```

Also `cp build/staging-config.sample.php build/staging-config.php` first (see the
file table above).

`P202_URL_MAP` lets a server-side sync between the two stacks (`p202 sync
--from dev --to staging`, profiles `http://localhost:8000` and
`http://localhost:8001`) reach `web` and `web2` inside the compose network.
A sync calls only public addresses unless the install that runs it admits
others, so add `define('P202_WEBHOOK_ALLOW_NETWORKS', '172.16.0.0/12');`
(Docker's default address pool) to the `202-config.php` of the stack named
by `--from`; that also lets it use plain `http://` there.
</details>

---

## Generated / gitignored artifacts

These appear under `build/` (or the repo root) at runtime and are **not** tracked —
don't commit them:

- `build/logs/` — PHPUnit testdox / JUnit output from CI.
- `build/debug/` — ad-hoc screenshots and HTML dumps from browser debugging.
- `build/staging-config.php`, `*.DS_Store` — local-only.
- `mysql_data_*/` (repo root) — MySQL data volumes for the staging/test stacks.

If you add a new generated path here, add it to `.gitignore` in the same change so
it never lands in a commit.

---

## How a container boots (the full chain)

```
docker compose up
   └─ web service builds/uses prosper202-web image (root ./Dockerfile, via build: .)
        └─ ENTRYPOINT docker-entrypoint.sh
             ├─ composer validate + install   (if vendor/ missing; from composer.lock;
             │                                 dev vs --no-dev by APP_ENV)
             ├─ php /usr/local/lib/prosper202/write-config.php /var/www/html
             │     → writes 202-config.php from env  (skipped if it exists)
             └─ exec apache2-foreground     (docker-serve.sh in the app stage)
   └─ db service (mysql) waits healthy before web starts
   └─ cron service polls 202-cronjobs/index.php once a minute
```

Knowing this chain is usually enough to debug a boot problem: a 500 on every page
almost always means `write-config.php` couldn't write/own `202-config.php`, and a
missing-dependency fatal means `composer install` didn't run (delete `vendor/` and
restart, or run it by hand in the container). A container that stops at boot with
"The lock file is not up to date" has a `composer.json` changed without its lock:
run `composer update <package>` and commit `composer.lock`.
