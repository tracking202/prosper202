# Prosper202 product analytics — portal API contract

This document defines the HTTP endpoint the **portal** (`my.tracking202.com`)
implements so that self-hosted Prosper202 installs can deliver product
analytics: custom attributes and behavioural events, used to segment
announcements and onboarding.

Chat is not part of this contract. Installs from 1.9.77 on do not store or
sync chat messages: `202-account/ajax/chat-pass.php` asks the portal for a
chat pass (`POST /api/v3/chat/pass`, `CHAT_PASS_URL` in `connect.php`) and
the chat box (`202-js/p202-chat.js`) talks to the chat service with it.
Installs still on 1.9.76 keep calling `/pull`, `/send` and `/read`: pull
answers with announcements only, and send answers 410 "Chat has moved.
Update Prosper202 to chat with support."

The client side (this repository) is implemented in:

- `202-config/Messaging/MessagingClient.class.php` — HTTP transport
- `202-config/Messaging/MessagingService.class.php` — the local queue and delivery
- `202-account/ajax/messaging/track.php` — the browser endpoint
- `202-js/p202-chat.js` — the `Prosper202Messenger` command queue
- `MessagingService::deliverPendingExclusive()` — background delivery, run
  hourly by `202-cronjobs/index.php` on every default deployment and by
  `202-cronjobs/sync-messaging.php` on its own, one at a time

Each install is self-hosted and can only make **outbound** HTTPS requests, so
all communication is client-initiated. The portal never connects to an
install.

**Opt-in.** An install records and sends nothing for a user until that user
turns usage data on (`analytics: "granted"`), wherever they are. A choice
never made (`unset`) is off. Before the opt-in there is no `/track` call for
the user at all, so the portal does not learn the user exists from this API;
what was recorded before a grant is never sent after it. The one call made
for a user who has not opted in to analytics carries only their consent
block, and only when it may be shared (below).

---

## Base URL

```
https://my.tracking202.com/api/v3/messaging
```

Configured client-side as `MESSAGING_API_URL` in `202-config/connect.php`
(environment override; `http://` only on loopback).

## Transport

- `POST` with a JSON body and `Content-Type: application/json`.
- Responses are JSON with HTTP `200` on success.
- Non-`200` responses (and `{"ok": false}`) are failures; the client keeps the
  rows queued and retries on a later delivery.
- TLS certificate verification is enforced. Use a valid certificate.

## Authentication & identity

Every request body includes an `identity` object. The portal authenticates the
install with `api_key` + `install_hash` and uses the remaining fields for
targeting.

```json
{
  "identity": {
    "install_hash":  "install identifier",
    "api_key":       "p202_customer_api_key for this install",
    "user_id":       123,
    "user_email":    "user@example.com",
    "registered_at": 1700000000,
    "attributes": {
      "plan": "pro",
      "clicks_30d": 18204,
      "offers": [ { "name": "…", "url": "…", "payout": 38.0 } ],
      "ltv": { "mrr": 546.0, "customers": 32 }
    },
    "consent": {
      "analytics":          "granted",
      "analytics_source":   "settings",
      "analytics_at":       "2026-07-16 16:09:24",
      "email_marketing":    "granted",
      "email_marketing_at": "2026-07-16 09:48:05"
    }
  }
}
```

| Field          | Source (client)                          | Purpose                              |
|----------------|------------------------------------------|--------------------------------------|
| `install_hash` | `202_users.install_hash`                 | Identifies the installation          |
| `api_key`      | `202_users.p202_customer_api_key`, or the install owner's for a sub-user without one | Authenticates the customer account |
| `user_id`      | local `202_users.user_id`                | Identifies the user within the install |
| `user_email`   | `202_users.user_email`                   | Targeting                            |
| `registered_at`| `202_users.user_time_register` (unix seconds) | Cohort targeting (e.g. "new users") |
| `attributes`   | `202_messaging_attributes` snapshot      | **Custom attributes for segmentation** |
| `consent`      | `202_users_pref` via `ConsentPolicy::deliveryState()` | **Consent bookkeeping** (see below) |

`attributes` is the latest snapshot of the user's segmentation profile: the offer/volume
profile computed by the sync cron (`OfferProfile::compute()` — 30-day volumes, per-offer
detail, account-level LTV aggregates, feature flags) merged with any custom attributes set
by page JavaScript via `Prosper202Messenger('update', {...})` (see *Client JavaScript API*
below). Values may be **nested objects and arrays** (e.g. `offers[]`, `ltv`, `device_mix`);
store them as JSON, not flat key/value pairs.

