# Maxx current-page click context

The Maxx loader and the Prosper202 landing script must be released together. An older landing script does not expose current-page readiness; the updated loader leaves a detected Prosper202 page unassigned when readiness cannot be established. Reusing a cookie would allow a previous page's click to claim the current assignment.

## Browser contract

`window.p202.clickContext()` returns a fresh object with exactly these fields:

```json
{"status":"ready","subid":"1042","t202ctx":"encoded-payload.mac"}
```

| Status | Meaning | Identifiers |
| --- | --- | --- |
| `pending` | The current page is waiting for its recorder, or an event-only snippet is waiting for a consent decision. | Empty strings |
| `ready` | The current recorder supplied its raw click ID and the token minted for that click. | `subid` is present; `t202ctx` can be empty for an unpaired account. |
| `event-only` | The server resolved `p202_beacon=0` and the visitor has consented. Maxx may submit the current rotator URL for verification. | Empty strings |
| `unavailable` | Recording failed, completed without context, or exceeded its ten-second deadline. | Empty strings |
| `denied` | Consent or the server's privacy policy withholds identification. | Empty strings |

Changes are also published as a `p202:clickcontext` event on `document`; `event.detail` has the same shape. Consumers must read this API rather than `tracking202subid`, `_t202SubidOrig`, or `tracking202ctx` cookies. The original-subid feature still serves its existing first-click attribution purpose.

The landing script includes a fresh `p202_context_request` nonce in its recorder request. The real recorder calls `window.p202ClickContextReady({subid,t202ctx}, requestId)`. A response for another request, a second response, or one arriving after the deadline cannot publish identification. Duplicate snippets share the in-flight recorder. A ready result remains usable for that page until consent is withheld.

A recording snippet with initial pending consent or refusal publishes terminal `denied`. A later grant does not revive its identity. An event-only snippet has no click to revive and may publish `event-only` after a pending visitor grants consent. It keeps that definitive state for a consumer that loads after the grant. Refusal remains terminal for both modes. Preset consent and consent-tool answers processed before context initialization are respected. The account's server-side privacy setting still applies independently.

Refusal clears the page's context, raw click and original-subid cookies. The simple and advanced recorders issue click cookies only when their request may recognize the visitor. Browser setters reject identification restored by a late response after refusal or the readiness deadline.

## Conversion contract

`conversion.recorded` carries a boolean `data.payload.consent_withheld` derived from the persisted conversion and click refusal state. The conversion stays in Prosper202's ledger and local reports.

A refund, chargeback or other reversal is sent to the paired Maxx webhook alone, as a `conversion.recorded` with a negative `payout`. Every other webhook endpoint reads that event as a new conversion, so none of them is sent one. The payload names the sale it takes back:

| Field | Value |
| --- | --- |
| `transaction_id`, `click_id`, `campaign_id`, `currency` | The sale's, whatever the notice stated |
| `payout` | Minus what the ledger took back. A payment notification takes at most what is left of its sale. A postback or `POST /conversions` refund larger than its sale is recorded, and sent, as stated, and Maxx stops at the sale |
| `conv_id` | What Maxx knows the refund by: it takes one `conv_id` off an order once. It is the refund's own conversion, so two partial refunds of the same amount stay two. A refund recorded twice under one transaction id and one reference, off a goal's conversion and then off the payment's, has the first one's both times |
| `reversal_conv_id` | The refund's own conversion, always. The dispatcher rechecks it before sending |
| `reverses_conv_id` | The sale's conversion |
| `parts` | Only when the refund was taken off several conversions: one event can reach several paid goals under one transaction id, and a refund of that sale reverses each. A list of `reversal_conv_id`, `reverses_conv_id` and `payout`, in the order the goals' conversions were recorded. The `payout` above is their sum, and the two ids above are the first part's |
| `idempotency_key` | `<click_id>:<transaction_id>:refund:<conv_id>`, never the sale's key |
| `paid_order` | Always `false` |

The refund is queued in the transaction that writes it to the ledger, so one that was not recorded is never sent. If it cannot be queued, it is still recorded and the error log says so. A deadlock or a lock timeout is the exception: the refund fails whole, and the notice sent again records and queues it. A Maxx service that reads refunds keeps the conversion and takes the money off. One that does not yet answers them as ignored, and they are not sent to it again later.

Only a refund or chargeback of a recorded sale is sent. Maxx can take money off an order and never put it back.

