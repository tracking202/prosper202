# Referral API

Prosper202 can put a **referral token** on the links it sends visitors out on.
The token carries the install's id, the click id and the start of a hash of the
click's record, so what the click was cannot be changed after the visitor has
left. Around it:

- the **event ledger** chains every click's and conversion's hash to the one
  before, so an entry changed later shows;
- a **claim** is a signed list of the clicks you sent one merchant in a period;
- a **receipt** is a merchant's signed statement that an order was credited to a
  token, and an **acknowledgement** that a token arrived;
- the **registry** answers which domain a token's referrer id belongs to.

When they disagree, a merchant's receipt outranks a network's postback, and a
postback outranks your own claim. None of them records or changes a conversion.

All of it is free.

## The token

```
0107c9304489-940418-f9d7d6c2516d3cd
referrer id  click  start of the hash
```

It is at most 40 characters of `0-9`, `a-f` and `-`. Two ways to send it:

- put **`[[t202ref]]`** in the campaign URL. It always fills in the token.
- set `emit_token` to true. `[[subid]]` then fills in the token in place of the
  bare click id, in every one of the account's links.

`emit_token` is off until you set it, here or on Account › Referral tokens. Networks return whatever they were sent, so
turn it on once you know your network's subid field takes 40 characters and
hyphens. Everything in Prosper202 that reads a returned subid (postbacks,
pixels, payment notifications, revenue uploads, imports, the API and the CLI)
takes the token and the bare id alike. A token another install made is not
taken as a click id of yours.

Traffic source pixels and postbacks still carry the bare id, and so do links a
landing page's own script fills in (PurLinks). A click with no token (an id over
11 digits, or a record that could not be made) is sent with its bare id.

`t202ref` in the query of a tracking link is something else: the referring URL
you pass in.

## Endpoints

Every route except the public ones needs the role permission
`access_to_campaign_data`: a record holds a click's cost and payout. The scope
area is `referral`.

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/referral/settings` | The account's and the install's settings |
| `PUT` | `/referral/settings` | Change the ones sent |
| `GET` | `/referral/key` | The public key document |
| `POST` | `/referral/key/rotate` | Admin. A new signing key; `{"revoke": true}` if the old one leaked |
| `GET` | `/referral/ledger` | The ledger's length, head, and last signed and witnessed entry |
| `GET` | `/referral/ledger/verify` | Admin. Recompute the chain and check every record and signed head |
| `GET` | `/referral/clicks/{click}` | One click's record, nonce, token, receipts, conversions and acknowledgements, by click id or token |
| `GET` | `/referral/claims` | The account's claims, newest first (`limit` 1 to 500) |
| `POST` | `/referral/claims` | Sign a claim (takes `Idempotency-Key`) |
| `GET` | `/referral/claims/{id}` | One claim with its signed document |
| `GET` | `/referral/receipts` | Filed documents, newest first (`click_id`, `kind` receipt or ack, `limit`) |
| `GET` | `/referral/resolve/{referrer}` | A referrer id's domain and keys, from this install's registry and then the one it is set to ask |
| `POST` | `/referral/register` | Admin. List this install's keys at `registry_url` |

Public, with no key:

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/.well-known/referral-keys/` (below the install's own directory) | The key document |
| `POST` | `/tracking202/static/receipt.php` | File a merchant's receipt or acknowledgement |
| `GET` | `/referral/registry/{referrer}` | The registry's entry, while `registry_open` is true |
| `POST` | `/referral/registry` | A signed registration: list the keys the domain it names publishes. `POST /referral/register` makes and sends one |

## Settings

| Field | Whose | Meaning |
| ----- | ----- | ------- |
| `emit_token` | The account's; needs `access_to_setup_section` | `[[subid]]` fills in the token. Default false |
| `ledger_enabled` | The install's; admin | Clicks and conversions are chained. Default true |
| `witness_url`, `witness_public_key` | The install's; admin | Where signed heads are sent, and the base64 Ed25519 key its answers are checked with. Set together. Default none |
| `registry_open` | The install's; admin | Serve `/referral/registry`. Default false |
| `registry_url` | The install's; admin | The registry `resolve` and `register` ask. Default none |

`referrer_id` is read-only, and null until the cron job has made the key.

## The ledger

The cron job writes it, a click about five minutes after it happened, so nothing
on a visitor's path waits for it. It starts when the install first runs 1.9.83:
earlier clicks are not in it. A head is signed every few minutes while there is
something new.

An entry holds only a hash. The record it was made from holds the click's
campaign, traffic source, landing page, cost, payout, bot and filter verdict, and
no address, browser or keyword. Deleting a click or an account deletes its
records and leaves the chain whole.

It takes about 500 bytes of disk for each click and each conversion. An install that
would rather not keep it sets `ledger_enabled` to false.

`verify` answers `intact` and a list of `problems`, each naming an entry. It finds
an entry changed, removed or put in, a record that is no longer the one committed
to, and a signed head the chain does not lead to. Somebody with the database and
the server can still remake the whole chain and its signatures. That is what a
witness is for: it signs the time it saw a head, and its key is not on this
server. No witness is set, and Prosper202 runs none yet.

A record says what was true when it was made. A cost or payout corrected later is
not written to the ledger.

## Claims

```json
{"merchant": "shop.example", "time_from": "2026-12-01", "time_to": "2026-12-07", "campaign_ids": [7]}
```

`time_from` and `time_to` are Unix seconds, a `YYYY-MM-DD` day in the account's
time zone, or a time with its offset; `time_to` is at least 10 minutes ago. Name
the campaigns whose clicks went to that merchant, 1 to 100. A claim holds at most
5,000 clicks: split a longer period. Bots and filtered clicks are left out unless
`include_excluded` is true. `clicks_without_record` counts clicks that could not
be signed for (sent before the ledger started, or while it was off).

`document` is what you send the merchant. It is evidence of what you say you sent,
and a merchant that kept the tokens can check it click by click.

## Receipts

A merchant posts a signed envelope to `/tracking202/static/receipt.php`. Prosper202
checks the token, reads the merchant's keys from
`https://<merchant>/.well-known/referral-keys/`, checks the signature and files
the document against the click. Keys are kept for an hour, and up to a day when
the merchant's server does not answer.

| Status | Meaning |
| ------ | ------- |
| 201 | Filed |
| 200 | This document was already filed |
| 400 | Not a document it takes; `field` names what is wrong. A document with a buyer's details is one |
| 403 | Not signed by a key the merchant publishes |
| 404 | The token is not one of this install's, or its click has been deleted |
| 409 | Another document for this order, or this token's acknowledgement, is already filed |
| 413 | Too large |
| 429 | Too many requests from this address |
| 503 | The merchant's keys could not be read; send it again |

## Rotating the key

`POST /referral/key/rotate` makes a new key, signs its hand-over with the old one
and keeps the referrer id, so tokens already sent stay yours. Documents the old
key signed still verify. With `"revoke": true` they do not: use it when the key
leaked, and sign the claims you still need again.

## The registry

An install with `registry_open` true serves a registry: it reads the keys from the
domain a registration names and answers by referrer id. The registration is signed
by the referrer's newest key, so a copy of a key document on another domain is
refused, whoever registers first. It is good for 10 minutes. Entries are read again
once a day.

To be listed somewhere, set `registry_url` and call `POST /referral/register`. The
domain listed is the install's tracking domain (My Account › Personal Settings of
the first user), which must serve the install from its top directory over HTTPS.
The install signs the registration itself. After a change of tracking domain or a
key rotation, call it again: the id moves to the new domain at once. The server's
clock has to be within 10 minutes of the registry's.
