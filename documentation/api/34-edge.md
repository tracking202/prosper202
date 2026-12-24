# Edge API

An edge is a worker close to your visitors that answers tracking links
itself and sends the clicks to the install afterwards. The install stays the
only place a click is stored. This page is the install's half of that
contract. An install that never makes an edge key takes nothing from an edge,
and shows nothing of one.

## The key

The edge signs in with one key, sent as `Authorization: Bearer p202edge_...`.
It opens `/edge/...` and nothing else: it is no API key, so every other v3
path, and v1 and v2, refuse it. An API key does not open `/edge/...`.

| Method | Path | Who | Description |
| ------ | ---- | --- | ----------- |
| `GET` | `/system/edge` | Admin + `access_to_settings` | Whether an edge is set up, its keys (first characters only) and what it has sent |
| `POST` | `/system/edge/key` | Admin + `access_to_settings` | Make a key, shown once. One made before goes on working for 24 hours |
| `DELETE` | `/system/edge/key` | Admin + `access_to_settings` | Revoke every key at once |
| `GET` | `/system/edge/refusals` | Admin + `access_to_settings` | Clicks refused, the latest first (`limit` 1-500, `offset`) |

`POST /system/edge/key` answers a second secret beside the key,
`install_token_key`, which signs [app-install tokens](#app-installs). It
stays the same when the key is replaced, and is deleted when the keys are
revoked.

The install stores the key's SHA-256, as it stores API keys, so a copy of
the database does not hold a key that works. To rotate, make a new key and
give it to the edge within the day. None of these is stageable or takes
`dry_run` (it is refused with 422). In the CLI they are `p202 system edge`.

## `POST /edge/clicks`

```json
{"clicks": [{
  "id": 10000000001,
  "at": 1797900000,
  "entry": "direct",
  "tracker": 4101,
  "url": "https://go.example.com/tracking202/redirect/dl.php?t202id=4101&t202kw=shoes",
  "ip": "203.0.113.9",
  "headers": {"user-agent": "Mozilla/5.0 ...", "referer": "https://news.example/"},
  "protocol": "HTTP/2",
  "campaign_id": 12,
  "cpc": "0.25",
  "payout": "4.00",
  "destination": "https://offer.example/?s=10000000001",
  "visitor_id": "0123456789abcdef0123456789abcdef"
}]}
```

1 to 2,000 clicks, as JSON, or the same gzipped with `Content-Encoding: gzip`
(at most 4 MB as sent and 12 MB unpacked).

The edge reports the request it answered and what it decided. The install
works out the rest (keyword, c1 to c4, UTM, place, device, filter reason,
visitor, publisher) with the functions its own links use, so a report cannot
tell the two apart. The click belongs to the account of the tracking link.

| Field | Required | Meaning |
| ----- | -------- | ------- |
| `id` | yes | The click's id, 10,000,000,000 to 999,999,999,999. The install gives out the ids below that itself |
| `at` | yes | When the visitor came, in Unix seconds; at most 5 minutes ahead of the install's clock |
| `entry` | yes | `direct` (`dl.php`) or `redirector` (`rtr.php`) |
| `tracker` | yes | The link's `t202id` |
| `url` | yes | The whole URL the visitor asked for |
| `ip` | yes | The visitor's address. The install masks it when the account's privacy setting says so |
| `campaign_id` | yes | The campaign the visitor was sent to, 0 for none |
| `cpc`, `payout` | yes | Decimal amounts as strings, at most 5 decimals; `cpc` is at most 99.99999 |
| `destination` | yes | Where the visitor was sent |
| `headers` | no | Only `user-agent`, `referer`, `accept-language`, `x-requested-with`, `sec-gpc`, `sec-fetch-dest`, `-mode`, `-site`, `-user`, `sec-ch-ua`, `-mobile`, `-platform`, and `signature-agent`, which names an AI agent that sends an ordinary browser's user agent; in lower case. Never send a cookie |
| `protocol` | no | The HTTP version, such as `HTTP/2` |
| `public_id` | no | A cloaked click's public id: `1`, the id padded to 12 digits, then the random digits |
| `visitor_id` | no | The `p202vid` cookie's value. Used only when the visitor consented |
| `landing_page_id`, `rule_id`, `redirect_id` | no | A redirector's choice |
| `reclick` | no | `true` for a redirector's repeat visit of a click sent before, under that click's id. A visit that refuses, by `p202_consent=0` or `Sec-GPC: 1`, is never a re-click: it is answered `invalid`; send it as a new click |

A field the install does not know is refused, never dropped.

### The answer

```json
{"data": {"stored": 1, "already_stored": 0, "refused": 0, "retry": 0,
  "clicks": [{"id": 10000000001, "status": "stored"}]}}
```

`clicks` answers each click in the order sent:

| `status` | Meaning | What the edge does |
| -------- | ------- | ------------------ |
| `stored` | Stored now | Forget it |
| `already_stored` | The same id and contents came before | Forget it |
| `refused` | Never stored however often it is sent; `reason` and `message` say why | Forget it, or keep it for a person |
| `retry` | Not stored, or not known to be finished; `message` says why | Send it again |

The status is 503 with `Retry-After` while any click is `retry`, else 200. An
edge that reads only the status can send the whole batch again: nothing is
stored twice. No chunk is started after 15 seconds, so a slow server answers
the clicks it did not reach as `retry`.

`reason` is one of:

- `invalid`: a field is missing, malformed or unknown.
- `id_out_of_range`: the id is not the edge's to give.
- `conflict`: the id is stored with other contents. What is stored is kept,
  and the refusal is written to the PHP error log.
- `tracker_unknown`: no tracking link has that `t202id`.
- `not_the_accounts`: the campaign, landing page, rule or destination named is
  not one of the tracking link's account, or a re-click's click was deleted by
  name since. A rule or destination removed since the visit is no reason: the
  click is stored with its id.
- `deleted`: the install has deleted its clicks from that time (the Click
  data setting, or a deletion by date), and would only delete it again.
- `click_unknown`: a re-click whose click was refused in the same batch, or
  has not come a day after the re-click was made. Until then, and whenever its
  click is answered `retry` in the same batch, it is `retry`. Send a click
  before its re-clicks or in the same batch, and hold back the re-clicks of a
  click answered `retry` until it is `stored` or `already_stored`: sent alone
  they are refused once they are a day old.
- `value_refused`: the database refuses a value. The PHP error log says which.

A body that is not a batch is a 400 or 422, one too large a 413, one in an
encoding other than gzip a 415, and a key that does not work a 401 (429 after
many of them); nothing of it is stored. `?dry_run` and `?staged` are a 422:
there is no preview. 503 with
`code: upgrade_pending` means the database is waiting for its upgrade.

`clicks_recorded` in `GET /system/info`, and Clicks recorded on
Account > Settings, are the install's own clicks and the edge's together.

### How it is stored

Clicks are written 500 to a transaction, one INSERT a table. A click the
database refuses is found by halving its chunk, undone and answered alone;
the others are stored. New clicks are stored before re-clicks, so a re-click
may be in its click's batch; one whose click is answered `retry` there is
`retry` too, however old it is. When a click is `refused`, forget the
re-clicks of it that are still to be sent. One batch is stored at a time; a
second one waits 5 seconds and is then answered `retry`.

A click may arrive long after it was made. It is reported at its own time,
and the hours of the attribution report, the fraud scores and the journeys
of conversions its visitor made since are worked out again.

500 was the fastest chunk measured, on PHP's default 128 MB and MariaDB
10.11 with the partitions the installer makes, 2,000 clicks a run with new
keywords, addresses and URLs in nearly every click:

| Clicks a transaction | Clicks a second (two runs) | PHP memory at its peak |
| -------------------: | -------------------------: | ---------------------: |
| 1 | 19 | 8 MB |
| 100 | 113, 111 | 16 MB |
| 250 | 124, 161 | 18 MB |
| 500 | 161, 175 | 20 MB |
| 1,000 | 158, 168 | 24 MB |
| 2,000 | 146, 150 | 30 MB |

The machine was busy with other work, so read them against each other. 2,000
clicks took 11 to 13 seconds, inside PHP's 30-second limit, which is why a
request takes no more.

## `GET /edge/handshake`

Which install this is and what it has stored, for the edge to ask when it
starts and now and then after:

```json
{"data": {"install_id": "5f0c...", "key": {"status": "active", "expires_at": null},
  "clicks_stored": 48210, "highest_click_id": 10000048233,
  "highest_fallback_click_id": null, "last_stored_at": 1797900012,
  "clicks_deleted_before": null, "time": 1797900020}}
```

| Field | Meaning |
| ----- | ------- |
| `install_id` | Names the install: another value is another database, one reinstalled in place included. Do not send it another install's clicks |
| `key` | `active`, or `replaced` with the time it ends (`expires_at`): fetch the new key before then |
| `clicks_stored` | How many clicks an edge sent that were ever stored |
| `highest_click_id`, `highest_fallback_click_id` | The highest id stored below 90,000,000,000, and from there up. An allocator that lost its number starts above this and above every id in the edge's own archive |
| `last_stored_at` | When a click was last stored, by the install's clock; `null` when none was. Not where to resume from ([After a restore](#get-edgeheld)) |
| `clicks_deleted_before` | Clicks from before then are answered `deleted` |

An edge key made after a backup was taken is not in the database it is
restored to: the edge gets a 401, and needs a new key.

## `GET /edge/held`

`GET /edge/held?from=1797897600&to=1797984000` answers how many clicks and
re-clicks of the edge's the install holds, for each hour (UTC) by the time
they were made (`at`):

```json
{"data": {"from": 1797897600, "to": 1797984000, "clicks_deleted_before": null,
  "hours": [{"hour": 1797897600, "clicks": 412, "reclicks": 9},
            {"hour": 1797904800, "clicks": 388, "reclicks": 0}]}}
```

`from` and `to` are Unix times at the start of an hour, `to` not included, 31
days apart at most. An hour with none is left out: read it as 0 and 0.

**After a restore.** A database put back from a backup has lost what was
stored since, and the edge finds it by counting. It keeps every click and
re-click it sent with the last answer to each. When it starts and once a day,
and at once when `clicks_stored` is lower than the install answered before, it
asks for the counts of every hour it keeps and compares them with its own: the
clicks, and the re-clicks, of that hour last answered `stored` or
`already_stored`. Re-clicks that are the same in every field, their second
included, are held as one, so the edge counts them as one.

- An hour with both counts equal is whole.
- An hour with any other count is sent again, all of it: first the clicks of
  every such hour, then the re-clicks. What is held is `already_stored`, the
  rest is stored, and nothing twice.
- An hour is compared once it is over and every click and re-click of it has
  been answered other than `retry`. Until then the counts may differ, or agree
  by chance.
- Hours that start before `clicks_deleted_before` are not compared: the
  install deleted clicks of them itself.
- A click deleted by name (`POST /clicks/delete`) is still counted, and is
  `already_stored` when it is sent again: it does not come back.
- An hour that holds more than the edge's own count after it was sent again
  has clicks the edge kept no record of. There is nothing to send.

`last_stored_at` is not where to resume from. It is when the newest click was
stored, so the first batch the edge sends after the restore moves it past
everything that was lost. Nor are the ids: they are not given out in the order
of time.

## Postbacks

An edge that answers a network's postback itself (202) passes the request on
to the same path here (`/tracking202/static/gpb.php?...`), with its method,
query and body as they came: the install checks the network's token or
signature as it always does, and the edge's key does not stand in for it.
Three headers say it was accepted already:

| Header | Value |
| ------ | ----- |
| `X-P202-Edge-Key` | The edge's key |
| `X-P202-Edge-Delivery` | The edge's own id for the request, 1 to 64 of `A-Z a-z 0-9 _ -`, the same each time it is sent |
| `X-P202-Edge-Accepted-At` | When the edge accepted it, in Unix seconds |

Without a key that works, or without a delivery id, the request is answered
and logged as any other. Never pass on these headers from a visitor or a
network. Send the click before its postback, and send the postback again,
under the same delivery id, after a 5xx or no answer.

The network cannot see what the install answers, so a request it recorded
nothing for is listed on Setup › Inbound Log under **Accepted by your edge,
not recorded here**, in `GET /conversions/undelivered` and by `p202
conversion inbound-log --undelivered`, with the reason and a link to its row of the log.
That covers a refusal, an error, and a sale or a reversal already on file
that the network sent a second time. A delivery sent again is listed by its
latest answer; one that was recorded, or is recorded with **Record it now**,
is not listed. The list holds what the [inbound log](10-conversions.md#inbound-log)
holds, and says so when that dropped some.

## App installs

A Google Play link carries `referrer=p202%3D[[p202_install_token]]`, which
names the click an app install came from ([Android installs](24-android-installs.md)).
For a click it redirects, the edge fills the token itself:

```
<click id>.<mac>
mac = base64url(first 12 bytes of HMAC-SHA256(key, "p202-install-v1|" + click id)), no padding
```

`key` is the 32 bytes `install_token_key` spells in hex. The edge also sets
the token as the visitor's `tracking202itok` cookie, and as
`tracking202itok_a_<campaign id>`, `HttpOnly`, `Secure` and `SameSite=None`,
as the install's links do; that cookie is what lets a landing page's link to
the store name the click. The edge never holds the install's own key, and
the install takes the edge's for edge click ids only.

An install that arrives before its click waits up to 24 hours for it, so an
edge sends its clicks well within a day. After `DELETE /system/edge/key`
every token the edge signed is a `bad_token`, one waiting for its click
included; those the install signed still work.
