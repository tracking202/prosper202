# Extensions

An extension adds something to Prosper202 without adding code to it. It is a
service its publisher runs on their own servers. Prosper202 gives it an API
key that holds only what you granted, sends it the events it asked for, and
shows its pages in fixed places, in a frame. Extensions are part of
Prosper202 itself, not of Pro, and a private one needs nobody's approval but
yours.

- **My Account › Extensions**: add, turn on, set up, upgrade and remove them.
- `p202 extension …`: the same from the command line ([Go CLI](../cli/10-go-cli.md#extensions)).
- [`/extensions`](../api/34-extensions.md): the same over the API.

Only an administrator whose role holds `access_to_api_integrations` can
change them. The people of the account who may see campaign data see their
pages.

## What an extension cannot do

- Run code in Prosper202. A manifest describes a service. There is no file to
  upload that this server would execute, and nothing of an extension's runs
  when a visitor is redirected.
- Touch Prosper202's tables. Its records live in its own service.
- Hold more than you granted, or more than you hold yourself. A permission is
  one API scope of one area, for the account it is installed on. These areas
  are never given: `users`, `system`, `sync`, `agent-guard`,
  `staged-changes` and `extensions`.
- See your session. Its pages get a token that is good for two minutes and
  opens nothing in Prosper202.

## Its life

| State | Its API key | Events | Its pages |
| --- | --- | --- | --- |
| Installed | none | none | not shown |
| Active | works | sent | shown |
| Quarantined | refused | not sent | not shown |

**Install** reads the manifest, checks it against this version and records
what you granted. Nothing is sent to the service yet. **Turn on** makes its
API key and its signing secret and shows both once: give them to the service.
**Turn off** deletes both, and turning it on again makes new ones.

**Upgrade** takes a newer version of the same extension. One that asks for
more permissions is refused until you grant them. If the manifest names a
`migrate_path`, its service is told first and the version changes only when
it answers.

**Roll back** returns to the version before, with the permissions that
version had. Going back does not by itself undo what a newer version did to
the service's records, so it is offered only when that version's manifest
says its migration can be reversed, and the service is told to reverse it.

**Uninstall** tells the service what its manifest promised about its own
records (`delete` or `retain`), then removes its key, signing secret,
settings and secrets here. A service that does not confirm stops the
uninstall, unless you say to go on (`force`): then what it did with its
records is between you and its publisher. The log of what was done to the
extension stays. Preview it first with `p202 extension uninstall <id> --dry-run`.

**Upgrading Prosper202** never waits for an extension. The first time an
extension is used after an upgrade, and at the latest when the cron job next
runs, its manifest is checked against the new version. One that does not fit
is quarantined, with the reason on its page. Its settings, key and signing
secret stay, so a version that fits puts it back to work with the same
credentials. The rest of Prosper202 goes on as before.

## Signed and unsigned

A manifest can be signed with its publisher's Ed25519 key. The signature
covers the file byte for byte.

- The first time, you are shown the key's fingerprint (`ed25519:…`). Compare
  it with the one the publisher gave you some other way, then trust it.
- Every later version must be signed with the same key. A publisher whose key
  changed has to be uninstalled and installed again.
- An unsigned extension can be installed when you say you know that nothing
  proves who wrote it. It is labelled Unsigned wherever it appears, and you
  are asked again at every upgrade.
- A signature that does not match is always refused.

```bash
p202 extension keygen --key-file publisher.key      # prints the fingerprint to give out
p202 extension sign manifest.json --key-file publisher.key   # writes manifest.json.sig
```

`install`, `upgrade` and `validate` read `manifest.json.sig` beside the
manifest. Keep `publisher.key` private: whoever has it can sign as you.

## Writing one

A working example, a count of conversions per campaign in about 200 lines of
Python, is in
[`documentation/examples/conversion-counter`](../examples/conversion-counter/service.py).

### The manifest

A JSON file of at most 64 KB. Its schema is
[`schemas/extension-manifest.v1.schema.json`](../../schemas/extension-manifest.v1.schema.json).
A field it does not know is refused, never ignored.

| Field | |
| --- | --- |
| `manifest_version` | `1` |
| `id` | A reverse-DNS name in lower case: `com.example.analytics` |
| `name`, `publisher`, `description` | Shown to whoever installs it |
| `version` | A semantic version: `1.4.0`, `2.0.0-beta.1` |
| `extension_api` | The extension API it was made for: `^1.0` is 1.0 and every later 1.x, `~1.0` and `1.0` are 1.0 alone. This version of Prosper202 offers 1.0 |
| `runtime.type` | `remote-service`, the only kind |
| `runtime.base_url` | Its https origin, on port 443 or 8443, with no path. It must resolve to a public address |
| `runtime.events_path`, `health_path`, `migrate_path`, `uninstall_path` | Paths on that origin. Each is optional, but `events` needs `events_path` |
| `requires.core_api` | `v3` |
| `requires.features` | Features it cannot work without, by their names in `GET /capabilities` |
| `permissions` | API scopes of one area: `reports:read`, `campaigns:stage`, `conversions:write`. Ask for `stage` where a person should approve each change |
| `events` | The events it wants, as `conversion.recorded.v1`. Each needs the permission that reads its records |
| `ui` | Its pages: `slot`, `title`, `path`, and optionally `version` and `height` (80 to 2000) |
| `settings` | Its settings: `name`, `title`, `kind` (`string`, `integer`, `boolean`, `choice`, `secret`), and optionally `required`, `default`, `choices` |
| `limits.requests_per_minute` | How often its key may call the API: 1 to 600, 60 when absent |
| `migrations.reversible` | Whether the service can undo this version's change to its records. `false` when absent |
| `data.on_uninstall`, `data.description` | `delete` or `retain`, and what it keeps |

Check one without installing it: `p202 extension validate manifest.json`.

### Calling the API

Send the API key as `Authorization: Bearer ext_…`. `GET /api/v3/extensions/self`
answers what was granted, the settings, and the values of its secrets; only
the extension's own key can read it. Settings are typed in Prosper202 and
checked against the manifest, and secrets are kept in the
[sealed store](integration-secrets.md).

### Events

Events are the ones outbound webhooks send ([LTV webhooks](../api/20-ltv.md)),
signed the [Standard Webhooks](https://www.standardwebhooks.com/) way with the
extension's signing secret. The type carries its version:
`conversion.recorded.v1`. The record is in `data`, except for
`conversion.recorded` and `engagement.recorded`, which hold it in
`data.payload`. An event may be sent more than once, so keep the
`webhook-id` of the ones you handled.

| Event | Permission |
| --- | --- |
| `conversion.recorded` | `conversions:read` |
| `customer.updated`, `revenue.recorded`, `subscription.changed`, `engagement.recorded` | `ltv:read` |
| `alert.conversions_stopped`, `alert.spend_without_conversions`, `alert.postback_refusals_spiked`, `alert.click_ids_missing`, `alert.link_down`, `alert.link_changed`, `alert.test` | `reports:read` |

Two more go to their own paths, signed the same way. Answer them with 2xx
within 10 seconds, only once the work is done, and expect that one may come
again:

- `extension.migrate.v1` to `migrate_path`: `direction` (`upgrade` or
  `downgrade`), `from_version`, `to_version`.
- `extension.uninstall.v1` to `uninstall_path`: `version`, `on_uninstall`.

`health_path` is asked every hour and by **Check health**; any 2xx is healthy. A
failing service is shown as failing and is not turned off.

### Sales of visitors who refused tracking

A sale whose visitor refused tracking is sent to you too, so that your totals
agree with Prosper202's. It says so: `data.payload.consent_withheld` is `true`,
and in `GET /conversions` its `consent_state` is `refused`.

**Such a sale must not leave your service.** Count it. Do not send it, or
anything in it (the click id, the transaction id, the IP address), to an ad
platform, a data broker or anyone else, and do not use it to recognise the
visitor. Read a `consent_withheld` that is missing or not `false` as `true`.

The event says what was known when the sale was recorded. A visitor who
refuses later is not announced to you. Prosper202 itself asks again before
each send to an ad platform, so where you can, let its
[destinations](destinations.md) do that sending.

Prosper202 cannot check what a service does with what it was sent. This is a
condition of using the extension API, and installing an extension means
trusting its publisher to keep it.

### Pages

| Slot | Where |
| --- | --- |
| `navigation.extensions` | A page of its own, with an item in the menu |
| `dashboard.widgets` | Home |
| `campaign.sidebar` | A campaign's edit page. Its context holds `campaign_id` |
| `reporting.tabs` | A report under Analyze |
| `customer.settings` | The extension's own page in My Account › Extensions |

Each is framed under a policy that allows that one origin, with
`sandbox="allow-scripts allow-forms allow-same-origin"`: your page can run
scripts and keep its own storage, and cannot move the page around it or open
windows.

**Serve your pages from a domain of your own.** A page on the same host as
the Prosper202 install, or on a subdomain of it, is not framed, because
browsers would send it that install's sign-in cookies.

The two pages talk with `postMessage`. Every message has `v: 1`. Check that a
message's `source` is `window.parent` and its `origin` is the install's, and
name that origin when you send one.

| From | Message | |
| --- | --- | --- |
| Prosper202 | `p202.hello` | Your page loaded |
| You | `p202.ready` | You are listening |
| Prosper202 | `p202.init` | `slot`, `slot_version`, `context`, `theme`, `token`, `expires_at` |
| You | `p202.token` | You need a new token; answered with `p202.token` |
| You | `p202.resize` | `height`, 80 to 2000 |
| Prosper202 | `p202.theme` | `light` or `dark`, when it changes |

The `token` is a JWT signed with HS256. The key is the base64-decoded part of
the signing secret after `whsec_`, the same as for events. Check, on your
server, its signature, that `typ` is `p202-slot+jwt`, that `aud` is your
extension's id, and that `exp` has not passed. It says which account
(`account_id`), installation, slot and context the page was opened for, and
does not say who is looking. Take the campaign from the token, not from the
message.

### Test it before you publish it

`p202 extension test` asks your service, from outside, what Prosper202 counts
on. It reads the manifest alone, needs no install and never sees your code.
Run it on a copy that may hold made-up records, started with a signing secret
of its own:

```bash
printf 'whsec_%s' "$(openssl rand -base64 32)" > test-secret     # start the copy with it
p202 extension test manifest.json --signing-secret-file test-secret \
    --service-url http://127.0.0.1:8808 --install-url https://track.example.com --with-hooks
```

It fails when the service

- is not at a public address on port 443 or 8443, or its `health_path` does
  not answer 2xx;
- does not take an example of each event the manifest names, the same event a
  second time, one with a field it does not know, or a sale whose visitor
  refused tracking;
- takes a message that is not signed, is signed with another secret, was
  changed after it was signed, or was signed an hour ago. The answer to those
  is 400, 401 or 403;
- does not answer its pages as `text/html`, or lets every site, or none, show
  them in a frame (`Content-Security-Policy: frame-ancestors`);
- with `--with-hooks`, does not take the migrate and uninstall messages, and
  each a second time. They can delete the copy's records.

The result is `passed` when every check was asked and passed, and `incomplete`
when something was not asked: `--service-url` leaves out your public address,
so run it once more without it when the service is there. Under `--json` the
answer names the manifest it tested by its SHA-256. What it cannot see is what
your service does with what it is sent.

### When the extension API changes

The version is `major.minor`. A minor version only adds: a field, an event, a
slot. Anything your service could misread takes a new major, and an extension
that does not name that major is quarantined rather than sent something else.
What version 1 promises, with an example of every message, is in
[`extension-api.v1.json`](https://github.com/tracking202/prosper202/blob/master/go-cli/internal/extensioncheck/extension-api.v1.json);
Prosper202's own tests fail when a message no longer has what is in it.

To try your extension on a version that is not released yet, take the
`prosper202-preview` zip from a run of the
[Extension Lab](https://github.com/tracking202/prosper202/actions/workflows/extension-lab.yml)
on that version's branch. It is not signed and not for a live install.

## When something is wrong

| You see | What to do |
| --- | --- |
| Quarantined | Its page says what this version lacks. Install a version made for it, or uninstall it |
| Its deliveries say "held: its extension is stopped" | They came due while it was quarantined. After the update, **Send again** in Setup › Outbound Log sends one |
| Failing | The service did not answer its health path as it should. The message says how |
| "This extension cannot be shown", because of the domain its pages are on | The publisher serves its pages from the install's own domain. They have to move them |
| The API answers 401 to its key | It is off, quarantined or uninstalled |
| 403 on an event or a route | It was not granted that permission |
| You lost the key or the signing secret | **Replace credentials**, or `p202 extension rotate-credentials <id>`. The old ones stop at once |

An extension's events and their retries are in the deliveries of its webhook,
which `webhook_id` names ([LTV webhooks](../api/20-ltv.md)).
