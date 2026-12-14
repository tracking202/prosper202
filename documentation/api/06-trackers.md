# Trackers API

Manage tracking links that tie campaigns, landing pages, PPC accounts, and rotators together.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/trackers` | List trackers (paginated) |
| `GET` | `/trackers/{id}` | Get a single tracker |
| `POST` | `/trackers` | Create a tracker |
| `PUT` | `/trackers/{id}` | Update a tracker |
| `DELETE` | `/trackers/{id}` | Delete a tracker |
| `POST` | `/trackers/bulk-upsert` | Bulk create/update |
| `GET` | `/trackers/{id}/url` | Get the tracking URL for a tracker |
| `POST` | `/trackers/check-links` | Check links before they go into an ad platform |

## Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `aff_campaign_id` | integer | Yes | Campaign this tracker is for; `0` for a redirector's link (`rotator_id`) or an advanced landing page's, which have none |
| `ppc_account_id` | integer | No | PPC account for cost tracking |
| `text_ad_id` | integer | No | Associated text ad |
| `landing_page_id` | integer | No | Landing page to send traffic to |
| `rotator_id` | integer | No | Rotator for split testing |
| `click_cpc` | decimal | No | Cost per click, 0 to 99.99999 |
| `click_cpa` | decimal | No | Cost per action, 0 to 99.99999 |
| `click_cloaking` | integer | No | `-1` the campaign's setting (default), `0` off for this link, `1` on for this link |
| `tracker_id_public` | integer | No | Public ID, the `t202id` in the tracking link (a free one is chosen if omitted). One another tracker holds, in any account, is a `422`: the click endpoints find a tracker by this id alone, so two sharing one would split each other's clicks |

A tracker costs per click or per action, as the cost type on Get Links
chooses: the redirects charge any tracker with a `click_cpa` per action, so
one holding both would be charged twice. Send one of `click_cpc` and
`click_cpa`; both in one request is a `422`. On an update, setting one
switches the tracker to it and clears the other:

```bash
# A CPC tracker becomes CPA: click_cpc is cleared
curl -X PUT https://your-domain.com/api/v3/trackers/42 \
  -H "Authorization: Bearer YOUR_API_KEY" -H "Content-Type: application/json" \
  -d '{"click_cpa": 3.00}'
```

## Get Tracking URL

`GET /trackers/{id}/url` returns the link to put in your traffic source, built
the way **Setup → Get Links** builds it:

```json
{
  "data": {
    "tracker_id": 42,
    "tracker_id_public": 8837291,
    "direct_url": "https://track.example.com/tracking202/redirect/dl.php?t202id=8837291&adid={ad_id}&c1={placement}&t202kw={keyword}",
    "tracking_params": "?t202id=8837291&adid={ad_id}&c1={placement}&t202kw={keyword}",
    "chatgpt_ads": null
  }
}
```

**ChatGPT Ads.** For a tracker whose traffic source account is on the ChatGPT
Ads source ([Add ChatGPT Ads](04-ppc-networks.md#add-chatgpt-ads)),
`chatgpt_ads` is what to paste into Ads Manager, as Get Links shows it; for any
other tracker it is `null`:

```json
"chatgpt_ads": {
  "destination": "landing_page",
  "destination_url": "https://shop.example.com/sale",
  "tracking_template": "utm_source=chatgpt&utm_medium=paid&utm_campaign={campaign_id}&utm_content={ad_id}&campaign_id={campaign_id}&ad_id={ad_id}&t202id=8837291&t202kw="
}
```

`destination_url` goes in the ad and `tracking_template` in its tracking
settings; ChatGPT appends the template to the URL and fills in `{campaign_id}`
and `{ad_id}`. It adds its click id, `oppref`, to the URL itself, which is why the
template leaves it out: OpenAI refuses a template that sets `oppref`. A tracker with a landing page sends the
visitor straight to the page (`destination` `landing_page`), and the template
carries `t202id` and `t202kw` for the page's landing page code. Any other
tracker's destination is its `dl.php` or `rtr.php` link with only `t202id`
(`destination` `tracking_link`), since ChatGPT fills its macros in the template
only. The link's other variables and tokens (`c1`, a custom variable) follow
in the template; what the template already sets (`utm_source`, `campaign_id`, ...)
is not written twice, and a variable named `oppref` is left out. The source's own `campaign_id` and `ad_id` variables give
those two parameters, so a placeholder you change on Traffic Sources reaches
the template; `utm_campaign` and `utm_content` keep `{campaign_id}` and `{ad_id}`.

**Which link.** A tracker with a landing page links to the landing page's own
URL with `t202id` added to its query (the parameters go before any `#fragment`,
where a browser sends them). A rotator tracker links to
`tracking202/redirect/rtr.php`, any other to `tracking202/redirect/dl.php`.