| What happened | Sent to Maxx |
| --- | --- |
| A full or partial refund, or a chargeback, from a payment notification, a postback, `POST /conversions` (`status` `reversed`, or a negative `payout` with the sale's `transaction_id`), or recorded from the inbound log | Yes, once each. A repeated notice sends nothing |
| A payment notification's refund, or `status` `reversed`, before its sale | Not until the sale is recorded. It takes nothing back then, and counts when it is sent again after the sale |
| A postback, pixel or `POST /conversions` refund with a negative `payout`, before its sale | Not while it stands on its own. When the sale arrives it is taken off it and sent, once. If it cannot be taken off (no exchange rate, or a debit of the sale in the customer ledger to review), it stays on file and is not sent |
| A refund stated in another currency than its sale | In the sale's currency when the ledger recorded it, which for a postback or pixel is after converting it ([Refunds](conversion-currency.md#refunds)). Without a rate it is not recorded, so nothing is sent. ClickBank's amounts are recorded as stated, in the sale's currency, and sent that way. Any other payment notification that names a currency other than its sale's is not recorded, so nothing is sent |
| A refund of a sale that several goals recorded | Yes, once, with the sum of what was taken off each. A part in another currency than the first is left out, and the error log names it. Maxx holds the order at the amount of the first goal it was sent, not at the goals' sum, and stops there. So after a refund of a part of the sale it can hold less than the ledger still credits |
| A sale deleted, or cleared with its subid or by a campaign reset | No. Maxx keeps the sale. A corrected subid list or a revenue upload often follows. Maxx answers the list's sale as a duplicate and is never sent an upload's, so a sale taken off there would stay off |
| A revenue upload that changes a sale's amount, and undoing one | No. An upload's rows are never sent to Maxx |
| A refund of a sale an upload has replaced | Yes. It comes off the sale Maxx was sent, although the ledger counts the upload's amount |
| A refund deleted | Not if it was still waiting and its sale stands. One already sent stays off in Maxx, and the same refund recorded again under another refund id is taken off twice there |
| A refund recorded while the webhook is stopped, because its deliveries kept failing or its address answered 410 | When the webhook is revived within 7 days, with the sales held beside it |
| A refund of a sale whose visitor refused consent | No. It is withheld because of the refusal, so Maxx may keep a sale it was sent before it |
| A refund of the second of two payment platforms' sales under one transaction id on a click | No. Maxx knows only the first |
| A refund of an order that a goal reports under the same transaction id on the click | Yes, once, whichever of the goal and the payment came first. Maxx counts the two as one order, at the amount of the one it was sent first, and takes the refund off it. The ledger takes it off the payment, and keeps what the goal's conversion counts: always in `accumulate` mode, and in `replace` mode when the goal came after the payment |
| A postback or `POST /conversions` refund taken off the goal's conversion before the payment arrived, and sent again after it | Both times, each with what the ledger took back and under the same `conv_id`. Maxx takes off whichever reaches it first, so one that never reached it is made up for. A larger amount the second time, stated or because `reversed` without an amount takes back all of a larger payment, changes nothing: Maxx can then keep revenue the ledger has refunded |
| Two refunds without a reference, one of the goal's conversion and then one of its payment | Both, and Maxx counts them as one. Give each refund a `reversal_id` of its own to have both counted |
| One refund reported under two references: by a postback off the goal's conversion, then by ClickBank's own notice off the payment's | Both, and Maxx takes both off. The ledger records two refunds as well. References are compared exactly, so `r1` and `R1` are two |
| A goal's conversion withdrawn when goals are evaluated again | No, because the goal can restore it |
| A click deleted with its conversions | No |
| A negative amount recorded as a correction of its own because it names no recorded sale, a refund of 0, or a refund of a sale of 0, of a conversion that is only tracked, or of the value carried from before the ledger | No. Maxx has no order to take it off |
| A refund written to the customer ledger alone: `POST /ltv/revenue`, a subscription's refund, or revenue reconciliation | No. It changes no conversion |

Of two orders on one click Maxx counts the first. A refund of that one leaves no revenue there although the second order stands, and a refund of the second changes nothing.

Before sending a `conversion.recorded` delivery to the account's paired Maxx webhook, the dispatcher rechecks the conversion and click under the existing click and consent locks. For a refund it rechecks the sale as well. A refund that does not name both by id is set aside with a `refund suppressed:` reason. If one of its `parts` was deleted while its sale stands, the refund is sent with what the others took back. A refusal written after queueing suppresses the pending delivery. Its status becomes `failed`, its attempt count stays unchanged, and its reason begins `consent withheld:`. Suppression does not mark the webhook dead. Other webhook endpoints retain their existing delivery behavior.

The delivery to the paired Maxx webhook leaves out `data.payload.ip`, the visitor's IP address, and `data.payload.pixel_type`. Maxx uses neither. The rest of the body is sent as it was queued, and the signature covers the body that is sent. A delivery queued before the upgrade is sent without them too. Other webhook endpoints subscribed to `conversion.recorded` still receive every field.

The dispatcher captures the paired-webhook classification before claiming the row, so disconnecting and pairing again cannot turn an already claimed Maxx conversion into an unrestricted generic delivery. A pairing-read failure leaves the row unclaimed. A consent-read or lock failure after claiming leaves the row pending until its lease expires, without counting an HTTP attempt. The guard holds the click and consent locks through the HTTP send, so a slow endpoint can delay other writes for that click until the request ends.

The Worker also rejects an envelope whose consent marker is true. Old queued envelopes without the marker still undergo the Prosper202 dispatch-time check.

## Focused checks

Run these JavaScript checks from the Prosper202 repository root:

```sh
node tests/Lpo/click-context-harness.js tracking202/static/landing.php
node tests/Consent/consent-harness.js tracking202/static/landing.php
node tests/Setup/landing-subid-orig-harness.js tracking202/static/landing.php
```

With PHP, Composer dependencies and a disposable MySQL or MariaDB test database configured through `P202_TEST_DB_*`, run each integration file separately:

```sh
vendor/bin/phpunit -c phpunit.ci.xml --group integration --exclude-group pending --no-coverage tests/Lpo/ClickContextCookieServedIntegrationTest.php
vendor/bin/phpunit -c phpunit.ci.xml --group integration --exclude-group pending --no-coverage tests/StaticEndpoint/ConversionBridgeIntegrationTest.php
vendor/bin/phpunit tests/Lpo/ClickContextScriptTest.php
```

The served test also needs a test-only `202-config.php` pointing at the same disposable database. The conversion integration test exercises the real ledger, queue, and dispatcher with a captured HTTP transport; the browser-to-Worker regression in Bandit exercises the actual recorder, postback and forwarded source report.

For an isolated service fixture, record a conversion through `/tracking202/static/gpb.php` using `subid`, `amount`, a unique `txid`, and the account's configured postback authentication (`p202_token`, or its signed-postback alternative). Drain the real queue with `php 202-cronjobs/ltv_webhooks.php --budget=10`. Require the corresponding delivery row to be `delivered`; a successful process exit alone does not prove delivery.
