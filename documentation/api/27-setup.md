# Setup API: templates, landing-page code, pixels and postbacks, traffic-source variables and pixels

What the UI's Setup section hands out and edits beyond its CRUD records, so an
agent can finish a landing-page tracker or a conversion-tracking setup without
the web UI:

| Method | Path | The Setup page |
| ------ | ---- | -------------- |
| `GET` | `/setup/progress` | Home › Get started |
| `GET` | `/setup/tracking-check` | Help › Is my tracking working? |
| `POST` | `/setup/tracking-check` | Help › Run a test; with `url`, Postback / Pixel › Send a test conversion |
| `GET` | `/landing-pages/{id}/code` | Get LP Code (simple and advanced) |
| `POST` | `/landing-pages/{id}/check` | Get LP Code's "Check my page": whether the page at the saved URL carries its code |
| `GET` | `/{resource}/{id}/uses` | Where an offer, network, traffic source or account, landing page or text ad is used |
| `GET` | `/conversions/postback-code` | Postback / Pixel |
| `GET` | `/setup/templates` | Start from a Template |
| `GET` | `/ppc-networks/{id}/variables` | Traffic Sources › variables |
| `POST` | `/ppc-networks/{id}/variables` | |
| `PUT` | `/ppc-networks/{id}/variables/{variableId}` | |
| `DELETE` | `/ppc-networks/{id}/variables/{variableId}` | |
| `GET` | `/ppc-accounts/{id}/pixels` | Traffic Sources › account › Advanced (pixels) |
| `POST` | `/ppc-accounts/{id}/pixels` | |
| `PUT` | `/ppc-accounts/{id}/pixels/{pixelId}` | |
| `DELETE` | `/ppc-accounts/{id}/pixels/{pixelId}` | |

Every route asks for what the Setup pages ask for: the role permission
`access_to_setup_section` (Super user, Admin and Campaign manager have it; a
Campaign optimizer or viewer is answered `403` naming it), plus the path's
scope (`setup:read`, `landing-pages:read`, `conversions:read`, `ppc-networks:read|write`,
`ppc-accounts:read|write`). Removing a variable asks for
`remove_traffic_source` as well, and first (Super user and Admin; a Campaign
manager is answered `403` naming it), as the variables dialog on Setup ›
Traffic Sources does: a Campaign manager adds and changes variables there, and
a save that leaves a saved one out is refused whole. Records are the caller's own: another account's
landing page, campaign, redirector, traffic source or account is a `404` (or,
inside `offers` or `campaign_id`, a `422` naming it). The capabilities report
`features.setup_section`.

The writes take an `Idempotency-Key`, can be staged with `?staged=1` (applied
through the real route, permission included), and the deletes preview with
`?dry_run=1`. Unknown fields and query parameters are refused by name.

## Get started — `GET /setup/progress`

How far the account is from its first conversion, read from its own records:

| Step | Done when |
| ---- | --------- |
| `traffic_source` | there is a traffic source account whose source is not removed |
| `campaign` | there is a campaign whose category is not removed |
| `link` | there is a tracking link, and the campaign, landing page, redirector and traffic source account it names are not removed; `url` is that link, for the ad, the named campaign's first |
| `click` | a click has been recorded |
| `conversion` | a conversion has been recorded, not a refund or a goal that pays nothing; `from` is `real`, or `test` for one made by testing your network's URL (`p202 setup check --url`). Help's own test does not count: it never tries that URL |

`next` is the first step left. `complete` is every step done, and Home then
drops the card. `activated` is the count to use for installs in use: it needs a
conversion of the account's own, and `activated_at` is when the first one
happened. `settings` is what nobody was asked for: the links' base, HTTPS and
the time zone.

It needs `:read` on `setup`, `ppc-accounts`, `campaigns`, `trackers`, `clicks`
and `conversions`.

## Is my tracking working? — `/setup/tracking-check`

`GET` reads, and changes nothing: the latest click, postback or pixel, and
conversion of the last 30 days, the cron job, the conversions waiting to be
sent to traffic sources, the tracking domain, and the last tracking check.
`status` is `broken`, `attention`, `working` or `not_checked`, and `checks`
holds one entry for each. It needs `setup:read`, `clicks:read` and
`conversions:read`.

`POST` with `{}` runs a tracking check. The server:

1. clicks a test tracking link on your tracking domain and reads the SubID out
   of the redirect;
2. finds that click in the database;
3. calls your postback URL with the SubID and your postback token or signature;
4. finds the conversion in the ledger, with its amount, and on the click.

An HTTP 200 alone never passes a step. A check that fails is a `200` with
`status: failed` and `failed_step`.

**Your reports leave the test out.** The click and conversion belong to a
reserved test account (your user id plus 8,000,000) that nobody can sign in to.
Reports, exports, attribution, LTV and learning read one account at a time, so
they never see it, and it has no traffic source, destination or webhook to send
through. The offer in the test campaign is under `.invalid`, and the check
never opens it. Click retention deletes the test clicks with the rest.

**The tracking domain.** The check uses the domain saved on Personal Settings,
under the rules postbacks are sent by: public addresses only, no redirects.
When there is no domain, or this server cannot reach it, it calls itself
directly, `reached_by` says `this_server`, and `domain_problem` says why. That
is a warning, not a failure: some hosts cannot reach their own public address.

**Evidence.** `evidence` lists the install id, version, click, transaction and
conversion ids, the postback mode and the last cron run. It is not signed: it is
the install's own statement, for someone who can look the records up.

**Your network's URL.** `POST` with `{"url": "…"}` reports the test conversion
through the postback or pixel URL you gave a network (`gpb.php`, `gpx.php` or
`upx.php`, or the image or iframe tag). Prosper202 fills it in as the network
would:

| In the URL | Sent |
| ---------- | ---- |
| `subid` or `sid` with a macro | the test click's SubID |
| no SubID (`subid` missing, empty or `[[subid]]`), on a postback that sends back an ad click id (`gclid`, `msclkid`, … or a [parameter you list](#when-the-network-does-not-send-the-subid-back)) | the ad click id the test click carried; one of your own parameters is sent as `gclid`, and `url.notes` says so |
| no SubID, on any other postback | nothing: the check fails at `url` |
| no SubID, on a pixel | the click's cookie, and `url.notes` says the pixel relies on it |
| `subid` with a fixed number, or with text around the macro (`c{aff_sub}`) | nothing: the check fails at `url` |
| `amount` with a macro | 1.00 in the macro's place |
| `amount` with a fixed number | as pasted |
| `amount` that does not arrive as a plain number (`$25`, `1,50`, `25USD`, `${{payout}}`) | as pasted, around any macro; the check fails at `postback`, because a real one is refused and records no sale |
| `amount` empty or missing | nothing: the conversion takes the test campaign's payout, which is 0 |
| a transaction id name (`txid`, `order_id`, …) with a macro | the test's own id |
| `[[payout]]`, `[[transactionid]]` or another of Prosper202's own tokens | as pasted: your network does not fill it. With `[[payout]]` the check fails at `conversion`, because a real one takes its campaign's payout instead |
| `p202_token` | as pasted, so a missing or rotated token fails as it will for the network. While the account asks for no token it passes, and `url.notes` says so |
| `p202_postback` | as pasted: the test is held to that saved postback's own mode and token, and fails at `postback` when it is deleted or not yours. One that is no saved postback's id fails at `url` |
| `status=reversed` on a postback | nothing: that URL takes a sale back, and the check fails at `url` |
| anything else | nothing; `url.not_sent` lists it |

A value with no macro marks that starts with a letter (`xxC1xx`) is taken for a
macro, and `url.notes` says that was a guess.

The URL's own host is never requested: the call goes to this install, and
`url.notes` says when the host is not the one in Setup's own URLs. Another path on
that host fails the check at `url`. `url.received` is
what the postback log holds for it. The result is not stored as the account's
latest check, so a wrong URL does not make Help say tracking is broken.

**Who may run it.** The key needs `setup:write` and `:write` on each kind of
record the check makes: `aff-networks`, `campaigns`, `trackers`, `clicks` and
`conversions`. The AI agent limits are asked for each one too. It cannot be
staged or previewed, and an account may run 6 a minute (`429` after that).
An install runs one check at a time: a check asked for while another runs
answers `409`, and records and stores nothing.

**Your postback credentials.** A check uses the token or signing secret your
account has and never replaces it. It makes one only when the account never had
any. When the stored one cannot be read, your networks' postbacks are refused
too, so the check fails at `postback` and says how to recover.

**How long a check counts.** A check older than 30 days, or run on another
tracking domain than the one saved now, no longer says that tracking works: its
entry in `checks` is `waiting`.

## Landing-page code — `GET /landing-pages/{id}/code`

Built by `Prosper202\Setup\LandingPageCode`, the class Get LP Code builds its
code with, so the strings are the page's byte for byte (a test holds them to
what the page served before the class existed). Every snippet starts from
`base_url`: the tracker link's base (the caller's own tracking domain, or the
host the request arrived at when none is set, plus the install directory) written
scheme-relative, `//track.example.com/`, as the page writes it — the code then
works on an http or an https landing page.

**A simple page** (`landing_page_type` 0) links out to its own campaign:

| Field | What it is |
| ----- | ---------- |
| `loader` | The script to put right above `</body>` of **only** the page visitors first arrive on |
| `loader_deferred_pixel` | The same script with the deferred pixel on (`p202_defpixel=1`); see [PurLinks](../features/purlinks.md) |
| `purlink` | The [PurLink](../features/purlinks.md): the campaign URL, a link straight to the offer. `null` when the campaign URL is not an absolute http(s) URL |
| `outbound_link` | Option 1: the link to the offer (`go.php?lpip=`) |
| `outbound_php` | Option 2: a PHP redirect page to save on your site and link to (hides the offer link) |
| `outbound_javascript` | Option 3: a JavaScript redirect page (lets other tags fire first) |

Each of the three leaves for the offer of the page it was made for, whichever
of your pages the visitor saw last. A redirect page saved before 1.9.80 follows
the last page seen: copy it again if you run several pages on one site.

Its campaign must be live, as the page only lists those (`422` on
`aff_campaign_id` otherwise); `offers` is refused.

**An advanced page** (`landing_page_type` 1) links out to each offer named in
`offers`, in order: `campaign:<aff_campaign_id>` (via `go.php?acip=` and
`off.php`) or `rotator:<rotator id>` (via `go.php?rpi=` and `offrtr.php`),
comma separated, at most 100. Each comes back in `offers[]` with `position`,
`type`, `id`, `public_id`, `name`, `outbound_link` and `outbound_php`; a
campaign offer also has `purlink`, its campaign URL with `acip=` naming the
offer (`null` when that cannot be written). Both page types have
`loader_deferred_pixel`.

```bash
curl -H "Authorization: Bearer $KEY" \
  "https://your-domain.com/api/v3/landing-pages/14/code?offers=campaign:3,rotator:2"
```

