# Campaigns API

Manage campaigns.

Campaign and landing-page list and detail calls normally assign missing
public IDs. Starting with 1.9.81, send `X-P202-Skip-Initialization: 1`
to leave those IDs unchanged. The same preference prevents tracking code
lookups from creating missing IDs or initializing postback settings.
A snippet that needs a missing public ID returns a validation error;
list the campaigns or landing pages once without the header to fill it in.
The postback-code response explains a missing token in
`postback_token_withheld`. This preference does not change permissions
or disable explicit writes. Older servers can ignore it.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/campaigns` | List campaigns (paginated) |
| `GET` | `/campaigns/overview` | Every campaign with its figures for a date range |
| `GET` | `/campaigns/{id}` | Get a single campaign |
| `POST` | `/campaigns` | Create a campaign |
| `PUT` | `/campaigns/{id}` | Update a campaign |
| `DELETE` | `/campaigns/{id}` | Delete a campaign |
| `POST` | `/campaigns/setup` | Create a campaign with its category, account, landing page and link |
| `POST` | `/campaigns/{id}/clone` | Copy a campaign's settings into a new one |
| `POST` | `/campaigns/bulk-upsert` | Bulk create/update campaigns |

## Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `aff_campaign_name` | string | Yes | Campaign name (max 50) |
| `aff_campaign_url` | string | Yes | Primary destination URL (max 2048) |
| `aff_campaign_url_2` | string | No | Alternate URL 2 (max 2048; `null` clears it) |
| `aff_campaign_url_3` | string | No | Alternate URL 3 (max 2048; `null` clears it) |
| `aff_campaign_url_4` | string | No | Alternate URL 4 (max 2048; `null` clears it) |
| `aff_campaign_url_5` | string | No | Alternate URL 5 (max 2048; `null` clears it) |
| `aff_campaign_payout` | decimal | Yes | Default payout amount, in your account's currency |
| `aff_campaign_currency` | string | No | The currency the campaign is paid in, one your account could use (default: your account's) |
| `aff_campaign_foreign_payout` | decimal | No | The payout in `aff_campaign_currency`, when that is not your account's (default 0) |
| `aff_network_id` | integer | Yes | Associated network ID |
| `aff_campaign_cloaking` | integer | No | Cloaking enabled (0/1) |
| `aff_campaign_rotate` | integer | No | Rotation enabled (0/1) |
| `attribution_model_id` | integer | No | The attribution model its conversions are credited with, overriding the account default: one of your models (`GET /attribution/models`); `null` or `0` returns it to the default. Anything else, including another account's model, is a `422` |

Auto-generated on create: `aff_campaign_time` (unix timestamp) and `aff_campaign_id_public`,
the id advanced landing-page code and `go.php?acip=` carry: a random digit, the
campaign id, a random digit, as the setup page makes it, so no two campaigns
share one. It is returned with the campaign and can be filtered on. A campaign
that has none (`NULL`, or `0`, which is no id — a setup-page save whose second
write failed, or a row from before the column was filled) is given one the
next time the API reads the account's campaigns (`GET /campaigns`,
`GET /campaigns/{id}`), as the landing-page code endpoint gives one to a
campaign it names; a campaign that has an id keeps it.

**A campaign paid in another currency** takes both payouts: on an account in
euros, `"aff_campaign_payout": 9.20, "aff_campaign_currency": "USD",
"aff_campaign_foreign_payout": 10`. The API converts neither (Setup ›
Campaigns does). Naming another currency with a payout and no
`aff_campaign_foreign_payout` is a `422` from 1.9.80: the payout would be read
as your account's currency, whatever the body named. A payout of `0` needs
none; the campaign is paid what its postbacks send, in its currency. To copy
campaigns from an account that counts in another currency (`p202 import`,
sync), give each its payout in this account's currency first.

**Changing `aff_campaign_url`.** Links redirect to the new URL within three
minutes (with memcached running, the redirect caches a link's row that long).
While MySQL is down, direct links (`dl.php`), landing-page links (`lp.php`)
and offer links (`off.php`) fall back to a URL kept in memcached; the first
click that sees the new URL rewrites it, so an outage sends visitors to the
current primary URL, not the one the link had at its first click, and a
cleared URL disables the fallback (an outage then answers with an error
page). A link that gets no click between the change and an outage still
falls back to its old URL.

**Changing `aff_network_id`.** The reports file each click under the
category its campaign was in when the click was rolled up, so moving a
campaign to another category queues every click it has for the cron job to
roll up again; the breakdowns by category show them under the new one from
its next run (`GET /system/dataengine` counts what is still queued).

## Example: Create Campaign

```bash
curl -X POST https://your-domain.com/api/v3/campaigns \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "aff_campaign_name": "Summer Promo",
    "aff_campaign_url": "https://example.com/go?sid=[[subid]]",
    "aff_campaign_payout": 2.50,
    "aff_network_id": 3
  }'
