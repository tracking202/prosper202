# Installing from a terminal, a script or an agent

`bin/p202-install` installs Prosper202 without a browser, up to one last step
that is a person's: creating the first account, with a link only the person
who installed it has. The setup wizard, `install.sh` and the Docker image run
the same code (`202-config/Install/`), so the result is the same however you
start.

You need PHP 8.3 or newer with mysqli, curl, mbstring, openssl and xml, a
MySQL 8.0+ or MariaDB 10.6+ server, and a web server pointed at the directory.

## 1. Get a checked release

Copy the zip and its SHA-256 from the
[Releases page](https://github.com/tracking202/prosper202/releases) (GitHub
shows the digest beside each file), then:

```bash
php p202-bootstrap --zip=prosper202-<version>.zip --sha256=<digest> --target=/var/www/track
```

`p202-bootstrap` is one file, [`bin/p202-bootstrap`](../bin/p202-bootstrap). It
unpacks nothing until the digest matches, refuses a zip with a path that leaves
the directory, and refuses a directory that is not empty. The setup wizard stays
closed on a copy it unpacked, so that no visitor sets the site up before you do;
delete `202-config/terminal-install` to use the wizard after all.

The digest proves that the zip is the one GitHub publishes and arrived whole.
It is not a signature. Releases are to be signed with an Ed25519 key, but no
release key is set yet; when one is, `--signature-file` checks it, and until
then that option refuses everything.

## 2. Install

Let the installer make a database and a user for it, with an administrator's
sign-in used once and not kept:

```bash
cd /var/www/track
sudo php bin/p202-install install --db-admin-user=root --url=https://track.example.com --cron
```

Where the administrator needs a password, put it in `P202_DB_ADMIN_PASS`. Or
name a database and user you made yourself:

```bash
P202_DB_PASS='…' php bin/p202-install install --db-host=localhost --db-name=track --db-user=track \
    --url=https://track.example.com --cron
```

Passwords are read from the environment only. An option would show them to
every user of the server in `ps`.

What it does, in order:

| Step | What | When it is there already |
|------|------|--------------------------|
| `preflight` | PHP, its extensions, `vendor/` | |
| `config` | Writes `202-config.php`, mode 0640, owned by the web server's user | Left exactly as it is |
| `database` | Makes the database, and a user that may act on it alone | Kept; a user with another password is never taken over |
| `schema` | Makes the tables | Kept |
| `invitation` | Prints the link that creates the first account | Replaced by a new one |
| `cron` | Adds one crontab line for the web server's user | Kept; every other line stays |
| `cron-run` | Waits, up to 90 seconds, until the line has been seen to run | |

It is safe to run again. A run that stopped is finished by the next one, and an
install that has its account is left alone. It never overwrites a
`202-config.php`, and it refuses a database that already holds another install.

`--web-user` names the web server's user when it is not www-data, apache,
nginx or http. `--cron-wait=0` skips the wait, and the answer then says
`unconfirmed`.

## 3. Create the first account

Open the printed link. It works once, for 72 hours (`--invite-hours`). The code
follows a `#`, which browsers do not send, so it is in no access log. For a new
one, run `php bin/p202-install invite --url=https://track.example.com`.

Until the account exists, nobody without the link can create it or see the
database settings: `202-config/install.php` and `202-config/setup-config.php`
send everyone else to `202-config/claim.php`. That page also takes the
database password from `202-config.php`, which only someone who can read the
server's files has.

A copy uploaded with **no** `202-config.php` opens the setup wizard, and the
database settings typed there decide who owns the install:

- **The database is on this server and has a password** (the usual case on
  shared hosting): typing the right one is the proof, and nothing more is asked.
  A wrong one is answered after a second, one at a time.
- **The database is on another server, or takes no password:** the wizard asks
  for a set-up code before it connects to anything. The code is in
  `202-set-up-code.php`, which the wizard makes beside `202-config-sample.php`;
  read it with your host's file manager or over FTP. The file shows nothing in a
  browser and is deleted once `202-config.php` is written.

"This server" is `localhost`, a `127.…` address or `::1`; any other name is asked
for the code. On shared hosting the other customers of the same server have
databases on it too, and one of them could finish a set-up you left open, so run
the wizard as soon as you upload.

## 4. Check it

```bash
php bin/p202-install verify
```

It reports whether `202-config.php` is private, whether the database user is
limited to its database, whether the tables and the account are there, whether
code and database are one version, whether the application's files are as they
were released, and whether the cron job runs.

With `--recording` it also records a click and a sale as a visitor's would be,
reads them back, and removes them: nothing of them is left in your reports.

## If you host installs for others

These are for a host's own scripts; `agent/PROTOCOL.md` has the program that uses them.

