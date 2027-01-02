# Upgrade baseline

Installs the releases people upgrade from, fills them, upgrades them to this
checkout's release ZIPs, and answers two questions:

- **`check`: is the upgrade right?** The schema ends as a fresh install's, every
  stored value is kept or changed exactly as documented, and an upgrade that
  lost its database connection finishes when it is run again. CI runs this
  (`.github/workflows/upgrade-baseline.yml`).
- **`measure`: what does it cost while clicks keep coming?** How long each path
  takes, which visitors are turned away, and what became of every click and
  sale the install accepted meanwhile. Run it on a quiet machine; CI does not.

`tests/live/upgrade-equals-install.sh` compares one upgrade (1.9.55) with a
fresh install table by table. This starts from five installs, keeps their
databases, and adds lost connections, traffic and both ways of putting the new
files in place.

## The installs

`origins.json` lists them. Each is installed by its own installer over HTTP,
on the PHP it ran on, from its own commit:

| id | release | from |
|---|---|---|
| `free-1.9.55` | 1.9.55 | its commit here; PHP 7.4 |
| `paid-1.9.56` | 1.9.56 | `P202_PAID_TREE`, a checkout of its own repository; PHP 7.4. Without it: **NOT RUN** |
| `1.9.77` | 1.9.77 | tag |
| `latest` | the highest `vN.N.N` tag | tag |
| `customized` | the same | tag, plus `customizations.json`: an operator's own columns, keys, table and wider column |

The version is read from the file that release keeps it in
(`202-config/connect.php`, later `202-config/version.php`) and compared with
`202_version` after the install.

`ub/seed.py` writes the same rows for the same size: 20 weeks of clicks, 12
campaigns, conversions with the ids networks really send (repeats only where
the release stored them, upper case, none), rotators, keywords, two currencies.
The filled database is kept as `database.sql.gz` with a `manifest.json` that
names what it was made from (commit, size, server version, the seeder's own
hash) and the dump's SHA-256. A later run uses it only if all of them match,
and makes it again otherwise.

No file, dump or listing of 1.9.56 belongs in this repository. Its known
differences from a fresh install are read from the file `P202_PAID_DIFFERENCES`
names (`{"differences": […], "differences_on_mysql": […]}`, lines as `check`
prints them), and `report --out` writes its results as figures only. Keep its
fixture directory and that file to yourself.

## Running it

It needs a database server whose user may create and drop `p202_ub_*_test`,
the `mysql` and `mysqldump` clients, Python 3.11, PHP 8.3, a PHP 7.4 for the
two old releases, Composer, and this commit's ZIPs:

```bash
build/scripts/package-release.sh

export P202_DB_HOST=127.0.0.1 P202_DB_PORT=3306 P202_DB_USER=root P202_DB_PASS=…
export P202_ORIGIN_PHP=php7.4          # 1.9.55
export P202_PAID_PHP=php7.4-memcached  # 1.9.56, with P202_PAID_TREE and P202_PAID_DIFFERENCES
export P202_UB_EDIT_HOSTS=yes          # see below
cd tests/live/upgrade-baseline
python3 test_upgrade_baseline.py                     # the parts that need none of this
python3 baseline.py check                            # all installs, 2,000 clicks each
python3 baseline.py measure --clicks 100000 --runs 3 # both paths, under 20 clicks a second
python3 baseline.py report results/*.json            # the tables below
python3 baseline.py report FILE… --out results       # a run's JSON, as it may be committed
```

`--origin`, `--path zip|one-click`, `--rate`, `--work` and `--fixtures` narrow
or move a run. It works in `/tmp/upgrade-baseline`
(`P202_UB_WORKDIR`), serves on port 8450 and 8451 (`P202_UB_PORT`), and exits 1
when it found a problem.

While it runs it **answers for my.prosper202.com and my.tracking202.com on this
machine's port 443** (`ub/portal.py`): the licence check, the release feed and
the upgrade ZIP the 1-click page downloads. That takes two lines in
`/etc/hosts`, which it adds and takes out again, so it starts only with
`P202_UB_EDIT_HOSTS=yes` (or in CI). The certificate is trusted by the PHP
servers it starts and by nothing else.

1.9.55 breaks with PHP's `memcached` extension and 1.9.56 does not start
without it, hence two interpreters. With a memcached server, set
`P202_UB_MEMCACHED=host:port`: it is emptied before each run.

## What `check` holds

For each install, with its statements read off the wire by `ub/tap.py`:

1. The upgrade page finishes and PHP and the upgrade log nothing.
2. The schema is a fresh install's (`../schema-diff.php`). An exception is
   written out line by line in `origins.json` or `customizations.json`, and one
   that stops being there fails too.
3. Every column that was there holds the values it held, compared per column
   and by primary key. A value an upgrade changes on purpose is listed under
   `changes` with the SQL that says what it must become.
4. The upgrade page, opened again, asks for nothing and writes nothing. The
   ladder itself, run again on the upgraded database, is recorded.
