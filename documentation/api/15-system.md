# System API

System health checks, diagnostics, and administration.

## Endpoints

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/system/health` | None | Health check |
| `GET` | `/system/version` | Admin | Version information |
| `GET` | `/system/db-stats` | Admin | Database table sizes and row counts |
| `GET` | `/system/partitions` | Admin + `access_to_settings` | Large tables that are not partitioned here (`?sql=1` adds the SQL that partitions them) |
| `GET` | `/system/cron` | Admin | Cron job status and recent logs |
| `GET` | `/system/errors` | Admin | Recent MySQL errors |
| `GET` | `/system/dataengine` | Admin | Data engine job status and pending work |
| `GET` | `/system/metrics` | Admin | Comprehensive system metrics |
| `GET` | `/system/info` | Admin + `access_to_settings` | What Account › Settings shows: versions, PHP limits, memcache, clicks, database size, cron, DataEngine, the GeoIP database and its refresh |
| `GET` | `/system/diagnostics` | Admin + `access_to_settings` | [One file for a support ticket](#diagnostics-for-support): versions, PHP, cron, GeoIP and recent errors, with no keys and no visitor data |
| `GET` | `/system/release-notes` | Admin + `access_to_settings` | The installed version's release notes, or those since a version |
| `GET` | `/system/login-log` | Admin + `access_to_settings` | Sign-in attempts, newest first: passed, failed or not completed |
| `GET` `PUT` | `/system/retention` | Admin + `access_to_settings` | Automatic click-data deletion (days), how long clicks' request headers are kept, and any scheduled one-off deletion |
| `POST` | `/system/retention/delete-before` | Admin + `access_to_settings` | Schedule the deletion of click data from before a day (`?dry_run=1` previews) |
| `GET` `PUT` | `/system/host-survey` | Admin + `access_to_settings` | Whether this install tells Tracking202 what it runs on, and the values |
| `GET` | `/system/edge`, `/system/edge/refusals` | Admin + `access_to_settings` | An [edge](34-edge.md): its keys, what it has sent, the clicks refused |
| `POST` `DELETE` | `/system/edge/key` | Admin + `access_to_settings` | Make or replace the edge's key; revoke every one |
| `GET` `PUT` | `/system/isp-lookup` | Admin + `access_to_settings` | MaxMind ISP and carrier lookup |
| `GET` `POST` | `/system/licence` | Admin + `access_to_settings` | This install's signed licence; `POST` installs a licence file |
| `POST` | `/system/licence/renew` | Admin + `access_to_settings` | Ask for the licence now |
| `GET` `PUT` | `/system/autocron` | Admin + `access_to_settings` | The hosted AutoCron switch, and whether this install's own cron job has run |
| `GET` | `/system/integrations` | Admin + `access_to_api_integrations` | The notification URLs to paste into each provider ([the list](../tutorials-and-guides/09-3rd-party-integrations.md#at-a-glance)) |
| `GET` | `/system/traffic-source-owners` | Admin + `access_to_settings` | Traffic sources another user's traffic source accounts name (taken by Setup's rename before 1.9.79); Account › Settings shows the same in a notice and a panel |
| `POST` | `/system/traffic-source-owners/repair` | Admin + `access_to_settings`, and a user who may act on both users | Move one back, or every one the report names a user for |
| `POST` | `/system/traffic-source-owners/split` | Admin + `access_to_settings`, and a user who may act on each user it names | Give each user whose accounts name a source a copy of their own: what clears a source accounts of more than one user name |

## Health Check

`GET /system/health` — no authentication required.

```json
{
  "data": {
    "status": "healthy",
    "timestamp": 1709942400,
    "api_version": "v3",
    "geoip_database": { "state": "stale", "built_at": 1530653216, "built_on": "2018-07-03", "age_days": 3034, "stale_after_days": 30 },
    "unsaved_click_redirects": { "state": "ok" },
    "warnings": ["The GeoIP database was built on 2018-07-03, 3034 days ago (stale after 30): visitors in address blocks allocated or moved since read as unplaced or in the wrong country. Set up its refresh in Account › Settings › GeoIP database."]
  }
}
```

| Field | Type | Description |
| ----- | ---- | ----------- |
| `status` | string | Health status, e.g. `healthy`. |
| `timestamp` | integer | Unix timestamp when the check ran. |
| `api_version` | string | API version this server implements. |
| `geoip_database` | object | The GeoLite2 City file every location lookup reads, from its own metadata: `state` (`current`, `stale`, `missing`, `unreadable`), `built_at` (unix seconds) and `built_on` (UTC day), `age_days`, and `stale_after_days` (30). The date and age are `null` when the file is missing or cannot be read. Neither its path nor a reader's error is said here; `GET /system/info` says both. |
| `unsaved_click_redirects` | object | `state` is `warning` when clicks were redirected without being saved in the past 7 days (the database refused the connection), or when this web server cannot count them, and `ok` otherwise; the warning adds a sentence to `warnings` and leaves `status` `healthy`. The count, its times and the file are not said here; `GET /system/info` and Account › Settings say them. |
| `warnings` | array of strings | A sentence for each problem the probe found; `[]` when there is none. A stale, missing or unreadable GeoIP database is one of them, and leaves `status` `healthy`: a liveness check that restarted the server for it would get the same file back. |

Why 30 days: MaxMind builds GeoLite2 City every Tuesday and Friday and the
refresh downloads it weekly, so a refreshing install's file is at most about
11 days old; at 30 the refresh has failed for three weeks running. It is also
the GeoLite EULA's limit (section 6.3: an old version is destroyed within 30
days of a new release).

## Version Info

`GET /system/version` — returns Prosper202, PHP, MySQL, and API version strings.

## Database Stats

`GET /system/db-stats` — returns estimated row counts and total database size per table.

## Diagnostics for Support

`GET /system/diagnostics` — what support asks about an install, for you to attach to a ticket. Account › Settings › System › **Download diagnostics** saves the same file, and `p202 system diagnostics > prosper202-diagnostics.json` prints it. Nothing is sent anywhere: read it, then send it yourself.

| Part | What is in it |
| ---- | ------------- |
| `about` | What the file holds and leaves out, and when it was made. |
| `could_not_read` | The parts below that could not be read. Each is `null`, the PHP error log says why, and the rest is still answered. |
| `prosper202` | The version, how the licence stands (never the key), and which files of the release were changed (`null` when the install was not made from a release zip). |
| `database_schema` | The version the database is at, whether an upgrade is needed, and tables that should be there and are not. |
| `php`, `server`, `requirements` | PHP's version, extensions and limits; the web server, operating system and control panel; the installer's checks. |
| `database`, `memcache` | The database's version, settings, size, largest tables and partitions, and how far its clock is from PHP's; whether Memcache runs. |
| `cron`, `reports` | When the cron job last ran and each of its jobs with it, postbacks waiting to be sent, report hours waiting. |
| `geoip` | The age of the GeoIP database and how its last refresh ended. |
| `address`, `clicks` | The tracking domain, the address the page was opened at, whether a proxy is trusted; how many clicks are recorded, and how many visitors were sent on unsaved. |
| `database_errors` | The last 20, newest first, with every value and number taken out of the statement. |

It never holds a password, key, token or other secret, a click, a visitor, a sale, a campaign, a user, or anyone's IP or email address. It does name your tracking domain. The PHP error log is not read, since what is in it cannot be told apart from a secret: look there yourself, and copy only the lines that matter.

When the database is down neither the page nor the command answers. `bin/p202-preflight` on the server checks PHP, the database connection and the files without it.

## Table Partitions

`GET /system/partitions` — which of the two tables a new install partitions by week, `202_clicks` and `202_dataengine`, are in one piece on this one.

Before 1.9.80 Prosper202 took MySQL 8 for a server that cannot partition, so an install made on MySQL 8 has both in one piece. Tracking and reports work the same, and an upgrade does not change them. MariaDB installs are not affected. Reports over the last weeks read less of a table partitioned by week: with 1 million clicks on MySQL 8, a 30-day summary took about half the time.

The other tables are in one piece by design. Installs made on MariaDB before 1.9.80 have 15 of them cut by ID; the cron job folds their empty partitions together, and there is nothing to do.

| Field | Type | Description |
| ----- | ---- | ----------- |
| `state` | string | `partitioned`: nothing to do. `unpartitioned`: the tables listed are in one piece. `unsupported`: this server cannot partition (a MariaDB without its partition plugin). |
| `unpartitioned` | array | `table`, `rows_estimate` and `size_bytes` (the server's estimates), smallest table first. |
| `notice` | string or null | The sentence Account › Settings shows. |
| `sql` | string or null | With `?sql=1`, the SQL that partitions them. Account › Settings downloads the same, and `p202 system partitions --sql` prints it. |

Prosper202 never runs that SQL. To partition the tables:

```bash
p202 system partitions --sql > partitions.sql   # or "Download the SQL" in Account › Settings
mysql -h HOST -u USER -p DATABASE < partitions.sql
```

What it costs, measured on MySQL 8.0:

| Table | Rows | Before | Copy | After |
| ----- | ---- | ------ | ---- | ----- |
| `202_clicks` | 1 million | 281 MB | 19 s | 283 MB |
| `202_dataengine` | 1 million | 405 MB | 13 s | 405 MB |
| `202_clicks` | 3 million | 836 MB | 174 s | 883 MB |

- **Time:** 13 to 58 seconds for each million rows of a table there (4 cores, shared with other work), more for each row as the table grows. It depends on your disk.
- **Clicks wait.** Reads of a table go on while it is copied. A write to it waits until the copy is done, so clicks and conversions wait too, and a visitor whose redirect waits longer than your server allows gets an error. With 600,000 clicks in `202_clicks` the longest redirect took 59 seconds, and every click was recorded. Do it when traffic is low or paused.
- **Disk:** room for a second copy of the largest table and a fifth more.
- **If it stops:** a statement that fails or is killed leaves its table as it was. The SQL gives up on a table after 30 seconds when a long read holds it, rather than hold every click behind that read. Get the SQL again: it lists only the tables still in one piece.
- **Clicks already recorded** stay together in the first weekly partition of `202_clicks` and `202_dataengine`; new weeks get their own, which the cron job adds.

## Cron Status

`GET /system/cron` — returns last run times for each cron job and recent log entries.

`202-cronjobs/index.php` runs one at a time, however long a run takes: each
run holds a lock (`flock()` on `202-cronjobs/cron-run.lock`) until it ends,
and the lock goes with the run's process if it dies. A run that finds it held
(a signed-in page's ping, a cron job's, AutoCron's) does nothing, records no
run, answers "Cron job already running" and writes
`Cron job already running: another run holds …` to the server's error log. The
web server's user and the user a crontab's `php` line runs as must both be
able to open that file: the run that makes it leaves it readable by every
user, and a run that cannot make, open or lock it stops with the reason (exit
1 on the command line, 500 over HTTP, and `202-config/cronjob.log`) rather
than running without the lock. `202-cronjobs/health.php`'s `isLocked` is
whether a run holds the lock now (`null` when it cannot be read).

The product-analytics delivery, which `index.php`'s hourly run makes and
`202-cronjobs/sync-messaging.php` makes on its own, holds a lock of its own
the same way (`flock()` on `202-cronjobs/analytics-delivery.lock`), so the two
never deliver at once. While one holds it the other delivers nothing:
`sync-messaging.php` answers "Analytics delivery already running", exits 0 and
writes `Analytics delivery already running: another run holds …` to the
server's error log, and the hourly run skips its delivery and goes on. A run
that cannot make, open or lock the file delivers nothing and says why
(`sync-messaging.php` exits 1; the hourly run writes `Analytics delivery
failed: …` to the error log), so the users who can open `cron-run.lock` must
be able to open this one too. Page delivery also uses `202-cronjobs/analytics-page.lock`; the web and cron users must both be able to open it. If the web server cannot create files in `202-cronjobs/`, create an empty `analytics-page.lock` alongside `analytics-delivery.lock` before upgrading.

## Errors

`GET /system/errors` — returns recent MySQL errors.

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `limit` | integer | 20 | Number of errors to return (1-100) |

## Data Engine

`GET /system/dataengine` — returns data engine job status, the count of pending dirty hours to process, and `reclick_backfill`: how far the cron job has brought the clicks re-clicked before 1.9.79 to one visit each (`percent`, `reclicked_clicks`, and a `note` saying what reports show meanwhile), or `null` when there is nothing left to bring over. When a click fails, the walk stops at it and every run tries it again: `stalled_at_click_id` names it, `failed_runs` counts the runs it failed with an error of its own and `failing_since` says when the first of those was, and the `note` says the walk is stopped; all three clear once a run gets past it. A lock wait, a deadlock, a timeout, a lost connection, a server that is full or read-only, a permission or table the install lacks, or another error not tied to the click's own data stops the run the same way and counts in none, however long it lasts: the walk waits at the click until the error clears, and `failed_runs` and `failing_since` keep what the click's own errors set before it (0 and `null` when there were none). A click that has failed with an error of its own in 10 runs over at least an hour from the first of them is stepped over, so it cannot hold back the clicks after it: `skipped_clicks` counts those, `last_skipped_click_id` names the latest, the server's error log names each (`p202 re-click backfill: click … stepped over`), and reports count each at every one of its visits. A walk that finished with a click stepped over still answers, with `in_progress` false, rather than `null`. `repeat_visit_backfill` is the same for where the outcomes of the repeat visits recorded before 1.9.80 count in `show=real` reports ([Repeat visits](11-reports.md#common-query-parameters)): `percent` and `worked_out_clicks`, or `null` when there is nothing to work out or it is done.

## Metrics

`GET /system/metrics` — returns comprehensive operational metrics:

```json
{
  "counters": {
    "jobs_started": 150,
    "jobs_succeeded": 145,
    "jobs_failed": 3,
    "jobs_partial": 2,
    "jobs_cancelled": 0,
    "bulk_upsert_created": 500,
    "bulk_upsert_updated": 200,
    "bulk_upsert_skipped": 10,
    "bulk_upsert_errors": 1,
    "conflicts": 0
  },
  "queue": {
    "queued_jobs": 2,
    "running_jobs": 1,
    "queue_lag_seconds": 45
  },
  "tracing": {
    "recent_spans": [ ... ]
  },
  "alerts": {
    "thresholds": { ... },
    "active": [ ... ]
  }
}
```

## Administration

The Account › Settings page (`202-account/administration.php`) and the URLs
of Account › API integrations, for this install. Each route asks for an Admin
or Super user key, like the rest of `/system`, **and** for the permission its
page asks for: `access_to_settings` (`access_to_api_integrations` for
`/system/integrations`). A Campaign manager's key is answered `403 Admin access
required.`; an Admin whose role lacks the permission is answered `403 This
account's role does not have the 'access_to_settings' permission.` Reads need
`system:read`, writes `system:write`. No write here can be staged
(`?staged=1` is a `422`), and only `PUT /system/autocron` makes a network
request.