| Command | What it does |
|---------|--------------|
| `pause` | Closes the pages and the API and says so to whoever opens them. Links, postbacks and the cron job go on |
| `resume` | Opens them again |
| `cron --remove` | Takes out the crontab line `cron` added, and no other |
| `install --tenant-id=ten_… --deployment-id=dep_…` | Writes the two ids a tenant's licence is made for into `202-config.php` |
| `licence --url=https://…` | Reads a licence on stdin and puts it in, once the install has its owner; before that the answer is `unconfirmed`. A licence is made out to the tracking domain: with `--url`, an owner who has saved none gets that one |

Whoever may change the install's files can undo `pause`.

## Upgrading from a zip

```bash
php bin/p202-install upgrade --zip=/path/prosper202-<version>.zip --sha256=<digest> --backup-taken
```

Back up the database and the directory first; `--backup-taken` says that you
did. The files are put in place as the in-app upgrade does, `202-config.php`
stays, and the database step follows. If that step stops, `php
bin/p202-install upgrade-database` carries on from there.

An upgrade replaces files you changed, and names them. It also checks your
extensions against the new version: one that does not fit is quarantined, with
the reason under My Account › Extensions, and never holds up the upgrade.

To see what was changed before you upgrade, run `verify`, or for every file:

```bash
sha256sum -c --quiet 202-config/release-files.sha256
```

Your web server's `.htaccess` files, `robots.txt`, the GeoIP database and what
is there only to read (`documentation/`, `sdk/`) are yours to change and are
not counted. A checkout of the repository has no such list and is not checked.

## Have your agent do it

The `install-prosper202` skill takes an agent from "set up Prosper202 on my
server and connect my Meta account" to a tracked first click. It leaves you two
things: creating the account, and typing in keys, which it never asks for in
the chat. Get its folder from the repository:

```bash
git clone --depth 1 https://github.com/tracking202/prosper202 prosper202-src
```

| App | Put the folder where |
|-----|----------------------|
| Claude Code | `mkdir -p ~/.claude/skills && cp -R prosper202-src/.claude/skills/install-prosper202 ~/.claude/skills/` |
| Codex, and the ChatGPT desktop app | `mkdir -p ~/.agents/skills && cp -R prosper202-src/.claude/skills/install-prosper202 ~/.agents/skills/` |
| ChatGPT Business, Enterprise, Healthcare or Edu | Plugins › Skills › Add › Upload from your computer, if your workspace allows it |
| ChatGPT on another plan | Paste `SKILL.md` into a new chat, then your request |

ChatGPT on the web has no shell on your server, so there it gives you each
command to run and reads what you paste back. Leave passwords, keys and the
claim link out of what you paste.

"Connect my Meta account" sets up tracking for your Meta ads and sends your
conversions to Meta's Conversions API. It does not sign in to the ad account,
read its spend or change its ads.

## On a hosting platform

`build/one-click/` in the repository has templates for Docker, DigitalOcean,
Hetzner, Render and Railway, and says what each was checked with. They are not
in the platforms' marketplaces yet.

## For programs: `--json`

With `--json`, stdout holds one line, whatever happens:

```json
{"ok": true, "complete": false, "steps": [{"step": "config", "status": "done", "detail": "…"}],
 "installed": false, "claim_url": "https://…", "claim_code": "p202own_…"}
```

- `status` is `done`, `already`, `skipped`, `unconfirmed` or `failed`.
- `verify` also answers `first_click_at`, the earliest click kept: null until the install tracks one.
- `verify` and `upgrade` answer `core_files_changed`, how many of the application's files were not as released (for
  `upgrade`, just before it). `upgrade` also answers `extensions_enabled` and `extensions_failing`. A count that is not
  known is not there.
- `complete` is false when something failed or is `unconfirmed`.
- A failure adds `error` with `step`, `message` and `hint`.
- `claim_url` and `claim_code` let whoever holds them create the owner's
  account. Hand them to the owner and do not log them.
- Exit status: 0 done, 1 failed, 2 wrong usage, 3 done with something
  unconfirmed.

This is the interface a hosting panel's plugin calls. The cPanel plugin below
makes the database through cPanel's own API and passes it in with `--db-name`,
`--db-user` and `P202_DB_PASS`, running as the account and not as root.

## On cPanel, for hosting companies

`build/cpanel/` in the repository adds Prosper202 to cPanel's Jupiter theme. As
root on the server:

```bash
sudo build/cpanel/install.sh --zip=prosper202-<version>.zip --sha256=<digest>
```

An account then finds Prosper202 under Software, picks a domain and a folder,
and gets the link that creates its own login. The plugin has been run against a
stand-in for cPanel's API, and **not yet on a real cPanel server**: try it on a
test server first. `build/cpanel/README.md` says what to check there, and how a
host with a partner account at Prosper202 lets its own agent do the installing
(`install.sh --agent`).