```

## Set Up a Campaign and Its Link

`POST /campaigns/setup` takes the parts of a tracking link and answers the
link. Each part is the id of one of yours, or an object with the fields its own
`POST` takes for a new one:

| Part | A new one is | Required |
| ---- | ------------ | -------- |
| `aff_network` | a category (`POST /aff-networks`) | With a new campaign |
| `ppc_network` | a traffic source (`POST /ppc-networks`), with its `variables`, a list of up to 50 as `POST /ppc-networks/{id}/variables` takes one | No |
| `ppc_account` | a traffic source account (`POST /ppc-accounts`), on `ppc_network`, or on the traffic source its own `ppc_network_id` names | With `ppc_network` |
| `campaign` | a campaign (`POST /campaigns`) | Yes |
| `landing_page` | a simple landing page (`POST /landing-pages`); without it the link is direct | No |
| `tracker` | the tracker (`POST /trackers`): `click_cpc` or `click_cpa`, `click_cloaking`, `text_ad_id`. Always new, never an id | No |

The setup fills in the ids that join the parts, so a part that sends one
(`campaign.aff_network_id`, `landing_page.aff_campaign_id`, the tracker's, and
`ppc_account.ppc_network_id` beside `ppc_network`) is a `422`. A landing page
named by id must be one of the campaign's, and a category sent beside a
campaign's id must be the campaign's own. A refused field is named by its part:
`landing_page.landing_page_url`. A new traffic source of a name you have already
is a `422` naming that one's id.

Everything new is created in one transaction: a failure in any part leaves
nothing behind. Send an `Idempotency-Key` so a retry after a lost answer
replays it.

```bash
curl -X POST "https://your-domain.com/api/v3/campaigns/setup" \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Idempotency-Key: spring-setup" \
  -H "Content-Type: application/json" \
  -d '{
    "aff_network": 3,
    "ppc_account": {"ppc_account_name": "Spring", "ppc_network_id": 5},
    "campaign": {"aff_campaign_name": "Offer", "aff_campaign_url": "https://offer.example/?s=[[subid]]", "aff_campaign_payout": 12},
    "landing_page": {"landing_page_nickname": "Page A", "landing_page_url": "https://lp.example/a"},
    "tracker": {"click_cpc": 0.25}
  }'
```

It answers `201`. `created` names the new parts, each with its record; a part
named by id is answered by that id. `link` is what `GET /trackers/{id}/url`
answers:

```json
{"data": {"created": ["ppc_account", "campaign", "landing_page", "tracker"],
          "aff_network": {"aff_network_id": 3},
          "campaign": {"aff_campaign_id": 42, "aff_campaign_name": "Offer"},
          "link": {"tracker_id": 9, "direct_url": "https://lp.example/a?t202id=391"}}}
