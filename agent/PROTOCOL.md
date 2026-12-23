# The host agent and its protocol

`p202-agent` looks after a Prosper202 on somebody's server for a control plane
the server was paired with. **No hosted control plane speaks this protocol
yet.** The other side exists only as `internal/fakeplane`, for the tests.

## What it can do

| Operation | Parameters | What runs |
|-----------|------------|-----------|
| `preflight` | `site` | the site's `bin/p202-install preflight` |
| `release` | `site`, `version`, `sha256` | `p202-bootstrap`, into the site's empty directory |
| `database` | `site` | a database and a user for it alone, then `p202-install install` |
| `cron` | `site` | `p202-install cron` |
| `verify` | `site` | `p202-install verify` |
| `upgrade` | `site`, `version`, `sha256`, `backup_taken: true` | `p202-install upgrade` |

There is no seventh, and no way to send a command, a path, an address, a
package or an environment. `site` is a name the server's operator gave a
directory when pairing; the control plane never learns or sends the directory.
`backup_taken` is the control plane's word that a backup was made: the agent
does not make or check one. `sha256` is the release zip's, as GitHub publishes
it. Releases carry no signature yet, so none is checked.

Answers leave out the owner's claim link and every message's detail. The owner
gets a link with `php bin/p202-install invite` on the server. A `database` job
run again on a site with no owner ends an earlier link.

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
site's user, and makes the site's database and user. Everything in the site's
own directory runs as the site's user, who could have changed it. It starts
programs by full path with a fixed argument list and environment, never a
shell. Both keep an audit log (`p202-agent audit` checks that no line was
changed); the helper's belongs to root.

The agent listens on nothing. `static_test.go` holds that, and that programs
are started in two places only.

## Pairing

1. The control plane makes a code: `p202pair.` and a compact JWS, header
   `{"alg":"EdDSA","kid":…,"typ":"p202-pair+jws"}`, claims `iss` (the control
   plane's origin), `aud` `"p202-agent"`, `jti`, `iat`, `exp`, at most 15
   minutes apart.
2. The operator runs `p202-agent pair --server=<origin> --site=main=<directory>`
   and types the code, which is on no command line.
3. The agent reads `GET <origin>/.well-known/p202-agent-keys.json`,
   `{"keys":[{"kid","alg":"EdDSA","crv":"Ed25519","x"}]}`. TLS vouches for it;
   `--key-fingerprint` (SHA-256 of the key's 32 bytes) vouches for it apart
   from TLS. It checks the code's signature, server and times with those keys.
4. It makes an Ed25519 key, which never leaves the server, and sends
   `POST /agent/v1/enroll` `{pairing_code, public_key, agent_version}`, signed
   with that key. The answer is `{host_id, poll_seconds}`. A code is good once:
   `410 pairing_not_open` after that.

The signing keys are then kept in root's `trust.json`. A control plane that
changes its key needs its hosts paired again. The pairing is also bound to
`/etc/machine-id`, so a copied disk does not act as the first server. That stops
an accident, not somebody who copies the id too.

## Requests

Every request is signed:

    P202-Host-Id, P202-Timestamp (within 300 s), P202-Nonce (used once),
    P202-Signature = base64url(Ed25519(
      "p202-agent-v1" LF host id LF timestamp LF nonce LF METHOD LF path?query LF hex(sha256(body))))

| Request | Body | Answer |
|---------|------|--------|
| `POST /agent/v1/jobs/lease` | `{max, agent_version}` | `{jobs: [{job_id, lease_id, envelope}]}` |
| `POST /agent/v1/jobs/{job_id}/result` | `{lease_id, status, evidence, error, retryable}` | 200 |
| `POST /agent/v1/keys/rotate` | `{public_key, proof}` | 200, also when the key is this one already |
| `POST /agent/v1/revoke` | `{}` | 200 |

`proof` is the new key's signature over
`"p202-agent-rotate-v1" LF host id LF old key LF new key`. A refusal is
`{"error":{"code","message"}}`; `401 host_revoked` ends the agent. Redirects are
not followed. A result that was not delivered is kept and sent again.

## Jobs

`envelope` is a compact JWS, header `typ` `p202-job+jws`, with exactly these
claims: `iss`, `aud` (the host id), `jti` (the job id), `lease_id`, `iat`, `exp`
(at most an hour apart), `operation`, `parameters`. An unknown or repeated key
anywhere refuses it. The helper keeps each `jti` until the job has expired, and
refuses it a second time.

A job with `retryable: false` that says what was done "is not known" is followed
by a `verify` job, never the same job again.

## Stopping it

| Command | What it does |
|---------|--------------|
| `p202-agent disable` / `enable` | No job is taken, and the helper refuses any |
| `p202-agent rotate` | A new host key; run it again if the answer was lost |
| `p202-agent revoke` | Tells the control plane, and removes the key and the trust either way |

None of them touches the site, its database or its crontab: tracking goes on.
A control plane that cannot be reached changes nothing on the server either.

## Installing it

No release carries the agent yet. From a checkout, with Go 1.27.5:

```bash
cd agent && CGO_ENABLED=0 go build -trimpath -ldflags "-X main.version=1.9.83" -o p202-agent .
sudo useradd --system --home-dir /var/lib/p202-agent --shell /usr/sbin/nologin p202-agent
sudo install -m 0755 p202-agent /usr/local/bin/
sudo install -D -m 0644 ../bin/p202-bootstrap /usr/local/lib/p202-agent/p202-bootstrap
sudo install -m 0440 packaging/p202-agent.sudoers /etc/sudoers.d/p202-agent
sudo install -m 0644 packaging/p202-agent.service /etc/systemd/system/
```

Then pair, and `sudo systemctl enable --now p202-agent`. It needs Linux, sudo,
MySQL or MariaDB on the same server with root signing in by socket, and a parent
directory for the site that only root may change.

`go test ./...` runs it against the fake. `real_test.go` runs the whole of it,
as root, on a machine to throw away.