Not available here, because the page asks a remote Prosper202 service for it:
"update available" (a feed on my.prosper202.com).

### Install details

`GET /system/info`

```json
{
  "data": {
    "version": "1.9.76",
    "schema_version": "1.9.76",
    "database_upgrade_needed": false,
    "php_version": "8.3.6",
    "mysql_version": "10.11.14-MariaDB",
    "php_safe_mode": false,
    "memcache": { "installed": false, "running": false },
    "php_limits": { "post_max_size": "8M", "upload_max_filesize": "2M", "max_input_time": "60", "max_execution_time": "30" },
    "clicks_recorded": 6,
    "database_size_bytes": 112427008,
    "cron_last_ran_at": 1791357600,
    "cron_last_ran_seconds_ago": 85,
    "dataengine": { "tasks_total": 0, "tasks_done": 0, "percent_done": 0, "minutes_left": 0 },
    "keyword_preference": "searched",
    "geoip_database": {
      "state": "current",
      "path": "/var/www/prosper202/202-config/geo/GeoLite2-City.mmdb",
      "database_type": "GeoLite2-City",
      "built_at": 1792500000,
      "built_on": "2026-10-20",
      "age_days": 3,
      "stale_after_days": 30,
      "reason": null
    },
    "geoip_refresh": {
      "configured": true,
      "account_id_stored": true,
      "license_key_stored": true,
      "schedule": "weekly",
      "last_attempt_at": 1792540800,
      "last_outcome": "refreshed",
      "last_error": null,
      "last_checked_at": 1792540800,
      "last_refreshed_at": 1792540800,
      "next_due_at": 1793142000
    },
    "unsaved_click_redirects": {
      "state": "counted",
      "count": 37,
      "first_at": 1792540800,
      "last_at": 1792541400,
      "warning": "37 clicks were redirected without being saved since 2026-10-20 00:00, the last at 2026-10-20 00:10 UTC: the database refused the connection (too many connections, or down). The visitors reached the offer; the clicks are not in any report."
    }
  }
}
```