```

(Shortened.) `?dry_run=1` answers `200` with `would_create` and the records as
they would be stored, `null` for the ids and the link, which only a real run
gives. It makes the records and rolls them back, so it finds everything the
setup would refuse. `?staged=1` records it as a proposal with that preview.

The role needs `access_to_setup_section`. The key needs write scope on
`campaigns` and on each kind of record it creates (`aff-networks`, `ppc-networks`,
`ppc-accounts`, `landing-pages`, `trackers`), or stage scope on each to
propose it; the [AI agent limits](32-agent-guard.md) check each kind too. Since 1.9.80, advertised as
`features.campaign_setup`.

### From a template

`template` names an ad platform, a network or both by their `key` in
[`GET /setup/templates`](27-setup.md#setup-templates--get-setuptemplates), and fills in what you leave out:

- `source`: the traffic source with that platform's tokens as its variables, and
  an account on it.
- `network`: the category, and `[[subid]]` in the network's parameter of each
  offer URL that does not carry it. Affise's page does not name its parameter,
  so put `[[subid]]` in the URL yourself; without it the setup is a `422`.

```bash
curl -X POST "https://your-domain.com/api/v3/campaigns/setup" \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Idempotency-Key: spring-template" \
  -H "Content-Type: application/json" \
  -d '{
    "template": {"source": "taboola", "network": "clickbank"},
    "campaign": {"aff_campaign_name": "Offer", "aff_campaign_url": "https://hop.clickbank.net/?affiliate=me&vendor=them", "aff_campaign_payout": 40}
  }'
```

What you send wins: a part you name is used as it is, and a field you send is
left alone. A traffic source, category or account that the template would make
and you have already (by the template's name; for the account, the only one on
the traffic source) is used unchanged and listed in `reused`. When you have more
than one, the setup is a `422` that names their ids, so you can send the one you
mean. The key needs the scope for each part the template fills in, whether or
not it turns out to be there.

The answer adds:

- `template`: `source`, `network`, `missing_variables` (tokens a traffic source
  that was there does not have) and `warnings`.
- `postback`: `url` to give the network, its `notes`, and `auth_mode` and
  `recovered` as `GET /conversions/postback-code` answers them. `incomplete`
  says why the URL has no token: a preview, a proposal applied later, or a key
  without `conversions:write`. `null` without a network.

## Clone a Campaign

`POST /campaigns/{id}/clone` creates a campaign with every setting of this
one: every field in the table above, `payout_mode`, `identity_signals` and
`app_registration_id`. The copy gets its own `aff_campaign_id` and
`aff_campaign_id_public`. The trackers, landing pages, text ads, goals, unit
economics and clicks stay with the source.

The body may name the copy with `aff_campaign_name`; without it the copy takes
the source's name with ` (Clone)` after it, cut to fit 50 characters. It may
also carry `source_version`, the campaign's `version` as the dry run or a `GET`
answered it: if the campaign has changed since, the clone is a `409` and nothing
is created. Any other field is a `422`.

The source is read and the copy written in one transaction, so a failure at
any step leaves nothing behind and the request can be sent again. An
`Idempotency-Key` makes the retry safe when the answer was lost.

```bash
# What the copy would hold; nothing is written
curl -X POST "https://your-domain.com/api/v3/campaigns/42/clone?dry_run=1" \
  -H "Authorization: Bearer YOUR_API_KEY"

curl -X POST https://your-domain.com/api/v3/campaigns/42/clone \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Idempotency-Key: clone-42-spring" \
  -H "Content-Type: application/json" \
  -d '{"aff_campaign_name": "Summer Promo B"}'
```

The clone answers `201` with the new campaign, as a create does. The dry run
answers `200`:

```json
{"data": {"dry_run": true, "action": "clone", "resource": "campaigns",
          "source_id": 42, "source_version": "5f0c…", "record": {"aff_campaign_name": "Summer Promo (Clone)", "aff_campaign_payout": 2.5}}}
