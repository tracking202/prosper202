# Referral token, claim and receipt: specification v1

Three objects let a referrer and a merchant compare notes without trusting each
other's database:

- a **token** on the outbound link, which commits the referrer to its click
  record before anyone knows whether a sale happens;
- a **claim**, signed by the referrer: these clicks were sent to this merchant;
- a **receipt**, signed by the merchant: this order was credited to this token.

An **arrival acknowledgement** is a smaller merchant-signed statement: this
token was seen at this time.

The key words MUST, MUST NOT, SHOULD and MAY are used as in RFC 2119.

## 1. Evidence ranking

When documents disagree, the one signed by the party with the least reason to
overstate wins:

1. a merchant-signed receipt;
2. a network-signed postback;
3. a referrer-signed claim.

A claim locates a discrepancy; only a receipt settles it. A signature proves who
wrote a document and that it has not changed since. It does not prove that what
it says was true.

## 2. Hashing

`H(label, f1, …, fn)` is SHA-256 over the label and the fields, each written as
its length in bytes (4 bytes, unsigned, big-endian) followed by its bytes. The
label is ASCII and separates the uses below, so a hash made for one can never be
read as another. Numbers are written as decimal ASCII with no sign or leading
zero. Hex is lower case.

| Label | Fields | Used for |
|---|---|---|
| `p202.key.v1` | public key (32 bytes) | key id: the first 16 hex characters |
| `p202.referrer.v1` | first public key (32 bytes) | referrer id: the first 12 hex characters |
| `p202.record.v1` | nonce (16 bytes), record | commitment (32 bytes) |
| `p202.order.v1` | merchant, order number | order hash (64 hex characters) |
| `p202.ledger.v1` | sequence, kind, sealed-at, commitment, previous entry hash | ledger entry |

The previous entry hash of the first ledger entry is 32 zero bytes.

## 3. Signatures

Every signed document is a DSSE v1 envelope signed with Ed25519:

```json
{
  "payloadType": "application/vnd.prosper202.receipt.v1+json",
  "payload": "<base64 of the JSON document's bytes>",
  "signatures": [{"keyid": "<key id>", "sig": "<base64 of the 64-byte signature>"}]
}
```

The signature covers `DSSEv1 <len type> <type> <len payload> <payload>`, with
lengths in decimal ASCII and the payload as raw bytes. The type is part of what
is signed, so a signed acknowledgement cannot be replayed as a receipt.

A verifier MUST check the signature over the decoded payload bytes before it
parses them, MUST refuse a payload type it did not ask for, and MUST NOT
re-encode the JSON to check it. An envelope carries exactly one signature.

| Document | Payload type |
|---|---|
| Key document hand-over | `application/vnd.prosper202.key-handover.v1+json` |
| Claim | `application/vnd.prosper202.claim.v1+json` |
| Arrival acknowledgement | `application/vnd.prosper202.ack.v1+json` |
| Receipt | `application/vnd.prosper202.receipt.v1+json` |
| Ledger checkpoint | `application/vnd.prosper202.checkpoint.v1+json` |
| Witness statement | `application/vnd.prosper202.witness.v1+json` |
| Registration | `application/vnd.prosper202.registration.v1+json` |

## 4. The token

```
<referrer id>-<click id>-<commitment prefix>
0107c9304489-940418-f9d7d6c2516d3cd
```

- referrer id: 12 hex characters;
- click id: 1 to 11 decimal digits, no leading zero;
- commitment prefix: the first 15 hex characters of the click's commitment.

A token is at most **40 characters** and uses only `0-9`, `a-f` and `-`. It
needs no URL encoding and survives a field that folds case: a reader lower-cases
it before reading. A click whose id has more than 11 digits is sent with its
bare id.

A bare numeric subid is still valid everywhere. It earns no receipt.

A reader MUST refuse a token whose referrer id is not its own.

Whoever files a merchant's document against a click MUST compare the prefix with
the click's commitment and refuse a token that differs. A referrer that only
wants the click id back, as when a network's postback returns the subid, MAY use
the click id without that comparison: a bare id in the same field would be
believed too.

### What the commitment covers

The record is a JSON document with these keys in this order, no spaces, amounts
as decimal strings:

```json
{"v":1,"type":"click","click":940418,"account":1,"at":1792570000,"campaign":7,"source":3,"landing_page":0,"cost":"0.25000","payout":"40.00000","bot":false,"filtered":false}
```

It holds no address, user agent or other personal data. The 16-byte nonce is
random and private until the referrer chooses to disclose the record, so nobody
can work the record out from the token by guessing.

### What the prefix does and does not prove

Fifteen hex characters are 60 bits. Finding a different record for a token that
has already been sent takes about 2^60 hashes. Preparing two records that share
a prefix *before* sending the token takes about 2^30, which is easy. The token
alone therefore does not stop a referrer who planned ahead; the full 32-byte
commitment in the signed ledger, once a witness has timestamped it, does.

The referrer id is 48 bits. It is a name, not proof of identity: identity is the
full key in the key document.

## 5. Keys

Each party publishes its keys on its own domain:

```
https://<domain>/.well-known/referral-keys/
```

An install in a subdirectory publishes below that directory.

```json
{
  "v": 1,
  "referrer": "0107c9304489",
  "receipt_endpoint": "https://track.example/tracking202/static/receipt.php",
  "keys": [
    {"id": "…", "alg": "Ed25519", "public": "<base64>", "from": 1792000000, "until": null, "handover": null}
  ]
}
```

A merchant's document carries `"merchant": "<domain>"` in place of `referrer`
and `receipt_endpoint`.

- Keys are listed oldest first. The referrer id is derived from the first, so it
  survives rotation.
- Every later key carries `handover`: an envelope signed by the key before it,
  whose payload is `{"v":1,"id":"<new key id>","public":"<new key>","from":<unix time>}`.
  A verifier MUST check the whole chain.
- `until` is when a key stopped signing. Documents it signed before then stay
  valid.
- `"revoked": true` marks a key that leaked. `until` is not enough for one,
  since whoever holds it can write any date. A verifier MUST refuse every
  document signed by a revoked key, apart from its hand-over to the next.
- A document lists at most 50 keys.
- A document is fetched over HTTPS, without following redirects.

## 6. The claim

Payload type `…claim.v1+json`:

```json
{
  "v": 1,
  "referrer": "0107c9304489",
  "merchant": "shop.example",
  "from": 1792540800,
  "to": 1792627199,
  "issued_at": 1792630000,
  "clicks": [
    {"click": 940418, "at": 1792570000, "commitment": "<64 hex>", "token": "0107c9304489-940418-f9d7d6c2516d3cd"}
  ]
}
```

A merchant that holds a token compares its last part with the first 15
characters of `commitment`. `token` is the token that belongs to the click,
whether or not the link carried it. It is null only for a click whose id is too
long for one (section 4).

A claim is for clicks, not orders, and says nothing about sales. An install
signs at most 5,000 clicks in one claim and splits a longer period.

## 7. The arrival acknowledgement

```json
{"v": 1, "merchant": "shop.example", "token": "0107c9304489-940418-f9d7d6c2516d3cd", "seen_at": 1792570003}
```

A merchant sends one acknowledgement per token.

## 8. The receipt

```json
{
  "v": 1,
  "merchant": "shop.example",
  "order": "<64 hex>",
  "amount": "120.00",
  "currency": "USD",
  "completed_at": 1792573320,
  "credited": {"token": "…", "rule": "last-link"},
  "touches": [{"token": "…", "at": 1792570003}, {"agent": "example-agent", "at": 1792570100}],
  "agent": {"declared": "example-agent", "verdict": "human-directed-agent"},
  "network_click_id": null
}
```

- One receipt per order. `order` is `H("p202.order.v1", merchant, order number)`,
  so two referrers shown the same order can see that it is the same one.
- `credited.rule` states why this token was credited, for the parties that were
  not.
- `touches` lists every observed touch, agents included, 100 at most. Each names
  a `token` or an `agent`, and not both. The tokens may be other referrers'.
- `amount` is a decimal string of at most five decimals and `currency` three
  capital letters. `touches`, `agent` and `network_click_id` MAY be left out.
- A receipt MUST NOT carry the buyer's name, address, email address, phone
  number or IP address, or the plain order number. A receiver MUST refuse a
  document with a key this section does not name.

Order numbers are often short and sequential, so the hash hides them from a
casual reader and not from someone who tries them all.

