# The host agent and its protocol

`p202-agent` looks after Prosper202 installs on somebody's server for a control
plane the server was paired with: a host who offers Prosper202 to customers, for
one. **No hosted control plane speaks to it yet.** `internal/fakeplane` is the
other side in the tests, and `internal/protocol/testdata/agent-vectors.json` has
requests and jobs signed on each side, which both sides' tests are held to.

## What it can do

A job is about one **deployment**, an install the control plane gave an id
(`dep_` and 32 hex digits), and is one of seven operations:

| Operation | Parameters | What the agent does |
|-----------|------------|---------------------|
| `provision` | `tenant_id`, `tracking_domain`, `plan_code`, `cpanel_username`, `previous_deployment_id`, `migrate_data`, `folder`, `contact_email`, `release` {`version`, `sha256`} | makes the install and answers with its owner's link: [below](#provision) |
| `verify` | `tracking_domain`, `require_data_migrated` | `p202-install preflight`, then `verify --recording`, which records a click and a sale, reads them back, removes them, and waits up to 3 minutes for the cron job |
| `invite` | none | `owned: true`, or a new owner's link, which ends the one before |
| `suspend` | `keep_redirects` | `true`: `p202-install pause`, which closes the pages and the API while links and postbacks go on. `false`: takes the crontab line out and shuts the site's directory (root's, 0700), which stops all of it |
| `resume` | none | undoes either |
| `upgrade` | `release` {`version`, `sha256`}, `backup_taken: true` | `p202-install upgrade`, for an install that has its owner |
| `terminate` | `reason`, `retain_data_days` | stops the install as `suspend` does with `false`, and deletes what `provision` made when the days are over, or at once for 0 |

There is no eighth, and no way to send a command, a path, an address to fetch, a
cPanel package or an environment. Every parameter is in every job; one that does
not apply is `null`. `backup_taken` is the control plane's word that a backup
was made: the agent does not make or check one. `sha256` is the release zip's,
as GitHub publishes it. Releases carry no signature yet, so none is checked.

`plan_code` and `previous_deployment_id` are taken and change nothing.
**`migrate_data: true` is refused:** the agent moves no data between servers.

`verify` looks from inside the server. It does not show that the domain's DNS,
certificate or web server work from outside.

### provision

The server was paired either for **one site** or for **cPanel accounts**.

- **One site** (`--site=main=/srv/prosper202`): the install goes into the
  directory the operator named, which must be empty or not there, with a
  database and a user of its own. The operator prepares the domain's web server
  and certificate. The control plane never learns or sends the directory, and
  `cpanel_username` and `folder` are refused. A job that fails keeps what it
  made, and the next try goes on from it.
