# Users API

Manage users, roles, API keys, and preferences.

## User Endpoints

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/users` | Admin | List all users |
| `GET` | `/users/{id}` | Self or Admin | Get user details |
| `POST` | `/users` | Admin | Create a user |
| `PUT` | `/users/{id}` | Self, or a user you may manage | Update a user |
| `DELETE` | `/users/{id}` | Super user | Soft-delete a user (never user 1 or yourself) |

### Who may act on whom

The API keeps the rules of **Account › User management**. *Admin* means the
Admin or Super user role; only the Super user role carries the
`add_edit_delete_admin` permission.

- **Your own account**: your email, name and password are always yours to
  change; changing your own password, or your own email to another
  address, needs `current_password` as well (see
  [User Fields](#user-fields)), since the lost-password page mails its reset
  to the stored email. Your preferences, your API keys and your time
  zone are Personal Settings', and need the `access_to_personal_settings`
  permission, as the page does (it shows a user without it only their email
  and password); the Campaign manager, optimizer, viewer and Publisher roles
  do not carry it. Your username and active flag are the Users page's and
  need a user you may manage, even when it is you.
- **Another user's account** needs Admin, and:
  - only user 1 acts on user 1 (the Super user account the installer
    created), whether to read its keys and preferences or to change them;
  - an account holding the Admin or Super user role is acted on only by a
    Super user — an Admin cannot change another Admin, nor its own roles.
- **Roles**: Super user (role 1) is never granted; Admin (role 2) is granted
  only by a Super user; user 1's roles are fixed.
- **Removing a user** needs the Super user role, and never removes user 1 or
  the caller. A browser the user is signed in on is signed out at its next
  request, as for a user switched off.

A refusal is `403` with the rule in `message`. Before these rules, an Admin
key could grant itself Super user, mint a full-access key for user 1 and set
user 1's password; `tests/Api/V3/UserManagementRulesInstanceTest.php` drives
each refusal against a running instance.

## Role Endpoints

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/users/roles` | Any Authenticated | List all available roles |
| `POST` | `/users/{id}/roles` | Admin, under the [rules above](#who-may-act-on-whom) | Assign a role to a user (`role_id`: a positive whole number; 2 needs a Super user, 1 is never granted) |
| `DELETE` | `/users/{id}/roles/{roleId}` | Admin, under the [rules above](#who-may-act-on-whom) | Remove a role from a user |

## API Key Endpoints

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/users/{id}/api-keys` | Self with `access_to_personal_settings`, or a user you may manage | List API keys (masked) |
| `POST` | `/users/{id}/api-keys` | Self with `access_to_personal_settings`, or a user you may manage | Generate a new API key |
| `POST` | `/users/{id}/api-keys/replace` | Self with `access_to_personal_settings`, or a user you may manage | Replace a key: a new one with the same scope and label, the old one works 24 hours more |
| `DELETE` | `/users/{id}/api-keys/{keyId}` | Self with `access_to_personal_settings`, or a user you may manage | Delete an API key |
| `DELETE` | `/users/{id}/api-keys/by-ref/{ref}` | Self with `access_to_personal_settings`, or a user you may manage | Delete an API key you no longer have, by the `ref` the list answers |

API keys are masked after the first 8 characters in list responses. The full key is only returned once, at creation time.

A key can be named when it is created, for what will use it: `"label"` in the body of `POST /users/{id}/api-keys`, `--name` on `p202 user apikey create`, or the name field in My Account. A name is up to 100 characters on one line and does not start with "AI:"; anything else is refused with `422`. It shows in the key lists and carries over when the key is replaced.

From 1.9.80 each key in the list also carries `last_used_at` (when it last authenticated a request, to within five minutes; `null` when no use is recorded), `last_used_api` (`v1`, `v2` or `v3`), `last_used_client` (the `User-Agent` that request sent, as the client named itself) and `ends_at`. `ends_at` is set on a key that was replaced, in My Account › Personal Settings › API keys, with `POST /users/{id}/api-keys/replace` (body `{"api_key": "<the old key>"}`) or with `p202 user apikey rotate`: the replaced key keeps working for 24 hours and is refused with `401` from then on, with a message saying it was replaced. It stays in the list for seven days after it ends and is then removed. To end a key at once, delete it. Replace answers `409` for a key already replaced and for an AI app's key (connect the app again), and `403` to a scoped caller for a key broader than its own.

From 1.9.80 each key also carries `device_name`: the device an app signed in on ([Signing an app in](35-app-sign-in.md)), or `null` for any other key. Such a key is ended with **Sign out this device** in My Account, by the app itself (`POST /connect/revoke`) or with `DELETE`; replacing it answers `409`.

From 1.9.80 each key also carries `ref`, which names it where the key itself is not known. It is the key's SHA-256 and signs in to nothing. `DELETE /users/{id}/api-keys/by-ref/{ref}` deletes that key; `p202 user apikey delete <user_id> --ref <ref>` does the same. With `?staged=1` the delete is proposed for a person to approve, which a delete that names the key itself cannot be: the proposal would show a working key to everyone who reviews it.

### What a key did

From 1.9.80, Account › **Key activity** lists each API key and AI connection of yours with the areas it read, changed and proposed in and when, its latest single changes and proposals, and a Revoke button that ends it as API keys' own does. An admin can pick another user they may manage.

- A read or a proposal counts when the API answered it. A change counts when it was made or may have been made: the client hung up, the answer was an error after the write, or an ad platform did not confirm it. A refused request (4xx) does not count.
- A repeat answered from an earlier request (`idempotent_replay` or `duplicate`) does not count: it changed nothing. Applying a staged change counts as a change by the key that applied it. A `dry_run` counts as a read.
- A change that reached a second area shows there too when the change feed holds it. `POST /ppc-networks/chatgpt-ads`, for one, also makes a traffic source account.
- Times are right to within five minutes: a key's further use of the same area inside five minutes is not written, so a busy key costs one write per area in that time.
- The record is made as the request ends, after the answer is sent. Under PHP-FPM the client does not wait for it. Under other servers the client can wait for it, for about a second at most when another request holds the row. A record that cannot be made is logged. A PHP process that is killed outright records nothing.
- Single changes come from the change feed: the newest 5,000 each of campaigns, categories, traffic sources, traffic source accounts, landing pages, text ads and tracking links, across the install. For other areas the page has only the time. A part of the feed, or the proposals, that cannot be read is named on the page.
- Not there: changes made on the web pages (a person made them, not a key), anything before 1.9.80, and API v1 and v2 calls beyond the key's last use.
- A revoked key stays on the page for 30 days, marked **Revoked**, with who revoked it and when, and what it did up to then. Kept of the key itself are its name and its first four characters: no key, no hash. The hourly cron job removes the record after 30 days. A request still running when its key is revoked may not be in it. A key that was replaced leaves the page a week after it ends, and is not kept.
- Revoking a key leaves its proposed changes waiting. The page says how many still wait and links to Proposed changes.
- A proposed delete is answered with the record it would delete, and it counts as a proposal, not as a read.

## Preference Endpoints

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/users/{id}/preferences` | Self with `access_to_personal_settings`, or a user you may manage | Get user preferences (an integration secret only as whether one is stored, never the secret) |
| `PUT` | `/users/{id}/preferences` | Self with `access_to_personal_settings`, or a user you may manage | Update preferences |

## Money-loss Alert Endpoints

Personal settings › **Money-loss alerts**
([what is alerted](../features/money-loss-alerts.md)). The page and these
routes check every value with the same rule and read the same list. Every
route asks what the preferences ask: your own with
`access_to_personal_settings`, or a user you may manage. The `PUT` can be
staged (`?staged=1`).

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/users/{id}/alert-settings` | The settings, where the alerts can go (`delivers_to`) and `limits` |
| `PUT` | `/users/{id}/alert-settings` | Change any of the settings below |
| `GET` | `/users/{id}/alerts?days=30&limit=20` | The alerts raised, the latest seen first; `days` up to 90, `limit` up to 200 |
| `GET` | `/users/{id}/watched-links` | The offers and landing pages checked every hour and what the last check found |

| Field | Value | Default |
| ----- | ----- | ------- |
| `enabled` | raise alerts at all | on |
| `notify_email`, `notify_slack`, `notify_telegram`, `notify_webhook` | send them there | on |
| `check_links` | check the links visitors are sent to every hour | on |
| `open_offer_links` | also open each offer's link once a day, and hourly while it is down, which its network may count as a click | off |
| `switch_off_dead_rules` | switch a redirector's rule off while every link it sends to is down | off |
| `gap_multiple` | 2 to 20: how many times its usual gap a campaign may go without a conversion | 5 |
| `min_conversions` | 3 to 1000: the converting hours in 7 days that make a campaign steady | 10 |
| `daily_cost_cap` | 0 to 9999999.99: a day's cost with no conversion that is an alert; 0 is no cap | 0 |

A field left out keeps its value; an unknown field or a value out of range is
a 422 naming it. `delivers_to` has the email address and whether a Slack
webhook and a Telegram bot are set, never the webhook's address or the bot's token.

```bash
curl -s -X PUT "$P202/api/v3/users/1/alert-settings" -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" -d '{"daily_cost_cap": 150, "notify_slack": false}'
```

Each alert has its `kind`, `message`, the `page` that shows the problem,
whether it is still going on (`active`), how it was sent (`delivery`:
`sent`, `failed`, `nowhere` or `not_tried`, with `sent_by` and
`delivery_note`) and whether it was `dismissed`. `truncated` says there are
more than `limit`. To show and dismiss what needs attention, alerts and the
rest, use [`GET /dashboard/attention`](34-attention.md).

Each watched link has its `kind` (`offer`, `landing_page`,
`redirector_default` or `redirector_rule`), `name`, `host`, `status` (`ok`,
`failing` after one failed check, `down` after two, or `unknown`), `detail`
in words, and the `route` it took when it was opened. `checking` says whether
the checks are on, and `rules_switched_off` lists the redirector rules that
are off because their links are down.

## Weekly Brief Endpoints

Account › **Weekly brief** ([what it says](../features/weekly-brief.md)).
Both ask what the preferences ask: your own with
`access_to_personal_settings`, or a user you may manage. The `PUT` can be
staged (`?staged=1`).

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/users/{id}/weekly-brief` | `enabled`, `next_at`, `sent_at`, `problem` (why the last one due was not sent) and `sent_to` |
| `PUT` | `/users/{id}/weekly-brief` | `{"enabled": true}` or `{"enabled": false}` |

A user whose role may not see campaign figures cannot be sent one: turning it
on for them is a 422. The channels are the alert settings' own.

## Click Filter Endpoints

Personal settings › **Click filtering**: which clicks are marked filtered
(recorded and redirected, shown under Filtered clicks, left out of Real
clicks). The page and these routes check every value with the same rule.
Every route asks what the preferences ask: your own with
`access_to_personal_settings`, or a user you may manage. The writes can be
staged (`?staged=1`).

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/users/{id}/click-filter` | The checks, the repeat window, the address list (`entries`) and `limits` |
| `PUT` | `/users/{id}/click-filter` | Change any of `sign_in_addresses`, `crawler_ranges`, `repeat_visits`, `repeat_window` |
| `POST` | `/users/{id}/click-filter/entries` | Add an entry: `address`, `action` (`count` or `filter`), `note` (201) |
| `PUT` | `/users/{id}/click-filter/entries/{entryId}` | Change an entry's `address`, `action` or `note` |
| `DELETE` | `/users/{id}/click-filter/entries/{entryId}` | Remove an entry (`?dry_run=1` previews it) |
| `GET` | `/users/{id}/click-filter/test?ip=203.0.113.7` | Would a click from this address be filtered, and by which rule? Records nothing |

**The checks**, in the order they are asked, each only when the one before
did not filter, and all on by default:

| Field | Filters a click |
| ----- | --------------- |
| `sign_in_addresses` | from an address a user of this install last signed in from (your own clicks) |
| `crawler_ranges` | from the built-in Google, Yahoo, Microsoft, Level 3 and PSI ranges (IPv4) |
| `repeat_visits` | from an address that clicked already within `repeat_window` |

`repeat_window` is `1h`, `6h`, `24h` (the default) or `7d`. `24h` is the
check as it always was: an address is remembered until the daily cleanup
removes it once it is a day old, so a repeat is filtered for a day to two
after the first click (longer without a cron job). The other windows are
exact; `7d` keeps the account's addresses for a week. The first click is
always counted. Under privacy the remembered address is the masked one
(/24, /48), so neighbours in one block are one visitor
([Privacy](#privacy-user_pref_privacy)).

**The address list** holds up to 500 entries, each an IPv4 or IPv6 address
or a CIDR block (`203.0.113.7`, `203.0.113.0/24`, `2001:db8::/32`), at most
/8 (IPv4) or /16 (IPv6) wide. `count` means always counted and beats every
check; `filter` means always filtered and beats the checks above. When a
click falls in several entries, a `count` entry wins, then the narrowest
block. A block is written where it starts (`203.0.113.7/24` is refused,
naming `203.0.113.0/24`), an IPv4 address as IPv4 (`::ffff:203.0.113.7` is
refused, naming `203.0.113.7`; a click that arrives that way is matched as
IPv4), and the same block twice is a 409 naming the entry. An entry is
compared with the address the click arrives from, before privacy masks it.
That address is the one the click path records, which a forwarding header
can claim (behind no proxy, a visitor chooses it), so keep `count` for
addresses you trust.

**Bot detection** (the visitor's browser, `click_bot`) is separate and always
filters; the test does not cover it. The test asks the sign-in check of the
account's own last sign-in address only, so it never says where another user
of the install signed in from; a click from another user's address is still
filtered.

A change applies to clicks from then on. An account that never changes
anything is filtered exactly as before 1.9.79. GET's body can be sent back
to PUT whole: `entries` and `limits` are accepted unchanged and refused
changed. Each filtered click records which rule filtered it, served as
`filter_reason` on [GET /clicks](09-clicks.md#why-a-click-is-filtered).

```bash
curl -s "$P202/api/v3/users/1/click-filter/test?ip=198.51.100.7" -H "Authorization: Bearer $KEY"
# {"data":{"ip":"198.51.100.7","filtered":false,"reason":null,"entry":null,
#   "explanation":"Counted: no rule filters it. Its next click before the daily cleanup would be filtered as a repeat visit.",
#   "checks":{"filter_list":null,"sign_in_address":{"enabled":true,"matches":false},
#             "crawler_range":{"enabled":true,"matches":false},
#             "repeat_visit":{"enabled":true,"window":"24h","matches":false}}, ...}}
```

## User Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `user_name` | string | Yes | Username, 1-50 characters; another account's (in any case) is `409`. Changing it on `PUT` renames the account, as the Users page does: it needs a user you may manage, even when that is you |
| `user_email` | string | Yes | Email address, at most 100 characters; another account's is `422`, and a deleted user's can be used again. Changing your own to another address needs `current_password`; the stored address sent back (a GET body) does not |
| `user_pass` | string | Yes (create) | Password, 8-72 characters (bcrypt reads only the first 72 bytes), hashed server-side. On an update, every remember-me key the user holds is deleted in the same write, so no browser kept signed in ("Keep me signed in") signs in with a cookie from before the new password, and every browser signed in as the user is signed out at its next request; a key or session that cannot be ended leaves the old password and answers `500` |
| `current_password` | string | When you change your **own** `user_pass`, or your **own** `user_email` to another address | Your present password, as Personal settings asks for it: a key that is not the password must not be enough to take over the sign-in, by a new password or by a new email the reset link is mailed to. Missing or wrong is `422` naming `current_password`. A Super user or Admin changing another user's password or email does not send it |
| `user_fname` | string | No | First name, at most 50 characters |
| `user_lname` | string | No | Last name, at most 50 characters |
| `user_timezone` | string | No | A PHP time zone name such as `America/New_York`, as Personal settings offers them (default: UTC); anything else is `422` |
| `user_active` | integer | No | `1` can sign in and use its API keys (default), `0` cannot: its keys answer `401`, and a browser it is signed in on is signed out at its next request, also one that makes no request until the user is `1` again. Every remember-me key the user holds is deleted in the same write, so no browser kept signed in signs back in when the user is `1` again; a key that cannot be deleted leaves the user as they were and answers `500`. Any other value is `422` rather than read as `0` |

A user also answers `user_public_publisher_id` (read-only): the id a publisher
link carries as `t202pubid`. Add `&t202pubid=<id>` to a tracking link to make
it that user's publisher link; its clicks are credited to the user when they
hold the Publisher role, the link's account may manage users, and that account
gave them the role (`POST /users/{id}/roles`, User management) or made a
publisher link for them in Get Links (since 1.9.80; the upgrade counts every
pair that was credited before). Any other `t202pubid` credits no
one, and the click is still recorded. Reports
break down and filter by publisher ([Reports](11-reports.md)).

## Preference Fields

`PUT /users/{id}/preferences` takes any subset of these. Each value is held to
the rule of the settings page that owns it, before anything is written; a key
not in this table is refused with `422` naming it rather than dropped, and a
free-text value given as `""` clears it. `GET` returns the whole preferences
row, and never an integration secret: each one is answered as whether one is
stored, `"cb_key": {"stored": true}` (or `false`). Those are the fields set on
Integrations below (`GET /system/integrations` says how many PayKickstart keys),
and the Landing Page Optimizer's `lpo_site_key` and `lpo_bridge_config`. A
column is served as stored only once it is on the list of columns that hold
no credential (`Prosper202\User\ServedPreferences`), so a new one is a secret
until someone decides otherwise.

A body `GET` answered can be sent back whole. Each key it holds that is not
in the table below (`user_id`, `cb_verified`, the report filters, …) is
read-only: accepted with the value `GET` gave it and refused with any other. A secret's
`{"stored": …}` sent back as `GET` gave it keeps the secret; any other object
is refused naming the field, so `{"stored": false}` does not remove one (send
`""`), and to change one send the new secret as a string. A body of nothing
but unchanged keys is `422` (`No valid fields to update`).

| Field | Values | Set on |
| ----- | ------ | ------ |
| `user_tracking_domain` | host such as `track.example.com`; `""` (what the installer leaves) builds a page's links on the address the page was opened on, and what is sent elsewhere on the server's own name ([FAQ](../tutorials-and-guides/11-frequently-asked-questions-faq.md#does-the-installer-set-my-tracking-domain)) | Personal settings |
| `user_daily_email` | hour `00`-`23`, or `""` for never; **no effect since 1.9.79**, when Tracking202 switched the hosted daily email report off. Still accepted and stored, so existing scripts are not refused | nowhere (Personal settings until 1.9.79) |
| `user_keyword_searched_or_bidded` | `searched`, `bidded` | Personal settings |
| `user_pref_referer_data` | `browser`, `t202ref` | Personal settings |
| `user_pref_dynamic_bid` | `0` (cost from the tracker), `1` (from the `t202b` parameter: a bid from 0 to 99.99, or the tracker's CPC for any other) | Personal settings |
| `user_pref_privacy` | `disabled`, `eu`, `all`: the three switches below at once (see [Privacy](#privacy-user_pref_privacy) below) | Personal settings |
| `user_pref_privacy_masking`, `user_pref_privacy_cookies`, `user_pref_privacy_consent` | `disabled`, `eu`, `all`, each for one purpose; one you do not send keeps its setting | Personal settings |
| `user_pref_consent_banner` | `1` (landing pages show the consent banner to a visitor the privacy setting holds back, unless the page has a consent tool of its own), `0` (none); see [Visitor consent](#visitor-consent) below | Personal settings |
| `user_pref_consent_tools` | `1` (landing pages take the answer of the page's IAB TCF v2 or Google Consent Mode tool), `0` (only `p202.consent()` and the banner count) | Personal settings |
| `user_pref_consent_signals` | `off`, `restricted`, `all`: what clicks do with a visitor's consent cookies (see [Consent cookies](../features/consent.md#consent-cookies-on-clicks)) | Personal settings |
| `user_pref_visitor_cookie_days` | `1` to `395`: days the `p202vid` cookie lasts, `180` unless set | Personal settings |
| `user_retention_clicks_days`, `user_retention_conversions_days`, `user_retention_ips_days`, `user_retention_identity_days`, `user_retention_deliveries_days` | days this account's records are kept, `0` (the default) to keep them: [Retention](#retention) | Personal settings |
| `user_consent_title`, `user_consent_text`, `user_consent_accept`, `user_consent_reject`, `user_consent_link` | the banner's wording: at most 80, 600, 40, 40 and 40 characters of text with no control characters, or `""` for the default wording | Personal settings |
| `user_consent_policy_url` | the privacy policy the banner links to: an `http://` or `https://` address of at most 255 characters, or `""` for no link | Personal settings |
| `user_pref_same_ip_fallback` | `1` (a pixel that names no click credits your latest click from the visitor's IP address), `0` (it credits none); see [Same-IP fallback](#same-ip-fallback-user_pref_same_ip_fallback) below | Personal settings |
| `user_pref_fast_postbacks` | `1` (a server postback is answered once it is checked and kept, and recorded right after), `0` (it is recorded, then answered; the default); see [Answer postbacks at once](10-conversions.md#answer-postbacks-at-once-user_pref_fast_postbacks) | Personal settings |
| `user_pref_click_id_params` | the postback parameters your networks send an ad click id back in, comma-separated (`aff_sub3`), or `""` for none; see [Ad click id parameters](#ad-click-id-parameters-user_pref_click_id_params) below | Personal settings |
| `user_pref_cloak_referer` | `origin`, `never` | Personal settings |
| `user_pref_ad_settings` | `show_all`, `hide_all` (the offers panel). `hide_login` was removed in 1.9.80 and is refused naming its replacement: an admin of a paid install hides the sign-in page's ad on Account › Settings › Sign-in page ad | Personal settings |
| `user_account_currency` | a supported 3-letter code | Personal settings: **re-prices every campaign's payout** into it through the exchange-rate service, in the same transaction as the rest of the request; `502` and nothing written when the service gives no rate. Conversions already recorded keep the currency they were recorded in and are not converted; the answer says so under `currency_change` ([Currencies](../features/conversion-currency.md)) |
| `user_pref_time_predefined` | `today`, `yesterday`, `last7`, `last14`, `last30`, `thismonth`, `lastmonth`, `thisyear`, `lastyear`, `alltime` | report pages |
| `user_pref_limit` | `10`, `25`, `50`, `75`, `100`, `150`, `200` | report pages |
| `user_cpc_or_cpv` | `cpc`, `cpv` | report pages |
| `chart_time_range` | `hours`, `days` | Overview chart (kept in `202_charts`, where the chart reads it) |
| `cb_key` | at most 250 characters (changing it resets `cb_verified`). `""` removes it | Integrations |
| `digistore24_passphrase` | the SHA passphrase of the Digistore24 IPN connection that sends to `tracking202/static/digistore24.php`, which you make up and enter in both places: 8 to 250 letters, digits and punctuation, stored trimmed and sealed (`documentation/features/integration-secrets.md`). `""` removes it | Integrations |
| `ipqs_api_key` | at most 250 characters. `""` removes it | Integrations |
| `jvzoo_ipn_secret_key` | the JVZIPN secret key (JVZoo, My Account › Account Details › Seller Settings) both JVZoo URLs are verified with, stored trimmed: at most 250 characters of text (a line break, a control character or bytes that are not UTF-8 are refused, since no notification would verify with them). `""` removes it | Integrations |
| `paykickstart_ipn_secret_keys` | the keys PayKickstart's product IPN is verified with, one for each PayKickstart campaign, separated by commas, spaces or new lines: at most 20, each 8 to 128 letters, digits and punctuation other than the comma. The list **replaces** every stored key (none can be read back), so send them all. A key that is not one is refused by its place in the list, never by its text. `""` removes it | Integrations |
| `shopify_webhook_secret` | the secret Shopify signs the store's webhooks with (Settings › Notifications › Webhooks, or a custom app's client secret), which `tracking202/static/shopify.php` verifies `X-Shopify-Hmac-Sha256` with, stored trimmed and sealed (it replaces the stored one at once, with no overlap; `documentation/features/integration-secrets.md`): 16 to 250 letters, digits and punctuation. `""` removes it | Integrations |
| `user_slack_incoming_webhook` | an `https://` URL at a public address: refused when it names a private, loopback, link-local or metadata address, a local name, a user name or a fragment (`P202_WEBHOOK_ALLOW_NETWORKS` in `202-config.php` admits the operator's own network). Each notice is checked again when it is sent, and one that fails is tried again for about three days. `""` removes it | Integrations |
| `stripe_webhook_secrets` | the signing secrets of the Stripe webhook endpoints that send to `tracking202/static/stripe.php`, each starting `whsec_`, separated by commas, spaces or new lines: at most 10, stored sealed (`documentation/features/integration-secrets.md`). The list **replaces** every stored secret (none can be read back), so send them all. One that is not a signing secret is refused by its place in the list, never by its text. `""` removes it | Integrations |
| `user_telegram_bot` | the bot's token as `@BotFather` gave it, a space, and the chat: its ID (a whole number, negative for a group or channel) or a public channel's `@name`. Each notice is tried again for about three days. `""` removes it | Integrations |
| `zaxaa_api_signature` | at most 250 characters, none a line break or a control character. `""` removes it | Integrations |
| `user_ltv_customer_cparam` | `0` (off), `1`-`4` (c1-c4) | LTV › Settings |
| `user_ltv_personalization_fields` | comma list of `first_name`, `last_name`, `company`, `city`, `country`, `cf:<field_key>`, `rec:next_offer` | LTV › Settings |
| `user_ltv_score_weights` | `volume:N,time:N,scroll:N,video:N,recency:N` summing to 100, or `""` for the defaults | LTV › Settings |
| `user_ltv_rec_fatigue` | `times,days` such as `3,21`, `0` for off, `""` for the defaults | LTV › Settings |

A change to one of the four `user_ltv_` values asks what LTV › Settings asks
of the other LTV settings writes: a key with `ltv:write` whose user's role has
`access_to_api_integrations`, or `403` naming what is missing and nothing
written. The value `GET` gave, sent back, is no change and passes whatever the
role (`principal.ltv.settings_write` on [`/capabilities`](17-capabilities.md)).

### Privacy (`user_pref_privacy`)

From 1.9.80 the setting is three switches, each `disabled`, `eu` or `all`:

| Switch | For a visitor it holds back |
| ------ | --------------------------- |
| `user_pref_privacy_masking` | the stored address is masked, and the user agent a conversion keeps is reduced to browser, system and major versions |
| `user_pref_privacy_cookies` | no tracking cookie is set or read, even after a yes |
| `user_pref_privacy_consent` | no cookie, and nothing that links the visit to another, until they say yes; a destination is sent nothing about them, even after a yes |

The upgrade gives all three the value the account had, so nothing changes
until you change one. To ask first and set cookies after a yes, set
`user_pref_privacy_consent` to `eu` and `user_pref_privacy_cookies` to
`disabled`. An address is sent to IPQualityScore only when neither the masking
nor the consent switch is `all`.

`user_pref_privacy` is the strictest of the three. Sent alone it sets all
three. Sent with a switch it must be the value `GET` gave (a body sent back)
or the strictest the switches come to; anything else is `422`. When something
that knows only `user_pref_privacy` has changed it (an older version, after a
rollback), its value applies to all three. The rest of this section describes
a visitor all three hold back.

A visitor the setting holds back is also asked before anything links them:
until they say yes on the landing page, the page keeps and sends no
landing-page id, a signed customer id links nothing, and no PurLink exit is
issued. Having said nothing is not a refusal, so a later yes on the same page
links the click. See [Visitor consent](#visitor-consent).

Which visitors are held back: no tracking cookies, and their address stored
masked — an IPv4 address keeps its /24 (`203.0.113.0`), an IPv6 one its /48.
That covers every row that keeps a visitor's address: the click, the
conversion's `ip`, the app intakes' `remote_ip` (Android installs and Apple
postbacks), and the error log the click path writes. And every cookie the
tracking links set: the click cookies on the tracker's site, the ones the
landing-page script sets on your page (`tracking202subid`,
`tracking202outbound`, `tracking202pci` and the personalization token), and
the `p202vid` visitor cookie, which a visitor held back is neither given nor
read for (see [Visitor identity](../features/visitor-identity.md)).

A held-back visitor who has said yes still gets [PurLinks](../features/purlinks.md): they set
no cookie and store no address, and record what the tracker's redirect would.
Before a yes, the links fall back to the tracker's redirect.
The deferred pixel, which fires the traffic source's own pixels on the landing
page, is not fired for them.

- `disabled`: nobody.
- `all`: every visitor.
- `eu` ("Enabled for European Traffic"): every visitor GeoIP does not place
  outside Europe and outside the European Union. That is the EU, the EEA
  (Norway, Iceland, Liechtenstein), Switzerland, the United Kingdom and the
  rest of Europe, France's overseas departments — and anyone GeoIP cannot
  place at all: a private or reserved address, a block allocated after the
  bundled database was built (it is GeoLite2 of 2018-07-03), or every visitor
  when the GeoIP library is missing. Holding back for more visitors than the
  EU's is deliberate: the GDPR applies across the EEA, the UK and Switzerland
  have laws of the same shape, and masking more costs a report precision,
  never a visitor privacy.

A new account starts at `eu`: every account made from 1.9.79 on, on a new
install and on an upgraded one, whichever way it is made (the installer,
Settings › Users, `POST /users`, `p202 user create`). An account made before
keeps the setting it had, which is `disabled` unless someone changed it: an
account started there until 1.9.79.

Which setting applies: the stricter of the install's (the first account's,
user 1) and the setting of the account the visitor's click belongs to — the
account that owns the tracker, landing page, campaign or click the request
names, and for the app intakes the account that owns the app (an
unregistered app's postback answers to the install's alone). A value that
cannot be read counts as `all`. Tracking links read the install's alone
before this release, so an account's own setting held back nobody unless the
install's did too. So an account added to an upgraded install holds back its
own visitors from Europe even while the first account is `disabled`; set it
to `disabled` to track them in full. And on a new install the first account's
`eu` holds back every account's: under it, no account's setting can track a
European visitor in full.

What the mask changes downstream. The duplicate-click filter remembers
addresses for a day, and under privacy it can only remember the masked one,
so two visitors in one /24 within a day count as one and the second click is
filtered. The "don't count my own clicks" filter compares the address a click
arrived from with the address you signed in from (stored as it arrived; it is
an operator's record, like the sign-in log), so your own clicks are filtered
under every setting and nobody else in your /24 is. `off.php` reached with
no click and no cookie (always the case for a visitor held back, who has
none) falls back to the visitor's last click by address; under privacy that
address names a /24, so a click is taken only when it is the one click from
that block in the look-back window, and with two or more none is, and the
miss is logged, rather than taking whichever neighbour clicked last. It
makes no guess for a visitor who refuses, nor by a full address (masking
`disabled`) for one who is set no cookie. A
conversion pixel makes no guess by address for a visitor held back (the
[same-IP fallback](#same-ip-fallback-user_pref_same_ip_fallback) below):
pass the subid in the pixel to credit every one. Rate limits on the public
endpoints key on the connection's address as it arrived and are not
affected.

### Ad click id parameters (`user_pref_click_id_params`)

Personal settings › Advanced › **Match conversions by ad click id**. When a
postback or pixel (`gpb.php`, `pb.php`, `gpx.php`, `upx.php`) arrives with its
SubID empty or unfilled, it finds
the click by an ad click id the postback sends back
([Setup](27-setup.md#when-the-network-does-not-send-the-subid-back)). A
postback that sends the id as `gclid`, `gbraid`, `wbraid`, `msclkid`,
`fbclid`, `ttclid` or `oppref` needs nothing here. This setting is for a network that
returns it under its own parameter name: list the names, separated by commas
(`aff_sub3` or `aff_sub3,sub5`), at most 5, each letters, digits, `_` and `-`
as it appears in the postback URL. The value of a listed parameter is tried
as every kind of ad click id, among this account's clicks only. `""` lists
none, the default. The six names above and the parameters a postback already
reads (`subid`, `amount`, `txid`, `p202_token` and the like) are refused.

### Retention

Each account sets its own limits, in days, up to `3650`. `0` keeps the
records, and is what every account has until it chooses, upgraded ones
included. The hourly cron deletes what is past a limit; it cannot be undone.

| Setting | Least | What happens after it |
| ------- | ----- | --------------------- |
| `user_retention_clicks_days` | 30 | the click goes, from every click table and report |
| `user_retention_conversions_days` | 30 | the conversion goes, with its attribution, goal rows, postbacks and destination deliveries. Clicks that old go too, so a report never counts a click whose conversions are missing. The customer and their revenue in LTV stay. A sale with a newer refund waits for the refund |
| `user_retention_ips_days` | 1 | the address on a click and a conversion is shortened (a /24, or a /48 for IPv6) and the conversion's user agent is removed |
| `user_retention_identity_days` | 7 | the identity graph's rows for the click go: its signals' hashes and its link to other visits |
| `user_retention_deliveries_days` | 7 | delivered and failed LTV webhook deliveries go, payload included; waiting ones stay |

An admin's *Auto-delete click data* (Account › Settings) covers every
account's clicks besides; the shorter of the two decides. An address is stored
once for the whole install and named by each click: after the limit no click
of yours names the full one, but the install's list of addresses still holds
it. App installs and postbacks have
[their own windows](19-app-measurement.md#retention).

### Visitor consent

How a landing page asks the visitors the privacy setting holds back
([Consent](../features/consent.md) has the page's side):

- `user_pref_consent_banner`: the landing page script's own banner, with
  equal Accept and Reject buttons, the wording above, and a way to change the
  choice afterwards. An account made from 1.9.80 on starts with it on; one
  made before starts with it off, so a page that already asks with a tool of
  its own does not get a second banner. With it off and no tool, a held-back
  visitor is never asked, and so never linked.
- `user_pref_consent_tools`: read the page's IAB TCF v2 tool (consent to
  purposes 1 and 7) or Google Consent Mode (`ad_storage` in a consent
  update). A tool on the page keeps the banner away whatever this says.

Each choice made on a page is recorded with the click, its source (`banner`,
`page`, `tcf`, `consent_mode` or `consent_mode_ads`) and, for the banner, the wording it was made
under. Global Privacy Control (`Sec-GPC: 1`, `navigator.globalPrivacyControl`)
is a refusal under every setting, `disabled` included, and a yes does not
override it.

### Same-IP fallback (`user_pref_same_ip_fallback`)

Personal settings › Advanced › **Match conversions by IP address**. When a
conversion pixel (`gpx.php`, `upx.php`, `px.php`) names no click, neither by
a subid nor by a tracking cookie, `1` credits the account's latest click from
the visitor's IP address in the last 30 days, and `0` credits none. It is a
guess: behind iCloud Private Relay on iPhones and behind a mobile network's
shared addresses many visitors arrive from one address, and the latest of
them takes the sale. Every conversion it finds is recorded with
`match_method` `same_ip` ([Conversions](10-conversions.md#how-each-conversions-click-was-found)),
so `GET /conversions?match_method=same_ip` lists them.

- **Default.** An account made from 1.9.79 on starts at `0`, the first
  account of a new install included. Every account that existed before the
  1.9.79 upgrade is set to `1`, which is how its pixels converted until then.
  To stop the guesses on such an account, choose Off on that page or send
  `{"user_pref_same_ip_fallback": 0}` here.
- **Never for a visitor who is given no `p202vid` cookie**
  ([Visitor identity](../features/visitor-identity.md#consent)): one the
  privacy setting holds back, one whose pixel request carries a
  `p202_consent` other than `1`, and one on a campaign whose
  `identity_signals` is `0`.
- **Not from an address a visitor refused at.** When a click of the account's
  from that address refused consent in the last 30 days, or was made in them
  and refused, nothing is guessed for the address: the pixel may be that
  visitor's, and it does not say so.
- **Of the same campaign.** A pixel that names a campaign is credited only with
  a click of that campaign: a visitor who clicked another of your offers last
  does not hand this sale to it. With no campaign named, the latest click of
  the account.
- **Whose clicks.** The account whose campaign the pixel names: `px.php`'s
  `acip`, and `cid` on `gpx.php` and `upx.php` (the advanced pixel). A
  `gpx.php` or `upx.php` request with no `cid` (the simple pixel, and the
  universal pixel's script) is the account's when only one account of the
  install has campaigns; on an install where several have, it guesses
  nothing and logs why. A `cid` that names no campaign guesses nothing.

## Examples

### Create User

```bash
curl -X POST https://your-domain.com/api/v3/users \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "user_name": "jdoe",
    "user_email": "jdoe@example.com",
    "user_pass": "securepassword123",
    "user_fname": "John",
    "user_lname": "Doe",
    "user_timezone": "America/New_York"
  }'
```

### Generate API Key

```bash
curl -X POST https://your-domain.com/api/v3/users/1/api-keys \
  -H "Authorization: Bearer YOUR_API_KEY"
```

Response (full key shown only once):
```json
{
  "_status": 201,
  "data": {
    "api_key": "p202_a1b2c3d4e5f6g7h8i9j0...",
    "user_id": 1,
    "scope": "*",
    "created_at": 1709942400
  }
}
```

### Generate a Scoped API Key

Pass `scope` (a comma-separated string or an array of tokens) to attenuate
the key — see [API Key Scopes](00-api-integrations.md#api-key-scopes) for
the grammar and enforcement rules. A read-only key for a reporting agent:

```bash
curl -X POST https://your-domain.com/api/v3/users/1/api-keys \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"scope": "read"}'
```

Rules enforced at creation:

- Unknown tokens are rejected with `422` (a typo must not mint a key that
  silently denies everything).
- A scoped key cannot mint a key broader than itself (`403`), and must name
  an explicit scope for any key it creates (`422` otherwise) — defaulting to
  full access would be a silent escalation.
- On a pre-1.9.75 schema without the `scope` column, requesting a scope
  returns `409` pointing at the upgrade.

`GET /users/{id}/api-keys` returns each key's `scope` alongside the masked
key (keys without one show `*`).

### Assign a Role

Make user 7 a Campaign manager (role 3; `GET /users/roles` lists them):

```bash
curl -X POST https://your-domain.com/api/v3/users/7/roles \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{ "role_id": 3 }'
```

### Change Your Own Password

```bash
curl -X PUT https://your-domain.com/api/v3/users/1 \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{ "user_pass": "a-new-password", "current_password": "the-old-one" }'
```

`p202 user update <id> --current-password --set-password` reads both without
echo, at a terminal or as two lines of piped stdin (current first).
`p202 user update <id> --user-email new@example.com --current-password` sends
the current password with a new email of your own.

A new password, set here, on Personal settings, on Account › Users or through
the reset link, deletes every remember-me key of the user and signs out every
browser signed in as them at its next request: a browser kept signed in, a
copy of its cookie, or a session someone already has, has to sign in with the
new password. Personal settings keeps the browser making the change signed
in; an admin's change keeps the admin's. A rehash of the same password as the
user signs in is not a change and ends nothing.
