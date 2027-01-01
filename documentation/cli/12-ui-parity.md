# What the UI does, through the API and `p202`

Every page of the web UI, the REST API route that does the same thing, and
the `p202` command for it. Use it to find the command for something you know
how to do on a page, and to see what still needs the browser. From the
command line, `p202 commands --brief` lists every command with the pages it
does and each page's command line, `p202 search <page name>` (`p202 search
spy`, `p202 search update cpc`) gives the same command line, and `p202
commands --json` lists each command's pages under `tasks` and the pages no
command does under `not_in_cli`.

| Mark | Meaning |
| ---- | ------- |
| ✅ | Everything the page does |
| ◐ | Most of it; the note says what is missing |
| ✗ | Not available through the API or CLI |
| — | Not applicable: the page shows content or talks to a hosted Prosper202 service, not this install |

Permissions follow the pages: a key acts as its user, and a route asks for
the role permission its page asks for, and a report shows a role what its
page shows it: without `access_to_campaign_data`, clicks, leads and money
are hidden (`null`, `"masked": true`) as the pages print `?` (see
[Role Permissions](../api/00-api-integrations.md#role-permissions)). A Setup
record links only to the caller's own records
([Linked Records](../api/00-api-integrations.md#linked-records)).

## Setup

| Page | API | CLI | |
| ---- | --- | --- | - |
| Start from a Template | `GET /setup/templates`, `POST /campaigns/setup` (`template`) | `p202 campaign templates`, `p202 campaign setup --source-template … --network-template …` | ✅ |
| Traffic Sources: sources and accounts | `/ppc-networks`, `/ppc-accounts` | `p202 ppc-network …`, `p202 ppc-account …` | ✅ |
| Traffic Sources: Add ChatGPT Ads; Get Links' ChatGPT Ads pair | `POST /ppc-networks/chatgpt-ads`, `GET /trackers/{id}/url` (`chatgpt_ads`) | `p202 ppc-network add-chatgpt-ads`, `p202 tracker get-url` | ✅ |
| Traffic Sources: an account's pixels, a source's custom variables | `/ppc-accounts/{id}/pixels`, `/ppc-networks/{id}/variables` ([Setup API](../api/27-setup.md)) | `p202 ppc-account pixel list\|create\|update\|delete`, `p202 ppc-network variable list\|create\|update\|delete` | ✅ |
| Categories | `/aff-networks` | `p202 aff-network …` | ◐ DNI networks (a hosted service) are not offered |
| Campaigns | `/campaigns` (+ `attribution_model_id`, `app_registration_id`) | `p202 campaign …`, `campaign setup` (`POST /campaigns/setup`), `campaign clone` (`POST /campaigns/{id}/clone`), `campaign check-urls`, `campaign replace-url` | ✅ |
| Landing Pages | `/landing-pages` | `p202 landing-page …` | ✅ |
| Text Ads | `/text-ads` | `p202 text-ad …` | ✅ |
| Check Ad Copy | `POST /text-ads/check-copy` | `p202 text-ad check-copy` | ✅ |
| Redirector: redirectors, rules, criteria | `/rotators`, `/rotators/{id}/rules` (`PUT` saves the whole set, in order, as the page does) | `p202 rotator …`, `rotator set-rules`, `rotator rule-create/update/delete`, `rotator criteria-values`, `rotator test`, `rotator trace` | ◐ criteria values that come from a hosted list for some types; the auto-monetizer is set on the page only |
| Mobile Apps (incl. goals, SKAN encodings, integrity) | `/apps/…`, `/goals/…` | `p202 app …`, `p202 goal …` | ✅ |
| Get LP Code | `GET /landing-pages/{id}/code` (`?offers=campaign:12,rotator:3` for an advanced page) | `p202 landing-page code <id>` (`--offer`) | ✅ |
| Get LP Code › Check my page, and each page's code check on Landing Pages | `POST /landing-pages/{id}/check` | `p202 landing-page check <id>` | ✅ |
| Get Links | `POST /trackers`, `GET /trackers/{id}/url` (`t202kw`, `c1`–`c4`, `utm_*`, the source's custom variables) | `p202 tracker create`, `tracker create-with-url`, `tracker get-url`, `tracker bulk-urls` | ✅ |
| Home › Get started | `GET /setup/progress` | `p202 setup progress` | ✅ |
| Postback / Pixel › Send a test conversion | `POST /setup/tracking-check` with `url` | `p202 setup check --url` | ✅ |
| Help › Is my tracking working?, Run a test | `GET /setup/tracking-check`, `POST /setup/tracking-check` | `p202 setup health`, `p202 setup check` | ✅ |
| Postback/Pixel | `GET /conversions/postback-code` | `p202 conversion postback-url`, `p202 conversion pixel` (`--type simple\|advanced\|universal`, `--iframe`) | ✅ |
| Postback/Pixel: Saved postbacks | `/conversions/postbacks[/{id}[/readiness\|/rotate]\|/apply-mode]`, `GET /conversions/postback-code?postback_id=` | `p202 conversion saved-postback list/get/create/update/delete/rotate/readiness/apply-mode`, `p202 conversion postback-url --postback-id` | ✅ |
| Inbound Log | `GET /conversions/inbound-log` (`search`), `POST /conversions/inbound-log/{id}/record` | `p202 conversion inbound-log --search`, `p202 conversion inbound-log record <inbound_id>` | ✅ |
| Inbound Log: postbacks waiting or failed | `GET /conversions/postback-queue`, `POST /conversions/postback-queue/retry` | `p202 conversion postback-queue`, `p202 conversion postback-queue retry` | ✅ |
| Inbound Log: accepted by your edge, not recorded here | `GET /conversions/undelivered` | `p202 conversion inbound-log --undelivered` | ✅ |
| Outbound Log | `GET /deliveries` (`channel`, `status`, `endpoint_id`), `POST /deliveries/{channel}/{id}/replay` | `p202 delivery list`, `p202 delivery replay <channel> <delivery_id>` | ✅ |
| Inbound Log: Shopify refunds not recorded | `GET /conversions/shopify-refunds`, `POST /conversions/shopify-refunds/{id}/record`, `POST /conversions/shopify-refunds/{id}/close` | `p202 conversion shopify-refunds list`, `record`, `close` | ✅ |
| Offline Conversions: the download | `GET /conversions/offline-export`, `GET /conversions/offline-export/summary` | `p202 conversion offline-export` (`--summary`) | ◐ the conversion names and the fetch URLs are set on the page only: a URL's key is shown once, there |

## Overview

| Page | API | CLI | |
| ---- | --- | --- | - |
| Campaign Overview | `/reports/summary`, `/reports/breakdown?breakdown=campaign` | `p202 report summary`, `report breakdown`, `p202 dashboard` | ✅ |
| Breakdown Analysis | `/reports/timeseries`, `/reports/breakdown` | `p202 report timeseries`, `report breakdown` | ✅ |
| Day Parting / Week Parting | `/reports/daypart`, `/reports/weekpart` | `p202 report daypart`, `report weekpart` | ✅ |
| Analyze › Bot Clicks | `/reports/bot-clicks` | `p202 report bot-clicks` (`--print request\|exclusions\|placement-exclusions` for the texts to copy) | ✅ |
| Analyze › Bot Clicks, the AI agents table | `/reports/groups?by=agent_kind,agent,agent_proof`, `agent_id` and `agent_kind` on every `/reports/*` | `p202 report groups --by agent_kind,agent,agent_proof`, `--agent-id`, `--agent-kind` | ✅ |
| Analyze › Referers, the From ChatGPT table | `/reports/breakdown?breakdown=chatgpt`, `chatgpt` on every `/reports/*` | `p202 report breakdown --breakdown chatgpt`, `--chatgpt` | ✅ |
| Analyze › Hour by Day | `/reports/hour-by-day` | `p202 report hour-by-day` (`--paste google\|microsoft\|meta` for the schedules) | ✅ |
| Group Overview (up to four groupings, nested, with subtotals) | `GET /reports/groups?by=…` (Goal / source is `goal`, Transaction ID `transaction`) | `p202 report groups --by …` | ◐ every level but Publisher/User, which is one group in an account's own report: the user its clicks belong to. The publishers its links credited are `publisher` |
| Channel Mix (what each traffic source's spend adds to total sales, and the budget move to make) | `GET /reports/channel-mix` | `p202 report channel-mix` (`--weekly`) | ✅ |
| Untracked Sales (sales from visitors who refused tracking, by day and campaign) | `GET /reports/refused-sales` | `p202 report refused-sales` | ✅ |
| Pacing (this month's spend against a budget and a target cost per sale, and the daily budget to set) | `GET /reports/pacing` | `p202 report pacing` (`--schedule`) | ✅ |
| Group Overview's Match method level (conversions by how their click was found) | `GET /reports/groups?by=match_method`, `GET /conversions/match-methods`, `GET /conversions?match_method=…` | `p202 report groups --by match_method`, `conversion match-methods`, `conversion list --match-method …` | ✅ the two `conversions` answers go by conversion time, not click time |
| Late Sales (sales still to come for the recent days, by day and by traffic source) | `GET /reports/late-sales` | `p202 report late-sales` (`--by-source`) | ✅ |
| Rotator breakdown | `GET /rotators/{id}/stats` | `p202 rotator stats` | ✅ each rule by the rule the click matched, offer-rotator clicks included, as the page counts them |

## Analyze

| Page | API | CLI | |
| ---- | --- | --- | - |
| Keywords, Text Ads, Countries, Cities, Regions, ISP/Carrier, Landing Pages, Devices, Browsers, Platforms | `/reports/breakdown?breakdown=…` | `p202 report breakdown --breakdown …`, `p202 analytics --group-by …` | ✅ |
| Referers, IPs, Custom Variables (`c1`–`c4`, UTM, a source's own as `var:<parameter>`), device type, rotator and rule | `/reports/breakdown?breakdown=referer\|referer_url\|ip\|c1…c4\|utm_*\|var:…\|device_type\|rotator\|rotator_rule` | `p202 report breakdown --breakdown …` | ✅ |
| Analyze › Publishers (what each publisher's links did) | `/reports/breakdown?breakdown=publisher`, `/reports/groups?by=publisher,publisher_link,campaign`, `publisher_id` on every `/reports/*` | `p202 report breakdown --breakdown publisher`, `p202 report groups --by publisher,publisher_link,campaign`, `--publisher-id` | ✅ |
| Analyze › Geo Confidence (how sure each country's, region's or city's results are, and what to scale, pull back or exclude) | `/reports/geo` | `p202 report geo`, connector `report_geo` | ✅ |
| Analyze › Geo Confidence › Apply to Google Ads (the calls written to a Google Ads campaign) | `/destinations/{id}/google-ads/campaigns`, `/destinations/{id}/google-ads/geo-bids` | `p202 destination campaigns`, `p202 destination geo-bids` | ✅ |
| Analyze › Ad Fatigue (which ads are wearing out, how sure, and when to have a new one live) | `/reports/fatigue` | `p202 report fatigue` | ✅ |
| Analyze › Client Report (a range written up for a client: what happened, why, what next; copy, download, print) | `GET /reports/client` (`html=1` for the document) | `p202 report client` (`--html`) | ✅ |
| Analyze › Account Health (a Google Ads export checked for waste and setup problems) | `POST /reports/account-health` | `p202 report account-health --file export.csv [--ppc-network-id 3]` | ✅ |
| The pages' filters (text ad, region, ISP, browser, platform, device type, keyword, IP, referer, "show") and periods | every `/reports/*` | every `p202 report …` command | ✅ |
| Customer LTV (customers, companies, subscriptions, products, fields, webhooks, integrations, merges) | `/ltv/…` | `p202 ltv …` | ✅ |
| Mobile Apps | `/apps/report`, `/apps/postbacks` | `p202 app report`, `app postbacks` | ✅ |
| CSV downloads | every list and report as JSON | `--csv` on any list or report, `--all` for every page | ✅ |

## Visitors and Spy

| Page | API | CLI | |
| ---- | --- | --- | - |
| Visitors › Not fraud (a click IPQualityScore filtered) | `POST /clicks/{id}/not-fraud` | `p202 click not-fraud <id>` | ✅ |
| Visitors: each click with its campaign, source, keyword, IP, location, device, referrer and landing URLs | `/clicks`, `/clicks/{id}`, `/clicks/{id}/conversions` | `p202 click list`, `click get`, `click conversions` | ✅ the same filters and periods as the reports |
| Spy: the newest clicks, then each new one | `/clicks` polled | `p202 click list --follow` | ✅ |

## Update

| Page | API | CLI | |
| ---- | --- | --- | - |
| Update Subids | `POST /conversions/subids` | `p202 conversion mark-subids` | ✅ |
| Update CPC | `POST /clicks/cpc` | `p202 click update-cpc` | ✅ |
| Reset Campaign Subids | `POST /conversions/subids/reset` | `p202 conversion reset-subids` | ✅ |
| Delete Subids | `POST /conversions/subids/delete` | `p202 conversion delete-subids` | ✅ |
| Upload Revenue Reports | `POST /conversions/uploads` | `p202 conversion upload-revenue` | ✅ |

Every Update write previews with `?dry_run=1` (`--dry-run`).

## Account

| Page | API | CLI | |
| ---- | --- | --- | - |
| Personal Settings: profile, password, time zone, currency, report and privacy preferences | `/users/{id}`, `/users/{id}/preferences` | `p202 user update`, `p202 user prefs get/update` | ✅ |
| Personal Settings: Click filtering (the checks, the repeat window, the address list, testing an address) | `/users/{id}/click-filter` | `p202 click-filter get/set/list/test` | ✅ |
| Personal Settings: Money-loss alerts (the settings, the alerts raised) | `/users/{id}/alert-settings`, `/users/{id}/alerts` | `p202 alert get/set/list` | ◐ Send a test alert is the page's only |
| Setup › Check Links: the links being watched | `/users/{id}/watched-links` | `p202 alert links` | ✅ |
| Home: money-loss alerts and the account's notices | `/dashboard/attention`, `/dashboard/attention/{item}/dismiss`, `…/restore` | `p202 attention list/dismiss/restore`; dismissing has no page, and hides the item from Home | ✅ |
| Personal Settings: REST API keys | `/users/{id}/api-keys` | `p202 user apikey create/list/rotate/delete`, `p202 whoami` | ✅ |
| Account › AI agent limits (on or off, mode, caps, steps, approvals, kill switch and what it paused, recent decisions) | `/agent-guard`, `/agent-guard/kill`, `/agent-guard/reset`, `/agent-guard/log` | `p202 agent-guard show/set/kill/reset/log`; `agent-guard check` (`POST /agent-guard/check`) has no page | ✅ |
| Account › Weekly brief (last week in one read, sending it on Mondays) | `GET /reports/weekly-brief`, `/users/{id}/weekly-brief` | `p202 brief show/status/set` | ✅ |
| Account › Proposed changes (each proposal in words, approve, discard) | `/staged-changes`, `/staged-changes/{id}/review`, `/staged-changes/{id}/apply`, `/staged-changes/{id}/discard` | `p202 change list/show/apply/discard` | ◐ the notice of a new proposal is set on the page |
| Account › Referral tokens: token on the links, event ledger on or off | `GET`/`PUT /referral/settings`, `GET /referral/ledger` | `p202 referral settings`, `settings set`, `ledger` | ✅ |
| Account › Key activity (what each key read, changed and proposed, by area; revoke) | `DELETE /users/{id}/api-keys/{keyId}` or `…/by-ref/{ref}` for the revoke; last use in `/users/{id}/api-keys` | `p202 user apikey list/delete` | ◐ the record by area is the page's |
| Personal Settings: the my.prosper202.com customer key, LPO pairing | — | — | — hosted service |
| Settings: what's new in the installed version | `/system/release-notes` | `p202 system release-notes` (`--since` for every later version) | ✅ |
| Settings: versions, cron, DataEngine, memcache, database size | `/system/info`, `/system/cron`, `/system/dataengine`, `/system/db-stats`, `/system/metrics` | `p202 system info`, `system cron`, `system dataengine`, `system db-stats`, `system metrics` | ✅ |
| Settings: Download diagnostics, for support | `/system/diagnostics` | `p202 system diagnostics` | ✅ |
| Settings: tables that are not partitioned, and the SQL | `/system/partitions` | `p202 system partitions [--sql]` | ✅ |
| Settings: login log | `/system/login-log` | `p202 system login-log` | ✅ |
| Settings: click-data retention, request header retention, delete before a date | `/system/retention`, `/system/retention/delete-before` | `p202 system retention show/set/delete-before` | ✅ |
| Settings: hosting details | `/system/host-survey` | `p202 system host-survey show/share/decline` | ✅ |
| Settings: ISP lookup | `/system/isp-lookup` | `p202 system isp-lookup show/enable/disable` | ✅ |
| Settings: traffic sources in another user's account (the notice and its panel) | `/system/traffic-source-owners`, `/system/traffic-source-owners/repair`, `/system/traffic-source-owners/split` | `p202 system traffic-source-owners show/repair/split` | ✅ |
| Licence: state, ask for one, install a licence file | `/system/licence`, `/system/licence/renew` | `p202 system licence show/renew/install` | ✅ |
| Settings: AutoCron | `/system/autocron` | `p202 system autocron show/enable/disable` | ✅ |
| Settings: "update available" | — | — | — hosted service |
| 3rd Party API Integrations: JVZoo's affiliate server-to-server postback URL | `GET /conversions/postback-code?amount={affiliate_amount}&subid={tid}` | `p202 conversion postback-url --amount '{affiliate_amount}' --subid '{tid}'` | ◐ add `&txid={transaction_id}&status={transaction_type}` to it by hand; the page's URL has them |
| 3rd Party API Integrations: Your connections, and each connection's own page (Integration Status for a role without this page) | `GET /integrations`, `GET /integrations/{key}`, `POST /integrations/{key}/test` | `p202 integration list`, `get <key>`, `test <key>` | ✅ |
| 3rd Party API Integrations: each integration's secret | `/users/{id}/preferences` | `p202 user prefs update` | ✅ |
| 3rd Party API Integrations: the URLs to paste into each network | `/system/integrations` | `p202 system integrations` | ✅ |
| 3rd Party API Integrations: record the notifications held for their currency | `/system/integrations/record-held` | `p202 system integrations record-held <integration>` | ✅ |
| 3rd Party API Integrations: Postback authentication | `GET`/`PUT /conversions/postback-auth`, `GET /conversions/postback-auth/readiness`, `POST /conversions/postback-auth/rotate` | `p202 conversion postback-auth get`, `readiness`, `set --mode`, `rotate --credential --grace-hours` | ✅ |
| 3rd Party API Integrations: DNI networks | — | — | — hosted service |
| Attribution: models, reports, journeys, exports | `/attribution/…` | `p202 attribution …` | ✅ |
| User Management: users, roles, keys | `/users`, `/users/{id}/roles`, `/users/{id}/api-keys` | `p202 user …`, `user role …`, `user apikey …` | ✅ |
| AI Skills: the media buyer skills for your settings, their ZIPs, checking a SKILL.md | `/reports/skills`, `/reports/skills/{id}`, `/reports/skills/check` | `p202 skill list/show/install/check` | ◐ the ZIPs for claude.ai are the page's; `p202 skill install` writes the folders Claude Code reads |
| What Prosper202 Learned: each learned setting, its evidence, Check now, Use expert default / Use learned | `/learning`, `/learning/refresh`, `/learning/hold`, `/learning/release` | `p202 learning list/refresh/hold/release` | ✅ |
| Extensions: add, turn on and off, settings, new credentials, upgrade, go back, uninstall | `/extensions…` | `p202 extension …` | ✅ |
| 1-click upgrade | — | — | ✗ run the upgrade from the page; `p202 system info` says when one is needed |
| GeoIP database: MaxMind account, refresh now | — | — | ✗ set up and run in Settings › GeoIP database; `p202 system info` reads its age and how the last refresh ended (`geoip_database`, `geoip_refresh`) |
| VIP Perks, App Store, Hot Deals, TV202, Help | — | — | — hosted services and content |

## Not on any page

What the CLI and API add that the UI has no page for: staging a write
(`--staged`), dry-run previews of every delete and Update
write, idempotent creates, `p202 sync`/`diff`/`export`/`import` across
servers, forecasts and forecast events, goals evaluation, the change feed,
`p202 commands --brief`, `p202 search` and `p202 commands --json` for
discovering commands, and
`p202 eval` for agent evaluation cases.