- **cPanel accounts** (`--whm`): see [cPanel servers](#cpanel-servers).

The same job again changes nothing that is there, does not upgrade, and answers
with a new link while there is no owner. The same deployment with another
tenant, domain, account or folder is refused, and so is a domain that has
another install here, or one that ended and whose data is still kept.

| `evidence` | |
|-------|---|
| `clickserver_version` | the version that is there now |
| `url` | the install's address, `https://<domain>` or `https://<domain>/<folder>` |
| `cpanel_username` | on a cPanel server |
| `owned` | whether somebody has made the first account |
| `claim_url` | while nobody has: the link to do so, once, for 72 hours |

**Whoever has `claim_url` owns the install**, so give it to the customer alone and do
not log it. The agent's own logs do not have it.

### Ending an install

`terminate` for a deployment this server does not have succeeds: there is
nothing to stop. The date the data goes is kept on the server, and the agent
deletes it itself within the hour: the site's directory, the database and its
user. On a cPanel server that is the account **with everything in it**, if
`provision` made it, its main domain is still the same and it has no other
domain; otherwise the rest of the customer's account stays. If another directory is where the site was, nothing
is deleted, and the log says so. **A server whose pairing was ended deletes
nothing**: its operator does.

### Licences

Every hour, and after a `verify` or `resume`, the agent asks for the licence of
each of its installs (`GET /agent/v1/entitlements`) and for what a licence is
checked against (`GET /entitlements/v1/documents`), and gives an install one it
does not have yet with `p202-install licence --url=<its address>`. An install
takes it once it has an owner, and checks it as it would one its owner had put
in; until then the agent offers it again. A licence names a tracking domain, so
an install whose owner has saved none is given the deployment's; one its owner
saved stays. A licence is good for 40 days at most, and the control plane makes
the next one well before that.

## cPanel servers

`p202-agent pair --server=<origin> --whm [--whm-package=<plan>]` lets the
control plane make cPanel accounts on the server, of that plan or WHM's
default. The operator chooses the plan; a job cannot name one.

| Parameter | |
|-----------|---|
| `tracking_domain` | the account's domain |
| `cpanel_username` | the account's, `[a-z][a-z0-9]{0,15}`; cPanel may refuse more. `null`: `p` and the first seven digits of the deployment's id |
| `contact_email` | the customer's, which cPanel keeps as the account's contact. `null`: none |
| `folder` | where under the domain, `[a-z0-9-]`, 1 to 63 characters; it must not exist yet. `null`: `p202` |

The helper runs the server's own `whmapi1` and `uapi` as root, which need no API
token. An account with both the username and the domain is used; one with only
one of them is another customer's, and the job is refused. A new account's
password is made by cPanel and shown to nobody: the customer gets into
cPanel by a password reset to `contact_email`, where the host allows one, or through the
host. Its domain is set to the oldest PHP
from 8.3 up that the server has; another account's PHP is not changed. The
database's password goes to `uapi` on its stdin and to the installer in its
environment, never in an argument. The release is unpacked and installed as the
account, not as root.

A job that fails takes back what it made and its error ends with "Nothing was
left behind", or names what is left. When a program stopped without an answer,
everything is kept, and the next try goes on from it.

An account that is suspended or gone, or another one of the same name, is never
touched. Whoever may change the account's files can undo `keep_redirects: true`
there; `false` they cannot.

### What the pages in cPanel ask

`p202-agent panel`, as root, is what `build/cpanel/install.sh --agent` puts
behind a page in cPanel and one in WHM. It installs nothing: it asks the control
plane, whose signed job then comes the usual way.

| Command | Request |
|---------|---------|
| `panel` | `GET /agent/v1/panel`: every account's installs, without links |
| `panel --account=NAME` | `GET /agent/v1/panel?cpanel_username=NAME`, with the owner's link |
| `panel --account=NAME --action=install --domain=NAME [--folder=NAME]` | `POST /agent/v1/panel` with `cpanel_username`, `action`, `tracking_domain` and `folder` |
| `panel --account=NAME --action=retry\|link --deployment=ID` | the same with `deployment_id`: the step that failed once more, or a new owner's link |

It prints one line of JSON in ASCII, the control plane's answer, and ends with 0
also when that is a refusal: `{"error": {"code", "message"}}`, with words an
account may read. Three of the codes are the agent's own: `not_set_up` (not
paired for cPanel accounts, revoked or disabled), `unavailable` (no answer; why
is on stderr) and `too_often` (over 20 requests of one account in a minute).
Whoever starts it says which account asks, so it has to know that from cPanel.

## Two processes

- **The agent** runs as `p202-agent`, a user with no privilege. It holds the
  host's key, asks for jobs, checks them, fetches the release's zip and starts
  the helper.
- **The helper** is the same binary, started by the one sudo rule in
  `packaging/p202-agent.sudoers`, with no argument. On its stdin it takes the
  job **as the control plane signed it**, then the zip. It checks everything
  again from root's files in `/etc/p202-agent`, so an attacker who has the
  agent's user can only pass on jobs the control plane signed for this host,
  once each, before they expire.

As root the helper unpacks a release whose SHA-256 matches, gives it to the
site's user, makes the site's database and user, and runs cPanel's two commands. Everything in the site's
own directory runs as the site's user, who could have changed it. It starts
programs by full path with a fixed argument list and environment, never a
shell. Both keep an audit log (`p202-agent audit` checks that no line was
changed); the helper's belongs to root.

One job runs at a time. In a job's place the helper also takes the word `due`,
to delete what ended installs kept until now, and `licence` with a licence the
control plane signed.

What it knows of each install is in `/var/lib/p202-agent-helper/installs`, root's.

The agent listens on nothing. `static_test.go` holds that, and that programs
are started in two places only.

## Pairing

1. The control plane makes a code, `p202pair_` and 43 characters, good once and
   for a short time, and shows it with its signing key's fingerprint.
2. The operator runs `p202-agent pair --server=<origin> --site=main=<directory>`,
   or `--whm`, and types the code, which is on no command line.
3. The agent makes an Ed25519 key, which never leaves the server, and sends
   `POST /agent/v1/enroll` `{pairing_code, public_key, agent_version}`, signed
   with that key and with no `P202-Host-Id`. The answer is `{host_id, signing_key,
   poll_seconds}`, `signing_key` being `{"kid","alg":"EdDSA","crv":"Ed25519","x"}`.
   The same key with the same code gets the same answer, for one that was lost;
   anybody else gets `410 pairing_not_open`.
4. TLS vouches for the signing key. `--key-fingerprint` (SHA-256 of the key's 32
   bytes, in hex) vouches for it apart from TLS: if it is not that, the agent ends
   the pairing it just made. Without the option, it shows the fingerprint.

