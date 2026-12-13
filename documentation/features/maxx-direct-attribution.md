# Maxx current-page click context

Maxx current-page attribution requires compatible versions of the Maxx loader and Prosper202 landing script. An older landing script does not expose current-page readiness; the updated loader leaves a detected Prosper202 page unassigned when readiness cannot be established. Reusing a cookie would allow a previous page's click to claim the current assignment.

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

Before sending a `conversion.recorded` delivery to the account's paired Maxx webhook, the dispatcher rechecks the conversion and click under the existing click and consent locks. A refusal written after queueing suppresses the pending delivery. Its status becomes `failed`, its attempt count stays unchanged, and its reason begins `consent withheld:`. Suppression does not mark the webhook dead. Other webhook endpoints retain their existing delivery behavior.

The dispatcher captures the paired-webhook classification before claiming the row, so disconnecting and pairing again cannot turn an already claimed Maxx conversion into an unrestricted generic delivery. A pairing-read failure leaves the row unclaimed. A consent-read or lock failure after claiming leaves the row pending until its lease expires, without counting an HTTP attempt. The guard holds the click and consent locks through the HTTP send, so a slow endpoint can delay other writes for that click until the request ends.

The Worker also rejects an envelope whose consent marker is true. Old queued envelopes without the marker still undergo the Prosper202 dispatch-time check.