**The base.** The tracking domain the key's user set in **Settings →
Personal**, or, when none is set, the host this request arrived at — the
address you called the API on, port included — followed by the directory
Prosper202 is installed in. (It was the server's own name and port, which
behind a reverse proxy or a published container port is an address only the
server can reach.) Set a tracking domain before handing links out: the address
you reach the API on is not always one a visitor can.

**The scheme.** `https` unless the install is explicitly http-only. A domain
stored with `https://` or `http://` keeps that scheme, whichever way the request
came; a domain stored without one, or none at all, takes the scheme this
request arrived on, as a proxy that terminates TLS reports it
(`X-Forwarded-Proto` or `Forwarded: proto=`, believed only from a proxy `P202_TRUSTED_PROXIES` lists: Cloudflare when it is not set). Setup › Get Links builds its links on the same rule, so
the page and this endpoint give one URL for the same tracker and request; to
have links on `https://` from a client that calls the API over plain HTTP,
store the domain as `https://track.example.com`.

**The variables.** After `t202id` come the traffic source's custom variables
(set on the traffic source in Setup → Traffic Sources), each as
`parameter=placeholder`, then the built-in tokens. A built-in token is written
only when it has a value, except `t202kw`, which is always present (empty when
nothing fills it). A traffic-source variable named after a built-in token gives
that token its default.

To fill a built-in token, pass it as a query parameter — the value is written
into the link as given, so pass the traffic source's macro:

```
GET /trackers/42/url?t202kw={keyword}&c1=fb&utm_source={source}
```

| Parameter | |
| --------- | - |
| `c1` `c2` `c3` `c4` | Custom tracking values |
| `utm_source` `utm_medium` `utm_campaign` `utm_term` `utm_content` | UTM values |
| `t202ref` | The referring page, when the source passes it |
| `t202b` | The bid, when the source passes it |
| `t202kw` | The keyword |

A value may not contain `&`, `#`, `?`, whitespace or control characters (it
would end the parameter or the URL), and is at most 255 bytes. Any other
parameter is refused with `422` naming it — a misspelled token is not silently
left out of the link.

## Check links

`POST /trackers/check-links` is **Setup → Check Links**: it checks up to 300
links, templates or final URL suffixes the way an ad platform will be handed
them, and holds any that carry `t202id` to your trackers. It reads only and
stores nothing, so a key with `trackers:read` may call it. The complete JSON
body, including escaping, must fit within 1 MiB (1,048,576 bytes). Split
larger batches into multiple requests.

```bash
curl -X POST https://your-domain.com/api/v3/trackers/check-links \
  -H "Authorization: Bearer YOUR_API_KEY" -H "Content-Type: application/json" \
  -d '{"platform": "google", "links": ["https://track.example.com/tracking202/redirect/dl.php?t202id=8837291&gclid=Cj0KCQiA"]}'
```

`platform` is `google`, `microsoft`, `meta`, `tiktok` or `linkedin`; left
out, each link's platform is told from its macros, its `utm_source` or its
template form. Each link comes back with a `status` (`break`, `warn` or
`ok`), its `issues` (each with a `severity`, a `code`, `text`, the `fix`
made for it and a `count` of how many times the problem is in the link),
`fixed` (the link with every fix made, or `null` when
nothing changed or the link would still break), and
`tracker` when its `t202id` is one of yours:

```json
{
  "data": {
    "platform": "google",
    "counts": {"break": 1, "warn": 0, "ok": 0},
    "total": 1,
    "links": [{
      "link": "https://track.example.com/tracking202/redirect/dl.php?t202id=8837291&gclid=Cj0KCQiA",
      "kind": "url",
      "status": "break",
      "issues": [
        {"severity": "break", "code": "clickid", "text": "Has a fixed gclid (Cj0KCQiA), copied from one click. …", "fix": "Removed gclid. Google Ads adds a fresh one per click.", "count": 1}
      ],
      "fixed": "https://track.example.com/tracking202/redirect/dl.php?t202id=8837291",
      "tracker": {"tracker_id": 42, "tracker_id_public": 8837291, "campaign": "Summer offer", "traffic_source": "Google Ads", "traffic_source_account": "Main"}
    }]
  }
}
```

What it checks, by `code`:

- **The link itself**: `invisible` (characters from copying), `trail`
  (punctuation after it), `leadq`, `scheme`, `http`, `short` (a link
  shortener), `space`, `chars`, `amp` (an empty `&&` or a stray `&`),
  `htmlamp` (`&amp;` copied from a page's code), `secondq` (a second `?`),
  `hashfirst` (parameters after `#`), `inner` (a link inside a parameter,
  unencoded), `noval`, `pct`, `plus`, `dup` (a name sent more than once
  with different values: PHP, which Prosper202 runs on, keeps the last),
  `dupsame`, `bracket` (a name Prosper202 reads, such as `c1`, a `utm_` name
  or a click id, sent with brackets as in `c1[]=`: PHP reads it as a list, so
  the click records none of it; a page's own list such as `filter[]=` is left
  alone), `long`, `bare`, `notlink`, `encoding`, `toolong`, and `more` (the
  issues past the first 20, counted).
- **Macros and click ids**: `clickid` (a click id fixed to one value),
  `macroforeign` (another platform's macro), `macrocase`, `macrounknown`,
  `lpurl` (a tracking template without the platform's landing page macro).
- **Analytics**: `utmcase` (`UTM_Source` is not read), `valcase`, `split`
  (one utm value spelled two ways across the links), `channel` and
  `unassigned` (utm values Google Analytics files in another channel, or in
  none), `nosource`, `nomedium`, `nocampaign`, `noutm`. On a Google Ads
  link (or one carrying `gclid`), `nosource` and `channel` are warnings, not
  breaks: with auto-tagging on, Google Analytics takes a linked account's
  clicks' source and medium from the gclid. On a Microsoft Ads link (or one
  carrying `msclkid`), `nosource` is a warning: its auto-tagging of UTM tags
  adds a missing `utm_source`. Both are account settings the check cannot
  see, so the text says what happens with each.
- **Against your trackers**: `notrackerid` (a link to the redirect with no
  `t202id`), `trackerid` (not a whole number), `trackercase` (`T202ID`),
  `notracker` (none of your trackers), `trackercampaign` (its campaign is
  deleted), `trackerredirector` (its redirector is gone), `trackerlanding`
  (its landing page is gone or deleted: a break for an advanced landing
  page, and for a simple one through `pt.php`; a warning otherwise),
  `trackerpath` (the link sends its tracker through a script that cannot run
  it: only `dl.php`, `pt.php` and `rtr.php` read `t202id`; `rtr.php` runs
  only a redirector's tracker, a redirector's runs only through `rtr.php`,
  and an advanced landing page's only through its page or `pt.php`),
  `trackervar` (a variable the traffic source passes is missing),
  `nokeyword` (no `t202kw`), `trackerdomain` (another host than your
  tracking domain).

The answer stays small whatever is pasted. A problem repeated in a link (one
parameter or macro many times) is one issue with its `count`. A link lists
at most 20 issues, worst first; past that the last is a `more` issue whose
`count` is how many are not listed. `params` lists the first 50 parameters
(and `t202id`, `t202kw` and the utm source, medium and campaign wherever
they are) with `params_total`, and `macros` the first 50 macros with
`macros_total`. A `split` issue names three other spellings and counts the
rest, and a value quoted in an issue is cut at 100 characters.

New codes may be added; read `severity` for what to do. The same check runs
in `p202 tracker check-links` and the Tracking202 connector's
`tracker_check_links` tool.

## Example: Create Tracker

```bash
curl -X POST https://your-domain.com/api/v3/trackers \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "aff_campaign_id": 5,
    "ppc_account_id": 1,
    "landing_page_id": 3,
    "click_cpc": 0.45
  }'
```