## 9. The receipt endpoint

`POST` the envelope as `application/json` to the `receipt_endpoint` of the
token's referrer. The same endpoint takes acknowledgements; the payload type
says which it is.

The receiver finds the merchant's keys at the domain the document names, checks
the signature, checks the token, and files the document against the click. It
SHOULD look the token up before it fetches anything, so that a stranger cannot
make it fetch addresses of their choosing. A document dated more than 10 minutes
ahead of the receiver's clock, or more than 10 minutes before its click, is
refused.
Filing a receipt never records or changes a conversion.

| Status | Meaning |
|---|---|
| 201 | Filed |
| 200 | This exact document was already filed |
| 400 | Not a well-formed envelope or document |
| 403 | The signature does not verify under the merchant's published keys |
| 404 | The token names no click here |
| 409 | A different document for this order (or, for an acknowledgement, this token) is already filed |
| 413 | The body is too large |
| 429 | Too many requests from this address |
| 503 | It could not be checked now; send it again |

## 10. The ledger

Each click and conversion has a record (section 4) and one ledger entry, which
holds the record's commitment and never the record. Entries are numbered from 1
with no gaps, and each hash covers the one before. Deleting a click's record and
nonce, for privacy or retention, leaves its commitment in place, so the chain
still verifies and the entry no longer says anything about anyone.

A conversion's record is:

```json
{"v":1,"type":"conversion","conversion":5012,"click":940418,"account":1,"at":1792573320,"campaign":7,"amount":"40.00000","currency":"USD","payable":true,"source":"postback","reverses":null}
```

`reverses` is the conversion a refund undoes, and a refund's `amount` is
negative. A record states the event as it stood when it was committed; version 1
has no entry for a later correction of a cost or a payout.

A checkpoint is a signed `{"v":1,"referrer":…,"seq":…,"head":"<64 hex>","at":…}`:
the sequence and hash of the newest entry.

### The witness

A chain alone cannot show that all of it was not made again yesterday. A witness
is somebody else who saw a checkpoint and says when. The referrer posts the
checkpoint envelope as JSON to the witness, which answers with an envelope of its
own, signed by its own key:

```json
{"v": 1, "checkpoint": "<SHA-256 of the posted body, 64 hex>", "at": 1792573401}
```

The referrer keeps the statement beside the checkpoint. It fixes everything up to
that entry: a record changed later no longer matches a commitment the witness
dated.

## 11. The registry

A registry answers which domain a referrer id belongs to. The referrer sends it a
registration, `POST` with the envelope (section 3) as the body, signed by its
newest key:

```json
{"v": 1, "referrer": "0107c9304489", "domain": "track.example", "at": 1792630000}
```

`at` is when it was signed. The registry reads the key document at `domain` itself
and stores it under the referrer id. `GET …/<referrer id>` answers:

```json
{"data": {"referrer": "0107c9304489", "domain": "track.example", "document": {"v": 1, "keys": []}}}
```

- An id belongs to the first key it was registered with. Another key whose id
  happens to be the same is refused.
- A key document is public, so a copy on another domain proves nothing. The
  registry MUST refuse a registration that is not signed by the newest key in the
  document it read, that key not being revoked, or whose `referrer` is not that
  document's. The domain in the payload is only a claim until then.
- It MUST refuse a registration whose `at` is more than 600 seconds from its own
  clock, and one that would move an id to another domain unless its `at` is later
  than that of the newest registration it took for the id. A registration
  sent again later therefore changes nothing.
- A later document for an id MUST begin with the keys already registered. Read
  from the listed domain, it MUST NOT trust a key again that was revoked. After a
  move the new domain's document says which keys are revoked: `revoked` is not
  signed, and the domain left behind may belong to somebody else by then.
- Before it moves an id, the registry SHOULD read the listed domain once more and
  refuse the move when that domain publishes a later key than the new one does: a
  replaced key may be in other hands.
- The registry vouches for the domain, not for the party. Whoever asks MUST check
  that the document's first key gives the id asked for.

## 12. Test vectors

`tests/fixtures/referral/spec-v1-vectors.json` holds keys, hashes, a token, a
claim, an acknowledgement, a receipt, two ledger entries, a checkpoint, a
witness's statement and a registration, with documents a verifier has to refuse. The examples above
are taken from it.
