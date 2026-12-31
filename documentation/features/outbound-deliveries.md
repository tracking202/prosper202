# Outbound deliveries

Setup › Outbound Log, `p202 delivery` and `/api/v3/deliveries` show what this
install sent to other systems, in one log:

| Channel | What | Set up on |
|---|---|---|
| `webhook` | LTV webhook events | Analyze › Customer LTV › Settings |
| `postback` | Postbacks to traffic sources, their corrections and retractions | Setup › Traffic Sources |
| `destination` | Conversions sent to GA4, Google Ads and the conversions APIs | Setup › Destinations |
| `slack` | Notices to the account's Slack webhook | Account › API integrations |
| `telegram` | The same notices to the account's Telegram chat | Account › API integrations |
| `export` | An attribution export's file, sent to the export's webhook | Account › Attribution › Exports |

Messages to customers keep their own rules and are not in this log.

To see how each receiver is doing instead of each delivery, open
[Connections](connections.md).

## Rules

- A delivery is queued in the database transaction of what it is about, so
  one is queued if and only if the write is kept.
- A send that fails is tried again up to 21 times over about three days: after
  1 minute, then 2, 4, … up to 6 hours apart, each wait shortened at random by
  up to a fifth.
- A receiver's `Retry-After` is honoured, up to 6 hours.
- A `410 Gone` ends it: the webhook is disabled, and any other delivery is
  failed with no more tries. A Slack or Telegram notice or an export also ends at a
  redirect, a refused address or a `4xx` other than 408 and 429, which another
  try would only meet again.
- A webhook is marked dead when one delivery used up its tries, or when every
  send to it failed for four days. A dead or disabled webhook gets nothing, but
  its events are still queued and held for 7 days, and reviving it sends them.
  LTV Settings and `p202 ltv webhooks list` say why it is off (`status_reason`).
- An extension's webhook is off while its extension is quarantined, and is on
  again once the extension is updated; it cannot be revived by hand until then.
- Receivers take turns. One that does not answer, or answers errors, is sent to
  after the ones that work, and still tried regularly. Accounts take turns too:
  one whose receiver just stopped answering waits behind the others.
- What still fails stays `failed` with the last answer until you send it
  again. For Slack and Telegram notices and exports that is the status and this
  server's own words (or the word Slack refuses with, such as `no_service`): the rest of an
  answer can repeat the notice or the webhook's address, so it is not kept. Status `withheld` was never sent (consent, privacy, or a traffic
  source with no correction URL), and `cancelled` was overtaken.
- A Slack or Telegram notice or an export that still waits after 7 days is failed, not sent.
- A failed delivery says when it first failed (`first_failed_at`; webhooks,
  Slack and Telegram notices and exports), and keeps that when it is sent again.

## Slack and Telegram notices

The log shows a notice by its name, with the service's host. Its text, which
can hold campaign and customer names, is never shown. It is deleted once the
service takes the notice, and the whole row 30 days after the notice was sent
or given up on. A notice goes to the webhook, or the bot and chat, saved when
it is sent. An account with both gets each notice in both, as two deliveries.

A money-loss alert goes to Slack and Telegram directly, not through this log:
its own row says how it was sent
([where alerts go](money-loss-alerts.md#where-alerts-go)).

## Attribution exports

An export is `completed` when its file is written; sending the file is a
delivery of its own. Every try, and sending it again, posts that same file
under the same `webhook-id`: the export does not run again. If the file is
gone, nothing is sent and the log says so; make the export again. Deleting the
export deletes its delivery.

## Sending one again

**Send again** on the page, `p202 delivery replay <channel> <delivery_id>` or
`POST /deliveries/{channel}/{id}/replay` puts a failed delivery back with all
its tries under the same idempotency key, so a receiver that already took it
sees a repeat. Slack and Telegram do not know repeats: a notice one took without answering
appears twice. It is refused when the webhook was stopped (revive it, which sends what it missed),
when a postback's conversion was deleted or corrected since, when an export's
file is gone, and for a Slack or Telegram notice while no webhook or bot is saved.

An API key with scopes needs `deliveries:read` to list and `deliveries:write`
to replay. A role sees webhooks and Slack and Telegram notices with access to Account › API
Integrations, exports with permission to view attribution reports, and the other
two with access to Setup and to campaign data.