`version` is the code's version and `schema_version` is the database's version from `202_version`.
`database_upgrade_needed` is true when the versions differ, or when an earlier build of this version set the database up (`202-config/upgrade.php` finishes it).
Open `202-config/upgrade.php` while signed in to run the upgrade. `memcache.running` is whether the server named
by `$mchost` answers. `dataengine.minutes_left` counts one task a minute, as
the page does. `keyword_preference` is the caller's.

`cron_last_ran_at` is the last run a scheduler started: a cron job's or
AutoCron's, as Settings' "Cron job last ran" tile reads it. Every signed-in
page pings the cron as it loads, and from 1.9.78 that run does the cron's
work without being counted, so an install with neither a cron job nor
AutoCron answers `null`, or an old time, however busy its pages are.
`GET /system/cron`'s `recent_logs` are the same record; its `jobs` are the
tiers that ran, whoever started them.

`geoip_database` is the GeoLite2 City file the click path, privacy `eu`, the
geo reports and the rotator's location rules read, as Settings' GeoIP database
panel shows it: its `state` (`current`; `stale` once it is older than
`stale_after_days`; `missing`; `unreadable`), `database_type`, its build date
(`built_at` in unix seconds, `built_on` the UTC day) and `age_days`, all read
from the file's own metadata, never its modification time. A missing or
unreadable file has no date and no age, and `reason` says why; a stale one's
`reason` says how old. A build date more than a day ahead of the server's clock
is `unreadable` too, not current.

`geoip_refresh` is the weekly refresh with the install's own MaxMind account:
`configured` when both the account ID and the licence key are stored
(`account_id_stored`, `license_key_stored`; the values are never served),
how the last run ended (`last_attempt_at`, `last_outcome` `refreshed`,
`current` or `failed`, and `last_error` with the reason), the last run that got
MaxMind's answer (`last_checked_at`), the last that replaced the file
(`last_refreshed_at`), and `next_due_at`, when the cron job's hourly tier next
runs it (now, when it is due already; `null` with no account stored). The
refresh is set up and run in Account › Settings; no route here makes a
network request.

`unsaved_click_redirects` counts the visitors dl.php, lp.php and off.php sent
to the URL they keep for an outage because the database refused the
connection (too many connections, or down): each one reached the offer, and
its click is in no report. `state` is `none` (nothing counted, and the count
can be written), `counted` (with `count` and the first and last times in unix
seconds), `unreadable` (the file cannot be read; never read as 0), or
`unrecordable`: the web server cannot write `202-config/temp/`, so a click
lost now is not counted, and the count and times are what the file held
before, or `null`. `warning` is the sentence Settings shows, `null` when there
is nothing to say. The count is kept in a file on the web server, not in the
database, so it is this web server's or container's alone: behind several,
each keeps its own, and one redeployed without `202-config/temp/` starts
again. It runs from the first one counted and is never reset except by
deleting the file. A count waits for no other, so under contention it can come
out low, never high. rtr.php, offrtr.php and a click answered 503 because no
URL was kept for an outage lose their clicks without being counted.

### Release notes

`GET /system/release-notes`

```json
{
  "data": {
    "installed_version": "1.9.79",
    "installed_version_has_notes": true,
    "latest_version_with_notes": "1.9.79",
    "since": null,
    "releases": [
      { "version": "1.9.79", "installed": true, "notes": ["New: …", "Fixed: …"] }
    ]
  }
}
```

The notes come from the file this install ships (`202-config/changelogs.json`),
so nothing newer than the installed version is in them and no network request
is made. Without parameters, `releases` holds the installed version. When the
file has no notes for it (a build made between releases),
`installed_version_has_notes` is `false` and `releases` is empty;
`latest_version_with_notes` is the newest version that has some.

`?since=1.9.76` lists every version after that one, newest first, compared as
versions (`1.9.10` is after `1.9.9`). A version is three or four numbers with
dots and no `v`; anything else, and any other parameter, is a `422` naming it.
A file that cannot be read is a `500`, never an empty list.

### Sign-in log

`GET /system/login-log?limit=50&status=not_completed`

| Parameter | Type | Default | Description |
| --------- | ---- | ------- | ----------- |
| `limit` | integer | 50 | 1-500; anything else is a `422` |
| `status` | string | every attempt | `passed`, `failed` or `not_completed`: that outcome's attempts only; anything else is a `422` |

Each row is `login_id`, `user_name` (as typed), `ip_address`, `login_time`
(unix seconds), `status` and `login_success`, newest first:

```json
{ "data": [ { "login_id": 812, "user_name": "ana", "ip_address": "198.51.100.7", "login_time": 1792039194, "login_success": false, "status": "not_completed" } ], "meta": { "limit": 50, "status": null } }
```