The signing key is then kept in root's `trust.json`, and every job and licence is
checked with it. A control plane that changes its key needs its hosts paired
again; an install made before is found again by its deployment's id. The pairing
is also bound to `/etc/machine-id`, so a copied disk does not act as the first
server. That stops an accident, not somebody who copies the id too.

## Requests

Every request but the documents' is signed:

    P202-Host-Id, P202-Timestamp (within 300 s), P202-Nonce (used once),
    P202-Signature = base64url(Ed25519(
      "p202-agent-v1" LF host id LF timestamp LF nonce LF METHOD LF path?query LF hex(sha256(body))))

| Request | Body | Answer |
|---------|------|--------|
| `POST /agent/v1/jobs/lease` | `{max, agent_version}` | `{jobs: [{job_id, lease_id, lease_expires_at, envelope}]}` |
| `POST /agent/v1/jobs/{job_id}/result` | `{lease_id, status: "succeeded", evidence}`, or `{lease_id, status: "failed", error, retryable}` | 200 |
| `GET /agent/v1/entitlements` | | `{entitlements: [{deployment_id, token, expires_at}]}` |
| `GET /entitlements/v1/documents` | | `{key_document, revocations}`, or 404 while there are none |
| `POST /agent/v1/keys/rotate` | `{public_key, proof}` | 200, also when the key is this one already |
| `POST /agent/v1/revoke` | `{}` | 200 |

`proof` is the new key's signature over
`"p202-agent-rotate-v1" LF host id LF old key LF new key`. A refusal is
`{"error":{"code","message"}}`; `401 host_revoked` ends the agent. Redirects are
not followed.

`evidence` is there for `provision`, `invite`, `upgrade` (`clickserver_version`) and
`verify` (`clickserver_version`, `preflight: "passed"`, `synthetic_click_id`,
`synthetic_conversion_id`, `conversion_persisted: true`, `workers_healthy: true`), and
not for the others. `upgrade` and `verify` add what the install says, as counts and
without names: `core_files_changed` (files of the application that are not the
release's; for an upgrade, just before it), `extensions_enabled` and
`extensions_failing`. An install before 1.9.80 says none of them, and none is
sent. `error` is one line of at most 500 characters.

A result that was not delivered is kept and sent again, and so is one refused
with `409 state_changed`. One refused otherwise (`job_cancelled`, `lease_not_held`)
is dropped, and the agent's log says so.

## Jobs

`envelope` is a compact JWS, header `typ` `p202-job+jws`, with exactly these
claims: `iss` (the origin that was paired), `aud` (the host id), `jti` (the job
id), `lease_id`, `attempt`, `deployment_id`, `operation`, `parameters`, `iat`, `exp`
(at most 12 hours apart). An unknown, missing or repeated key anywhere refuses it.

A job whose lease ran out is handed out again with the next `attempt`. The helper
keeps the last attempt of each `jti` until it has expired, and refuses that one or
an earlier one a second time.

`retryable: true` means that the same job may be tried again as it is.

## Stopping it

| Command | What it does |
|---------|--------------|
| `p202-agent disable` / `enable` | No job is taken, and the helper refuses any; nothing that is due is deleted |
| `p202-agent rotate` | A new host key; run it again if the answer was lost |
| `p202-agent revoke` | Tells the control plane, and removes the key and the trust either way |

None of them touches a site, its database or its crontab: tracking goes on.
A control plane that cannot be reached changes nothing on the server either.

## Installing it

No release carries the agent yet. From a checkout, with Go 1.27.5:

```bash
cd agent && CGO_ENABLED=0 go build -trimpath -ldflags "-X main.version=1.9.80" -o p202-agent .
sudo useradd --system --home-dir /var/lib/p202-agent --shell /usr/sbin/nologin p202-agent
sudo install -m 0755 p202-agent /usr/local/bin/
sudo install -D -m 0644 ../bin/p202-bootstrap /usr/local/lib/p202-agent/p202-bootstrap
sudo install -m 0440 packaging/p202-agent.sudoers /etc/sudoers.d/p202-agent
sudo install -m 0644 packaging/p202-agent.service /etc/systemd/system/
```

Then pair, and `sudo systemctl enable --now p202-agent`. It needs Linux, sudo,
MySQL or MariaDB on the same server with root signing in by socket, and a parent
directory for the site that only root may change.

On a cPanel server also `sudo install -D -m 0644 packaging/p202-agent-whm.conf
/etc/systemd/system/p202-agent.service.d/whm.conf`: the service hides `/home`,
where the accounts are, without it. MySQL is then cPanel's to look after, and
the last two of those needs fall away.

`go test ./...` runs it against the fake. `real_test.go` runs the whole of it,
as root, on a machine to throw away; `tests/live/whm-provision.sh` does so for
a cPanel server, with stand-ins for cPanel's commands. It has not run on a real
one yet.
