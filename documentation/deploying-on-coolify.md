# Deploying Prosper202 on Coolify

[Coolify](https://coolify.io) is a self-hosted, open-source platform that turns
any VPS into your own Heroku/Netlify: it builds from git, routes domains,
issues Let's Encrypt certificates, and restarts things that die. Prosper202
ships a ready-made stack for it — [`docker-compose.coolify.yaml`](../docker-compose.coolify.yaml)
— that runs the web app, MySQL, memcached, and the cron poller with one click.

## 1. Install Coolify on your server

Follow the official guide: <https://coolify.io/docs/get-started/installation>.

You need a server (VPS or dedicated) with SSH root access and at least
**2 CPU cores, 2 GB RAM, and 30 GB of disk**. On Ubuntu LTS the whole install
is one command:

```bash
curl -fsSL https://cdn.coollabs.io/coolify/install.sh | sudo bash
```

Then open `http://<your-server-ip>:8000`, create the Coolify admin account
immediately (the first visitor claims the instance), and finish Coolify's
onboarding — let it manage **localhost** unless you want to deploy to a
separate server.

## 2. Create the Prosper202 resource

1. In the Coolify dashboard, open a project and click **+ New** →
   **Public Repository** (or **Private Repository (GitHub App)** if you deploy
   a private fork).
2. Repository URL: `https://github.com/tracking202/prosper202`, branch `master`
   (or your fork/branch).
3. Set **Build Pack** to **Docker Compose**.
4. Set **Docker Compose Location** to `/docker-compose.coolify.yaml`.
   *(The default `/docker-compose.yaml` is the development stack — bind
   mounts, port 8000, `display_errors` on. Don't deploy that one.)*
5. Continue. Coolify parses the compose file and shows the services.

## 3. Set the domain

To serve Prosper202 under a path of a site you already have
(`https://www.example.com/t/`), set `P202_BASE_PATH` to the path on this
resource, and send the path here from your site's web server or CDN:
[path mode](features/path-mode.md). The site's name, not a tracking domain, is
then what visitors see. For a domain of its own, the older setup, read on.

On the **web** service, set the domain your tracker will run on, e.g.
`https://track.example.com` (the compose file's `SERVICE_FQDN_WEB_80` variable
tells Coolify to route the domain to Apache on port 80). Point the domain's
DNS A record at your server first; Coolify then provisions the Let's Encrypt
certificate automatically.

Everything else is hands-off:

- **Database password** — Coolify generates `SERVICE_PASSWORD_MYSQL` on first
  deploy and injects it into both the web and db containers. The container
  writes its own `202-config.php` at startup; you never edit a config file.
  This is MySQL's root password. The web container uses it only to make a
  database user that may act on the Prosper202 database alone, and the site
  runs as that user. Set `DB_USER` and `DB_PASSWORD` to use one of your own. Note the password is baked into the MySQL data volume on first start,
  so don't rotate the variable later without also changing it inside MySQL.
- **Cron** — the `cron` service polls `202-cronjobs/index.php` once a minute,
  and the `attribution-cron` service runs the standalone CLI workers that
  `index.php` does not cover on its own schedule: the multi-touch attribution
  worker, the API v3 sync worker and the LTV webhook dispatcher every minute,
  and the attribution postback retention prune hourly. No host crontab needed.
- **HTTPS detection** — Coolify's proxy terminates TLS; the image maps
  `X-Forwarded-Proto` back to `HTTPS=on` so secure cookies and generated URLs
  are correct.
- **Visitor addresses** — the web service sets `P202_TRUSTED_PROXIES` to
  `cloudflare` and the private address ranges, so the `X-Forwarded-For` hop
  Coolify's proxy adds names each visitor (their country, ISP,
  duplicate-click filter and rate limits), and so does Cloudflare's when it
  proxies your domain too. Nothing else can reach the container. To trust
  another proxy in front, set the variable to the whole list
  (`cloudflare,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7,<yours>`).
- **MaxMind ISP database** — if you buy the optional ISP/carrier database,
  upload it to `/var/lib/prosper202/geo/` inside the web container (the
  `geo_isp` volume), not the docroot — the admin page shows this path when
  `P202_GEO_DIR` is set. Files there survive redeploys; anything placed in
  the container's docroot does not.
- **GeoLite2 City refresh** — the free city database lives in the image, at
  `202-config/geo/GeoLite2-City.mmdb`, and the refresh in Account › Settings ›
  GeoIP database replaces it there with your MaxMind account's download. A
  redeploy puts the image's copy back; the web container's cron job sees the
  file is not the one it installed and downloads it again within the hour. The
  web container's user needs write access to that directory.

## 4. Deploy and finish the wizard

Click **Deploy**. Coolify builds the image from git (the app and its Composer
dependencies are baked in, installed from the repository's `composer.lock` so
every build of one commit runs the same dependency set — first build takes a few
minutes) and starts the stack; the web service reports healthy once `/health/`
responds.

Then open the **web** service's log. Until there is an account, each start
prints a link of the form `https://<your domain>/202-config/claim.php#code=…`.
Open it, validate your API key and create the admin account. The link works
once, for 72 hours; restart the web service for a new one. Nobody without it
can claim the install.

## Day-2 operations

- **Upgrades** — click **Redeploy** (or enable auto-deploy on push). The image
  is rebuilt from git; your data lives in the `db_data` volume and survives
  redeploys. `202-config.php` is regenerated from the environment on boot when
  missing, so a fresh container wires itself back to the same database. After
  a redeploy that ships a new Prosper202 version, the app walks you through
  the one-click **database** upgrade on your next login.
- **In-app 1-click upgrade is disabled** — Prosper202's built-in auto-upgrade
  downloads files over HTTP and overwrites the docroot, which on this
  deployment would be silently reverted by the next redeploy. The stack sets
  `P202_DISABLE_AUTO_UPGRADE=1` (and the app also detects Coolify's own
  `COOLIFY_*` variables), so the upgrade pages refuse to run and the "new
  version" banner points at the redeploy flow instead.
- **MySQL settings** — from 1.9.80 the template's `db` service runs with
  `--max-connections=400` (the web container's 150 PHP workers each hold
  one connection while they answer a request; MySQL's default of 151 refused
  clicks under load, and a refused click is sent on without being saved) and
  with the binary log off (`--skip-log-bin`: nothing replicates from this
  database, and the log costs every commit a second write). With the binary
  log off there is no point-in-time recovery from it: a restore goes back to
  the last backup, and the commits after it are not replayed. To keep it,
  remove `--skip-log-bin` from the service's `command`. Binary log files an
  earlier deploy wrote stay in `db_data` until you delete them. To trade up
  to a second of commits on a crash for faster writes, add
  `--innodb-flush-log-at-trx-commit=2` to the service's `command`; it is off
  by default. Reports over a large click history are faster when MySQL keeps
  more of it in memory than its default 128 MB: on a server with memory to
  spare, add `--innodb-buffer-pool-size=512M` to the same `command` (with
  1,000,000 clicks a 30-day summary took about 0.3 seconds instead of 0.5,
  measured on MariaDB 10.11). Leave it out on the minimum 2 GB server, where
  Apache's workers need that memory. A deployment made from an earlier template is not changed by
  this one: it keeps the `command` it has until you edit its compose file
  in Coolify.
- **Apache and PHP** — from 1.9.82 the image runs the README's Apache tuning
  for click traffic: the event MPM with PHP-FPM in place of mod_php, so a
  visitor's idle connection holds no PHP worker; no `.htaccess` lookups;
  `KeepAliveTimeout 2`; and access-log lines written 4 KB at a time. A line
  shows in the container's log once its process has filled that buffer, or when
  the container stops, so on a quiet install the log runs behind; errors are
  written at once. Up to 150 PHP requests run together: set `P202_PHP_WORKERS`
  on the web service to change it (about 30 MB each when busy, and above 150
  raise `--max-connections` too). `tests/live/image-load.sh <image>` is the
  load test. A proxy in front of the container that keeps its connections to Apache
  open for longer than that can send a request on one Apache has just
  closed; how Coolify's proxy handles that has not been measured.
- **Clicks redirected unsaved** — counted on Account › Settings and
  `GET /api/v3/system/info` (`unsaved_click_redirects`; the unauthenticated
  `GET /api/v3/system/health` says only whether there is anything to look
  at). The count is a file in `202-config/temp/` inside the web container,
  so each container keeps its own and a redeploy starts it again.
- **Backups** — nearly all state is MySQL (`db_data` volume). Set
  `P202_BACKUP_KEY` and turn on Account › Settings › Backups with
  S3-compatible storage ([Database backups](features/backups.md)), use
  Coolify's scheduled backup feature, or run `mysqldump` in the db container. Note the
  single quotes: the password variable only exists *inside* the container, so
  it must be expanded by the container's shell, not your host shell:

  ```bash
  docker exec <db-container> sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' > prosper202-backup.sql
  ```
  After restoring one, restart the memcached container before taking
  traffic: tracking links cache the ids of the rows they look up for 30
  days, and the restored database may give a cached id to another value.
  Do not empty the `api_state` volume. What the API recorded after the
  backup (idempotency records, staged changes, sync jobs) is set aside on
  its own at the first request that uses it
  ([restoring a database](api/00-api-integrations.md)), and the
  `ga4-refunds` and `ga4-refund-proofs` directories, if you made them, are
  what stops a refund Google Analytics already has from being sent again:
  read [GA4 refunds after a database
  restore](features/destinations.md#ga4-refunds-after-a-database-restore)
  before the delivery workers run on the restored database.
  Resetting the `db_data` volume and installing again needs nothing: each
  install keeps its API state in a directory of its own in the volume, and
  the server log names the previous install's, which you can remove.
  The `attribution_exports` volume is reserved for attribution export files
  (they can be regenerated by re-running an export, so backing them up is
  optional), REST API v3 sync-job state lives in the `api_state` volume, and
  an uploaded MaxMind ISP database lives in the `geo_isp` volume.
  From 1.9.79 the `api_state` volume holds one directory per install
  (`install-<hash of the install's id>`). What an earlier version kept at
  its top level is left there and named in the server log the first time
  1.9.79 serves the API ("the API state in … is not used"): copy any
  in-flight staged changes or sync jobs it holds into the directory the log
  names, then remove what is at the top level.
- **Scaling note** — this stack is a single-server deployment, which is the
  standard Prosper202 topology. For a tuned bare-metal click server, see the
  Nginx/Apache configs referenced in the main [README](../README.md).

## Running the stack without Coolify

The same file works with plain docker compose — supply the password Coolify
would have generated. Store it in `.env` (which compose reads automatically,
and which is gitignored), **not** as a one-off shell variable: the password is
baked into the MySQL volume on first start, and every later compose command
needs the same value or the containers will regenerate `202-config.php` with
credentials that can't connect.

The generate-if-absent guard makes the command safe to re-run: appending a
second, different password would win compose's interpolation while the
database volume keeps the original.

```bash
grep -qs '^SERVICE_PASSWORD_MYSQL=' .env || echo "SERVICE_PASSWORD_MYSQL=$(openssl rand -hex 16)" >> .env
docker compose -f docker-compose.coolify.yaml up -d --build
```

There are no host port mappings, so front it with your own reverse proxy that
forwards to the `web` container (and sets `X-Forwarded-Proto`).
