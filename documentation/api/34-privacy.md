# Privacy API

Answers a person who asks what you hold about them, or asks you to delete it.

| Method | Path | Scope | |
| ------ | ---- | ----- | - |
| `POST` | `/privacy/export` | `privacy:read` | everything the account holds about one person |
| `POST` | `/privacy/delete` | `privacy:write` | deletes it; `?dry_run=1` shows what would go |
| `GET` | `/privacy/requests` | `privacy:read` | the record: every export and deletion, and what visitors asked for |
| `POST` | `/privacy/requests/dismiss` | `privacy:write` | turns down requests visitors sent; deletes nobody's data |

All need the role permission `access_to_campaign_data`, and dismissing also
`access_to_update_section`. Deleting needs that and
`delete_individual_subids`, as Update › Delete Subids does.

## Naming the person

Send exactly one of:

| Field | |
| ----- | - |
| `visitor_id` | their `p202vid` cookie, 32 hex characters. The tracking domain's privacy page shows it to them. |
| `click_id` | one of their clicks |
| `email_sha256` | SHA-256 of the trimmed, lower-case address, in hex. Send the hash, never the address: `email` is refused. |
| `request_id` | a deletion they asked for on the privacy page, from `GET /privacy/requests` |

A person is what proof ties together, in this account only:

- the clicks that came with one browser's own `p202vid` cookie;
- a customer a click or conversion names by a signed `cust` or through your
  authenticated API, and that customer's other clicks named the same way;
- the cookies those clicks came with, followed until nothing new is found.

An unsigned `cust` on a pixel, and a landing page's `p202lpid`, tie nothing:
anyone can send the first and copy the second into a link. Neither does a
click that two browsers' cookies came with. What only those reach is not
silently dropped: `left_out` in every answer has a row for it.

| `left_out` | |
| ---------- | - |
| `what` | `customers`, `clicks` or `shared signals` |
| `count` | how many |
| `ids` | up to 100 of them |
| `why` | why it was not followed, and what to send if it is theirs |

When you know it is the same person, send `include_linked: true` beside the
field that names them. It follows every link, so check first: whoever made the
link chose what it points to. A cookie or customer id that joined more than 20
visitors is many people's and is never followed; its row says `shared signals`.

A signed customer id proves which customer it is, not whose browser sent it.
Someone who holds another person's signed link can tie their own click to that
customer. People who share a browser are one person here. Read the check
before you delete.

**Know who is asking.** The API trusts the key's holder to have verified that
the person asking is the one the click, cookie or address belongs to. A
visitor who asks through the privacy page proves only the cookie their
browser holds.

## Export

```bash
curl -X POST "$P202/api/v3/privacy/export" -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" -d '{"click_id": 940001}'
```

`data` holds `clicks`, `conversions`, `hashed_contacts` (the SHA-256 hashes of
an email or phone sent with a sale), `consent` (choices on your consent banner), `identity` (which kinds of signal linked each click, never the
hashes), `app_installs` and `customers` (the record, aliases, custom fields,
revenue and engagement events), with `left_out`. Nobody found is empty lists,
not an error. A person with more than 2,000 clicks gets 2,000 and `complete:
false`. An export for a `request_id` holds what that request found when it was
sent, though the visitor's cookie links nothing any more.

## Delete

Check first, then send the same body without `dry_run`:

```bash
curl -X POST "$P202/api/v3/privacy/delete?dry_run=1" -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" -d '{"email_sha256": "<64 hex>"}'
```

| Goes | How |
| ---- | --- |
| Clicks | every row of each click, as `POST /clicks/delete` |
| Conversions | marked deleted, with the address and browser blanked; pending postbacks are cancelled and sent ones get a retraction record |
| Customers | name, contact, aliases, custom fields, engagement events and tokens, as `DELETE /ltv/customers/{id}`; webhooks hear `customer.updated` with `erased: true`. They go with the last of the person's clicks |
| Identity graph | the person's signals and visitor rows |
| Logs | the inbound log's rows and the kept postbacks for their clicks, and webhook deliveries that name their click or customer, sent or still waiting |

| Stays | Why |
| ----- | --- |
| Revenue events and subscriptions | your totals; the customer they are under has no name, contact or alias |
| The transaction ID and amount of a deleted conversion | your record against the network's; reports leave it out |
| A click an app install was matched to | the install's goals count from it. Its visitor link, ad click ids and referring page go, and its address is shortened; so do the install's address, referrer and what the app sent. |
| What an app sent, while its install is still being checked | the check reads it. Send the click's `click_id` again once the check is over. |
| What was already sent | ad platforms, webhook receivers and your own backups keep their copies. Ask them yourself. |

`kept` in the answer counts each of those but the last. One request takes
2,000 clicks. `complete` is true only when the person was read again after the
deletion and nothing of theirs was left; when it is false, or the deletion
stopped part way, send the same request again until it is true.

## The record

Every export and deletion is written down before it runs: who ran it, when,
its `state` (`started`, `done`, `partial`, `failed`, `dismissed`) and how many clicks,
conversions and customers it covered. A check (`dry_run`) is not. The person
is held only as `subject_hash`, a hash made with the account's own key; after
the key is replaced (every 400 days) nothing can match it to anyone.

`?state=received` lists what visitors asked for on the
privacy page and nobody has carried out yet. Send its `request_id` to
`/privacy/delete`. Deleting the person by another field also closes the
requests they sent.

An account holds 1,000 waiting requests. A visitor who asks when it is full is
opted out all the same, and shown the visit numbers to send you, which are
click ids. Turn down requests that name nobody with

```json
POST /api/v3/privacy/requests/dismiss
{"request_ids": [12, 13]}
```

`dismissed` lists those that were waiting, `not_waiting` the rest. What a
request held to find its person goes with it, so a dismissed one cannot be
carried out (409).

`visitor_page` in the answer is the address of that page.

## The visitors' page

`tracking202/static/privacy.php` on your tracking domain is for the people
whose clicks you track. Link to it from your privacy policy. It loads nothing
from any other server, and shows the visitor:

- the id their browser carries (`p202vid`), or that it carries none;
- **a copy** of the visits made under that very id: time, address, location,
  device, referring page, keyword, their consent answers and when a
  conversion was recorded. Not your campaigns or amounts, and not the
  person's other devices or customer record, which someone sharing the
  browser could otherwise read. Up to the newest 500 visits of each account;
- **an opt-out**: the id is removed from the browser, withdrawn in every
  account that holds it (as [a refusal](../features/consent.md) is), and a
  `p202optout` cookie, the same for everyone, makes every later click of that
  browser a refusal for 13 months, whatever a link or banner says;
- **a request to be deleted**, which also opts them out. It deletes nothing
  by itself: it waits under `?state=received` for you, with up to 20,000 of
  that browser's visits, since a cookie proves
  a browser and not a person, and a deletion takes your conversions with it.

A visitor with several browsers, or who clicked links on several of your
tracking domains, opens the page in each. A landing page on another site than
your tracking domain does not see the opt-out in a browser that blocks
third-party cookies; Global Privacy Control reaches those too. An address
may open the page 60 times and press its buttons 10 times a minute.

CLI: `p202 privacy export|delete|requests|dismiss`
([Go CLI](../cli/10-go-cli.md)).