Money in the profile is in the account's own currency and nothing is converted. Where some of
it was earned in another currency there is no one figure: `income_30d` and `net_30d` are then
`null`, an offer has no `epc`, and `ltv` no `avg_ltv`. Read an absent or `null` figure as "not known", never as 0.

**Consent-driven variance:** for users who have not granted analytics consent, the client
**omits `identity.attributes` entirely**. Treat a missing `attributes` key as "no consent",
not as an empty profile — and never wipe a previously-stored profile because a request
arrived without one.

`consent` rides on every call, and a call is made for a user without analytics consent
only when their block may be shared (`ConsentPolicy::BLOCK_SHAREABLE_SQL`): they granted
analytics or marketing email, or a call was already made for them (acknowledged or not),
so that a later "no" reaches a portal that may hold a "yes". A user who never opted in to
anything, and for whom no call was ever made, is not announced. Semantics: each flag is
`granted|denied|unset`, and only an explicit `"granted"` is consent: `unset` means **no**
for analytics as for marketing email, whatever the user's location. Anything other than an
explicit `email_marketing: "granted"` (including a missing `consent` object from an older
client) means **no marketing email** to that user. Analytics consent and email consent
are independent flags. A client that cannot read a user's consent sends nothing for that
user rather than a stand-in block, so a stored denial is never overwritten with `unset`.

Only an active, undeleted user has an identity
(`MessagingService::identityFor()`, which the chat pass request is built from
too). If `api_key`/`install_hash` do not validate, respond `401`. The client degrades
gracefully (shows cached data, no error to the user).

---

## `POST /track`

Delivers custom attributes and behavioural events. The client queues them
locally and delivers in batches, so one call may carry the latest attribute
snapshot plus several events.

**Request**

```json
{
  "identity": { ... },
  "consent": {
    "analytics":          "granted",
    "analytics_source":   "settings",
    "analytics_at":       "2026-07-16 16:09:24",
    "email_marketing":    "granted",
    "email_marketing_at": "2026-07-16 09:48:05",
    "version":            7
  },
  "attributes": {
    "plan": "pro",
    "clicks_30d": 18204
  },
  "events": [
    {
      "name": "tracker_created",
      "metadata": { "tracker_id": 42, "source": "google" },
      "occurred_at": "2026-06-16T07:05:00Z",
      "client_token": "uuid for idempotency",
      "tier": "analytics"
    }
  ]
}
```

**Response**

```json
{ "ok": true, "consent_ack": 7 }
```

`consent_ack` is the `consent.version` of this request, as a JSON integer, and
the portal sends it **only after the consent block is stored**. A response
without it (or with another number) leaves the change pending on the install:
the events and snapshot it carried are marked delivered, and the consent block
is sent again by the next cron run, every run, until a response acknowledges
that version (`MessagingService::SYNC_UNACKED`). A storage failure must
therefore answer without `consent_ack`, or with a non-200, never `ok` alone.

- `attributes` mirrors what is sent inside `identity.attributes`; it is included here too
  so a dedicated flush can update the central profile even when no message is pulled.
  For non-consented users the client sends `{}` — treat that as "no update", never as an
  instruction to clear the stored profile.
- `consent` is the same block as `identity.consent` (top-level here per the receiver
  contract), plus `version`; store the latest values. Tolerate its absence (older clients)
  and fail closed: no explicit `email_marketing: "granted"` means no marketing email.
  `version` is an integer the install assigns at each of the user's consent changes as
  `GREATEST(previous + 1, UNIX_TIMESTAMP())`, read from its database server, so it only
  grows: every change gets a version above the install's previous one, and, once that
  server's clock has passed the versions assigned before, above every one of them too,
  those sent before a database was restored from a backup or copied to another server
  included. A version is ahead of the clock only by the changes made faster than one
  a second. A block whose version is lower than one already stored for the user is
  therefore an older delivery arriving late, or comes from an install whose database
  went back (a restore forgets the choices made after its backup, and a server whose
  clock runs behind assigns versions below the old ones). Acknowledge it either way,
  and fail closed: apply it, flag by flag, where it narrows consent (`unset` where
  `granted` is stored, `denied` where `granted` or `unset` is), never where it would
  widen it, and keep the higher version. A block without a valid `version` (from an
  older client, or `identity.consent` on any endpoint) is treated the same way once
  the receiver holds a version for that user.
