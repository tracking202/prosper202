# Prosper202 ClickServer

Self-hosted conversion and click tracking and marketing analytics platform. Track clicks, conversions, and revenue across any traffic source with full data ownership — your data stays on your servers.

Since 2007, Prosper202 has helped marketers take control of their tracking with an open, self-hosted platform that works with any traffic source and any destination: an online store, a SaaS trial or demo-request page, or a lead form.

**Current version: 1.9.79.** Download it from the [Releases page](https://github.com/tracking202/prosper202/releases); what changed is in the [1.9.79 release notes](.github/release-notes/1.9.79.md) and [`changelogs.txt`](changelogs.txt).

**Quick start:** shared hosting, upload the [release zip](#download--upload-no-terminal) and follow the setup wizard; on a server with a terminal, `git clone` and run [`./install.sh`](#quick-install) or [Docker](#docker); then connect the [CLI](#cli-tools) or an [AI app over MCP](#ai-apps-mcp).

![Account overview: 30 days of clicks, sales and trial sign-ups for a demo store and SaaS app, with a daily chart and per-campaign income, cost, net and ROI](documentation/images/readme/account-overview.png)

## Key Features

- **Self-Hosted & Full Source Code** — Run Prosper202 100% on your own servers for ultimate control of your proprietary data and marketing methods. Customize the full source code to meet your needs.
- **Click & Conversion Tracking** — Real-time click capture with sub-ID parameters, referrer tracking, and automatic IP/UA logging. Server-to-server postback and pixel tracking with revenue, payout, and status fields. Every conversion is a ledger row that records what produced it, so any click's value can be explained row by row, and a campaign chooses whether repeat conversions keep the latest payout or add up.
- **Goals & Web Events** — Define what counts as a conversion — an event with conditions, the Nth purchase, a running total, a step after another goal, within a time window — and what each is worth. Goals are versioned, shared by web campaigns and apps, and paid per campaign; events arrive as `event=` on your postbacks and pixels, through `POST /api/v3/events`, or from `p202.track()` on a landing page ([goals](documentation/api/22-goals.md), [events](documentation/api/23-events.md)).
- **12+ Report Types** — Keywords, geo, device, browser, OS, referrer, ISP, landing page, and custom dimension reports. Track profit and loss, conversion metrics, EPC per keyword, per text ad, per referrer, and more.

  ![Countries report: clicks, conversions, income, cost, net and ROI for the last 30 days by visitor country](documentation/images/readme/report-countries.png)
- **Multi-Touch Attribution** — Each conversion's value spread over the visitor's own clicks across campaigns (joined by first-party identity signals, never IP), under last-touch, first-touch, linear, time-decay and position-based models, with reports by campaign, source, keyword, landing page, country, device or day ([guide](documentation/tutorials-and-guides/14-advanced-attribution-engine.md)).
- **Mobile App Measurement (iOS and Android)** — On iOS, act as your app's SKAdNetwork and AdAttributionKit endpoint: receive Apple's signed install postbacks, verify their signatures, decode conversion values into goals and revenue, and report installs by ad network, source identifier, and country. The bundled P202Attribution Swift SDK evaluates your goals on the device against a mapping it fetches from your server at runtime, so changing it never requires an App Store resubmission ([guide](documentation/api/19-app-measurement.md)). On Android, the Prosper202 Android SDK reads the Google Play install referrer and turns each install, and the events after it, into a conversion on the click that sent the user to the store, reported by campaign and goal, with optional Play Integrity checks and click-injection and click-spamming signals ([installs](documentation/api/24-android-installs.md), [SDK](documentation/api/25-android-sdk.md)).
- **Customer LTV** — Customer records with identity resolution, a unified revenue ledger, products, subscriptions and companies; realized and predictive lifetime value, MRR and churn; next-offer recommendations; and LTV fields as dynamic tokens on your landing pages. Viewing and changing LTV data is governed by role permissions.
- **Split Testing** — Run unlimited weighted split tests to discover your best marketing message and offer. Pause non-converting tests and automatically send all traffic to the winner.
- **Smart Redirector & Traffic Rules** — Rule-based traffic distribution with weighted rotation, geo-targeting, and device filtering.
- **BlazerCache Technology** — Fast redirects that continue working even if the database goes down, preventing lost revenue.
- **Click Filtering You Control** — Personal Settings › Click filtering switches each filter check on or off, sets the repeat-click window (1 hour to 7 days), and keeps an always-count / always-filter list of addresses or CIDR blocks; test an address to see which rule would apply (also `p202 click-filter` and `/api/v3/users/{id}/click-filter`). Bot detection always applies.

  <img src="documentation/images/readme/click-filtering.png" alt="Personal Settings, Click filtering: on/off switches for own clicks, search engine crawlers and repeat visits, the repeat-visit window, and an always-filter list of addresses" width="640">
- **Fraud Prevention** — Sentinel Traffic Quality Enforcer (T.Q.E.) redirects potentially fraudulent traffic away from your landing pages.
- **Landing Page Personalization** — Dynamically display ISP, device, postal code, geo location, keyword, UTM variables, browser, OS, and more on your landing pages.
- **GeoIP Database Panel** — Account › Settings shows the build date and age of the GeoLite2 City database every location lookup reads, and keeps it current from your own free MaxMind GeoLite account ([setup guide](documentation/tutorials-and-guides/08-maxmind-integrations.md)).
- **Device Detection** — Automatically detect device types and models for full insights into mobile-targeted campaigns.
- **Multi-Currency & Timezone** — Automatically convert payouts into your local currency and display reports in your local timezone.
- **Offline Conversions for Google Ads and Microsoft Advertising** — Clicks keep their GCLID, GBRAID, WBRAID, MSCLKID, FBCLID and TTCLID, and UTM values. Setup › Offline Conversions writes your conversions as Google Ads' offline conversion import file (Data Manager, or the classic Uploads template) or Microsoft Advertising's, with a conversion name per campaign, each conversion's time, value, currency and order id, and Google's consent columns. Only conversions whose click was named, not guessed from an IP address, are sent. Download a file, or give the platform a private URL it fetches on a schedule; the API (`GET /conversions/offline-export`) and `p202 conversion offline-export` write the same file ([guide](documentation/features/offline-conversions.md)).
- **WordPress Integration** — Two-way communication between WordPress and Prosper202, instantly setting up posts and pages as landing pages.
- **Deep Linking** — Boost conversion rates by deep linking directly into apps, reducing friction for users.
- **Connect AI Apps (MCP)** — `p202 mcp` serves Prosper202 to AI apps on your computer (Claude Desktop, Claude Code, Cursor and others), and claude.ai and other hosted AI apps connect through Tracking202's MCP server, approved on your own install with read-only, propose-changes or read-and-change access ([below](#ai-apps-mcp)).
- **Team Access** — Full role-based authentication with no limit on users and no per-seat costs.
- **API & CLI Tools** — Full REST API and CLI tools designed for both human developers and AI agents. Automate campaign management, pull reports, and integrate with your existing tools. CLI-first design works seamlessly with AI coding agents like Claude Code, Codex, and OpenClaw, and agents can be given least-privilege API keys and made to propose writes for a person to approve instead of performing them ([building agents](documentation/tutorials-and-guides/17-building-agents-on-prosper202.md)).
- **Forecasting** — `p202 forecast` projects any metric forward with calibrated bands, coherent multi-metric output, seasonality, and anomaly handling ([guide](documentation/cli/11-forecasting.md)).

## Requirements

- PHP 8.3+
- MySQL 8.0+ or MariaDB 10.6+ (the installer and the upgrade page refuse older versions)
- Web server: **Nginx with PHP-FPM (recommended for manual installs)** or **Apache** (as used in the official Docker image)
- Composer (installs from source only; the release zip bundles `vendor/`)
- Go 1.27.5+ (optional, to build the Go CLI from source; the release zip bundles its binaries)

### Supported versions

The versions every change is tested against in CI. Versions between the minimum and these should work; anything else is untested.

| Component | Tested in CI | Minimum (refused below) | Notes |
|-----------|--------------|-------------------------|-------|
| PHP | 8.3, 8.4, 8.5 | 8.3 | Unit tests on all three; integration tests on 8.3 |
| MySQL | 8.0, 8.4 LTS | 8.0 | MySQL 8.0 reached end of life in April 2026; use 8.4 LTS for new installs |
| MariaDB | 11.4 LTS | 10.6 | |

### Check a server first

`bin/p202-preflight` says whether a server is ready, before or after the
install: PHP and its extensions, the database version, writable directories,
disk and memory, and, given an address, DNS, the HTTPS certificate and whether
the domain is served from this directory. Run it as the web server's user:

```bash
sudo -u www-data P202_PREFLIGHT_DB_PASS=... bin/p202-preflight \
  --db-host=127.0.0.1 --db-user=prosper202 --url=https://your-domain.com
```

`--json` prints the report for a program: a `verdict` of `ready`, `not_ready`
or `incomplete`, and one entry per check with its `id`, `required`, `status`
(`pass`, `warn`, `fail` or `not_run`), what was `observed`, what is `expected`
and a `message`. A check that could not run is `not_run`, and a required one
makes the report `incomplete`, never `ready`. Exit status: 0 ready, 1 not
ready, 3 incomplete, 2 wrong usage. The installer's first page shows the same
checks, and until an account exists `202-config/preflight.php` answers the same
JSON, with HTTP 200 only when ready.

## Installation

There are two tracks. Pick by what you have access to:

| You have… | Use | What you do |
|-----------|-----|-------------|
| Shared/cPanel hosting, **no terminal** | **Download & upload** (below) | Upload a pre-built zip, click through the wizard |
| A terminal (VPS, local, Docker) | **From source** (below) | `git clone` + `./install.sh` or Docker |
| A VPS running [Coolify](https://coolify.io) | **Coolify** (below) | Point Coolify at this repo, click Deploy |

### Download & Upload (no terminal)

For shared hosting (cPanel/Plesk) where you can't run Composer. Use the **release
zip**, not a `git clone` — the release already bundles all PHP dependencies
(`vendor/`) and the Go CLI binaries, so nothing needs to be compiled on the server.

1. Download `prosper202-<version>.zip` from the
   [Releases page](https://github.com/tracking202/prosper202/releases).
2. Upload and extract it into your web root (cPanel **File Manager → Upload →
   Extract**, or FTP).
3. Browse to your site. The setup wizard runs automatically and walks you through
   every step — it checks requirements, **creates the database for you**, validates
   your API key, and creates your admin account. No config file editing, no terminal.
   If your database is on another server or has no password, it also asks for a code
   from `202-set-up-code.php`, a small file it makes beside `202-config-sample.php`,
   to check that the server is yours.

> Maintainers build this zip with `build/scripts/package-release.sh` (see
> [Building a release](#building-a-release)).

#### Verify a download

Optional, and worth doing for a zip that reached you any other way than the
Releases page. From 1.9.80 each release is signed with
[Sigstore](https://www.sigstore.dev/) by the workflow that built it, and lists
its contents in an SBOM (`prosper202-<version>.cdx.json`, CycloneDX).

The signature says who built the file. With
[cosign](https://docs.sigstore.dev/cosign/system_config/installation/)
installed, download the zip and the `.sigstore.json` file of the same name, then:

```bash
version=1.9.80
cosign verify-blob "prosper202-${version}.zip" \
  --bundle "prosper202-${version}.zip.sigstore.json" \
  --certificate-identity "https://github.com/tracking202/prosper202/.github/workflows/release.yml@refs/tags/v${version}" \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com
```

It prints `Verified OK`. Anything else means the zip is not the one that
version's release built: do not install it.

Without cosign, the checksum says the download is complete and unchanged from
the one on the Releases page. Download `SHA256SUMS` beside the zip:

```bash
sha256sum --check --ignore-missing SHA256SUMS     # macOS: shasum -a 256 --check --ignore-missing SHA256SUMS
```

The container image is signed the same way: `cosign verify
ghcr.io/tracking202/prosper202:<version>` with the same two `--certificate-…`
options.

> **Coming soon:** a one-click install via Softaculous/Installatron, so you can
> install Prosper202 straight from your hosting control panel with no upload step.
> It is packaged from the same release zip; until it lands in those catalogs, use
> the download-and-upload steps above.

### From source

#### Quick Install

```bash
git clone https://github.com/tracking202/prosper202.git
cd prosper202
./install.sh
```

The install script will:
- Check for PHP and Composer (installs Composer if missing)
- Install PHP dependencies
- Make the database, `202-config.php` and the tables
- Print a one-time link that creates your account, and how to add the cron job

It runs `bin/p202-install`, which also installs without questions, from a script
or an agent: [Installing from a terminal](documentation/installing-from-a-terminal.md).

#### Docker

```bash
git clone https://github.com/tracking202/prosper202.git
cd prosper202
echo "MYSQL_ROOT_PASSWORD=$(openssl rand -hex 16)" > .env
docker compose up -d
```

Dependencies are automatically installed on container startup. Alternatively, run `./install.sh` and pick the Docker option — it generates the `.env` for you. The link that creates your account is in the web container's log: `docker compose logs web | grep claim.php`.

- Application: `http://localhost:8000`
- phpMyAdmin (optional): `docker compose --profile debug up -d`, then `http://127.0.0.1:8080` (user `root`, password from your `.env`)

#### Coolify (self-hosted PaaS)

Running [Coolify](https://coolify.io) on a VPS? The repo ships a production
stack for it — `docker-compose.coolify.yaml` — with TLS, the database password,
`202-config.php`, and cron all handled automatically:

1. [Install Coolify](https://coolify.io/docs/get-started/installation) on your server.
2. Add this repository as a **Docker Compose** resource with the compose
   location set to `/docker-compose.coolify.yaml`.
3. Set your domain on the `web` service and click **Deploy**, then open the
   domain and finish the setup wizard.

Full walkthrough: [documentation/deploying-on-coolify.md](documentation/deploying-on-coolify.md).

#### Security defaults

Because anyone can deploy this compose file as-is, it ships with no known credentials or unnecessarily exposed services:

- There is no default database password. `docker compose up` refuses to start until you set `MYSQL_ROOT_PASSWORD` (the value is baked into the database volume on first start; changing `.env` later won't change the actual MySQL password).
- MySQL and memcached are not published on any host port — they are reachable only from the other containers.
- phpMyAdmin does not start by default. It requires the `debug` profile and binds to `127.0.0.1` only, so it is never reachable from another machine.
- The web container denies all dotfile requests (keeping `/.well-known/` for ACME), so `.env` and `.git` in the bind-mounted document root are not servable over port 8000.
- The application itself is published on port 8000 with **no account until you open the link in the web container's log** and finish the install. Nobody without that link, or the database password, can create the account.

This stack is a development configuration (PHP `display_errors` is on). For production click servers, use the Manual Installation below with the tuned Nginx or Apache configs.

#### Manual Installation

1. Clone and install dependencies:
   ```bash
   git clone https://github.com/tracking202/prosper202.git
   cd prosper202
   composer install --no-dev
   ```

2. Configure the application:
   ```bash
   cp 202-config-sample.php 202-config.php
   # Edit 202-config.php with your database credentials
   ```

3. To serve Prosper202 under a path of a site you already have (`https://www.example.com/t/`), follow [path mode](documentation/features/path-mode.md) instead of this step: it has the configs for nginx, Cloudflare, Fastly and AWS CloudFront.

   For a domain of its own, the older setup, configure nginx to point to the project root. Example site configuration, tuned for click traffic (many small concurrent requests):
   ```nginx
   # Reuse FastCGI connections to PHP-FPM instead of opening one per request
   upstream php_fpm {
       server unix:/path/to/php-fpm.sock; # or server 127.0.0.1:9000; adjust to your PHP-FPM setup
       keepalive 16;
   }

   # Scripts and stylesheets the browser may keep for good: the pages name
   # each by its bytes (?v=<12 hex digits>), and the third-party ones carry
   # their version in the path. Everything else gets no header from this.
   map "$uri?$arg_v" $p202_asset_cache {
       default "";
       "~^/202-(css|js)/vendor/.+[.](css|js|woff2?)[?]" "public, max-age=2592000, immutable";
       "~^/202-(css|js)/.+[.](css|js)[?][0-9a-f]{12}$"  "public, max-age=2592000, immutable";
   }

   server {
       listen 80;
       server_name your-domain.com;
       root /path/to/prosper202;
       index index.php index.html;

       # Buffer access-log writes; under click bursts an unbuffered log
       # costs one write() per hit
       access_log /var/log/nginx/prosper202.access.log combined buffer=64k flush=5s;

       # Cache the stat() results behind the try_files lookups
       open_file_cache max=10000 inactive=30s;
       open_file_cache_valid 60s;

       # nginx compresses nothing but HTML unless told to
       gzip on;
       gzip_vary on;
       gzip_min_length 1024;
       gzip_types text/css text/javascript application/javascript application/json image/svg+xml;
       add_header Cache-Control $p202_asset_cache;

       location / {
           try_files $uri $uri/ /index.php?$query_string;
       }

       location /api/v3/ {
           try_files $uri $uri/ /api/v3/index.php?$query_string;
       }

       location ~ \.php$ {
           fastcgi_pass php_fpm;
           fastcgi_keep_conn on;
           fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
           include fastcgi_params;
       }

       # Deny dotfiles (.git, .env, ...) but keep /.well-known/ reachable
       # for ACME (Let's Encrypt) HTTP-01 validation
       location ~ /\.(?!well-known/) {
           deny all;
       }

       # Attribution export CSVs and upgrade zips; served only through the
       # authenticated download endpoints (^~ wins over the .php regex)
       location ^~ /202-config/temp/ {
           deny all;
       }

       # GeoIP databases: read by the install, never served (a refreshed
       # GeoLite2 file is licensed for this install's use only)
       location ^~ /202-config/geo/ {
           deny all;
       }
   }
   ```

   In `nginx.conf`, make sure `worker_processes auto;` is set and raise `worker_connections` (e.g. `4096`) if you expect sustained click volume. Concurrency is ultimately capped by PHP-FPM, so size `pm.max_children` in your FPM pool to match.

4. Reload nginx:
   ```bash
   sudo nginx -t && sudo systemctl reload nginx
   ```

5. Access the application in your browser.

#### Apache Alternative

If you prefer Apache over Nginx, point your document root at the project directory and ensure `mod_rewrite` is enabled so the `.htaccess` files shipped in `api/v3/`, `tracking202/update/reports/` and `202-config/geo/` can handle routing (the last refuses every request, so the GeoIP databases are never served). Those files only need `AllowOverride FileInfo Options=FollowSymLinks` (`FileInfo` for the rewrite rules, `Options=FollowSymLinks` for the `Options +FollowSymLinks` line in the reports rules) — avoid `AllowOverride All`, which is broader than required. Example virtual host:

```apache
<VirtualHost *:80>
    ServerName your-domain.com
    DocumentRoot /path/to/prosper202

    <Directory /path/to/prosper202>
        Options -Indexes +FollowSymLinks
        AllowOverride FileInfo Options=FollowSymLinks
        Require all granted
    </Directory>

    # Attribution export CSVs and upgrade zips, served only through the
    # authenticated download endpoints. The directory's own .htaccess needs
    # AllowOverride AuthConfig, so the deny lives here instead.
    <Directory /path/to/prosper202/202-config/temp>
        AllowOverride None
        Require all denied
    </Directory>

    # GeoIP databases: read by the install, never served
    <Directory /path/to/prosper202/202-config/geo>
        AllowOverride None
        Require all denied
    </Directory>

    # Deny dotfiles (.git, .env, ...) but keep /.well-known/ reachable for
    # ACME (Let's Encrypt) HTTP-01 validation, matching the Nginx example above
    <LocationMatch "/\.(?!well-known/)">
        Require all denied
    </LocationMatch>
</VirtualHost>
```

The example assumes PHP is already hooked up — either mod_php (`sudo a2enmod php8.3`) or PHP-FPM (`sudo a2enmod proxy_fcgi setenvif && sudo a2enconf php8.3-fpm`). Enable the rewrite module and restart:

```bash
sudo a2enmod rewrite
sudo systemctl restart apache2
```

##### Apache tuned for click traffic

The simple vhost above prioritizes working out of the box with the repo's `.htaccess` files. For a production click server, two things in it cost real throughput:

- Any `AllowOverride` other than `None` makes Apache stat and re-parse `.htaccess` files in every directory along the request path, on every request.
- mod_php forces the prefork MPM — one heavyweight process per connection. The event MPM with PHP-FPM handles click-burst concurrency far better (the same model as the Nginx setup).

This variant sets `AllowOverride None` and inlines the shipped `.htaccess` rules into the vhost, so keep it in sync if those files change:

```apache
<VirtualHost *:80>
    ServerName your-domain.com
    DocumentRoot /path/to/prosper202

    <Directory /path/to/prosper202>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    # Inlined from api/v3/.htaccess
    <Directory /path/to/prosper202/api/v3>
        RewriteEngine On
        RewriteCond %{REQUEST_FILENAME} !-f
        RewriteCond %{REQUEST_FILENAME} !-d
        RewriteRule ^ index.php [QSA,L]
    </Directory>

    # Inlined from tracking202/update/reports/.htaccess
    <Directory /path/to/prosper202/tracking202/update/reports>
        RewriteEngine On
        RewriteRule .* /202-404.php [L]
    </Directory>

    # PHP via FPM so the event MPM stays in place
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
    </FilesMatch>

    # Attribution export CSVs and upgrade zips: with AllowOverride None the
    # directory's .htaccess is never read, so this is the only deny
    <Directory /path/to/prosper202/202-config/temp>
        Require all denied
    </Directory>

    # GeoIP databases: read by the install, never served
    <Directory /path/to/prosper202/202-config/geo>
        Require all denied
    </Directory>

    # Deny dotfiles (.git, .env, ...) but keep /.well-known/ for ACME
    <LocationMatch "/\.(?!well-known/)">
        Require all denied
    </LocationMatch>

    # Keep connections open across a visitor's click/redirect chain,
    # but release them quickly so workers aren't pinned by idle clients
    KeepAlive On
    MaxKeepAliveRequests 1000
    KeepAliveTimeout 2
</VirtualHost>
```

Switch the MPM and PHP handler to match:

```bash
sudo a2dismod php8.3 mpm_prefork   # skip php8.3 if mod_php was never enabled
sudo a2enmod mpm_event proxy_fcgi setenvif rewrite
sudo a2enconf php8.3-fpm
sudo systemctl restart apache2
```

The production Docker image (the Dockerfile's default stage, which the Coolify
stack builds) ships this configuration, with buffered access logs
(`BufferedLogs On`); see `build/docker/`.

As with Nginx, throughput is ultimately capped by PHP-FPM, so size `pm.max_children` in your FPM pool to your traffic; raise `MaxRequestWorkers` in `mpm_event.conf` alongside it.

##### Compression and caching

In either Apache virtual host, these two lines (the Docker image has them) send scripts, stylesheets and API answers compressed, and let the browser keep a script or stylesheet without asking again. The pages name each file by its bytes (`?v=<12 hex digits>`) or, for the third-party ones, by its version, so an upgrade is a new address:

```apache
    Header set Cache-Control "public, max-age=2592000, immutable" "expr=%{REQUEST_URI} =~ m#^/202-(css|js)/.+[.](css|js|woff2?)$# && (%{REQUEST_URI} =~ m#^/202-(css|js)/vendor/# || %{QUERY_STRING} =~ m#^v=[0-9a-f]{12}$#)"
    AddOutputFilterByType DEFLATE text/css text/javascript application/javascript application/json image/svg+xml
```

They need `sudo a2enmod headers deflate` first.

### Upgrading

**Back up the database before you upgrade.** An upgrade changes the database in
place and there is no downgrade: restoring a backup taken before the upgrade is
the only way back. From 1.9.76, putting the old files back on an upgraded
database leaves an install that can no longer record conversions. Take a full
`mysqldump` (or your host's snapshot) of the Prosper202 database after the site
stops taking traffic, then upgrade — through `202-config/upgrade.php`, or the
**1-Click Upgrade** button in the new-version notice under the header. Both
pages say the same above their button. From 1.9.55, the 1-click page replaces
the files and then sends you to the upgrade page for the database step, which
checks the database server's version before it changes anything.
From 1.9.80 the 1-click page also makes an encrypted backup of its own before it
changes anything, and stops if that fails; daily backups are on Account ›
Settings ([Database backups](documentation/features/backups.md)).
The 1-click upgrade installs only a release signed by Tracking202: it downloads
over HTTPS from my.prosper202.com, checks the zip's signature before writing
anything, and refuses a download that does not verify, saying why. It needs
PHP's sodium extension.

On a large install the upgrade page can outlast a proxy's time limit (a million
conversions takes one to two minutes). The upgrade keeps running on the server:
wait a few minutes and reload the page, which sends you to sign in once it has
finished. What changed in each release is in [`changelogs.txt`](changelogs.txt);
the step-by-step guide is
[Upgrading Prosper202](https://prosper202.com/documentation/tutorials-and-guides/upgrading).

## API v3

REST API under `/api/v3/` with bearer token authentication. Covers campaigns, categories, PPC networks, PPC accounts, trackers, landing pages, text ads, clicks, conversions (with each click's conversions explained row by row), reports, rotators, goals, web events, multi-touch attribution (models, reports, journeys and exports), app measurement (the iOS and Android app registry, SKAdNetwork and AdAttributionKit postbacks, SKAN encodings, Android installs and Play Integrity), customer LTV, forecast events, and users, plus server-side sync, capability discovery, and system operations.

Writes are built to be safe to automate: API keys can be scoped to read-only, one area, or propose-only; any write can be staged with `?staged=1` as a proposal someone approves later (`/api/v3/staged-changes`, or `p202 change`); deletes preview their cascade with `?dry_run=1`; and most creates honor an `Idempotency-Key`, so a retry does not make a duplicate. The full surface is described in [`docs/openapi.yaml`](docs/openapi.yaml) and the [API guides](documentation/api/).

```bash
curl -H "Authorization: Bearer <api-key>" https://your-server/api/v3/campaigns
```

## CLI Tools

Two command-line tools answer to `p202`. The **Go CLI** (`go-cli/`, below)
is the primary one: it has the full command set, profiles, staged writes,
dry-run deletes and agent-readable errors. The **legacy PHP CLI** (`bin/p202`)
covers a subset with `noun:verb` command names, and says so: its
`--version` line and `list` name it and point at the Go CLI. Both read
`~/.p202/config.json`, and the PHP CLI uses the Go CLI's active profile, so
a server set up with either is the one both use. Call each by its path
(`./go-cli/p202`, `./bin/p202`) when both are on your `PATH`.

### Legacy PHP CLI (`bin/p202`)

Symfony Console CLI for managing remote Prosper202 installations; a subset of
the Go CLI's commands. It stays at `bin/p202` for the scripts that call it.
Like the Go CLI's, its flags are written in kebab-case; the snake_case
spelling is accepted too (`--aff-campaign-id` or `--aff_campaign_id`).

```bash
# Configure
bin/p202 config:set-url https://your-server
bin/p202 config:set-key <api-key>

# Use
bin/p202 campaign:list
bin/p202 tracker:get 42
bin/p202 rotator:create --name "My Rotator"
```

### Go CLI (`go-cli/`)

A single static binary for humans and AI agents. Every command has a table
view for people and `--json` / `--csv` / `--ndjson` for scripts. Command
reference: [p202 CLI reference](https://prosper202.com/documentation/cli/); guide: [Go CLI (p202)](documentation/cli/10-go-cli.md).

<img src="documentation/images/readme/cli-report-summary.png" alt="Terminal running p202 report summary --period last30 --table: clicks, leads, cost, income, net, EPC and ROI for the last 30 days" width="640">

**1. Set up once**

A release zip has the binary built, under `go-cli/dist/<os>-<arch>/`; from 1.9.80 each
release also attaches it on its own ([Installation](docs/cli.md#installation)). From a
checkout, `cd go-cli && make build` writes `./p202`.

```bash
./p202 config set-url https://your-server
echo "$KEY" | ./p202 config set-key    # or run it alone to type the key
./p202 config test            # verifies URL + key against the instance
```

**2. Use it**

```bash
./p202 campaign list --json                 # any entity: list / get / create / update / delete
./p202 report summary --period last7
./p202 app report --group-by ad-network            # iOS SKAdNetwork / AdAttributionKit installs with decoded revenue
./p202 forecast --metric revenue --horizon 7
./p202 sync all --from prod --to staging    # replicate between instances
```

Housekeeping that used to take a script:

```bash
./p202 campaign list --with-stats --period last30   # every campaign with its clicks, leads, income, cost and net
./p202 campaign check-urls                          # destination URLs whose host is dead, found without sending a click
./p202 campaign replace-url --match old-shop.example --with shop.example --dry-run
                                                    # bulk-rewrite destination URLs; a real run saves an undo manifest
./p202 conversion import orders-export.csv --dry-run
                                                    # record an exported conversion file against its clicks, re-runnable
./p202 analytics --group-by country --split-at "$(($(date -u +%s) - 30 * 86400))"
                                                    # compare countries before vs. after 30 days ago
                                                    # (recent sales still arriving: compare clicks)
./p202 system health                                # API reachability and the TLS certificate's expiry
```

**3. Built for agents**

An agent should be able to find the right command, read its output, and
recover from a failure without a person in the loop. So:

- **JSON without asking.** When an AI agent runs p202 — Claude Code, Codex,
  Gemini CLI and Cursor's CLI agent set a marker such as `AI_AGENT` or
  `CLAUDECODE` in the environment — output is compact JSON with no `--json`
  needed. People at a terminal and existing scripts keep tables; `--table`,
  `P202_OUTPUT` or `p202 config set-default output.format` override it, and
  `p202 config show` says which format is in use and why.
- **Find a command by describing the task.** `p202 commands --brief` lists
  every command on one line with the web UI page it does, about 6,000 tokens:
  the catalog an agent reads to choose. `p202 search find dead destination links`
  ranks commands by your words, offline; the name of a
  web UI page (`p202 search spy`) or the words for it (`p202 search realtime
  traffic`) give the exact command line, and a weak first match is flagged as
  one (`good_match: false`) rather than passed off as the answer;
  `p202 commands --json` lists every command and flag, with its allowed
  values, in one call.
- **Valid values are always spelled out.** Every flag that takes a fixed set
  lists it in its help, and a wrong value is refused before any request with
  the full list: `--period must be one of: today, yesterday, last7, last14,
  last30, last90, thismonth, lastmonth, thisyear, lastyear, alltime; got
  "last31"`.
- **Writes can wait for a person.** `--staged` records any write as a
  proposal that someone reviews and runs with `p202 change apply`, `--dry-run`
  previews deletes and bulk edits, and API keys can be scoped down to
  read-only or propose-only. The agent reference is
  [`docs/cli-agent.md`](docs/cli-agent.md).

Errors are written for an agent to act on:

- **Exit codes mean something:** `1` bad input, `2` auth, `3` network,
  `4` server error, `5` partial failure, `6` licence, `7` rate limited
  (wait `retry_after_seconds`, then run it again), and they hold through
  error wrapping.
- **Every error carries a recovery hint.** In human mode:

  ```text
  Error [auth]: fetching historical data: API error (401): invalid api key
  Hint: Verify your API key: run `p202 config get`, then `p202 config set-key <key>` if it's wrong.
  ```

- **Under `--json` the error is a structured envelope on stderr** (stdout
  stays empty), so nothing has to be parsed from prose:

  ```json
  {"error":{"category":"auth","message":"fetching historical data: API error (401): invalid api key","hint":"Verify your API key: run `p202 config get`, then `p202 config set-key <key>` if it's wrong.","exit_code":2,"command":"p202 forecast","http_status":401}}
  ```

  Details and the hint sources: [Errors](documentation/cli/10-go-cli.md#errors).

**4. Forecasting**

`p202 forecast` projects any metric forward from its history, locally, with
no extra dependencies. Ask for one metric or all core metrics at once:

```bash
./p202 forecast --metric clicks --horizon 3 --json
```

```json
{
  "data": [
    { "date": "2026-07-31", "total_clicks": 497.94, "lower_bound": 329.14, "upper_bound": 635.98, "p50": 557.68 }
  ],
  "meta": {
    "method": "ensemble", "weights": { "linear": 0.305, "sma": 0.37, "wma": 0.325 },
    "bounds": "p05-p95 (90%)", "anomalies_masked": ["2026-07-25", "2026-07-26"], "rmse": 95.67
  }
}
```

What the output is telling you: an ensemble of three methods produced the
point forecast; the band is the empirical 90% range from rolling backtests
(not a normal-distribution guess); two days were recognised as a tracking
outage and excluded from fitting; and the model's typical error on this
series has been about 96 clicks. Beyond that, the engine keeps
`leads = clicks × click_conv_rate ÷ 100` and `net = income − cost` exact across
`--all-metrics`, applies weekday/hourly profiles only when the data really
repeats, and fits the new level after a detected shift. Each of these is
walked through with real output in the
[Forecasting Guide](documentation/cli/11-forecasting.md).

## AI apps (MCP)

Your AI app works on your own install. The clicks, conversions and customer records it reads are in your database, and you decide what it may change:

- **Proposals, not changes:** with `p202 mcp install` (its default), `--staged`, or "propose changes" on the hosted connector, every write becomes a proposal with a change id. Nothing changes until a person approves it on Account › Proposed changes or with `p202 change apply`; either way the write runs with that person's own permissions, in the account it was proposed for; a propose-only key cannot make the writes it proposes.
- **Keys limited to the job:** an API key can be held to reading, proposing or writing, per area, and cannot make a broader key. A hosted connection never gets users, system settings or sync, and reads customer records only when you tick "Also read my customers' records" ([scopes](documentation/api/00-api-integrations.md#api-key-scopes)).
- **Deletes wait for you:** an AI app's delete, merge or undo is recorded as a proposal and runs only when you approve it on Account › Proposed changes, which shows what goes, even with full access. Your own scripts delete as before. An agent that runs commands in a shell with your key counts as a script, so give it a `read,stage` key ([staged writes](documentation/api/00-api-integrations.md#staged-writes)).
- **Spend limits for AI agents:** Account › AI agent limits can hold an AI connection's writes to daily, monthly and per-campaign caps, step limits on budgets and bids, approval rules and a kill switch, with a log of every decision ([AI agent limits](documentation/api/32-agent-guard.md)).
- **What leaves your server:** `p202 mcp` on your computer talks to your install directly and records nothing; the install itself checks its licence key with my.prosper202.com. Through the hosted connector, answers pass via Tracking202's server to your AI app; it records which tools were called and whether they worked, not what they returned (details below).

**On your computer**, `p202 mcp` serves the Go CLI's commands as MCP tools over stdin/stdout. Tools carry read/write hints, but approval prompts depend on the app's settings. Without `--read-only` or `--staged`, a write can run as soon as the app calls its tool. A delete never does: it waits as a proposal until you approve it, even with full access:

```bash
claude mcp add prosper202 -- p202 mcp --read-only    # reads only (start here)
claude mcp add prosper202 -- p202 --staged mcp       # writes become proposals for a person to apply
claude mcp add prosper202 -- p202 mcp                # reads and writes; deletes wait for you
```

Claude Desktop and Cursor take the same command in their MCP settings. `p202 mcp install` writes it into the app for you, with writes as proposals unless you say otherwise:

```bash
p202 mcp install --client claude-desktop                  # writes become proposals (the default)
p202 mcp install --client claude-code --access read-only  # reads only
```

It also takes `--client cursor` and `--client codex`, and `--access full` for reads and writes (deletes still wait for you).

**Hosted AI apps** (claude.ai and others) add `https://mcp.prosper202.com/mcp` as a connector, then sign in and approve the connection on your own install (1.9.78 or later, served over HTTPS), choosing read only, propose changes, or read and change. Whichever you choose, what the app wants to delete waits for you to approve it (1.9.80 or later). The connection is an API key under My Account › Personal Settings › API keys; remove it there to disconnect. From 1.9.80 your install approves the connection with an active free ClickServer licence (your my.prosper202.com key, confirmed by Tracking202; no paid subscription), as `p202` and `p202 mcp` need; the hosted connector needs the same active free licence, and no paid subscription.

Overview: [Prosper202 for AI assistants](https://prosper202.com/ai/); command reference: [p202 mcp](https://prosper202.com/documentation/cli/mcp); tools, limits and what the hosted connector records: [MCP Server](documentation/cli/10-go-cli.md#mcp-server-ai-assistants).

## Development Setup

```bash
composer install
```

Working on the Docker stack, CI, or release tooling itself? See
**[`build/README.md`](build/README.md)** — a standalone contributor reference for
the image, the three compose stacks (dev / staging / test-install), the entrypoint
and config-writing scripts, and how a container boots.

### Running Tests

```bash
# PHP tests
composer test

# Go CLI tests
cd go-cli && make test
```

### Linting

```bash
./scripts/php-lint.sh
```

### Building a release

Produce the self-contained zip used by the [Download & Upload](#download--upload-no-terminal)
track. It bundles `vendor/` (Composer `--no-dev`, installed from the committed
`composer.lock`) and cross-built Go CLI binaries so end users need no Composer or Go
toolchain, and it leaves out the test suites and developer tooling as listed in
[`build/release-manifest.php`](build/release-manifest.php) (two fixtures the
bundled CLI and SDKs point at ship with them):

```bash
build/scripts/package-release.sh
# -> dist/prosper202-<version>.zip, its -upgrade.zip, the SBOM and SHA256SUMS
```

The version comes from `202-config/version.php`, the single source of truth, and is
passed through to the Go build so the CLI's `--version` matches the zip name.

Tagged releases (`v*`) are built and published automatically by the
[`Release` workflow](.github/workflows/release.yml). For the full maintainer
process — versioning, tagging, CI, local builds, and troubleshooting — see
**[RELEASING.md](RELEASING.md)**.

## Configuration

- **Main config**: `202-config.php` (created from `202-config-sample.php`)
- **Database**: MySQL/MariaDB with optional read replica support
- **Caching**: Memcached integration available

## Directory Structure

- `202-config/` - Core configuration, database classes, utilities
- `202-account/` - User management and administration
- `api/` - REST API (v1, v2, and v3)
- `cli/` - PHP CLI commands and client
- `go-cli/` - Go CLI client
- `bin/` - Entry scripts (`p202`)
- `tracking202/` - Main tracking application (redirects, setup, reporting)
- `202-cronjobs/` - Background job processing
- `sdk/` - Mobile app SDKs: `ios-attribution/` (Swift) and `android-attribution/` (Kotlin)
- `documentation/` - User, API, and CLI guides
- `docs/` - OpenAPI spec (`openapi.yaml`) and CLI references (`cli.md`, `cli-agent.md`)
- `build/` - Docker, CI, and release tooling (see [`build/README.md`](build/README.md) for the contributor reference)
- `tests/` - PHPUnit test suite, plus live, browser, and agent-eval passes

## Documentation and support

- Website: [prosper202.com](https://prosper202.com/)
- User, API and CLI guides: [Documentation](https://prosper202.com/documentation/) ([introduction](https://prosper202.com/documentation/introduction)); source in [`documentation/`](documentation/)
- API reference: [`docs/openapi.yaml`](docs/openapi.yaml); CLI references: [`docs/cli.md`](docs/cli.md), [`docs/cli-agent.md`](docs/cli-agent.md)
- Help and paid support plans: [Help and Support](https://prosper202.com/documentation/tutorials-and-guides/help-and-support)
- Security vulnerabilities: report them privately, as [SECURITY.md](SECURITY.md) says, not in a public issue

## License

Business Source License 1.1 (BUSL-1.1) — see [LICENSE](LICENSE) for the full text.

- **Licensor:** Blue Terra LLC
- **Licensed Work:** Prosper202
- **Additional Use Grant:** You may use the Licensed Work for any purpose, including production use, except you may not offer it as a hosted or managed service to third parties.
- **Change Date:** 2031-02-22
- **Change License:** GPL-2.0-or-later