5. The next visitor's click is recorded and its sale credited.
6. The connection is lost at seven statements: early, in the middle, late, and
   three times inside the newest version's own step, every other time after the
   server already had the statement. Each time the page must not say
   "Success!", and a second run must end like 2 and 3.

On MySQL 8 the releases before 1.9.80 left `202_clicks` and `202_dataengine`
unpartitioned. The upgrade says so and gives the SQL; `check` runs that SQL
before it compares.

## What `measure` does

- **zip**: the full ZIP copied over the install, then the upgrade page.
  1.9.55 and 1.9.56 do not run on PHP 8, so their traffic moves to a second
  server with the new files at that moment, as a host's PHP switch would.
- **one-click**: the install's own 1-click page with the `-upgrade` ZIP, then
  the next page a person opens, then the upgrade page. Only from 1.9.77 on.
  The two old releases' own updaters ask an address through a `curl` binary at
  a fixed path and are not driven here.

Clicks on `dl.php` come at a fixed rate whether or not earlier ones were
answered, and a click's time counts from when it was due, so a stall is charged
to every visitor who met it. Every fifth click is followed by its sale on
`gpb.php` two seconds later. The run is 20 s before, the files, 5 s with new
files and the old schema, the upgrade, 20 s after.

A click counts as accepted when the visitor was sent to the offer with a click
id, a sale when it was answered 2xx. Each accepted one is then looked up:
exactly one row, the right campaign, the right click id, the right payout. Row
locks are the server's own counters; waits for a table's metadata lock have no
counter and are sampled every 20 ms, so that column is an estimate.

Before the runs with traffic the same upgrade is made once alone, through the
tap, to name its slowest statements.

## Results