`status` is how the attempt ended: `passed`, `failed` (the user name or
password was wrong or left out, or the database failed before the password
was checked), or
`not_completed` — the password was right, but a database failure stopped the
sign-in (recording it, starting the session, or storing a re-hashed legacy
password) and the user was asked to try again. The sign-in throttle (10
failures per user name, 50 per address, in 15 minutes) counts `failed` alone,
so a database hiccup never locks anyone out. `login_success` is true for
`passed` alone. A row holding a value no version of Prosper202 writes answers
`status: "unknown"`, which no `status` filter selects. `meta.status` is the
filter asked for, or null.

Nothing else from `202_users_log` is served: it also holds each attempt's
request snapshot and, on installs from before the password was filtered, the
password typed.

### Click-data retention

The cron job reads these settings from user 1's preferences, so they are
read and written there, whoever calls; they apply to every account's clicks.

`GET /system/retention`

```json
{ "data": { "auto_delete_days": 180, "request_headers_days": 60, "scheduled_deletion": { "before": "2026-01-01", "cutoff_time": 1767225600, "through_click_id": null, "clicks_remaining": 1500 } } }
```

`scheduled_deletion` is null when no one-off deletion was scheduled; while one
is, the cron job deletes every click all of whose rows were recorded before
`cutoff_time` (`before` is the day it falls on in your time zone), and
`clicks_remaining` counts those still there. An install that scheduled one
with an earlier version shows `through_click_id` instead, with `cutoff_time`
null: the cron job deletes the clicks below that id, as it was scheduled,
`before` is the day of the click the id names, and `clicks_remaining` counts
the clicks below it.

`PUT /system/retention` with `{"auto_delete_days": 180}` sets the automatic
deletion: a whole number of days from 0 (keep every click) to 36500, as a
JSON integer or a string of digits. `{"request_headers_days": 30}` sets how
long each click's request headers are kept: 1 to 36500 days, with no value
that keeps them for good. Send either or both; one not sent stays as it is.
The answer adds `previous_auto_delete_days` and
`previous_request_headers_days`. When the stored `request_headers_days` is not
a number of days (a hand edit), a request that does not set it is a `409` and
writes nothing; one that sets it replaces it, with
`previous_request_headers_days` null.

`request_headers_days` (60 unless changed, on a new install and an upgraded
one) is how long `202_click_request_flags` keeps the request headers bot
checks read for each click: codes and flags, and an app's package name from
`X-Requested-With`. The cron
job's hourly run deletes the rows recorded before midnight that began the day
that many days ago (server time), a batch of 1,000 at a time for up to 20
seconds, by the click's time (`recorded_at`); a click deleted sooner by
`auto_delete_days` or a one-off deletion takes its headers with it. 60 days
covers the Bot Clicks report's 30-day default and the 60 days Google's
invalid click review takes requests for.