```

(`record` holds every field; two are shown.) A campaign that is not yours is a
`404`. One whose category was removed is a `422` on `aff_network_id`. With
`?staged=1` the clone is recorded as a proposal whose `preview` is the dry
run's answer and which keeps its `source_version`: applying it after the
campaign changed is a `409`, so stage it again. Since 1.9.80, advertised as `features.campaign_clone`.

## Every Campaign with Its Figures

`GET /campaigns/overview` answers one row per campaign: the record
`GET /campaigns` answers, with `total_clicks`, `total_click_throughs`,
`total_leads`, `total_income`, `total_cost`, `total_net`, `epc`, `avg_cpc`,
`conv_rate`, `roi` and `cpa` for a window. The figures are the campaign
breakdown's (`GET /reports/breakdown?breakdown=campaign`): each row states its
`currency`, and one that also earned in another lists it in `other_currencies`
and has no `total_net`, `epc` or `roi` (see [Reports](11-reports.md)). A
campaign with no clicks in the window is listed with `0`s, where the breakdown
leaves it out.
A removed campaign is not listed.

| Parameter | Meaning |
| --------- | ------- |
| `period`, `time_from`, `time_to` | The window, as in the [reports](11-reports.md) (all time without one) |
| `show` | Which clicks count: `all` (default), `real`, `filtered`, `filtered_bot`, `leads` |
| `q`, `filter[<field>]` | Which campaigns, as on `GET /campaigns` |
| `sort`, `sort_dir` | A field `GET /campaigns` sorts by, or any figure above |
| `limit`, `offset` | The page: 50 rows by default, 500 at most |

Any other parameter is a `422`, the reports' other filters included.

```bash
curl -H "Authorization: Bearer YOUR_API_KEY" \
  "https://your-domain.com/api/v3/campaigns/overview?period=last7&sort=total_net&sort_dir=desc"
```

```json
{"data": [{"aff_campaign_id": 42, "aff_campaign_name": "Summer Promo", "total_clicks": 180, "total_net": 61.5},
          {"aff_campaign_id": 57, "aff_campaign_name": "Not started", "total_clicks": 0, "total_net": 0}],
 "truncated": false, "pagination": {"total": 2, "limit": 50, "offset": 0},
 "currency": "USD", "other_currencies": []}
```

(Rows are shortened.) The key needs read scope on `campaigns` and `reports`,
and the role `access_to_setup_section`. A role without
`access_to_campaign_data` gets the clicks, leads and money as `null`, with
`masked: true`. Since 1.9.80, advertised as `features.campaign_overview`.

## Bulk Upsert

`POST /campaigns/bulk-upsert` accepts an array of campaign objects. Requires an `Idempotency-Key` header.

The key identifies one batch. Retrying it with the same rows replays the
recorded response instead of re-applying them; reusing a key for anything
else — different rows, or a different endpoint — is refused with `422`, so
mint a new key for a new batch. A retry sent while the first request is still
running is a `409` (`idempotency_in_flight`): wait and send it again. If the
first request died part-way, retries are a `409` (`idempotency_indeterminate`)
once five minutes have passed: read the records, then send the missing rows
under a new key. No row is stored twice either way.

Rows without an `aff_campaign_id` (or `id`) are created and must include all
required fields. Rows with an existing ID are updated and may send only the
fields being changed.

Each row is answered in `data` (`created`, `updated`, `skipped` or `error`,
with `field_errors` for a refused field) and counted in `summary`. A row
answered `"retryable": true` was not stored, for a reason that is not its own
(a lock conflict with another write, or a database failure): send it again
under a new `Idempotency-Key`. One answered `"unconfirmed": true` may or may
not be stored: look it up first (see
[Request Bodies](00-api-integrations.md#request-bodies)).

```bash
curl -X POST https://your-domain.com/api/v3/campaigns/bulk-upsert \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Idempotency-Key: unique-request-id" \
  -H "Content-Type: application/json" \
  -d '[
    { "aff_campaign_name": "Campaign A", "aff_campaign_url": "https://...", "aff_campaign_payout": 1.50, "aff_network_id": 3 },
    { "aff_campaign_name": "Campaign B", "aff_campaign_url": "https://...", "aff_campaign_payout": 2.00, "aff_network_id": 3 }
  ]'
```