Measured on 2 January 2027 on one four-core Linux machine shared with other
work, PHP 8.3.6's built-in server with eight workers, and MariaDB 10.11.14 with
a 1 GB buffer pool and defaults otherwise, commit `fb2ea84dc`. `results/` holds
each run's JSON (of 1.9.56 the figures only); `baseline.py report
results/*.json` prints every table, latency per phase and the slowest
statements included. A figure is the middle run, with the lowest and the
highest beside it.

### Is it right

2,000 clicks in each install. MySQL 8.0.46 gives the same table.

| From | Statements | Writes | Of them schema changes | Schema beside a fresh install | Values kept | Lost connections finished by a second run | Writes of an upgrade run on an upgraded database | Problems |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| free-1.9.55 (1.9.55) | 1152 | 519 | 454 | the same | 347 columns, 0 changed unasked | 7 of 7 | 3 of 31 | 0 |
| paid-1.9.56 (1.9.56) | 1145 | 514 | 451 | 8 listed lines differ | 353 columns, 0 changed unasked | 7 of 7 | 3 of 31 | 0 |
| 1.9.77 (1.9.77) | 827 | 368 | 334 | the same | 391 columns, 0 changed unasked | 7 of 7 | 3 of 31 | 0 |
| latest (1.9.79) | 727 | 320 | 292 | the same | 407 columns, 0 changed unasked | 7 of 7 | 3 of 31 | 0 |
| customized (1.9.79) | 727 | 320 | 292 | 7 listed lines differ | 411 columns, 0 changed unasked | 7 of 7 | 3 of 31 | 0 |

The listed lines are the operator's own changes for `customized`, and for
1.9.56 indexes and a collation its tables keep (on MySQL 8 the same difference
takes 18 lines, since it prints the collation per column). The three writes of
a second ladder run are two `CREATE TABLE IF NOT EXISTS` and one row in
`202_schema_repairs`; the page itself, opened again, sends 31 statements and
writes nothing.

### What it costs

100,000 clicks in each install (about 917,000 rows), 20 clicks a second:

| From, path | Runs | Upgrade page, s | Files, s | Longest run of refused clicks, s | Sales not taken | Accepted events | Of them lost/twice/changed | Row-lock waits | Waited for a table's lock, s (sampled) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| free-1.9.55 (1.9.55), zip | 3 | 2.72 (2.65 to 19.49) | 0.00 (0.00 to 0.00) | 6.15 (6.05 to 10.80) | 24 of 609 | 3628 | 0/0/0 | 2 (2 to 19) | 0.02 (0.00 to 16.32) |
| free-1.9.55 (1.9.55), zip, six more | 6 | 2.21 (2.04 to 2.40) | 0.00 (0.00 to 0.00) | 5.90 (5.85 to 5.95) | 48 of 1115 | 6634 | 0/0/0 | 0 (0 to 3) | 0.00 (0.00 to 0.04) |
| paid-1.9.56 (1.9.56), zip | 3 | 2.41 (2.32 to 2.56) | 0.00 (0.00 to 0.00) | 5.95 (5.90 to 5.95) | 24 of 558 | 3326 | 0/0/0 | 2 (2 to 3) | 0.00 (0.00 to 0.02) |
| 1.9.77 (1.9.77), zip | 3 | 1.36 (1.28 to 1.42) | 0.22 (0.21 to 0.23) | 0.00 (0.00 to 0.00) | 12 of 619 | 3708 | 0/0/0 | 3 (2 to 3) | 0.06 (0.02 to 0.08) |
| 1.9.77 (1.9.77), one-click | 3 | 1.41 (1.34 to 1.51) | 1.82 (1.76 to 2.47) | 0.45 (0.00 to 1.35) | 11 of 633 | 3797 | 1/0/0 | 2 (0 to 3) | 0.06 (0.04 to 0.06) |
| latest (1.9.79), zip | 3 | 1.29 (1.25 to 1.50) | 0.20 (0.20 to 0.21) | 0.00 (0.00 to 0.00) | 12 of 619 | 3707 | 0/0/0 | 2 (0 to 4) | 0.02 (0.00 to 0.04) |
| latest (1.9.79), one-click | 3 | 1.27 (1.26 to 1.42) | 1.90 (1.87 to 2.01) | 0.30 (0.00 to 0.80) | 13 of 635 | 3802 | 0/0/0 | 1 (0 to 3) | 0.02 (0.02 to 0.04) |
| customized (1.9.79), zip | 3 | 1.31 (1.21 to 1.55) | 0.20 (0.20 to 0.20) | 0.00 (0.00 to 0.00) | 12 of 619 | 3709 | 0/0/0 | 1 (0 to 1) | 0.00 (0.00 to 0.02) |
| customized (1.9.79), one-click | 3 | 1.31 (1.29 to 1.44) | 1.95 (1.93 to 1.98) | 0.65 (0.65 to 0.75) | 7 of 632 | 3788 | 0/0/0 | 2 (0 to 3) | 0.02 (0.00 to 0.02) |

1,000,000 clicks (about 9 million rows):

| From, path | Runs | Upgrade page, s | Files, s | Longest run of refused clicks, s | Sales not taken | Accepted events | Of them lost/twice/changed | Row-lock waits | Waited for a table's lock, s (sampled) |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| free-1.9.55 (1.9.55), zip | 3 | 9.58 (9.50 to 10.28) | 0.00 (0.00 to 0.00) | 9.35 (9.35 to 9.75) | 24 of 604 | 3603 | 0/0/0 | 1 (0 to 1) | 0.02 (0.00 to 0.02) |
| latest (1.9.79), zip | 3 | 5.54 (5.53 to 5.95) | 0.20 (0.19 to 0.20) | 0.00 (0.00 to 0.00) | 8 of 671 | 4023 | 0/0/0 | 3 (1 to 4) | 0.02 (0.00 to 0.06) |

- **From 1.9.55 and 1.9.56 no click is taken between the new files and the
  middle of the upgrade.** The new click path reads columns the old schema does
  not have, so every click and sale in that window is answered 500. Here the
  window was 5 s by design plus up to half of the upgrade; on a real install it
  lasts as long as it takes someone to open the upgrade page.
- **From 1.9.77 and 1.9.79 clicks go on**, before and during the upgrade. Some
  are refused while the files change: with the 1-click page 107 of 358 clicks
  and 31 of 66 sales sent in those two seconds, with the ZIP no click and 36 of
  181 sales in the seconds after it, when PHP still runs old files beside new
  ones. In one run four of those sales were recorded although they were answered
  500.
- **One accepted click was lost**, in one of the nine 1-click runs (1,277
  accepted events, from 1.9.77): 1.9.77 redirects the visitor first and stores
  the click after, and its own updater was rewriting the location database at
  that moment. 1.9.80 places nobody and goes on when that file cannot be read.
- **One upgrade from 1.9.55 took 19.5 s**; the other eight at that size took 2.0
  to 2.7 s. While it ran, clicks waited for `202_users_pref` and took 0.8 s at
  the median. It did not come back in six more runs and is not explained.
- Clicks take longer after the upgrade than before it: 41 ms against 28 ms
  from 1.9.77, 43 against 33 from 1.9.79 (100,000 clicks, the middle run's
  median).

### What the numbers do not say

- They are one machine's, over loopback, on PHP's built-in server. Use them to
  compare one commit with another on the same machine, not to promise a time.
  PHP-FPM keeps its workers and its opcode cache in another way, so the seconds
  of old files beside new ones will differ there.
- The rows are made up. An install with other proportions (many more
  conversions, keywords or visitors a click) spends its time elsewhere, and a
  database larger than its server's memory is not measured here at all.
- At 20 clicks a second no table's lock was waited for long, the 19.5 s run
  apart. A busier install, or one report holding a table open, will make both
  wait longer.
- "Accepted and kept" covers the redirect `dl.php` and the postback `gpb.php`.
  The landing-page scripts, pixels and the redirector are not driven.
- 1.9.55's `gpb.php` writes neither the amount nor the transaction id to
  `202_conversion_logs`; the click holds the amount, and 1.9.80 keeps both as
  they are. A run counts such sales as `log_amount_differs`, not as changed.
