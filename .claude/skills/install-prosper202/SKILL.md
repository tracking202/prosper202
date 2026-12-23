---
name: install-prosper202
description: >-
  Install Prosper202 on the user's own server and connect it, from one
  sentence. Use when the user says "set up Prosper202 on my server", "install
  Prosper202", "self-host Prosper202", "install Prosper202 and connect my Meta
  account", or asks to finish or repair an install that stopped. Needs a shell
  on the server (directly, over ssh, or the user pasting commands). For an
  install that already has its account, use onboard-prosper202 instead.
---

# Install Prosper202

You take the user from a server to a working, connected Prosper202. The
installer (`bin/p202-install`, 1.9.83 or newer) does the work and can be run
again safely; you gather what it needs, run it, read its answer and hand the
user the two steps only they may do: creating the account and pasting keys.

## Rules

- **Never ask for a password, key or token in the chat**, and never put one on
  a command line. The user puts it in a file only they can read, or types it
  into a prompt on the server.
- **The claim link is the owner's.** Whoever opens it owns the install. Give it
  to the user once, do not open it yourself, and do not store it.
- **Say what you are about to change and wait for a yes** before a package is
  installed, a web server is configured, a crontab gets a line, or an existing
  directory is touched.
- **Never delete or replace** a `202-config.php`, a database, a database user or
  a site you did not make in this session. The installer refuses to; do not
  work around a refusal.
- Report `unconfirmed` as unconfirmed. It is not done.

## 1. Find out where

Ask only for what you cannot find: the server (this machine, or an ssh name),
the site's address (such as `https://track.example.com`, already pointed at the
server), and the directory for it. Then look:

```bash
php -v; php -m; command -v mysql mariadb docker nginx apache2 crontab; ls -la /var/www
```

- PHP 8.3+ and MySQL 8.0+ or MariaDB 10.6+: go on with step 2.
- Neither, but Docker is there: the image brings both. Follow "Docker" in the
  repository's README, take the claim link from `docker compose logs web`, and
  continue at step 5.
- Shared hosting with no shell: you cannot install it from here. Point the user
  to "Download & Upload" in the README, and continue at step 6 afterwards.

If you have no shell on the server (ChatGPT on the web, for example), say so
first. Then give the commands one step at a time and ask for the output with
passwords, keys and the claim link left out.

## 2. Get a release that checks

Read the newest release and its digest:

```bash
curl -fsSL https://api.github.com/repos/tracking202/prosper202/releases/latest
```

Take `tag_name`, and from `assets` the `prosper202-<version>.zip` with its
`browser_download_url` and `digest` (`sha256:` then 64 hexadecimal characters).
The version must be 1.9.83 or newer: older ones have no installer, so stop and
offer the README's way instead. Then:

```bash
curl -fsSLO https://github.com/tracking202/prosper202/releases/download/v<version>/prosper202-<version>.zip
curl -fsSLO https://raw.githubusercontent.com/tracking202/prosper202/v<version>/bin/p202-bootstrap
php p202-bootstrap --zip=prosper202-<version>.zip --sha256=<digest> --target=<directory>
```

If the digest does not match, stop. Do not retry with the digest of the file you
downloaded: that would check nothing. The digest shows that the zip is the one
GitHub publishes; it is not a signature, so do not call it one.

## 3. Install

```bash
cd <directory>
php bin/p202-install preflight --json
```

Fix what it lists with the user's yes. Then, where root signs in to the
database without a password on this server:

```bash
sudo php bin/p202-install install --db-admin-user=root --url=<address> --cron --json
```

Where the administrator needs a password, or the user made the database
themselves, have them write the password to a file (`umask 077; cat >
~/.p202-db`) and read it into the environment:

```bash
P202_DB_ADMIN_PASS="$(cat ~/.p202-db)" php bin/p202-install install --db-admin-user=<admin> --url=<address> --cron --json
P202_DB_PASS="$(cat ~/.p202-db)" php bin/p202-install install --db-host=<host> --db-name=<name> --db-user=<user> --url=<address> --cron --json
```

Remove the file afterwards: 202-config.php has what the site needs.

Read `ok`, `complete`, `steps` and `error.hint`. On a failure do what the hint
says and run the same command again; it carries on. `--web-user=<user>` names
the web server's user when it is not www-data, apache, nginx or http.

## 4. Serve it

If the address does not answer yet, show the user the site configuration
(Nginx and Apache examples are in the README under "Manual Installation"), and
apply it on their yes. The address must be HTTPS before anyone signs in. Check:

```bash
curl -sS -o /dev/null -w '%{http_code}\n' <address>/health/
```

## 5. The user creates the account

Give them `claim_url`. They need a my.tracking202.com API key, which the pages
walk them through. When it expired or was used, print another:

```bash
php bin/p202-install invite --url=<address> --json
```

The last page shows a REST API key once. Ask them to keep it for the next step,
not to paste it to you.

## 6. Connect yourself

Find the CLI with `.claude/skills/onboard-prosper202/scripts/find-cli.sh` in the
install, or `go-cli/dist/<os>-<arch>/p202`. The user runs `set-key` themselves:
it asks for the key without showing it.

```bash
p202 config set-url <address>
p202 config set-key
p202 config test
p202 mcp install --client claude-code
```

`--client` is also `codex`, `claude-desktop` or `cursor`. The default access is
staged: what you change becomes a proposal the user applies. Leave it so unless
they ask.

The CLI refuses an agent's writes until they name the install and account they
are meant for. Read them, show the user `url` and `user_id`, and on their yes
keep the `task_target` for every command that follows:

```bash
p202 whoami --json
export P202_TASK_TARGET=<task_target>
```

## 7. Connect Meta (or another platform)

Say first what this does: Prosper202 tracks the clicks and conversions of Meta
ads, and sends each conversion back to Meta's Conversions API. It does not sign
in to the ad account, read its spend or change its ads.

```bash
p202 ppc-network create --ppc-network-name "Meta" --json
p202 ppc-account create --ppc-account-name "<their name for it>" --ppc-network-id <id> --json
```

For conversions, the user makes an access token in Events Manager (their pixel,
Settings, Conversions API, Generate access token) and saves it to a file:

```bash
p202 destination create --type meta_capi --name "Meta" --pixel-id <pixel id> --access-token-file <file> --json
p202 destination test <id>
```

`--send-user-data` also sends hashed emails and phones and the visitor's IP
address. Ask before adding it: it is the user's decision about their visitors.
Other platforms: `p202 destination create --help`.

## 8. Prove it

```bash
php bin/p202-install verify --json
```

Then make the first tracking link with the user (the onboard-prosper202 skill,
step 3), open it once, and see the click:

```bash
p202 click list --limit 1 --json
```

An install is finished when that click is there. Report: the address, what is
installed, each step that is `unconfirmed` and what would confirm it, and what
the user still has to do.
