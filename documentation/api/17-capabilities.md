# Capabilities API

API version and feature detection.

## Endpoints

| Method | Path | Auth | Description |
| ------ | ---- | ---- | ----------- |
| `GET` | `/versions` | None | List supported API versions |
| `GET` | `/capabilities` | Bearer | Full feature and capability matrix |

## Versions

`GET /versions` — no authentication required.

```json
{
  "data": {
    "preferred": "v3",
    "supported": ["v3"]
  }
}
```

## Capabilities Response

`GET /capabilities` — requires `Authorization: Bearer <api_key>`.

```json
{
  "data": {
    "api_version": "v3",
    "entity_support": {
      "aff-networks":   { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true },
      "ppc-networks":   { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true },
      "ppc-accounts":   { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true },
      "campaigns":      { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true },
      "landing-pages":  { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true },
      "text-ads":       { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true },
      "trackers":       { "list": true, "get": true, "create": true, "update": true, "delete": true, "bulk_upsert": true }
    },
    "sync_features": {
      "diff": true,
      "sync_plan": true,
      "async_jobs": true,
      "incremental": true,
      "prune": true,
      "force_update": true,
      "server_fk_remap": true
    },
    "features": {
      "api_key_scopes": true,
      "create_idempotency": true,
      "delete_dry_run": true,
      "response_sanitization": true,
      "staged_writes": true,
      "report_breakdowns": ["campaign", "aff_network", "ppc_account", "ppc_network", "landing_page", "keyword", "country", "city", "region", "browser", "platform", "device", "isp", "text_ad"]
    },
    "limits": {
      "max_bulk_rows": 500,
      "max_job_concurrency": 5,
      "max_job_events_page": 500,
      "rate_limits": {
        "sync_per_minute": 30,
        "bulk_upsert_per_minute": 60
      }
    },
    "shell": true,
    "cli": true,
    "server": {
      "build": "1.9.58",
      "commit": "abc1234",
      "environment": "production",
      "timezone_support": "named-timezone"
    },
    "principal": {
      "user_id": 1,
      "roles": ["super user"],
      "scopes": ["*"],
      "ltv": {
        "read": true,
        "settings_read": true,
        "crm_write": true,
        "incoming": true,
        "settings_write": true
      }
    }
  }
}
```

### Fields