- Every event carries `tier`: `"essential"` (operational/lifecycle, such as a sign-in) or
  `"analytics"` (behavioural). Both arrive only for users who granted analytics, recorded
  after the grant; the tier is a label for how the portal may use the event, not a way
  past consent. Store it, and never treat an unrecognized tier as `essential`.
- `occurred_at` is in UTC and says so (`Z`) from 1.9.82 on; convert it from there. Earlier
  clients send `YYYY-MM-DD HH:MM:SS` with no zone, in the zone of whoever recorded it.
- Each event has a `client_token`; treat repeated tokens as idempotent so retries do not
  double-count.
- The central server stores attributes on the user profile and records events on a
  timeline, both usable to define audiences for broadcasts.
- The client calls `/track` only when, with analytics granted, an event is
  pending or the attribute snapshot changed since the last delivery, or when a
  consent change that may be shared is not yet acknowledged (then with
  `events: []` if nothing else is pending), at most once per
  `MESSAGING_SYNC_THROTTLE` seconds (default 20) per user from a page, and
  once per run from the cron job.

---

## Client JavaScript API

Page code on a Prosper202 install feeds this through a command queue on a
single global function, which `template_bottom()` defines on every signed-in
page and `202-js/p202-chat.js` replaces when it loads, replaying anything
queued.

```js
// Set/merge custom attributes on the current user (for segmentation):
Prosper202Messenger('update', { plan: 'pro', monthly_clicks: 18204 });

// Record a behavioural event (optionally with metadata):
Prosper202Messenger('trackEvent', 'created_tracker', { tracker_id: 42 });

// The chat box:
Prosper202Messenger('show');     // open it
Prosper202Messenger('hide');     // close it
Prosper202Messenger('toggle');   // toggle it
```

`update` and `trackEvent` POST to `202-account/ajax/messaging/track.php`, which
records the data (`202_messaging_attributes`, `202_messaging_events`) and then
delivers whatever is pending to `POST /track`, throttled per user. Its answer
says what happened (`delivery`: `sent`, `more`, `idle`, `throttled`,
`unacknowledged` or `failed`); when
the delivery was held back it carries `retry_after_s`, and the page posts
`flush=1` after that long so a held-back event does not wait for the next one.
Attribute values should be scalars.

---

## Error handling

| Situation                         | Portal response  | Client behaviour                        |
|-----------------------------------|------------------|-----------------------------------------|
| Bad/missing auth                  | `401`            | Logged; rows stay queued                |
| Malformed request                 | `400`            | Logged; an event is retried up to five times, then marked failed |
| Transient server error            | `5xx`            | Retried once at once, then on the next delivery |
| Success                           | `200` + `ok:true`| Rows marked sent, snapshot marked clean |
| Success, consent stored           | `200` + `ok:true` + `consent_ack` | The consent change is marked delivered |

The client never shows transport errors to users.

---

## Operational note: the cron delivers users one by one

`MessagingService::deliverPendingExclusive()` lists the active users who granted
analytics and have an event still pending or a changed attribute snapshot, and
those with an unacknowledged consent change that may be shared, and delivers
each one's rows in
batches of 100 events, one `/track` call per batch, up to 10 batches a user a
run. Users with nothing pending are not visited. After three failed
deliveries in a row the run stops and the rest wait for the next run: the
portal is most likely down, and each failed delivery spends one of an event's
five attempts. A delivery the portal answered without acknowledging its consent
version is not a failure here: the run goes on, and the change is sent again
next run.

`202-cronjobs/index.php` runs it hourly, so a portal outage of a few hours
does not use up those attempts. `202-cronjobs/sync-messaging.php` is the same
run on its own, for an operator who wants a tighter cadence; not more often
than every 5 minutes. The two never deliver at once: each run holds a lock
(`flock()` on `202-cronjobs/analytics-delivery.lock`) until it ends, with no
age, and the kernel releases it if the run's process dies. While one holds it,
the other delivers nothing: `index.php`'s hourly run skips its delivery, and
`sync-messaging.php` says "Analytics delivery already running" and exits 0.
Two deliveries at once read the same pending rows, so each event was sent
twice, and while the portal was down each spent two of its five attempts on
one outage.

The page and cron also coordinate using `202-cronjobs/analytics-page.lock`. The web and cron users must both be able to open it; if the web server cannot create files in `202-cronjobs/`, create this empty lock alongside `analytics-delivery.lock` before upgrading.

The page's own delivery (`track.php`) sends one batch a request. It answers
`delivery: "more"` with `retry_after_s` when rows are left, as it does for
`"throttled"`, and the page asks again then.