Refused, as the page refuses: an advanced page with no offer (`422`, "Please
select a campaign or rotator"); an offer that is not yours or was
removed (`422` on `offers[N]`, "Offer N: that campaign is not yours, or it was
removed."). Beyond the page: a malformed offer (`campaign:1e3`, `lp:2`,
spaces) is refused by position, never skipped. A landing page or campaign
without a public id (made through the API before ids were assigned) is given
one first.

`segments` lists the elements the loader fills on the page (Dynamic Content
Segments), e.g. `<span name="t202Country" t202Default="Your Country">Your
Country</span>`.


## Setup templates — `GET /setup/templates`

What a new campaign needs from its two sides, so nobody has to look it up: an ad
platform's tokens for the tracking link, and a network's click id parameter and
postback macros. A campaign takes one of each; [`POST /campaigns/setup`](02-campaigns.md#from-a-template)
fills in from them by `key`.

- `sources[]`: `key`, `name`, `click_id` (the parameter the platform's click id
  arrives in), and `variables`, each with the `name`, `parameter` and
  `placeholder` a [traffic source variable](#a-traffic-sources-custom-variables--ppc-networksidvariables) has.
- `networks[]`: `key`, `name`, `click_id_parameter` (the offer URL's parameter
  for `[[subid]]`, `null` when the network's page does not name it), the macros
  `subid`, `payout` and `transaction_id`, and `postback_url`, your own postback
  URL with those macros, ready to give the network.
- Both: `notes`, what to check on their side, and `docs` with `docs_date`, the
  page the values were read on and its own date (`null` when it shows none).
- `postback_auth_mode` and `postback_auth_recovered`, as
  `GET /conversions/postback-code` answers them.

The postback token in `postback_url` needs `conversions:write`, as it does
there. Another key gets the URLs without it, and `postback_urls_incomplete`
says why; it is `null` when the URLs are whole.

No template sets a cost: Taboola's `{cpc}` arrives encrypted, and the pages read
for the others give no cost token for a link. Since 1.9.80, advertised as
`features.setup_templates`.

## Check a landing page's code — `POST /landing-pages/{id}/check`

"Check my page" on Get LP Code. The server fetches the landing page's saved
URL and reads its HTML for the code above. No body and no parameters. A key
with `landing-pages:read` may call it: it changes no setup.

```json
{"data": {"landing_page_id": 12, "landing_page_id_public": 6122,
          "landing_page_url": "https://lp.example.com/spring",
          "status": "absent", "found": false,
          "message": "The code was not found on your page at https://lp.example.com. …",
          "other_landing_page_ids_public": [],
          "checked_at": 1794300000, "fetched": true}}
```

`status` is `present`, `legacy` (the older `landing.js` code, which still
works), `mixed` (this page's code and another landing page's),
`other_tracker` (loaded from a host that is not this install's tracking
domain), `wrong_id`, `commented` (only inside an HTML comment), `absent`, or
`error` when the page could not be fetched; `found` is true for `present` and
`legacy`. A page that cannot be fetched is a `200` with `status: "error"`. The
answer is kept: Setup › Landing Pages shows it beside the page. That page
checks a landing page with no answer for its present URL when the list is
opened, and the cron job checks each page again about once a day.

Only public addresses are fetched, each redirect is checked, and the fetch
stops at 10 seconds or 2 MB. Code a tag manager adds after the page loads is
not seen. Not stageable; no dry run.

Every answer has `checked_at` (when the check was made) and `fetched`. A
page checked less than 30 seconds ago, for the URL it has now, is answered
from that check without fetching it: `fetched` is false,
`fetch_again_in_seconds` says when the page is fetched again, and `note` says
so. That answer costs nothing. Otherwise each API key may have 10 pages
fetched a minute (a fixed window that starts at the key's first fetch in
it, so a key can have up to 20 fetched across the end of one window and the
start of the next), counted by the key the request authenticated with; past
that the answer is a `429` with `Retry-After`, `retry_after_seconds` and
`rate_limit`, and nothing is fetched:

```json
{"error": true, "status": 429,
 "message": "This API key has had the 10 landing page fetches it may have this minute: nothing was fetched. Try again in 37 seconds.",
 "retry_after_seconds": 37,
 "rate_limit": {"limit": 10, "window_seconds": 60, "per": "api_key"}}
```

## Where a Library record is used — `GET /{resource}/{id}/uses`

A soft delete takes a record out of the Library and leaves everything that
points at it pointing: a link keeps sending clicks to a deleted offer. So the
Library records say what uses them, three ways, all from one reader and all
the account's own live records (another account's rows that name an id never
count, and a deleted landing page, text ad, offer, account or ad connection
does not):

- **A list's counts**: `?with=usage` on `/campaigns`, `/aff-networks`,
  `/ppc-networks`, `/ppc-accounts`, `/landing-pages` and `/text-ads` adds a
  `usage` object to each row. `/landing-pages` also takes `with=health` and
  `with=last_seen`, in any combination (`with=usage,health,last_seen`). The fields are opt-in, so a row read for a
  `PUT` body carries nothing the record does not have. Any other value, an
  empty item or a repeat is a `422` naming `with`.
- **One record's uses**: `GET /campaigns/{id}/uses` (and the same under the
  other five) names them, the first 25 of each kind, lowest id first.
- **A delete's dry run**: `DELETE /campaigns/{id}?dry_run=1` carries the
  same object as `in_use_by`.

| Resource | Kinds of use |
| -------- | ------------ |
| `campaigns` | `trackers`, `landing_pages`, `text_ads`, `rotators` (its default, or any rule's redirect) |
| `aff-networks` | `campaigns` |
| `ppc-networks` | `ppc_accounts` |
| `ppc-accounts` | `trackers`, `ad_connections` |
| `landing-pages` | `trackers`, `text_ads`, `rotators` |
| `text-ads` | `trackers` |

A rotator counts once however many of its redirects name the record.

```json
GET /campaigns?with=usage
{"data": [{"aff_campaign_id": 7, "aff_campaign_name": "Spring offer", …,
           "usage": {"trackers": 3, "landing_pages": 1, "text_ads": 0,
                     "rotators": 1, "total": 5}}], …}

GET /campaigns/7/uses
{"data": {"resource": "campaigns", "id": 7, "total": 5, "uses": {
  "trackers": {"count": 3, "records": [{"id": 41, "name": null, "path": "/trackers/41"}, …]},
  "landing_pages": {"count": 1, "records": [{"id": 12, "name": "Spring LP", "path": "/landing-pages/12"}]},
  "text_ads": {"count": 0, "records": []},
  "rotators": {"count": 1, "records": [{"id": 3, "name": "Spring split", "path": "/rotators/3"}]}}}}
```

`health` on a landing page is its stored code check (above) for the URL it
has now: `status`, `level` (`good`, `warn`, `bad` or `unchecked`), `label`
(the words Setup › Landing Pages shows), `message` and `checked_at`. A page
with no check of its present URL is `"status": "unchecked"` with a null
`message` and `checked_at`. Reading it fetches nothing.

`last_seen_at` on a landing page is when it last had a click, in unix
seconds. Each click on the page notes its time once the click is stored, at
most once a minute a page, so the answer can be up to 60 seconds behind the
latest click, and a click recorded late never moves it back. A page with no
click since the install was upgraded to 1.9.80 is `null`: the time starts
then, and older clicks are not scanned for it.

```json
GET /landing-pages?with=last_seen
{"data": [{"landing_page_id": 12, "landing_page_nickname": "Spring LP", …,
           "last_seen_at": 1764150000},
          {"landing_page_id": 13, …, "last_seen_at": null}], …}
```

## Pixels and postback URLs — `GET /conversions/postback-code`

What Postback / Pixel shows, built by `Prosper202\Setup\PostbackCode` (the
page's own script writes the same strings; a test runs it and compares):

| Field | What it is |
| ----- | ---------- |
| `simple.pixel` / `simple.postback_url` | The image pixel (gpx.php) and the server-to-server postback (gpb.php) |
| `advanced.pixel` / `advanced.postback_url` | The same with `cid` — the campaign a conversion is recorded under when a visitor clicked several |
| `universal.javascript` / `universal.iframe` | The smart pixel (upx.php), which also fires the account's traffic-source pixels |

| Parameter | Default | Description |
| --------- | ------- | ----------- |
| `amount` | empty (pays the campaign's payout) | A number or the network's payout macro, e.g. `{payout}` |
| `subid` | empty (`subid=` for you to fill) | The network's sub id macro: `{aff_sub}` (HasOffers), `#s2#` (Cake), `xxC1xx` (HitPath), `[=SID=]` (LinkTrust) |
| `campaign_id` | none | The advanced pixel's `cid`: one of your live campaigns |
| `scheme` | the one the tracking domain is saved with, else the request's (as the page and tracker links decide it) | `http` or `https` |
| `postback_id` | none (your account's token) | One of your [saved postbacks](#saved-postbacks): the URLs then carry its id and its own token, and the answer its `postback_id`, `postback_name` and mode. Needs `conversions:write` |

`amount` and `subid` are written in as given, so what would break a URL, an
HTML attribute or a JavaScript string is refused: whitespace, quotes, `<`, `>`,
`\`, `&` and control characters.

For a key with `conversions:write`, every URL ends with the account's postback
token, `&p202_token=…`, minted the first time a URL is handed out; the answer
also carries it as `postback_token`, with the account's mode as
`postback_auth_mode` ([below](#postback-authentication)). Once the account
requires it, the token records and reverses conversions, so a key without `conversions:write` gets the URLs
without it: `postback_token` is `null` and `postback_token_withheld` says why. In `signed` mode these URLs are refused
as they are: sign them. A pixel a browser loads cannot sign, so it is refused too.

```bash
curl -H "Authorization: Bearer $KEY" \
  "https://your-domain.com/api/v3/conversions/postback-code?subid=%7Baff_sub%7D&amount=%7Bpayout%7D"
```

## When the network does not send the SubID back

Some networks leave the sub id macro unfilled, so the global postback arrives
as `gpb.php?subid={aff_sub}&amount=49.00` with the macro itself where the
click's id should be, or with `subid=` empty. Until 1.9.80 that conversion was
answered `SubID not found` and lost. Now `gpb.php` looks for the click by an
**ad click id** the postback sends back instead (and since 1.9.80 so do
`pb.php`, `gpx.php` and `upx.php`; [below](#the-other-postbacks-and-pixels)): the `gclid`, `gbraid` or
`wbraid` Google put on the ad click, Microsoft's `msclkid`, Meta's `fbclid`,
TikTok's `ttclid` or OpenAI's `oppref` (ChatGPT ads), which every click keeps.

A SubID that is there is read exactly as before. The ad click id is asked
only when `subid` (and `sid`) is empty or is one unfilled macro and nothing
else: `[[subid]]`, `{aff_sub}`, `{{name}}`, `${name}`, `[name]`, `[=SID=]`,
`#s2#`, `%subid1%` or `<name>`. A SubID that holds anything else and names no
click is still refused, whatever else the postback sends.

**Setting it up**, for a store, Northwind Outdoor, advertising on Google
through a network whose postbacks drop the sub id:

1. Hand the network the ad click id when you send it the visitor. In the
   campaign's URL put the token in one of the network's sub id slots, e.g.
   `https://network.example/offer/812?aff_sub={aff_sub}&aff_sub3=[[gclid]]`
   (`[[msclkid]]`, `[[fbclid]]`, `[[ttclid]]`, `[[oppref]]`, `[[gbraid]]` and `[[wbraid]]`
   work the same way).
2. Have the network send it back. Either name it for what it is in the
   postback URL you give the network:

   ```
   https://track.northwind.example/tracking202/static/gpb.php?subid={aff_sub}&amount={payout}&gclid={aff_sub3}&p202_token=<your token>
   ```

   or, when the network's postback is fixed and returns it under its own
   name (`...&aff_sub3=Cj0KCQiA...`), tell Prosper202 that name: Personal
   settings › Advanced › **Match conversions by ad click id**, `aff_sub3`
   (`user_pref_click_id_params` on
   [`PUT /users/{id}/preferences`](14-users.md#ad-click-id-parameters-user_pref_click_id_params),
   `p202 user prefs update <id> --user-pref-click-id-params aff_sub3`). You
   need not say which platform's id it carries: the value is tried as each
   kind.

What it will and will not match:

- **One visitor's click.** An ad click id names one ad click, so several
  clicks carrying it are that visitor recorded more than once (a reloaded
  landing URL makes two). The conversion goes to the latest of them, by the
  time of its last visit. A retry of a sale stays where the sale is: when one
  of those clicks already holds the order number or event the postback
  sends (or, for a postback with neither, already converted), that click
  is taken, and the retry is answered as the duplicate it is.
- **Never a choice a report would show.** When the clicks carrying the ids
  sent are on more than one campaign, from more than one traffic source
  account, or of more than one account, nothing says which converted: the
  postback is answered `409` and nothing is recorded; when the clicks are
  all your account's, your Setup › Inbound Log says which of those it was.
  Send the SubID to settle those.
- **An id, not a placeholder.** Only a value with an id's shape is looked
  up: at least 8 letters, digits and `.` `_` `~` `-`, with a letter and a
  digit among them, as every gclid, gbraid, wbraid, ttclid, msclkid and
  fbclid is. What a page or template writes where the id was meant to go
  (`undefined`, `null`, `(not set)`, an unfilled `__GCLID__`, a `{{ gclid }}`
  or `$gclid` it left, the parameter's own name, `test`) is not: every
  visitor whose page wrote it shares it.
- **Exactly.** An id's case is part of it: `Cj0KCQ...` and `cj0kcq...` are
  different ids.
- **The last 30 days.** The click must have been visited in the last 30 days.
- **After the upgrade.** Until the 1.9.80 database upgrade has run, a
  postback that needs this lookup is answered `503` (with `Retry-After`),
  which a network that retries sends again; the upgrade fills the lookup
  for the clicks of the last 30 days.
- **Your own clicks.** A parameter you name in Personal settings is looked up
  among your account's clicks only. Whichever way the click is found, the
  postback must still pass that click's account's
  [postback authentication](#postback-authentication).

A conversion found this way is recorded with `match_method` `ad_click_id`
([Conversions](10-conversions.md#how-each-conversions-click-was-found)), so
`GET /conversions?match_method=ad_click_id` lists them, and Setup › Inbound
Log says which parameter found the click and how many clicks carry it, or
why none was found.

### The other postbacks and pixels

Since 1.9.80 the per-campaign postback and the global pixels read an unfilled
SubID the same way and look the click up by the same ad click ids:

- **`pb.php`** answers as `gpb.php` does (`404`, `409` or `503`), and the
  click must also be one of its own campaign's (`acip`), as a click its SubID
  names must: `404 Unknown subid for this campaign` otherwise.
- **`gpx.php` and `upx.php`** first try the visitor's tracking cookie, then
  the ad click id, then the visitor cookie's latest click (inferred,
  `visitor_cookie`), then, where your account has it on, the
  [same-IP fallback](14-users.md#same-ip-fallback-user_pref_same_ip_fallback) as before. A pixel answers its
  visitor the same either way, so an id that finds no click, or more than
  one, records nothing by itself; the Inbound Log says why.
- **`px.php` and `cb202.php`** are not asked: neither reads a SubID a network
  fills. `px.php`'s click is the one the visitor's cookie names, and
  ClickBank's tracking code is filled by Prosper202's own HopLink redirect.

## Postback authentication

Once your account requires it (its mode, below), authentication refuses
postbacks and pixels that carry neither your account's token nor a valid
signature. Each account gets two credentials, made the first time one is
needed (a postback URL handed out, the API Integrations page, `GET` or `PUT`
`/conversions/postback-auth`, or a rotation):

- a **postback token**, 32 hex characters, which every pixel and postback URL
  Setup hands out carries as `p202_token`;
- a **signing secret**, 64 hex characters, which no URL ever carries: a
  sender that can compute an HMAC keys `p202_sig` with it
  ([below](#signed-postbacks)).

The account's **mode** says what `pb.php`, `gpb.php`, `px.php`, `gpx.php` and
`upx.php` require of a request for its campaign or click:

| `mode` | What happens |
| ------ | ------------ |
| `off` | Every request for the account is accepted, as before 1.9.80, whatever credentials it carries: refusing a stale or wrong token would stop no one (leaving it out passes) and would lose the conversions of URLs that still carry a replaced token. |
| `token` | The token or a valid signature is needed. |
| `signed` | Only a valid signature is accepted. The token alone is refused, with a message naming the signing secret. **A pixel cannot sign** (the visitor's browser loads it), so `px.php`, `gpx.php` and `upx.php` are refused too unless the request is signed. |
| `token`, `signed` | A wrong token or signature is refused. One account's token or secret opens nothing of another account's. |

A refusal is `403` with a JSON message, and nothing is recorded. `gpx.php` has
sent its image already, so it only logs the refusal.

Accounts that existed when the install upgraded to 1.9.80 start at `off`, so
the postbacks their networks already call keep converting: copy the URLs
again from Setup (they now carry the token), give them to your networks,
then choose `token`. An account made after 1.9.80 starts at `token`. Choose
`signed` only once every sender signs and no pixel is in use.

**From 1.9.80, an account still on the original `off` setting from the
1.9.80 upgrade is due to require the token in 30 days.** The upgrade dates
only accounts with no credential history. Accounts at `off` with issued
credentials stay there because 1.9.80 did not track whether their owners
chose that mode. The date is `token_required_from` in the answers below.
Until then, Home and Account › API Integrations show the date, how many
postbacks and pixels came without the token in the last 7 days, and who
sent them.
On that date the switch takes effect if the Inbound Log covers the last 7
days and every postback and pixel in that window had a verified token or
signature. A missing, invalid or unread credential keeps the account at
`off`. Home shows the hold, and the next check is at least an hour later.
The switch also waits if retention or the Inbound Log's per-minute limit
may have left gaps in that week. If a switch was already scheduled when
retention tracking became available, it waits until that tracking covers the
full window. You can require the token yourself once your senders carry it. Once
it takes effect the account is in `token` mode for good (requests refused
afterwards do not undo it), `token_required_from` becomes the moment it did,
a request with neither the token nor a signature is refused, and its Inbound
Log entry says the token has been required since then. A refused request is kept in the Inbound Log
and can still be recorded from there once you have checked it. Choosing a mode
yourself, before or after the date, ends the switch: choose `off` (Not
required) to keep accepting postbacks and pixels without the token, and the
upgrade never sets a date for it again.

Both credentials are stored encrypted (AES-256-GCM, under a key kept in the
database's deployment secrets). The token is shown on Setup › Postback /
Pixel; both are shown on Account › API Integrations › Postback
authentication. The token is a URL parameter, so it lands in the logs of
whoever relays the request; rotate it if it leaks. **A pixel runs in the
visitor's browser, so anyone who sees a page with your pixel can read its
token.** For senders that can sign, `signed` mode is the stronger choice: it
accepts only signed requests.

| Method | Path | Body | Permission and key scope |
| ------ | ---- | ---- | ---------- |
| `GET` | `/conversions/postback-auth` | — | `access_to_api_integrations`, `conversions:write` |
| `PUT` | `/conversions/postback-auth` | `{"mode": "token"}` (`off`, `token` or `signed`) | `access_to_api_integrations`, `conversions:write` |
| `GET` | `/conversions/postback-auth/readiness` | — | `access_to_api_integrations`, `conversions:write` |
| `POST` | `/conversions/postback-auth/rotate` | `{"credential": "token", "grace_hours": 168}` (`token` or `signing_secret`; 0–720 hours, default 168) | `access_to_api_integrations`, `conversions:write` |

The read hands out the token and the signing secret, which record and
reverse conversions under the modes that require them, so it asks what the page asks and a key that may write
conversions. `GET /conversions/postback-code` answers the token
(`postback_token`) and the mode (`postback_auth_mode`) with the snippets,
under Setup's permission, to a key with `conversions:write` only. The mode
and the credentials it needs are saved together or not at all. The rotation
honors `Idempotency-Key`: a retry answers the first rotation instead of
rotating again (a replay shows the credentials as they are now, since the
recorded answer keeps none).

If a stored token or secret cannot be read (the key that encrypts them was
lost from the database, or a value was altered), under `token` and `signed` a
postback that presents it is answered `500` and never let through (`gpx.php`
has sent its image already, so it records nothing and logs why), while one that presents nothing is
still decided by the mode, and `off` accepts both. Opening Account › API
Integrations, Setup › Postback / Pixel, `GET` or `PUT`
`/conversions/postback-auth`, or a rotation replaces it with a new one, and the answer says so (`recovered`):
the old ones stopped working, so copy your URLs again.

`token_required_from` (Unix seconds, or null) is that switch: while `mode`
is still `off`, when it is due (held if it has passed); under `token`, when it
took effect; null once a mode has been chosen.

A rotation makes a new token or signing secret; the old one keeps working
for `grace_hours` (`previous_token_valid_until`,
`previous_signing_secret_valid_until`) while your networks or signing
servers move to the new one. `0` stops it at once. Two of each work at most:
one an earlier rotation kept working is dropped.

### Saved postbacks

From 1.9.80 you can save a postback for each network, so that one network's
can be required, replaced or stopped on its own. Each has a name, an id its
URLs carry (`p202_postback=<24 hex characters>`), and its own mode, token and
signing secret:

```
https://track.example.com/tracking202/static/gpb.php?amount={payout}&subid={aff_sub}&p202_postback=<its id>&p202_token=<its token>
```

`pb.php`, `gpb.php`, `px.php`, `gpx.php` and `upx.php` check a request that
names one against that one alone, by its own mode and with its own token and
secret:

- the account's token does not open it, nor its token anything else;
- an id that is deleted, unknown, malformed or another account's is refused
  with `403`, whatever your account's mode is: it is never read as naming
  none;
- on `gpb.php` the id goes in the URL, not in a posted form's body.

A URL that names no saved postback, which every URL copied before 1.9.80 is,
keeps following the account's mode above.

| Method | Path | Body |
| ------ | ---- | ---- |
| `GET` | `/conversions/postbacks` | — (no credentials in the list) |
| `POST` | `/conversions/postbacks` | `{"name": "MaxBounty", "mode": "token"}` (`mode` optional) |
| `GET` | `/conversions/postbacks/{id}` | — (with its token and signing secret) |
| `PUT` | `/conversions/postbacks/{id}` | `{"name": "…", "mode": "signed"}` (either or both) |
| `DELETE` | `/conversions/postbacks/{id}` | — (`?dry_run=1` previews) |
| `POST` | `/conversions/postbacks/{id}/rotate` | `{"credential": "token", "grace_hours": 168}`, as the account's rotation |
| `GET` | `/conversions/postbacks/{id}/readiness` | — (the last 7 days' requests that named it) |
| `POST` | `/conversions/postbacks/apply-mode` | `{"override_ids": [3]}` (optional; `?dry_run=1` previews) |

Each asks for `access_to_api_integrations` and `conversions:write`, as
`/conversions/postback-auth` does. An account keeps up to 200, and their names
differ. A create and a rotation honor `Idempotency-Key`.

**Its mode is the account's until you set it.** A new one takes the account's
mode, and the date the account is due to require the token if there is one.
Sending `mode` as `off`, `token` or `signed` sets it individually
(`mode_set_individually`); `mode: "account"` makes it take the account's again.
Changing the account's mode changes no saved postback by itself.

**`apply-mode`** puts the account's mode on every saved postback that was not
set individually. It never changes one that was unless `override_ids` names it:
those are answered under `left_alone`, beside `changed` and `already`, so
preview it with `?dry_run=1` to see which it would leave.

For a list, detail, readiness or postback-code lookup, the header
`X-P202-Skip-Initialization: 1` reports the stored mode without checking whether
a scheduled token requirement should take effect. With `postback_id`, a
postback-code lookup still requires `conversions:write` and returns the saved
postback's existing token. Without `postback_id`, the same header leaves out
the account token and explains why in `postback_token_withheld`.

A date a saved postback took from the account works as the account's does, for
the requests that name it: on that date it starts requiring its token if every
request of a full week that named it carried a valid one, and is held at `off`
until then. Choosing a mode for it ends its switch.

Its token and signing secret are stored as the account's are. Deleting it
erases them, and every request that names it is refused from then on, so move
the network to another URL first; the conversions it recorded stay. If a stored
one cannot be read (`unreadable` names it), a request presenting it is answered
`500`, and a rotation replaces it.

The Inbound Log names the saved postback a request came in on
([Inbound log](10-conversions.md#inbound-log)).

### Signed postbacks

A sender that can compute an HMAC (your own server, a CRM webhook you
script) sends `p202_ts` and `p202_sig` instead of the token, keyed with the
signing secret, so no credential travels:

- `p202_ts`: Unix seconds; it must be within 300 seconds of the server's
  clock.
- `p202_sig`: lower-case hex HMAC-SHA256, keyed with the signing secret (its
  64 characters as text; not the URL token, which is refused as a key), of

  ```
  P202-POSTBACK-V1\n<endpoint>\n<canonical query>
  ```

  `<endpoint>` is `pb`, `gpb`, `px`, `gpx` or `upx`. `<canonical query>` is
  every parameter of the URL except `p202_sig` (`p202_ts` included): each
  name and value decoded, then percent-encoded as RFC 3986 says (PHP's
  `rawurlencode()`: letters, digits and `-._~` as they are, a space as
  `%20`), written `name=value`, sorted by name and then by value as bytes,
  and joined with `&`. A parameter sent twice is in it twice.

Inside the window the same signed request can be sent again; the conversion
is deduplicated as a network's retry is, by its transaction id (or once per
click without one). Send a transaction id.

```php
$secret = '…';                                   // signing_secret, from GET /conversions/postback-auth
$params = ['subid' => '123', 'amount' => '9.99', 'txid' => 'A-1', 'p202_ts' => (string) time()];
$pairs = [];
foreach ($params as $name => $value) {
    $pairs[] = [rawurlencode($name), rawurlencode($value)];
}
usort($pairs, fn ($a, $b) => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));
$canonical = implode('&', array_map(fn ($p) => $p[0] . '=' . $p[1], $pairs));
$params['p202_sig'] = hash_hmac('sha256', "P202-POSTBACK-V1\ngpb\n" . $canonical, $secret);
$url = 'https://track.example.com/tracking202/static/gpb.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
```

For `subid=123&amount=9.99&txid=A-1&p202_ts=1800000000` to `gpb`, the string
signed is:

```
P202-POSTBACK-V1
gpb
amount=9.99&p202_ts=1800000000&subid=123&txid=A-1
```

To send a sale as JSON with the same secret, use
[`POST /conversions/signed`](10-conversions.md#signed-conversions).

A PurLink SubID's signature says which click and offer the SubID names; it
does not authenticate the postback, and the mode applies all the same.
Payment notifications, and Shopify order webhooks on `gpb.php`, verify their
own signatures and are not affected.

## A traffic source's custom variables — `/ppc-networks/{id}/variables`

The extra `parameter=placeholder` pairs every tracking link of the source's
accounts carries (`GET /trackers/{id}/url` writes the live ones after
`t202id`). A variable whose parameter is a built-in token (c1–c4, utm_*,
t202ref, t202b, t202kw) sets that token's default instead.

Fields: `name` (shown in reports), `parameter`, `placeholder`. The Setup
dialog's rules hold — the source must be yours and not removed, every field
is required and not blank, a variable is only read or changed within its own
source, and a removed variable is retired (`deleted = 1`: new links stop
carrying it, clicks already recorded keep its values). Beyond the dialog,
what would break every link of the source is refused, because the link
builder writes both into the link as given: more than 255 characters, spaces,
`&`, `#`, `?` or control characters, an `=` in the parameter, and the
parameter `t202id` (the link's own id).

```bash
curl -X POST -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"name":"Ad id","parameter":"adid","placeholder":"{ad_id}"}' \
  https://your-domain.com/api/v3/ppc-networks/3/variables
```

## An account's pixels — `/ppc-accounts/{id}/pixels`

What the account fires when one of its clicks converts. Fields:

| Field | Description |
| ----- | ----------- |
| `pixel_type_id` | 1 Image, 2 Iframe, 3 Javascript, 4 Postback (server to server), 5 Raw (markup as given), 6 Bot202 Facebook Pixel Assistant, 7 ChatGPT Ads Pixel (answered with `pixel_type`, the name) |
| `pixel_code` | For every type except Raw, Bot202 Facebook Pixel Assistant and ChatGPT Ads Pixel, the URL from the pixel's src — several separated by spaces — with tokens such as `[[subid]]`, `[[payout]]`, `[[transactionid]]` filled in when it fires. A ChatGPT Ads Pixel's is the OpenAI pixel id (`px_4821`); OpenAI's base code or image tag is taken too and only the id is stored, and a code holding none is refused ([ChatGPT Ads, step 4](../features/chatgpt-ads.md#4-put-openais-pixel-on-your-landing-page)) |
| `correction_url` | Postback pixels only: where a correction goes when a conversion it announced is replaced; one URL per code URL, in the same order. `""` removes it |

The account form's rules hold: the account must be yours (and filed under
one of your traffic sources), a pixel is saved only with a type and a code
(trimmed), a correction URL goes on a Postback pixel only and is checked as
the form checks it, a pixel that stops being a Postback keeps no correction
URL, and a removed pixel is erased with its correction URL. Beyond the form:
the type must be one `202_pixel_types` names, and a Postback's URLs must be
http(s) — the only ones the postback sender calls.

**A visitor who refused consent** (`p202_consent`) is sent none of an
account's pixels, of any type, and none of its postbacks: the conversion
counts, and its outbox rows are `withheld` with the reason
([destinations.md](../features/destinations.md#privacy-and-personal-data)).

**Where a postback goes.** This server sends a Postback pixel's URLs (and its
correction URLs) itself, on behalf of whoever saved the pixel and of anyone
who sends `gpb.php` a click id, so it sends them only to public addresses.
When a postback is sent, its host is resolved, and it is refused if any
address the host resolves to is private, loopback, link-local (where cloud
metadata answers), carrier-grade NAT, multicast, reserved or another range
that is not globally reachable, IPv4 or IPv6 (an IPv4 address carried inside
IPv6, `::ffff:10.0.0.1`, is judged as that address). The connection goes to
the address that passed, with the host pinned and no proxy, and each redirect
the network answers with (at most 5) is checked the same way before it is
followed. http:// and any port are fine. A refused postback is not sent: its
outbox row is `failed` at once with the reason in `last_error`, it is not
retried, the error log names the pixel and the host (never the URL's path or
query, which can hold the network's key), and `gpb.php` and `upx.php` answer
as they always have.

Saving refuses what shows without a lookup, on `pixel_code` or
`correction_url`: such an address written in the URL (in any spelling:
`2130706433` and `0177.0.0.1` are refused by name), a local name
(`localhost`, a single label, `.local`, `.internal`), a user name or password
before the host, a scheme other than http(s). A host made of tokens
(`http://[[c1]].network.example/`) is checked when it is filled. A URL the
pixel already holds (saved by an earlier version) is not refused when the
pixel is saved again, so `PUT` of a pixel's own `GET` body still works, but
it is refused when it is sent. Setup › Traffic Sources refuses the same, in
the same words.

An operator whose network really receives postbacks on their own network
admits it with the setting the export webhooks use, in `202-config.php`:

```php
define('P202_WEBHOOK_ALLOW_NETWORKS', '10.20.0.0/16');
```

Link-local addresses and the cloud metadata endpoints are never admitted, and
an entry that does not parse holds every postback (each is kept and retried)
until it is fixed.

A code is stored as sent (only trimmed) and fired as stored: a Raw pixel's
backslashes, `"a\\nb"` in a script included, read back byte for byte. The
account form keeps them too (it read a Raw pixel through `stripslashes()`,
so every save of the account lost a level of backslashes), stores the CRLF
line breaks a browser submits as `\n`, refuses a code with no type, and
removes a pixel whose code is cleared — the only pixel included, which it
used to leave firing. Deleting the last pixel here is `DELETE` on its id,
as for any other.

```bash
curl -X POST -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"pixel_type_id":4,"pixel_code":"https://network.example/pb?click=[[subid]]&payout=[[payout]]"}' \
  https://your-domain.com/api/v3/ppc-accounts/4/pixels
```

## From the CLI

```bash
p202 landing-page code 12                                    # simple page
p202 landing-page code 14 --offer campaign:3 --offer rotator:2
p202 conversion postback-url --subid '{aff_sub}' --amount '{payout}'
p202 conversion pixel --type universal
p202 conversion postback-auth get                            # mode, token, signing secret, how to sign
p202 conversion postback-auth readiness                      # who a stricter mode would refuse, from the last 7 days
p202 conversion postback-auth set --mode token               # off | token | signed
p202 conversion postback-auth rotate --credential signing_secret --grace-hours 168
p202 conversion saved-postback create --name 'MaxBounty'      # one network's own postback
p202 conversion postback-url --postback-id 3 --subid '{aff_sub}'
p202 conversion saved-postback rotate 3 --grace-hours 0       # its token leaked: only its URLs change
p202 conversion saved-postback apply-mode --dry-run           # what the account's mode would change, and leave alone
p202 ppc-network variable create 3 --name 'Ad id' --parameter adid --placeholder '{ad_id}'
p202 ppc-account pixel create 4 --type-id 4 --code 'https://network.example/pb?click=[[subid]]'
```

See [the Go CLI guide](../cli/10-go-cli.md#setup-code-and-traffic-source-settings).
