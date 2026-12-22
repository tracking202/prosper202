# Campaigns API

Manage campaigns.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/campaigns` | List campaigns (paginated) |
| `GET` | `/campaigns/overview` | Every campaign with its figures for a date range |
| `GET` | `/campaigns/{id}` | Get a single campaign |
| `POST` | `/campaigns` | Create a campaign |
| `PUT` | `/campaigns/{id}` | Update a campaign |
| `DELETE` | `/campaigns/{id}` | Delete a campaign |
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
| `aff_campaign_payout` | decimal | Yes | Default payout amount |
| `aff_campaign_currency` | string | No | Currency code (max 3) |
| `aff_campaign_foreign_payout` | decimal | No | Foreign currency payout (default 0) |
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

## Every Campaign with Its Figures

`GET /campaigns/overview` answers one row per campaign: the record
`GET /campaigns` answers, with `total_clicks`, `total_click_throughs`,
`total_leads`, `total_income`, `total_cost`, `total_net`, `epc`, `avg_cpc`,
`conv_rate`, `roi` and `cpa` for a window. The figures are the campaign
breakdown's (`GET /reports/breakdown?breakdown=campaign`), and a campaign with
no clicks in the window is listed with `0`s, where the breakdown leaves it out.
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
`masked: true`. Since 1.9.82, advertised as `features.campaign_overview`.

## Bulk Upsert

`POST /campaigns/bulk-upsert` accepts an array of campaign objects. Requires an `Idempotency-Key` header.

The key identifies one batch. Retrying it with the same rows replays the
recorded response instead of re-applying them; reusing a key for anything
else — different rows, or a different endpoint — is refused with `422`, so
mint a new key for a new batch.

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