With `auto_delete_days` N, the cron job deletes every click recorded before
midnight that began the day N days ago (the server's time zone): N whole
days and today are kept. A click is deleted when all of its rows are that
old — one a rotator re-click gave a newer row is kept whole until that row
ages out. Click ids are not in time order, so the job selects the old
clicks themselves rather than an id boundary. (It used to delete the ids
below the oldest old click — in practice nothing.)

Both deletions (this one and the one-off below) select the clicks the same
way, and go through
`Prosper202\Click\ClickRetention`: a batch of 1,000 clicks is deleted from
every click table in one transaction, for up to 20 seconds each cron run,
so a backlog drains over the following runs and no table keeps a row of a
click another has lost. The click tables are `202_clicks`,
`202_clicks_advance`, `202_clicks_record`, `202_clicks_site`,
`202_clicks_spy`, `202_clicks_tracking`, `202_clicks_variable`,
`202_clicks_rotator`, `202_cpa_trackers`, `202_google`, `202_bing`,
`202_facebook`, `202_dataengine` (the Overview's aggregate), and the
identity graph's per-click `202_identity_observations` and
`202_clicks_visitor`. Conversions, their attribution journeys and credits,
the LTV and app records and setup data are kept (`ClickRetention::KEPT`
gives the reason for each). The attribution reports' rollup is marked in
the same transaction, so it is summed again from the clicks that remain
and agrees with the Overview.

`POST /system/retention/delete-before` schedules the page's one-off "Delete
click data from before". It is irreversible, so it has two steps:

1. **Preview** with `?dry_run=1` and `{"before": "2026-01-01"}`. Nothing is
   written. The answer names `cutoff_time` — midnight that begins `before`,
   in the caller's time zone — and counts what the cron job would delete
   now, by the selection it deletes by: `clicks`, and their rows per click
   table (`rows`).
2. **Schedule** with `{"before": "2026-01-01", "cutoff_time": 1767225600}`.
   It is stored only if the day still begins at that time in the caller's
   zone (the account's zone can change in between); otherwise nothing is
   written and the answer is a `409` with `details.current_cutoff_time`.
   Without `cutoff_time` the write is a `422`. When no click is from before
   the day, nothing is written (`scheduled: false`).

`before` must be a calendar day written `YYYY-MM-DD`, not after today. A
time zone the server does not know is a `409`, never read as UTC. The cron
job deletes every click all of whose rows were recorded before
`cutoff_time`, by the same rule as the automatic deletion: a click visited
again on or after the day (a rotator re-click gives it a new row) is kept
whole. A new schedule replaces the one before it. Setup data is kept. The
time stays set when the deletion is done (`clicks_remaining` reads 0), and
a Slack webhook, if set, hears once, from the run that deletes the last of
it.

This deletion used to store a click id — the newest click at or before
the day — and delete every click below it. Ids are not in time order, so
that deleted a click re-clicked after the day and kept the newest click
from before it. `through_click_id` is no longer part of the request or the
preview; an id an install scheduled that way is still carried out (it is
all that was stored, so the day cannot be recovered from it), and
`GET /system/retention` shows it until a new schedule replaces it.

### Hosting survey

`GET /system/host-survey` and `PUT /system/host-survey`: Account › Settings › Hosting details, also asked once by the installer. It tells Tracking202 which panels, databases and PHP versions to support first.

- **Nothing is sent unless an administrator says yes.** No answer is chosen for you, not answering sends nothing, and nothing asks again.
- **What a yes sends:** `panel`, `container`, `php` and `database`, each from a closed list, with the message's version number. A version is cut to its release (`8.3`, `mysql-8.0`) and one not listed is `other`. A panel or container the server cannot see is `unknown`, and you may fill it in.
- **What never goes with it:** a web or email address, a name, the licence key, the install id, or the Prosper202 version. Tracking202 sees the address the request comes from, as with any request, and does not store it with the values. It keeps a count for each month and combination.
- **When:** the daily cron job sends it, once per install. If Tracking202 cannot be reached it tries once a day, 14 times at most. No page waits for it.
- **Changing your mind:** a no removes the stored values. Values already sent cannot be traced to the install, so they cannot be taken back.

```bash
curl -X PUT https://your-domain.com/api/v3/system/host-survey \
  -H "Authorization: Bearer YOUR_API_KEY" -H "Content-Type: application/json" \
  -d '{"answer": "yes", "values": {"panel": "cpanel", "container": "no", "php": "8.3", "database": "mysql-8.0"}}'
```

A yes names all four values as `GET` shows them under `values`. A different value for one the server knows is a 422 naming it. `{"answer": "no"}` takes no `values`. The answer also has `agreed_values`, `answered_at`, `sent_at` and `tries`. For a test, `HOST_SURVEY_API_URL` in the server's environment names another receiver.

### ISP and carrier lookup

`GET /system/isp-lookup` answers `enabled` (the caller's `maxmind_isp`: the
redirects read it for the trackers the caller owns), `database_file`
(`GeoIP2-ISP.mmdb`, `GeoIPISP.dat`, or null) and `database_dir`
(`P202_GEO_DIR`, or `202-config/geo`).

`PUT /system/isp-lookup` with `{"enabled": true}` or `{"enabled": false}`
(JSON booleans only). Turning it on while no ISP database file is in place is
a `422` naming the directory. Live traffic picks a change up within five
minutes.

### Licence

`GET /system/licence` answers what Account › Licence shows: `state`,
`licensed`, `pro`, `headline` and `what_to_do` in words, `expires_at` (and
`works_until`, later when the licence has a grace period), the `install_id`
and `tracking_domain` a licence for this install names, and how the last
request for one went. Times are unix seconds.

| `state` | Means |
|---|---|
| `licensed` | Good until `expires_at` |
| `grace` | Ran out, still works until `works_until` |
| `expired`, `revoked` | Ran out, or was withdrawn: install or ask for a new one |
| `not_this_install` | Made out to another install or tracking domain |
| `refused` | Its signature or contents do not verify |
| `none`, `unreadable`, `unavailable` | No signed licence decides: the ClickServer API key does, as before. `unavailable` is a version that does not use signed licences yet |

A signed licence is checked on the server itself, without asking anyone. The
cron job asks for the next one half way through its life, and at most once an
hour while that fails; no failure ends the one installed. Once a day, at a
time of day of the install's own, it also reads the list of withdrawn
licences. Clicks, conversions, pixels, postbacks and redirects never read any
of it.

What the check on the server itself cannot do:

- A licence is judged by the latest time the install has seen, so setting the
  clock back does not extend one. A clock that once ran past the end of a
  licence ends it: `state` is `expired`, the headline says the clock was
  ahead, and the next request asks Tracking202 for a licence to replace it (one a day at
  most; an offline server gets a new file from the licence file page). A
  server whose clock is frozen altogether is not detected.
- A licence names a tracking domain. An install that has saved none (Personal
  Settings, as the first user) is not given one, and stays on its ClickServer
  API key as before.

An install a partner company hosts holds a licence that company issued. The
company gives it the first one, by the page, the API or the CLI, and sets
`P202_TENANT_ID` and `P202_DEPLOYMENT_ID` (in `202-config.php` or the
environment), which the licence names. From then on the install asks the
origin in the licence's `issued_by`, over HTTPS on port 443, and not
my.prosper202.com: `POST /entitlements/v1/renew` with the licence it holds as
the form field `entitlement`, and `GET /entitlements/v1/documents` for the
list of withdrawn licences. The times and rules are the same as above. It asks
nobody while it holds no such licence, and never an address on a private
network that `P202_WEBHOOK_ALLOW_NETWORKS` does not list. The issuer must be one that Tracking202 lists as a partner.

`POST /system/licence` installs the licence file my.prosper202.com shows for
a server that cannot reach it. The body is the file as it is:
`{"p202_licence": 1, "entitlement": "…", "key_document": "…", "revocations": "…" or null}`.
A `422` says why it was refused; the licence installed stays.

`POST /system/licence/renew` asks for one now. `409` says why there is none to
be had, `503` that no usable answer came.

These three are served to the Go CLI on an install without a licence, so that
it can be given one.

### AutoCron

`GET /system/autocron`

```json
{
  "data": {
    "enabled": false,
    "cron_last_ran_at": 1797894000,
    "cron_last_ran_seconds_ago": 42,
    "own_cron_job_ran_recently": true
  }
}
```

`enabled` is the caller's switch, the one Account › Settings › AutoCron shows
them. `cron_last_ran_at` is the last run a cron job or AutoCron made, or `null`;
the ping a signed-in page sends is not one. `own_cron_job_ran_recently` is the
page's five-minute check: `true` or `false` while AutoCron is off, and `null`
while it is on and in the answer that turns it off, because the run recorded
may be AutoCron's own. For five minutes after that, a `true` may still be
AutoCron's last run. Anyone can open the cron's address, so a run is a sign of
a cron job and not proof of one.

`PUT /system/autocron` with `{"enabled": true}` or `{"enabled": false}` (JSON
booleans only) answers the same fields and `warning`. It asks the hosted
AutoCron service to add or remove this install's address (the install owner's
tracking domain), and saves the switch only once the service has taken the
change. It can take up to 20 seconds.

Turning it on while a cron job ran in the last five minutes is a `409`, as
the page leaves it off. If that run was not your own cron job's, send
`{"enabled": true, "no_own_cron_job": true}`.

| Answer | `details.reason` | What happened |
| ------ | ---------------- | ------------- |
| `409` | `cron_ran_recently` | Left off, and the service not asked |
| `409` | `settings_busy` | Another save of the same user's settings held its lock; nothing changed |
| `409` | `address_refused` | The service calls only public web addresses |
| `409` | `switch_off_key_damaged`, `switch_off_key_refused` | The switch-off key stored here is damaged, or the service did not accept it: turn AutoCron on again for a new one, then off |
| `503` | `switch_off_key_unreadable`, `address_unreadable` | The database could not be read; the service was not asked |
| `503` | `turned_away` | The service refused the change for now |
| `503` | `no_answer` | No usable answer. The setting here is unchanged; the service may have taken the change |
| `500`, code `write_committed` | | The service switched, and the setting could not be saved here, so the two differ until the same request is sent again |

`details.enabled` is the setting as it stands. The service takes a repeated
request, so sending one again is always safe. `warning` on a `200` says the
switch is on but the service's switch-off key could not be kept; turning
AutoCron on again gets a new one.

### Integration URLs

`GET /system/integrations`

```json
{
  "data": {
    "base_url": "https://track.example.com/",
    "integrations": [
      { "integration": "clickbank", "name": "ClickBank", "label": "INS URL", "url": "https://track.example.com/tracking202/static/cb202.php", "secret_stored": true, "verified": false },
      { "integration": "jvzoo", "name": "JVZoo", "label": "Affiliate IPN URL", "url": "https://track.example.com/tracking202/static/jvzoo.php?role=affiliate", "secret_stored": true,
        "no_role_url": { "read_as": "affiliate", "vendor_no_affiliate": 0, "refused": 0, "as_affiliate": 0, "as_vendor": 0, "conflict": 0, "more": false } },
      { "integration": "jvzoo_vendor", "name": "JVZoo", "label": "Vendor JVZIPN URL", "url": "https://track.example.com/tracking202/static/jvzoo.php?role=vendor", "secret_stored": true },
      { "integration": "paykickstart", "name": "PayKickstart", "label": "IPN URL", "url": "https://track.example.com/tracking202/static/paykickstart.php", "secret_stored": true, "keys_stored": 2,
        "held_notifications": { "recordable": 0, "waiting": 0, "waiting_currencies": [] } },
      { "integration": "shopify", "name": "Shopify", "label": "Webhook URL", "url": "https://track.example.com/tracking202/static/shopify.php", "secret_stored": true,
        "secret_set_at": 1764000000, "previous_secret_expires_at": null,
        "held_notifications": { "recordable": 0, "waiting": 3, "waiting_currencies": ["EUR"] } },
      { "integration": "zaxaa", "name": "Zaxaa", "label": "ZPN URL", "url": "https://track.example.com/tracking202/static/zpn.php", "secret_stored": false,
        "held_notifications": { "recordable": 0, "waiting": 0, "waiting_currencies": [] } }
    ]
  }
}
```

The base is the one tracker links use: the caller's own tracking domain (or,
when none is set, the host the request arrived at) and the install's path, as
the API integrations page builds it for the signed-in user. `secret_stored`
says whether the caller has stored the key each notification is checked with (null: it needs
none); `keys_stored`, for an integration that takes a list, counts them:
PayKickstart's IPN secret keys, one for each PayKickstart campaign, and
Stripe's signing secrets, one for each webhook endpoint. The secrets are never served — `PUT
/users/{id}/preferences` sets them, and its `GET` answers each only as
`{"stored": true}` or `{"stored": false}`.

Shopify's, Stripe's and Digistore24's secrets are kept sealed in the integration secrets store
(`documentation/features/integration-secrets.md`): the entry also says when
it was set (`secret_set_at`, Unix seconds, null when none is) and, after a
rotation on Account › API integrations, until when the secret it replaced
still verifies webhooks (`previous_secret_expires_at`, else null). A stored
secret that cannot be opened (sealed with a key the server does not have)
is a `500` naming it in the server log, never `secret_stored: false`.

`held_notifications` (for an integration that `record-held` takes) is what the page's card
says: a notification stating another currency than the account counts in
records nothing and is held. `waiting` are held in a currency the account
does not count in (`waiting_currencies`); `recordable` are held in the one
it counts in now, and Account › API integrations records them with one
button. `no_role_url`, on the `jvzoo` entry, is the JVZoo card's count of
what the URL Prosper202 1.9.56 showed (no `?role=`) received in the last 30
days, and how the account reads that URL (`read_as`); `more` is true when
the newest 499 JVZoo requests do not reach back that far, so the counts are
at least these. Either key is left out when it cannot be read (before the
upgrade has run), never served as zero. A notification is held for 90 days,
and only in a currency an account can count in. A refund that arrives while
its sale is held is held with it, whatever the account counts in by then.

`POST /system/integrations/record-held` with `{"integration": "shopify"}`
(a `422` for another value names them all) is the card's Record button: the caller's held
notifications of that integration stated in the currency the account counts
in now go through the checks one arriving now goes through, in the order
they arrived, at most 200 a request. It answers
`{"data": {"integration": "shopify", "recorded": 3, "on_file": 0, "refused": 0, "failed": 0, "left": 0, "first_refusal": ""}}`;
send it again while `left` is above 0. Sent twice, each is recorded once.
`refused` ones would be refused arriving now too and are held no longer
(`first_refusal` says why); `failed` ones stay held: they could not be
recorded just now, or are refunds whose sale is itself still held. Any other `integration`
is a `422`. Not stageable, and it has no preview.

PayKickstart's URL takes its **product (vendor) IPN**, which a vendor sets
under each product's IPN Integration tab: a sale is recorded on the click the
checkout link's `subid=[[subid]]` names, and a refund reverses it (see
[3rd party integrations](../tutorials-and-guides/09-3rd-party-integrations.md#paykickstart)).
PayKickstart's Affiliate IPN carries no click and no signature, so it cannot
update conversions; this URL answers it `415`, saying so.

JVZoo has two URLs, both verified with the account's JVZIPN secret key
(`secret_stored` is the same for both, and true only for a key the endpoint
can sign with): `jvzoo` (`?role=affiliate`) for an affiliate's **Affiliate
IPN**, where the click is the `tid=[[subid]]` on the affiliate link, and
`jvzoo_vendor` (`?role=vendor`) for a product's **JVZIPN v1** URL, where the
click is the `subid=[[subid]]` on the buy link. A sale or rebill is recorded,
a refund or chargeback reverses it (see
[3rd party integrations](../tutorials-and-guides/09-3rd-party-integrations.md#jvzoo)).
The JVZoo card's other affiliate URL, for JVZoo's server-to-server postback, is
the account's own postback URL and not in this answer: it carries the postback
token.

## Traffic sources taken before 1.9.79

Before 1.9.79, renaming a traffic source on Setup › Traffic Sources wrote
`UPDATE 202_ppc_networks SET user_id = <the renamer>, … WHERE ppc_network_id =
<the posted id>` and checked nothing: a user who could open Setup could rename
another user's source and take it into their own account. Its traffic source
accounts stayed with their user, whose `GET /ppc-networks/{id}` then answered
`404`, and whose reports put each click those accounts recorded from then on
under no traffic source: a report row takes the source only from the click's
own account. 1.9.79 refuses the
rename of another user's source; these routes find the sources taken
before, and move one back, or split one, on an operator's say-so. Nothing is
moved by itself, and the upgrade neither looks nor moves. From 1.9.80 the cron
job splits by itself the sources a copy is right for whatever made the
mismatch (below), and leaves the rest listed.

`GET /system/traffic-source-owners`

```json
{
  "data": {
    "sources": [
      {
        "ppc_network_id": 7, "ppc_network_name": "Google Ads", "removed": false, "ppc_network_time": 1100000000,
        "owner": { "user_id": 3, "user_name": "taker", "user_deleted": false, "user_active": true, "ppc_accounts": 0, "removed_ppc_accounts": 0,
                   "ppc_account_ids": [], "last_ppc_account_time": null, "clicks": 0, "conversions": 0 },
        "named_by": [
          { "user_id": 2, "user_name": "owner", "user_deleted": false, "user_active": true, "ppc_accounts": 2, "removed_ppc_accounts": 1,
            "ppc_account_ids": [4, 5, 6], "last_ppc_account_time": 1000000000, "clicks": 1200, "conversions": 14 }
        ],
        "repair_to_user_id": 2,
        "ambiguous": [],
        "variables_unrecorded": true,
        "auto_split": false,
        "auto_split_blocked_by": ["may_be_theirs"],
        "custom_variables": 2
      }
    ],
    "repairable": 1,
    "ambiguous": 0,
    "variables_unrecorded": 1,
    "auto_split": 0,
    "splits": [
      { "ppc_network_id": 12, "ppc_network_name": "Search Ads", "removed": false,
        "owner_user_id": 5, "owner_user_name": "keeper", "automatic": true, "actor_user_id": 0, "split_at": 1794300000,
        "copies": [ { "user_id": 2, "user_name": "owner", "ppc_network_id": 21, "ppc_account_ids": [9], "custom_variables": 2 } ] }
    ],
    "splits_note": "A split gave each of these users a traffic source of their own: …",
    "variables_note": "Custom variable values are not being recorded for clicks on the traffic source accounts that name another user's traffic source: a click records only the variables of a source in its own user's account. Until the source is moved back or split, the values those clicks arrive with are not stored and cannot be recovered later."
  }
}
```

A source is listed when traffic source accounts (live or removed) of a user
other than its own name it: `owner` is the user it is in now, `named_by` each
user whose accounts name it. For each, the accounts, the clicks recorded on
them (each click once, whatever its visits) and the conversions that count on
those clicks (a reversal is not counted again). `custom_variables` is how
many live custom variables the source has, which a split copies. The takeover
changed nothing else, so a source taken with no account under it leaves no
sign and is not listed.

### Custom variables are not recorded until the source is moved or split

A click records only the custom variables of a traffic source in its own
user's account. So a click on a traffic source account in `named_by` reads
none of the listed source's variables, and the values its link carries for
them are not stored: they are not in Analyze › Variables, and they cannot be
recovered later. The source's own user's accounts are not affected. This
holds from the click after the source left the account (or the account was
put on another user's source) until the source is moved back or split.

- `variables_unrecorded` on a source is `true` when it has live custom
  variables, so there is something its other users' clicks are not recording.
  `data.variables_unrecorded` counts those sources, and `data.variables_note`
  is the sentence above in the report's words (`null` when it counts none).
  Account › Settings shows the sentence in its notice and marks each such
  source, and `p202 system traffic-source-owners show` prints it under its
  table.
- The server's error log says so while it happens. A line is written when a
  click on a direct link, a redirector link or a landing page's recorder
  arrives with a value for at least one of that source's variables, and it
  names the user, the traffic source account, the source, the user the
  source is in and how many values came, never a value or the visitor:

  ```
  p202 click: a click on traffic source account 12 of user 2 came with 2 custom variable values and is stored without them: the account names traffic source 7, which is in user 3's account, …
  ```

  The line is written once an hour for each traffic source account, not for
  each click, on every install: what was said is kept in the database (a row
  a day old is removed by the cron job), with memcache in front of it where
  it is in use. If that cannot be read or kept, each PHP process still says
  it at most once an hour. A click that came with no value for those
  variables, a source with no variables and an account on its own user's
  source write nothing; an account on its own source is not looked at.
- A landing page's script captures the variables it is given the names of,
  and it is given none for another user's source. Its clicks lose the values
  the same way, but the recorder never receives them, so the log has no line
  for them: the report's `variables_unrecorded` is what says so there.

### What the cron job splits by itself

Once an hour the cron job gives a copy to each user whose accounts name a
listed source, without being asked, when a copy is right whatever made the
mismatch: every traffic source account of another user that names the source
was saved at or after the source's last save. The source was then where it is
now when each of those accounts came to name it (what the API made before
1.9.77), so no move would be a move back. The split is the one `POST
/system/traffic-source-owners/split` makes, below:

- the source stays in its user's account, with its accounts, its variables
  and its name: nothing is taken from that user;
- each other user gets a traffic source of their own, a copy with the
  source's name and custom variables, and their accounts use it;
- new clicks on those accounts record their custom variable values again,
  within three minutes of the split (clicks read the source from memcache);
- the values their earlier clicks recorded are kept and read under the copy
  in Analyze › Variables (below), and their reports list those clicks under
  the copy after the cron job's next run.

A listed source's `auto_split` says whether the next hourly run splits it,
and `auto_split_blocked_by` why not:

- `may_be_theirs`: a user whose accounts name it saved one of them before the
  source was last saved, or removed one (removing an account on Setup stamps
  it with the time of the removal, so its time no longer says when it came to
  name the source). That is what a source taken by a rename looks like,
  and moving it back may be what you want, which a copy would put out of
  reach: the source would leave this report. It waits for your move or split;
- `same_name`: a user who would get a copy already has a live traffic source
  of that name, and you may want their accounts on that one;
- `no_such_user`, `deleted_user`: no split copies into such an account.

`data.auto_split` counts the sources waiting for the next run, and
`data.splits` lists every split of the last 30 days, newest first: the source,
the user it stayed with, each user's copy and the traffic source accounts
moved onto it, `split_at`, and `automatic` (`true` for the cron job's, with
`actor_user_id` 0; a user's split names the user). `data.splits_note` says
what a split did. Account › Settings shows the same list under the sources
that still need a decision, and keeps a notice above its tiles while a split
of the last 30 days is listed; `p202 system traffic-source-owners show` prints
it under its table. The server's error log has a line for each split.

Nothing else is automatic: no source is ever moved without an operator, and
the upgrade neither looks nor splits (the first hourly run after it does).

The same rows have other origins: before 1.9.77 the API put a traffic source
account under whatever source it was sent (an account a user made on a source
an admin set up for them), and an admin may have moved a source on purpose.
`repair_to_user_id` is the one user a repair takes the source to without being
told; it is null, and `ambiguous` lists why, when:

- `owner_has_accounts`: the user it is in has accounts on it too;
- `several_users`: accounts of more than one other user name it;
- `saved_after_rename`: an account of another user was saved after the source
  was last saved, or in the same second (the times are whole seconds). The
  rename stamped `ppc_network_time`, so the accounts of the user a source was
  taken from were all saved before it, while an account the API put on another
  user's source was saved after that source. (A source renamed by its own user
  after that reads as taken.)
- `no_such_user`: a user it names has no user record;
- `deleted_user`: a user it names is deleted. Nobody signs in as a deleted
  user, and a source moved into that account would leave the report for good,
  so no repair moves a source there, named or not (`to_user_id` naming one is
  a `422`).

A switched-off user (`user_active: false`, Account › Users' Active switch) can
be switched on again, and the source is still theirs, so it is shown and does
not stop a repair.

`POST /system/traffic-source-owners/repair`

- `{"ppc_network_id": 7}` moves the source to its `repair_to_user_id`.
- `{"ppc_network_id": 9, "to_user_id": 4}` moves it to a user you name, who
  must be one of its `named_by` users; the only way to move an ambiguous one.
- `"owner_user_id"` and `"repair_to_user_id"` send back the report's
  `owner.user_id` and `repair_to_user_id` as you read them (send
  `repair_to_user_id` only without `to_user_id`). The report can change
  between your read and the request: another admin's repair, an
  account added or moved. With them, a source that is in another account by
  now, or would go to another user, is a `422` naming the field rather than a
  move from or to a user you were never shown:
  `{"ppc_network_id": 7, "owner_user_id": 3, "repair_to_user_id": 2}`. The
  CLI always sends them.
- `{"all": true}` moves every source the report names a `repair_to_user_id`
  for as the server reads it then, and answers the others under `skipped`
  with a `reason`: `ambiguous`, `not_permitted` (the caller may not act on one
  of the users) or `changed`. It takes neither field above, so it can move a
  source that came into the report after you read it; the CLI's `--all` sends
  one request per source it showed you instead.

```json
{ "data": { "repaired": [ { "ppc_network_id": 7, "ppc_network_name": "Google Ads", "removed": false, "from_user_id": 3, "to_user_id": 2, "ppc_accounts": 3, "queued_ppc_accounts": 3 } ], "skipped": [] } }
```

Each source moves in a transaction of its own: the two users, then the source,
are locked, everything is read again, and nothing is written unless it still
leads to the same two users. The users are locked first, as a user's deletion
locks the user first, so a repair waits for a user being deleted and then
reads them as deleted. The accounts naming the source are read, not locked: a
click's report rollup share-locks the click's account and then its source, so
a repair holding the source and waiting for an account deadlocked with it.
Only the source's own user can add an account to it, and one added meanwhile
leaves the source in the report. Only the source's `user_id` changes: its name stays
as the rename left it, its custom variables go with it, and a removed source
stays removed. Every account naming it is queued for the cron job's report
rollup, so the report rows take the source from it again on the cron job's
next run. Each move is written to the PHP error log: `Prosper202 traffic
source repair: traffic source 7 ("Google Ads") moved from user 3 to user 2,
whose 3 traffic source account(s) name it, at user 1's request`.

A source the report does not list, an ambiguous one without `to_user_id`, a
`to_user_id` that is not one of its `named_by` users, an `owner_user_id` or
`repair_to_user_id` the report no longer gives, and a source that changed
after it was read are each a `422` naming the field; nothing is moved.
With `all`, a failure after some sources moved is a `500` naming them; sending
the request again moves only what the report still names a user for.

`POST /system/traffic-source-owners/split`

No move clears a source marked `owner_has_accounts` or `several_users`:
whichever user it is in, another user's accounts still name it, and the
report lists it again. The split leaves it where it is and gives each other
user a copy of their own.

- `{"ppc_network_id": 9}` leaves source 9 in the account it is in, untouched,
  and gives each of its `named_by` users a new source in their own account,
  with its name, its removed mark and its live custom variables (a removed
  variable is not copied). That user's traffic source accounts naming it,
  removed ones too, move onto their copy; a report filter of theirs set to the
  source (`user_pref_ppc_network_id`) is set to the copy; and those accounts
  are queued for the cron job's report rollup. The source's own user's
  accounts stay on it.
- `"owner_user_id"` and `"copy_to_user_ids"` send back the report's
  `owner.user_id` and its `named_by` user ids as you read them:
  `{"ppc_network_id": 9, "owner_user_id": 1, "copy_to_user_ids": [4, 6]}`. A
  source that is in another account by now, or would give copies to other
  users, is a `422` naming the field rather than copies for users you were
  never shown. The CLI always sends them.
- There is no `to_user_id` and no `all`. To have the source end up with
  another user, move it there first (`repair` with `to_user_id`); the user it
  leaves, if their accounts name it, is then listed under `named_by`, and a
  split gives them a copy.

```json
{ "data": { "ppc_network_id": 9, "ppc_network_name": "Shared", "removed": false, "owner_user_id": 1,
  "copies": [ { "user_id": 4, "ppc_network_id": 21, "ppc_account_ids": [10], "custom_variables": 2 },
              { "user_id": 6, "ppc_network_id": 22, "ppc_account_ids": [11], "custom_variables": 2 } ],
  "queued_ppc_accounts": 2 } }
```

The clicks already on the moved accounts are reported under the copy once the
cron job has re-rolled them: until the split, a report row took no source for
them (it takes the source only from the click's own account, and the source
was another user's), so the breakdown by traffic source left them out. Pages
that look a click's source up through its account (the Overview, Visitors,
`GET /clicks`) show the copy at once.

The custom variable values those clicks recorded earlier are kept. While the
accounts named another user's source, Analyze › Variables showed that user
none of them: the report lists a value only under a source of the user's own.
After the split it lists them under the copy, by the copy's variables, in one
group with the values recorded from then on: each of the copy's variables
remembers the variable it was copied from (from 1.9.80; a copy made by an
earlier version lists its earlier values as "Unnamed variable"). A rename of
the copy's variable renames both; a rename in the other user's account shows
nowhere in this one.

It is one transaction: the users (a user being deleted is waited for, then
read as deleted), then the accounts that move, by id, then the source are
locked, in the order a click's report rollup takes an account and then its
source, so the two do not deadlock; everything is read again, and nothing is
written unless it still resolves the same way. A failure part way leaves
nothing written. A rebuild of an hour that reads a click of the source's own
user and then one of a user who gets a copy takes the rows in that order
instead, and can deadlock with a split: measured, the server rolled the
rebuild back, and the cron job takes its hour again on its next run. If the
split is the one rolled back, it answers `500` with nothing written, and can
be sent again. Each split is written to the PHP error log: `Prosper202
traffic source split: traffic source 9 ("Shared") stays in user 1's account;
user 4's 1 traffic source account(s) now name its copy, traffic source 21;
user 6's 1 traffic source account(s) now name its copy, traffic source 22; at
user 1's request`.

A source the report does not list, one a `named_by` user of which has no user
record or is deleted (nothing is copied into a deleted account), an
`owner_user_id` or `copy_to_user_ids` the report no longer gives, and a source
that changed after it was read are each a `422` naming the field; nothing is
copied.

All three routes need an Admin or Super user key whose role has
`access_to_settings`, like the rest of Account › Settings: the report names
every user's sources. A repair moves a source out of one user's account into
another's, so the key's user must also be one that may act on both, as
Account › Users allows: only user 1 moves a source into or out of user 1's
account, and an Admin's or the Super user's account needs
`add_edit_delete_admin` (a `403` otherwise). A split asks the same of the user
the source is in and of each user who gets a copy. Reads need `system:read`,
the repair and the split `system:write`. None can be staged, and neither the
repair nor the split has a preview (`?dry_run=1` is a `422`): the report is
what they would do. The CLI is `p202 system traffic-source-owners show`,
`repair` and `split`.

### On Account › Settings

An owner who uses neither the API nor the CLI finds the same report on
Account › Settings. The page shows it to the users these routes answer: an
Admin or the Super user whose role has `access_to_settings`, asked through the
same checks, in the same order. When the report lists a source, a notice above
the tiles says how many are listed and how many need a user chosen; its
**Review** link opens the panel (`administration.php?traffic_sources=review`,
landing on `#traffic-source-owners`), which lists each source as `GET` does:
the user it is in, each user whose accounts name it with their accounts,
clicks and conversions, and the user it goes to or why you choose. The notice
reads only whether anything is listed; the clicks and conversions are counted
when the panel is open. When a listed source has custom variables, the notice
also says that their values are not being recorded for clicks on the other
users' accounts until it is moved back or split, and the panel marks the
source **custom variables not recorded**.

Each row's **Move back…** opens a confirmation that names the source, the user
it leaves and the user it goes to, or, for an ambiguous source, asks which of
the users whose accounts name it, as `to_user_id` does. Saying yes posts what
`POST /system/traffic-source-owners/repair` takes, with the `owner_user_id`
and `repair_to_user_id` the panel showed, and the page runs the same code: the
same check that you may act on both users (a user you may not is not offered),
the same locks, and the same refusal, said in the panel the page lands on,
when the source has changed since the page was read. The form carries the
session's token, and a post without it moves nothing. A source both users have
traffic source accounts on stays listed wherever it is: whichever user it is
in, the other's accounts name it.

For such a source (`owner_has_accounts` or `several_users`) the row also has
**Split…**, whose confirmation names the user it stays with, each user who
gets a copy with the accounts that move onto it, and what is copied. Saying
yes posts what `POST /system/traffic-source-owners/split` takes, with the
`owner_user_id` and `copy_to_user_ids` the panel showed, and the page answers
as it does a move: what was copied, or why nothing was. The split is not
offered when it would be refused for a user it names (one you may not act on,
or one who is deleted or has no record), and the row says why.
