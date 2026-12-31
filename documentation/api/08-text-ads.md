# Text Ads API

Manage text ad creatives for tracking copy performance.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/text-ads` | List text ads (paginated) |
| `GET` | `/text-ads/{id}` | Get a single text ad |
| `POST` | `/text-ads` | Create a text ad |
| `PUT` | `/text-ads/{id}` | Update a text ad |
| `DELETE` | `/text-ads/{id}` | Delete a text ad |
| `POST` | `/text-ads/check-copy` | Check ad copy, or saved text ads, against the platforms' limits and rules |

## Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `text_ad_name` | string | Yes | Ad name (max 100) |
| `text_ad_headline` | string | Yes | Ad headline (max 100) |
| `text_ad_description` | string | Yes | Ad description (max 100) |
| `text_ad_display_url` | string | Yes | Display URL (max 100) |
| `aff_campaign_id` | integer | For type 0 | The campaign whose links offer the ad (default 0, refused for type 0) |
| `landing_page_id` | integer | For type 1 | The advanced landing page whose links offer the ad (default 0, refused for type 1) |
| `text_ad_type` | integer | No | 0 (default) a campaign's ad; 1 an advanced landing page's ad |

Auto-generated on create: `text_ad_time` (unix timestamp).

An ad names the record whose links offer it, as Setup › Text Ads requires: a
campaign's ad (type 0) its campaign, an advanced landing page's ad (type 1) a
page with `landing_page_type` 1. A write that leaves it naming none, or a
type 1 ad naming a simple page, is a 422 naming the field. An ad stored that
way before the API checked it saves when re-sent as it is (a full `PUT`, a
sync), so long as the write does not change its type.

## Example

```bash
curl -X POST https://your-domain.com/api/v3/text-ads \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "text_ad_name": "Summer Sale Ad v2",
    "text_ad_headline": "50% Off This Weekend",
    "text_ad_description": "Limited time offer on all products.",
    "text_ad_display_url": "example.com/summer-sale",
    "aff_campaign_id": 12
  }'
```

## Checking ad copy

`POST /text-ads/check-copy` checks ad copy against each ad platform's
character limits and its style and policy rules, and answers what to fix. It
stores nothing and asks no AI model: the checks are rules, so the same copy
gets the same answer. It needs a role with Setup access (the same as Setup >
Check Ad Copy), and a read-only key may call it.

Send exactly one source:

| Field | Type | Description |
| ----- | ---- | ----------- |
| `copy` | string | Pasted copy, at most 1,000,000 bytes: labelled lines (`H1:`, `D1:`, `Path1:`, `Primary text:`, `[pin 1]`, a line of `---` between ads), unlabelled lines, or an export with Headline and Description columns (Google Ads Editor, Microsoft Advertising bulk, CSV, tab- or semicolon-separated) |
| `text_ad_ids` | integer list | Saved text ads of this account, 1 to 300 ids. An id that is not the account's, or a removed ad, is refused naming it |
| `all_text_ads` | boolean | `true` checks every saved text ad of the account, the first 300 by id; `ads_not_checked` counts the rest |

And optionally:

| Field | Type | Description |
| ----- | ---- | ----------- |
| `platforms` | string list | `google`, `microsoft`, `meta`, `tiktok`, `linkedin` (default all five) |
| `keywords` | string list | Up to 5 keywords (80 characters each) the headlines should carry |
| `unlabeled_as` | string | Pasted copy only: what a line with no label is, `auto` (default: 30 characters or fewer is a headline), `headline`, `description` or `primary_text` |

A saved text ad is read as one ad: its headline as headline 1 and its
description as description 1 (its display URL is not checked). An ad with
neither, or with text that is not valid UTF-8, is listed in `skipped`, and so
is a pasted ad of more than 100 lines. At most 300 ads and 10,000 lines are
checked in one request; `ads_not_checked` counts the ads past either limit.
Unknown keys and malformed values, `null` included, are refused with 422,
naming the field.

The answer's `data` holds:

- `summary`: `ads`, `lines`, `lines_to_fix`, `lines_to_check`,
  `over_hard_limit` (refused as written), `cut_off` (shown cut short),
  `style_or_policy`, `style_or_policy_to_fix` and `ad_problems`.
- `ads`: one per ad, with its `label`, `text_ad_id` (null for pasted copy),
  the ad's own `issues` (too few headlines, a missing keyword) and its
  `lines`. Each line has its `role`, `index`, `text`, `pin`, the `counts` for
  each platform field it was checked against (`count`, `limit`, `hard`,
  `over`), a `status` of `fix`, `check` or `fits`, its `issues`
  (`severity`, `code`, `what`, `why`, `fix`), and a `suggested` rewrite where
  a safe change exists, with `suggested_still_over`.
- `fields`: per platform field, how many lines were checked, how many were
  over and the longest.
- `limits`: the limits checked. Google Ads and Microsoft Advertising refuse a
  headline over 30 characters, a description over 90 and a path over 15,
  counting a double-width character as 2, and TikTok refuses ad text over
  100, counted the same way; Meta and LinkedIn cut longer text off.
- `format` (`lines`, `table` or `text_ads`), `skipped` (what could not be
  read) and `ads_not_checked`.

Servers that serve the route list `features.ad_copy_check` in
`GET /capabilities`.

```bash
curl -X POST https://your-domain.com/api/v3/text-ads/check-copy \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"copy": "H1: Trail Running Shoes\nH2: Grip On Wet Rock\nD1: Built for wet trails.", "platforms": ["google"]}'
```