| Field | Type | Description |
| ----- | ---- | ----------- |
| `api_version` | string | API version this server implements. |
| `entity_support` | object | Map of entity → object of supported operations. Each value is an object of booleans keyed by `list`, `get`, `create`, `update`, `delete`, and `bulk_upsert`. Entity keys are hyphenated: `aff-networks`, `ppc-networks`, `ppc-accounts`, `campaigns`, `landing-pages`, `text-ads`, `forecast-events`, `trackers`, `apps`, `app-skan-encodings` (no `bulk_upsert`), `app-postbacks` (read-only: `list` and `get`), and `goals` (no `bulk_upsert`; `delete` archives). `features.goals` lists the goal `scopes`, the `subjects` evaluated, and the `evaluator_format` of the shared vectors; `features.events` the most events per request and per click, the most properties per event, and the goal tokens a traffic source's pixel can carry. |
| `sync_features` | object | Booleans for supported sync capabilities: `diff`, `sync_plan`, `async_jobs`, `incremental`, `prune`, `force_update`, `server_fk_remap`. |
| `features.api_key_scopes` | boolean | Scoped API keys can be minted (the `scope` column exists — fresh installs and 1.9.75+). Scope *enforcement* always runs; unscoped keys are full-access. See [API Key Scopes](00-api-integrations.md#api-key-scopes). |
| `features.create_idempotency` | boolean | `Idempotency-Key` honored on single POST creates across the operator surface (retries replay instead of duplicating). |
| `features.setup_templates` | boolean | `GET /setup/templates`, and `template` and `ppc_network` in `POST /campaigns/setup`. See [Setup templates](27-setup.md#setup-templates--get-setuptemplates). |
| `features.delete_dry_run` | boolean | `?dry_run=1` on DELETE previews the delete without performing it; unsupported endpoints reject rather than fall through. See [Delete Dry-Run](00-api-integrations.md#delete-dry-run). |
| `features.response_sanitization` | boolean | Visitor-authored strings (keyword/city/region/ISP/browser/platform/device names) are stripped of control and bidirectional characters and length-capped at serialization. |
| `features.staged_writes` | boolean | `?staged=1` on an operator-surface write records it as a proposal with a server-issued change id; `/staged-changes` lists, applies, and discards, with validation re-run at apply time. See [Staged Writes](00-api-integrations.md#staged-writes). |
| `features.app_platforms` | array | The platforms the app registry (`/apps`, the `apps` scope area) takes a registration for (`ios`, `android`). `p202 app` commands require it. See [App measurement](19-app-measurement.md). |
| `features.app_postbacks` | array | The platform-signed postback protocols this server receives, verifies and stores (`skadnetwork`, `adattributionkit`): Apple's SKAdNetwork receiver at `/.well-known/skadnetwork/report-attribution/` and AdAttributionKit receiver at `/.well-known/appattribution/report-attribution/`, served under `/apps/postbacks`, `/apps/report` and `/apps/verify`, decoded through `/apps/skan-encodings`, and the public `GET /apps/schema` (selected by the `X-P202-App-Token` header) that app builds fetch at runtime. See [App measurement](19-app-measurement.md). |
| `features.account_health` | boolean | `POST /reports/account-health` checks a Google Ads account export and can judge its waste on a traffic source's tracked sales (1.9.81 and later). See [Account health](11-reports.md#account-health). |
| `features.ad_copy_check` | boolean | `POST /text-ads/check-copy` checks ad copy, or the account's saved text ads, against the platforms' limits and rules (1.9.81 and later). See [Text Ads](08-text-ads.md#checking-ad-copy). |
| `features.campaign_clone` | boolean | `POST /campaigns/{id}/clone` copies a campaign's settings in one request, with `?dry_run=1` (1.9.82 and later). See [Campaigns](02-campaigns.md). |
| `features.campaign_setup` | boolean | `POST /campaigns/setup` creates a campaign with its parts and its tracking link in one request, with `?dry_run=1` (1.9.82 and later). See [Campaigns](02-campaigns.md). |
| `features.report_breakdowns` | array | The dimensions `GET /reports/breakdown` accepts as `breakdown`, read from the report controller's own list; `var:<parameter>` is accepted besides. The Go CLI checks a dimension it does not know against this list before refusing it. |
| `limits.max_bulk_rows` | integer | Maximum rows per bulk-upsert request. |
| `limits.max_job_concurrency` | integer | Maximum concurrent async jobs. |
| `limits.max_job_events_page` | integer | Maximum job events returned per page. |
| `limits.rate_limits.sync_per_minute` | integer | Allowed sync requests per minute. |
| `limits.rate_limits.bulk_upsert_per_minute` | integer | Allowed bulk-upsert requests per minute. |
| `shell` | boolean | The same verdict as `cli` (from 1.9.80): what `p202 shell` needs. Builds of the Go CLI before 1.9.80 refused the shell when it was `false`. |
| `cli` | boolean | Whether this install serves the Go CLI (`p202`, `p202 shell`, `p202 mcp`). A signed licence the install holds decides first, without asking anyone ([Licence](15-system.md#licence)). Otherwise: the install's ClickServer API key is an active free ClickServer licence, i.e. my.prosper202.com confirms it: valid, with an answer that says whether it is paid (paid or not). No paid subscription is needed (installs before 1.9.80 asked for one here). Tracking202 refuses a key it does not know and, for accounts made since October 2026, a key whose account has no CPM* newsletter subscription. While it is `false`, every Go CLI request other than the API root, `/capabilities`, `/system/licence` and reads of `/system/{health,version,info}` is answered **402** with `category: licence` (exit code 6 in the CLI). The server tells the Go CLI apart by the User-Agent it sends, so this is a licensing prompt rather than an access control: the same API key keeps answering curl, the PHP CLI and the web app whatever the value. Only my.prosper202.com's own answer decides: an allow is remembered per key for an hour, a refusal for five minutes. An unreachable server, an error page, malformed JSON, "Key not checked" or a "Key valid" without a boolean `paid` is no answer (nothing is recorded from it), and a 30-day grace period applies: the CLI is served only if the last answer for the key, which the install keeps in its database (the web sign-in's own record), was a confirmed valid and came within the last 30 days (for a key with nothing recorded yet, or a record the install cannot read, the answer the install cached on disk within those 30 days). Otherwise this is `false`, and the 402's message says the licence could not be checked with Tracking202, to make sure the server can reach my.prosper202.com over HTTPS, and how to reach support. An unanswered check is not asked again for 60 seconds. A sub-user with no key of their own is judged by the account owner's key (the lowest active, undeleted user on the same `install_hash` who holds one, the web app's own rule); when the install cannot tell whose key decides (a user with no `install_hash`, or a key lookup that fails), or the check itself throws, this reads `true`: those are the install's own errors, not a missing answer from Tracking202. |
| `server.build` | string | Server build/version string. |
| `server.commit` | string | Git commit the server was built from. |
| `server.environment` | string | Deployment environment (e.g. `production`). |
| `server.timezone_support` | string | `named-timezone`: every report reads hours, days, weeks and months in the account's own time zone (the user's `user_timezone`), daylight saving and half-hour offsets included — `/reports/*`, `/ltv/cohorts`, `/attribution/reports/breakdown?group_by=day` and the report pages alike. The server converts from PHP's zone database, so this holds whatever the database server knows about zones, and it is the only value this server sends. Older servers probed MySQL's zone tables and could send `fallback-only` (their daypart and weekpart then counted UTC hours) or `unknown`. |
| `principal.user_id` | integer | The user the calling key acts as. |
| `principal.roles` | array | That user's role names (`super user`, `admin`, …). |
| `principal.scopes` | array | The key's scopes: `*` is full access; `read`, `write`, `stage` and `<area>:<action>` narrow it (see [API Key Scopes](00-api-integrations.md#api-key-scopes)). |
| `principal.ltv` | object | Which parts of Customer LTV this key may use, `true` or `false` each: what the `/ltv` routes would answer, from the key's scope and its user's role (the permissions the LTV pages ask). `read`: the reports and the customer, company, product, subscription and field lists (`ltv:read`, campaign data). `settings_read`: webhooks, their deliveries and integrations (`ltv:read`, campaign data and API integrations). `crm_write`: customer, company and product writes (`ltv:write`, Setup). `incoming`: revenue, events, subscriptions and next-offer impressions sent in (`ltv:write`, campaign data). `settings_write`: fields, webhooks and integrations, and the LTV › Settings values of `PUT /users/{id}/preferences` (`ltv:write`, API integrations). A client leaves out what is `false`. A server without it predates it. |

`principal` is the calling key's own facts, so any valid key reads it whatever
its scope. It is how a key holder learns which account it is and what it may
do without already knowing its user id; `p202 whoami` and `p202 config test`
show it. A server without the block predates it.

## Use Cases

- **Client libraries**: Auto-detect available features before making API calls.
- **Sync tools**: Check which entities support sync before building a sync plan.
- **Version negotiation**: Determine the appropriate API version to use.
