# Outbound deliveries

Setup › Outbound Log, `p202 delivery` and `/api/v3/deliveries` show what this
install sent to other systems, in one log:

| Channel | What | Set up on |
|---|---|---|
| `webhook` | LTV webhook events | Analyze › Customer LTV › Settings |
| `postback` | Postbacks to traffic sources, their corrections and retractions | Setup › Traffic Sources |
| `destination` | Conversions sent to GA4, Google Ads and the conversions APIs | Setup › Destinations |

Attribution export webhooks, Slack notices and messages to customers keep
their own rules and are not in this log.

To see how each receiver is doing instead of each delivery, open
[Connections](connections.md).

## Rules

- A delivery is queued in the database transaction of what it is about, so
  one is queued if and only if the write is kept.
- A send that fails is tried again up to 21 times over about three days: after
  1 minute, then 2, 4, … up to 6 hours apart, each wait shortened at random by
  up to a fifth.
- A receiver's `Retry-After` is honoured, up to 6 hours.
- A `410 Gone` ends it: the webhook is disabled, and a postback is failed
  with no more tries.
- A webhook is marked dead when one delivery used up its tries, or when every
  send to it failed for four days. A dead or disabled webhook gets nothing, but
  its events are still queued and held for 7 days, and reviving it sends them.
  LTV Settings and `p202 ltv webhooks list` say why it is off (`status_reason`).
- Receivers take turns. One that does not answer, or answers errors, is sent to
  after the ones that work, and still tried regularly, so it delays no other.
- What still fails stays `failed` with the last answer until you send it
  again. Status `withheld` was never sent (consent, privacy, or a traffic
  source with no correction URL), and `cancelled` was overtaken.

## Sending one again

**Send again** on the page, `p202 delivery replay <channel> <delivery_id>` or
`POST /deliveries/{channel}/{id}/replay` puts a failed delivery back with all
its tries under the same idempotency key, so a receiver that already took it
sees a repeat. It is refused when the webhook was stopped (revive it, which sends what it missed),
and when a postback's conversion was deleted or corrected since.

An API key with scopes needs `deliveries:read` to list and `deliveries:write`
to replay. A role sees webhooks with access to Account › API Integrations, and
the other two with access to Setup and to campaign data.
