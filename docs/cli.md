# Prosper202 CLI (`p202`)

A command-line tool for managing a Prosper202 tracking instance. Distributed as a single static binary with zero dependencies.

This is the Go CLI (`go-cli/`). The repository also ships a legacy PHP CLI at `bin/p202` that answers to the same name with a subset of these commands and `noun:verb` names; if `p202 --version` prints `p202 legacy PHP CLI (bin/p202)`, the `p202` on your `PATH` is that one.

## Installation

### From the server zip

Every release zip (`prosper202-<version>.zip` on the
[releases page](https://github.com/tracking202/prosper202/releases)) carries the CLI already
built, so an install made from it has the binary on the server and you have it in the download:

| Platform         | Path in the zip                               |
|------------------|-----------------------------------------------|
| Linux (x86_64)   | `prosper202/go-cli/dist/linux-amd64/p202`       |
| Linux (ARM64)    | `prosper202/go-cli/dist/linux-arm64/p202`       |
| macOS (Intel)    | `prosper202/go-cli/dist/darwin-amd64/p202`      |
| macOS (Apple Si) | `prosper202/go-cli/dist/darwin-arm64/p202`      |
| Windows (x86_64) | `prosper202/go-cli/dist/windows-amd64/p202.exe` |
| Windows (ARM64)  | `prosper202/go-cli/dist/windows-arm64/p202.exe` |

Copy the one for your computer to a directory on your `PATH`.

### On its own, from 1.9.83

From 1.9.83 each release also attaches the CLI alone, one archive per platform, with
`checksums.txt` over all six. Earlier releases have only the server zip.

`p202_<version>_<os>_<arch>.tar.gz` for `linux` and `darwin` (macOS), `.zip` for `windows`;
`<arch>` is `amd64` or `arm64`. Each holds the binary and the licence.

```bash
VERSION=1.9.83 OS=linux ARCH=amd64
BASE="https://github.com/tracking202/prosper202/releases/download/v$VERSION"
curl -fLO "$BASE/p202_${VERSION}_${OS}_${ARCH}.tar.gz"
curl -fLO "$BASE/checksums.txt"
grep "p202_${VERSION}_${OS}_${ARCH}.tar.gz" checksums.txt | sha256sum --check    # macOS: shasum -a 256 --check
tar -xzf "p202_${VERSION}_${OS}_${ARCH}.tar.gz" p202
sudo mv p202 /usr/local/bin/
p202 --version
```

### Build from source

Needs Go 1.27.5+ and a checkout of the repository (the release zip carries no Go source).

```bash
cd go-cli
make build          # ./p202 for this computer
make all            # every platform, under dist/<os>-<arch>/
```

`go install` does not work, on purpose: the module is named `p202`, not by its address, and
renaming it was decided against. Use an archive or build from a checkout.

## Quick start

```bash
# 1. Point the CLI at your Prosper202 instance
p202 config set-url https://your-prosper202.example.com

# 2. Set your API key
echo "$KEY" | p202 config set-key     # or run it alone and type the key at the hidden prompt

# 3. Verify the connection
p202 config test

# 4. Start using it
p202 campaign list
p202 report summary --period today
```

## Finding a command

```bash
p202 commands --brief             # every command on one line, with the UI page it does
p202 search breakdown by browser   # rank commands for a task (offline)
p202 commands                      # the whole command tree, indented
p202 commands --json               # every command and flag, with allowed values
p202 commands --json report losers # and what that report prints (output_fields)
```

`p202 commands --brief` is the catalog to read when choosing a command: each command
on one line with its summary and the web UI pages it does (with each page's command
line), then the pages no command does and where they are done instead. It is about
10,000 tokens, prints as text even for an agent (`--json` gives it as JSON), and takes
a subtree like `p202 commands` does.

`p202 search <words...>` matches your words against every command's name, aliases,
description, examples, flags, the values its flags accept, and the tasks it runs: the
web UI page that does the same ("Spy") and the words people use for it ("realtime
traffic"). Plural forms, inflected forms (imported, charged), split words (real time,
real-time) and common synonyms match (referrer/referer, offer/campaign, dead/broken,
undo/revert, link/url, create/add/new/set up, delete/remove/get rid), the web UI's
"redirector" reads as `rotator`, a command's own words and nothing more
find it, in any order or opening with another word for the verb ("remove a goal" is `goal delete`),
one sentence that asks for a new thing by its name, alone or with "for", "with" or "that" next
("create a campaign for ...", "I need a goal"), finds the one command ending in `create` that makes it (a tracker has two), and "per"/"by" ask for a breakdown. Misspellings are not
corrected: a word no command mentions is listed first ("No command mentions:
language."; `unknown_terms` in JSON) -- the commands lack it or call it something
else. Each result says why it matched and, when a flag value or a task
matched, prints the command line to try. It lists candidates, best first (`--limit N`,
default 5), and says when the first is not a confident match (`good_match: false` in
JSON: it matched under three quarters of your words, it deletes something your words do not
ask to delete, or it removes, renames, replaces or undoes something else than you asked); `--quiet` prints the first path
alone, and only for a confident match with no unknown word whose first result scores at
least 1.25 times the next (or whose words are a page's, a task's or a command's own, or ask for a new thing); otherwise it
exits 1 with the candidates in its hint. Without `--quiet` it fails (exit 1, nothing on stdout) only when nothing matches, or
when the words name a UI page no command does, which it answers with where that page's
work is done instead.

`p202 commands [command...]` lists the tree, or one subtree (`p202 commands report`).
With `--json` each command carries its flags' name, shorthand, type, default, usage,
`required`, `aliases` when the parser takes other names for it, and for fixed-set flags
`allowed_values` and `value_aliases`. Global flags appear once. `--ndjson` prints one command per line and `--quiet` prints paths only;
`--brief` is the one-line-per-command catalog above.

Every flag that takes a fixed set of values lists the set in `--help`. A value outside
the set is refused before any request, with every accepted value in the message.

## Global flags

Flags are written in kebab-case (`--aff-campaign-id`); the snake_case spelling (`--aff_campaign_id`) is accepted too. `--category-id` is accepted for `--aff-network-id` and `--campaign-id` for `--aff-campaign-id` where a command has the flag and no `--campaign-id` of its own (`app:link` keeps its own); giving both names of one option is refused.

| Flag       | Description                              |
|------------|------------------------------------------|
| `--json`   | Output pretty-printed JSON instead of formatted tables |
| `--ndjson` | Output one compact JSON object per row   |
| `--csv`    | Output CSV instead of formatted tables   |
| `-q`, `--quiet` | Print only ids, one per line        |
| `--table`  | Output tables even when an AI agent would get JSON |
| `--profile` | Override active profile for this command |
| `--group`  | Select a profile tag group for multi-profile commands (`report summary`, `dashboard`, `exec`) |

`--json` and `--csv` are mutually exclusive, and so is `--table` with any other format flag.

### How a table writes a number

By what the field is, so a quantity of 1.5 does not read like money: money always with cents, and up to
4 decimals when it is finer (`500.00`, `0.0042`); a percentage with its sign (`conv_rate`, `roi`,
`*_pct`: `1.5%`); a fraction or a multiple without one (`repeat_rate` `0.5`); a count or a quantity as
the number itself (`3`, `1.5`). `--json`, `--ndjson` and `--csv` carry the values as the server sent them.

### Output format when no flag is given

People get tables. When an AI agent runs `p202` (one of `AI_AGENT`, `CLAUDECODE`, `GEMINI_CLI`,
`CODEX_SANDBOX`, `CODEX_SANDBOX_NETWORK_DISABLED`, `CODEX_THREAD_ID` or `CURSOR_AGENT` is set to a
value other than empty, `0`, `false`, `no` or `off`), every command prints compact single-line JSON
and errors print as the JSON envelope on stderr. The first of these that applies decides:

1. A format flag (`--json`, `--ndjson`, `--csv`, `-q`, `--table`).
2. `P202_OUTPUT=json|table|ndjson|csv` in the environment (JSON from here is pretty-printed).
3. The profile default: `p202 config set-default output.format table`.
4. An agent marker: compact JSON, unless `--wide`, `--raw-headers` or `--fields` asks for a table shape.
5. A table.

`p202 config show` prints the format in use and the reason (`Output: table (default)`,
`output_source: agent:CLAUDECODE`). `--json` output is unchanged by any of this.
[docs/cli-agent.md](cli-agent.md#output-agents-get-json-without-asking) has the evidence behind
each marker and the ones deliberately left out.

## Configuration

The CLI stores its configuration in `~/.p202/config.json` with `0600` permissions.

```json
{
  "active_profile": "default",
  "profiles": {
    "default": {
      "url": "https://your-prosper202.example.com",
      "api_key": "your_api_key_here",
      "defaults": {
        "report.period": "last30"
      },
      "tags": ["env:prod"]
    }
  }
}
```

On Windows, this path is typically `%USERPROFILE%\\.p202\\config.json` (that is, the current user's home directory under `.p202`).

Legacy single-profile files (`url`, `api_key`) are auto-migrated in memory to `profiles.default` and written back in profile format on the next config write.

### `p202 config set-url <url>`

Set the Prosper202 instance URL. Trailing slashes are stripped automatically.

### `p202 config set-key <api-key>`

Set the API key used for authentication.

### `p202 config show`

Display the current configuration. The API key is masked in output (first 4 + last 4 characters shown).

```
$ p202 config show
Config file: ~/.p202/config.json
Active:      default
Profile:     default
URL:         https://prosper.example.com
API key:     abc1...xyz9
Profiles:    default
Output:      table (default)
```

The last line (`output_format` and `output_source` under JSON) says which output format commands
use and why: `flag`, `P202_OUTPUT`, `config`, `agent:<VARIABLE>` or `default`.

### `p202 config test`

Checks that the instance answers (the health endpoint, which needs no key) and
then that it accepts the configured key, printing the user the key acts as. A
refused key exits 2 (`auth`). The health check alone used to be the whole test,
so any key passed.

### `p202 whoami`

The user, roles and scopes the configured key acts as, with the username and
email, the profile and the URL:

```bash
p202 whoami --json
p202 --profile staging whoami
```

### Multi-profile config commands

```bash
p202 config add-profile prod --url https://prod.example.com --key PROD_KEY
p202 config add-profile staging --url https://staging.example.com --key STAGING_KEY
p202 config list-profiles
p202 config use prod
p202 --profile staging config show
p202 config rename-profile staging stage
p202 config remove-profile stage --force
```

| Command | Description |
|---------|-------------|
| `config add-profile <name> --url <url> --key <key>` | Create a named profile |
| `config remove-profile <name> [--force]` | Remove a profile (active profile removal is blocked) |
| `config use <name>` | Set active profile |
| `config list-profiles [--tag <tag>]` | List profiles and active marker |
| `config rename-profile <old> <new>` | Rename a profile |
| `config tag-profile <name> <tag> [<tag>...]` | Add profile tags (stored lowercase) |
| `config untag-profile <name> <tag> [<tag>...]` | Remove profile tags |

`config set-url`, `config set-key`, `config show`, and all `config *-default` commands operate on the resolved profile (`--profile` override or active profile).

### One run without saving: `P202_URL` and `P202_API_KEY`

```bash
P202_URL=https://staging.example.com P202_API_KEY="$STAGING_KEY" p202 campaign list
```

Either variable overrides the active profile for that run and is never saved. A profile you name
(`--profile`, `--group`, a shell `use`, `exec --profiles`) ranks above both. `config show` and `whoami`
say which are in use, and never print the key.

The saved key goes only to the address it was saved for: `P202_URL` naming another scheme, host, port or
path without `P202_API_KEY` is refused (exit 1) before any request. A value that cannot be read stops the
run. `p202 mcp` and `p202 mcp install` need `--profile` while either is set. Unset them in a script or CI
job that means to use the saved profile.

### Config defaults

Set reusable defaults for high-frequency flags:

```bash
p202 config set-default report.period last30
p202 config get-default report.period
p202 config get-default
p202 config unset-default report.period
```

Supported default keys include:
- `report.period`, `report.time_from`, `report.time_to`
- `report.aff_campaign_id`, `report.ppc_account_id`, `report.aff_network_id`, `report.ppc_network_id`, `report.landing_page_id`, `report.country_id`
- `report.breakdown`, `report.sort`, `report.sort_dir`, `report.limit`, `report.offset`, `report.interval`
- `crud.aff_campaign_id`, `crud.ppc_account_id`, `crud.aff_network_id`, `crud.ppc_network_id`, `crud.landing_page_id`, `crud.text_ad_id`, `crud.rotator_id`, `crud.country_id`
- `output.format`: `json`, `table`, `ndjson` or `csv`; the output format when no format flag or `P202_OUTPUT` is given (see [Global flags](#output-format-when-no-flag-is-given))

### Feature flags

Optional environment flags for staged rollout:
- `CLI_ENABLE_RESOLVE_NAMES=0|1` controls `--resolve-names` list behavior.
- `CLI_ENABLE_ANALYTICS_SHORTHAND=0|1` controls `p202 analytics`.

If unset, both features are enabled by default.

## Resource management (CRUD)

Seven resource types share identical CRUD commands:

| Resource       | Command          |
|----------------|------------------|
| Campaigns      | `p202 campaign`  |
| Categories     | `p202 aff-network` |
| Traffic sources | `p202 ppc-network` |
| Traffic source accounts | `p202 ppc-account` |
| Trackers       | `p202 tracker`   |
| Landing pages  | `p202 landing-page` |
| Text ads       | `p202 text-ad`   |

### List resources

```bash
p202 campaign list
p202 campaign list --limit 10 --offset 20
p202 campaign list --page 3
p202 campaign list --aff-network-id 5
```

| Flag | Description |
|------|-------------|
| `-l, --limit <n>` | Maximum results |
| `-o, --offset <n>` | Pagination offset |
| `--page <n>` | Page number |
| `--all` | Fetch all rows across pages (overrides `--limit`) |
| `--resolve-names` | Resolve foreign key IDs to human-readable names |
| Entity-specific filter flags (for example `--aff-network-id`) | Filter by related entity |

When the response contains more rows than shown, a truncation warning appears on stderr: `Warning: Showing N of M results. Use --all to fetch all.` A command without `--all` names the next `--offset` instead. This warning is suppressed in `--json` mode.

`--resolve-names` adds companion fields (for example `campaign_name`) without removing original ID fields. If a lookup fails, the fallback value is `id:<n>`.

Legacy raw filter syntax (`--filter[aff_network_id]`) is still accepted where previously supported.

### Get a resource

```bash
p202 campaign get 42
```

### Create a resource

```bash
p202 campaign create \
  --aff-campaign-name "Q1 Offer" \
  --aff-campaign-url "https://example.com/offer"
```

Required and optional fields vary by resource type. The CLI validates required fields before making the API call.

### Update a resource

```bash
p202 campaign update 42 --aff-campaign-name "Q1 Offer (Updated)"
```

At least one field flag must be provided.

### Delete a resource

```bash
p202 campaign delete 42                    # Prompts for confirmation
p202 campaign delete 42 --force            # Skips confirmation
p202 campaign delete --ids 42,43,44 --force # Bulk delete
```

| Flag          | Description              |
|---------------|--------------------------|
| `-f, --force` | Skip confirmation prompt |
| `--ids <list>` | Comma-separated IDs for bulk delete |

Bulk delete (`--ids`) processes each ID individually and reports a summary. If any ID fails, the command exits with code 5 (partial failure) and the summary shows the count of succeeded/failed operations.

## Resource field reference

### Campaign (`p202 campaign`)

| Flag | Required | Description |
|------|----------|-------------|
| `--aff-campaign-name` | Yes | Campaign name |
| `--aff-campaign-url` | Yes | Primary offer URL |
| `--aff-campaign-url-2` | No | Offer URL 2 (on update, `""` clears it) |
| `--aff-campaign-url-3` | No | Offer URL 3 (on update, `""` clears it) |
| `--aff-campaign-url-4` | No | Offer URL 4 (on update, `""` clears it) |
| `--aff-campaign-url-5` | No | Offer URL 5 (on update, `""` clears it) |
| `--aff-campaign-payout` | Yes | Default payout |
| `--aff-campaign-currency` | No | Currency code |
| `--aff-campaign-foreign-payout` | No | Foreign currency payout |
| `--aff-network-id` | Yes | Category id, from `p202 aff-network list` |
| `--aff-campaign-cloaking` | No | Enable cloaking (0/1) |
| `--aff-campaign-rotate` | No | Enable rotation (0/1) |
| `--payout-mode` | No | How conversions set a click's value: `replace` (default) or `accumulate` |
| `--identity-signals` | No | Link this campaign's clicks into multi-touch journeys (1, default) or not (0) |
| `--app-registration-id` | No | The Android app registration the campaign's store links install (0 unlinks) |
| `--attribution-model-id` | No | The attribution model its conversions are credited with, overriding the account default (`p202 attribution model list`; 0 returns it to the default) |

Create a campaign with everything its link needs, in one request (`POST /campaigns/setup`,
servers from 1.9.82):

```bash
p202 campaign setup --aff-network-id 3 --ppc-account-id 7 \
  --aff-campaign-name "Offer" --aff-campaign-url "https://offer.example/?s=[[subid]]" --aff-campaign-payout 12 \
  --landing-page-nickname "Page A" --landing-page-url https://lp.example/a \
  --click-cpc 0.25 --dry-run
```

Each part is the id of one there is or a new one's fields, never both: `--aff-network-id` or
`--aff-network-name`; `--ppc-account-id`, or `--ppc-account-name` with `--ppc-network-id` or
`--ppc-network-name`;
`--aff-campaign-id` or the three campaign flags; `--landing-page-id` or the two landing page flags.
Only the campaign is required, and a new one needs its category. If any part is refused or fails,
nothing is created. The answer's `link.direct_url` is the tracking link.

Start from an ad platform and a network to have their values filled in:

```bash
p202 campaign templates
p202 campaign setup --source-template taboola --network-template clickbank \
  --aff-campaign-name "Offer" --aff-campaign-url "https://hop.clickbank.net/?affiliate=me&vendor=them" --aff-campaign-payout 40
```

This makes the traffic source with the platform's tokens, an account on it and the category, or uses
the ones of that name you have, and prints the tracking link and the postback URL to give the network.

Campaign utility subcommand:

```bash
p202 campaign clone 42 --dry-run   # what the copy would hold; creates nothing
p202 campaign clone 42
p202 campaign clone 42 --name "Q1 Offer (Copy)"
```

The copy has every setting of the campaign itself. Its trackers, landing pages,
text ads, goals and unit economics are not copied. It is one request
(`POST /campaigns/{id}/clone`), so a failure leaves nothing behind. On a server
from before 1.9.82 the CLI reads the campaign and creates another from it, and
`--dry-run` is refused.

Find campaigns by offer URL, and rewrite offer URLs in bulk:

```bash
# Every campaign with a URL (any of the five slots) containing the text; case-insensitive, all pages
p202 campaign list --url-contains old-network.com

# Preview: which campaign, slot, old URL and new URL. Writes nothing.
p202 campaign replace-url --match old-network.com --set 'https://example.com/?utm_source={slug}' --dry-run

# Swap just the matched text, e.g. http -> https for one host
p202 campaign replace-url --match http://promo.example.com --with https://promo.example.com

# Revert that run: the path is printed after "Undo with:" (preview with --dry-run)
p202 campaign replace-url --undo ~/.p202/undo/replace-url-20260930T101500Z.json
```

| Flag | Description |
|------|-------------|
| `--match <text>` | Required unless `--undo`. Text the URLs to change contain (case-insensitive) |
| `--with <text>` | Replace the matched text inside the URL |
| `--set <url>` | Replace the whole URL; `{id}` and `{slug}` (campaign name, lowercased and hyphenated) are filled per campaign. Must be absolute `http(s)://` |
| `--slot <1-5\|all>` | URL slots to consider, comma-separated (default `all`; 1 is `aff_campaign_url`) |
| `--ids <list>` | Only these campaign IDs |
| `--aff-network-id <id>` | Only campaigns in this category |
| `--dry-run` | List the changes without writing |
| `-f, --force` | Skip the confirmation prompt |
| `--undo <file>` | Revert a run from its undo manifest (see below); not combinable with `--match`, `--with`, `--set`, `--slot`, `--ids`, `--aff-network-id` |

Pass exactly one of `--with` or `--set`. Without `--dry-run` the change list is printed and
confirmed first; `--staged` records one proposal per campaign instead of writing. Each campaign
gets a single `PUT /campaigns/{id}` carrying only its changed slots. The output lists every slot
with `status` `applied`, `staged` (with `change_id`) or `failed`; any failure exits 5 (partial
failure). Matching runs in the CLI over every page, so it works with any server version.

**Undo.** Every run that applies at least one change saves an undo manifest to
`~/.p202/undo/replace-url-<UTC time>.json` (directory `0700`, file `0600`) and prints
`Undo with: p202 campaign replace-url --undo <file> --profile <name>`; under `--json` the path is
also `meta.undo_manifest`. The manifest holds only the `applied` slots (staged and failed ones
changed nothing), with the profile and base URL the writes went to and the original flags:

```json
{
  "format": "p202.campaign.replace-url.undo",
  "version": 1,
  "created_at": "2026-09-30T10:15:00Z",
  "profile": "default",
  "base_url": "https://tracker.example.com",
  "match": "g2afse.com",
  "set": "https://example.com/?utm_source={slug}",
  "changes": [
    {"aff_campaign_id": "279", "aff_campaign_name": "Darkmoon Realm", "field": "aff_campaign_url",
     "old_url": "https://aanicca.g2afse.com/click?pid=2753", "new_url": "https://example.com/?utm_source=darkmoon-realm"}
  ]
}
```

`--undo <file>` refuses (exit 1, before any request) a manifest written against a different base
URL than the active profile's; the hint names the `--profile` to use, or how to add one. It re-reads every campaign
and restores `old_url` only where the slot still holds the manifest's `new_url`. Slots changed
since, slots already restored, and campaigns deleted since are left alone and listed with
`status` `skipped` and the reason in `error`; skipped slots alone do not make the run fail.
Rows show `old_url` as the current value and `new_url` as the restored one, and `--dry-run`, the
prompt, `--force`, `--staged` and exit 5 on a failed `PUT` work as in a normal run. An undo that
applies changes saves its own manifest (with `undo_of`), so it can be undone too.

If the manifest cannot be saved after the writes (for example `~/.p202` is not writable), the
rows are still printed, the manifest is printed on stderr after `Undo manifest` (save it to a
file to use with `--undo`), and the command exits 5 (`partial_failure`): the writes happened,
but their undo record did not.

Find dead offer URLs **without sending a click**. Opening an offer link can register one, so by
default no HTTP request is made:

```bash
# Every offer URL slot of every campaign
p202 campaign check-urls

# One network's primary URLs, with more time per host
p202 campaign check-urls --aff-network-id 32 --slot 1 --timeout 10s --json
```

| Flag | Description |
|------|-------------|
| `--url-contains <text>` | Only URLs containing the text (case-insensitive, per slot) |
| `--slot <1-5\|all>` | URL slots to check, comma-separated (default `all`) |
| `--ids <list>` | Only these campaign IDs |
| `--aff-network-id <id>` | Only campaigns in this category |
| `--timeout <duration>` | Time per host for DNS, connect and TLS together, and per `--http` request (default `5s`) |
| `--http` | Also send one request per URL (see below); asks first |
| `-f, --force` | Skip the `--http` confirmation |

Each unique host (scheme, host and port) is checked once: a DNS lookup, a TCP connect and, for
`https`, a TLS handshake with normal certificate verification, after which the connection is
closed. There is one row per campaign URL slot: `aff_campaign_id`, `aff_campaign_name`, `field`,
`url`, `host` (`host:port`), `status` and `detail`. `status` is one of:

- `ok`: the detail gives the address reached and, for https, the certificate's expiry date
- `invalid_url`: does not parse, has no host, is not http/https, or has a click token in the host
- `dns_failed`: the detail says `no such host` when the domain does not resolve
- `connect_failed`: e.g. connection refused
- `timeout`: no answer to the connect or TLS handshake within `--timeout`
- `tls_failed`: the detail starts with `expired`, `hostname mismatch`, `unknown authority` or
  `invalid certificate`

Tokens such as `[[subid]]` are fine anywhere except the host. A summary with the count per status
goes to stderr.

`--http` also sends one `HEAD` per unique URL on a host that passed (a `GET` only if `HEAD` gets
405), follows no redirects, and adds `http_status` and `location`. A request that fails is
reported as `http_failed`. The offer's network may record each request as a click, so the command
warns and asks first (`--force` skips the question). Tokens are sent as `p202check`.
`http_status` is reported but not judged: a 4xx leaves `status` as `ok`.

Like `p202 rotator check`, it exits 5 (`partial_failure`) when any row's `status` is not `ok`, with
every row still on stdout. Exit 0 means every URL in scope passed.

Every campaign with its figures for a period, the ones with no clicks included, in one request
(`GET /campaigns/overview`, servers from 1.9.82):

```bash
p202 campaign overview --period last7 --sort total_net
p202 campaign overview --search spring --show real
```

`--period` defaults to `last30`. A figure sorts highest first and a campaign field lowest first unless
`--sort-dir` says otherwise. `--search` and `--aff-network-id` choose the campaigns; `--limit` (500 at
most) and `--offset` page. It needs a key with read scope on `campaigns` and `reports`.

Put each campaign's recent traffic next to its URLs:

```bash
# Every campaign on an old network's links, with its last-30-day clicks, conversions and revenue
p202 campaign list --url-contains old-network.com --with-stats

# Only campaigns that still get traffic in the last 90 days
p202 campaign list --with-stats --period last90 --min-clicks 1
```

| Flag | Description |
|------|-------------|
| `--with-stats` | Add `total_clicks`, `total_leads`, `total_income`, `total_cost` and `total_net` (Clicks, Conversions, Revenue, Cost, Profit in tables) to every row; a campaign with no traffic in the window gets `0`s, and one whose `other_currencies` holds an amount that is not 0 gets `total_net` `null` |
| `--period <p>` | Window: `today`, `yesterday`, `last7`, `last14`, `last30`, `last90`, `thismonth`, `lastmonth`, `thisyear`, `lastyear`, `alltime` (default `last30`) |
| `--days <n>` | Window of the last N days instead; `--period` wins when both are given (as in `analytics`) |
| `--min-clicks <n>` | Only campaigns with at least N clicks in the window; searches every page, so no `--page/--limit/--offset` |

`--with-stats` works with `--url-contains`, `--all`, `--aff-network-id` and plain paging. It reads the
campaign breakdown once (`GET /reports/breakdown?breakdown=campaign`, paged 500 rows at a time),
so the API key needs `reports:read` (or `read`) as well as `campaigns:read`; a 403 there says so. The
stats are not narrowed by `--aff-network-id`: a campaign's clicks count wherever they were recorded.
The window flags are refused without `--with-stats`. There is no last-click date: no API endpoint
returns one per campaign without a request per campaign.

`p202 campaign optimize <id>` prints a diagnosis on stderr: clicks, conversions, the reports' `conv_rate`
(conversions ÷ click-throughs) beside the conversions per click, EPC, and the break-even CPC (the campaign's
payout × conversions per click, since a click is what the traffic costs). On landing-page traffic the two rates
differ, and `conv_rate` is the one every report shows. Stdout lists the other campaigns ranked by EPC, each
row with its `aff_campaign_id`, the id `rotator create --default-campaign` takes. When the campaign loses money
and the top row earns more per click, the Next step names that id (`p202 rotator create --name "Salvage"
--default-campaign 11`); when none earns more, it says there is no salvage offer and gives `p202 report losers`
with the same window and filters. A ranking or summary that cannot be read (a 5xx, a key whose scope refuses
it, an unreachable server, an answer that is not one) fails the command with that error's category, exit code
and hint, and prints nothing else; it is never shown as an empty ranking. The campaign is the argument:
`--aff-campaign-id` is refused, and a configured `report.aff_campaign_id` default does not narrow the ranking.

### Category (`p202 aff-network`)

| Flag | Required | Description |
|------|----------|-------------|
| `--aff-network-name` | Yes | Category name |
| `--dni-network-id` | No | DNI network ID |

### Traffic source (`p202 ppc-network`)

| Flag                 | Required | Description  |
|----------------------|----------|--------------|
| `--ppc-network-name` | Yes      | Network name |

`p202 ppc-network update <id> --ppc-network-name Main` renames a source in
place: its accounts, and the trackers and clicks recorded on them, keep it.
`delete` (`--dry-run` first) removes the source alone, as Setup › Traffic
Sources does; its accounts are not deleted with it, so delete them first
(`p202 ppc-account delete`) if they are to go too. `aff-network delete` is the
same for a category and its campaigns, and `ppc-account delete` for an account
and the trackers that name it.

`p202 ppc-network add-chatgpt-ads` is Setup › Traffic Sources' **Add ChatGPT
Ads**: it makes the source ChatGPT Ads, an account on it and the variables
`campaign_id={campaign_id}` and `ad_id={ad_id}`. Run again, it adds only what is
missing; a source you named ChatGPT Ads yourself (the only one of that name)
becomes the ChatGPT Ads source rather than gaining a twin. `tracker get-url`
then answers `chatgpt_ads` for a tracker on its account: the destination URL
and the tracking template to paste into Ads Manager.

A traffic source's custom variables — the extra `parameter=placeholder` pairs
its tracking links carry, edited in Setup › Traffic Sources › variables:

```bash
p202 ppc-network variable list 3
p202 ppc-network variable create 3 --name 'Ad id' --parameter adid --placeholder '{ad_id}'
p202 ppc-network variable update 3 7 --placeholder '{{ad.id}}'
p202 ppc-network variable delete 3 7 --dry-run      # then --force
```

`tracker get-url` writes the live ones into every link of the source's
accounts; a parameter that is a built-in token (c1-c4, utm_*, t202kw, t202ref,
t202b) sets that token's default instead. Every field is required and not
blank; spaces, `&`, `#`, `?`, an `=` in the parameter, and the parameter
`t202id` are refused (they would break every link). A removed variable is
retired: clicks already recorded keep its values. Needs a role with
`access_to_setup_section` (Super user, Admin or Campaign manager), and `delete`
one with `remove_traffic_source` too (Super user or Admin), as the page's
variables dialog does.

### Traffic source account (`p202 ppc-account`)

| Flag | Required | Description |
|------|----------|-------------|
| `--ppc-account-name` | Yes | Account name |
| `--ppc-network-id` | Yes | The traffic source it is in (`p202 ppc-network list`) |
| `--ppc-account-default` | No | Mark it the default account (1) or not (0, the default) |

The pixels an account fires when one of its clicks converts (Setup › Traffic
Sources › the account's Advanced):

```bash
p202 ppc-account pixel list 4
p202 ppc-account pixel create 4 --type-id 4 --code 'https://network.example/pb?click=[[subid]]&payout=[[payout]]'
p202 ppc-account pixel create 4 --type-id 1 --code 'https://ads.example/px.gif?c=[[subid]]'
p202 ppc-account pixel update 4 9 --correction-url 'https://network.example/fix?tx=[[transactionid]]'
p202 ppc-account pixel update 4 9 --correction-url ''    # removes it
p202 ppc-account pixel delete 4 9 --force
```

`--type-id`: 1 Image, 2 Iframe, 3 Javascript, 4 Postback (server to server),
5 Raw (markup as given), 6 Bot202 Facebook Pixel Assistant. For every type but
Raw, `--code` is the pixel's URL (several separated by spaces); a Postback's
must be http(s), to a public address: one aimed at a private, loopback or
metadata address or a local name, or with a user name or password, is refused
on its field (`P202_WEBHOOK_ALLOW_NETWORKS` in `202-config.php` admits the
operator's own network). `--correction-url` goes on a Postback only, one URL
per code URL in the same order. A removed pixel goes with its correction URL.

### Tracker (`p202 tracker`)

| Flag | Required | Description |
|------|----------|-------------|
| `--aff-campaign-id` | Yes | Campaign ID |
| `--ppc-account-id` | No | Traffic source account id (`p202 ppc-account list`) |
| `--text-ad-id` | No | Text ad ID |
| `--landing-page-id` | No | Landing page ID |
| `--rotator-id` | No | Rotator ID |
| `--click-cpc` | No | Cost per click (0 to 99.99999). On `update`, switches a CPA tracker to CPC |
| `--click-cpa` | No | Cost per action (0 to 99.99999). On `update`, switches a CPC tracker to CPA. Not with `--click-cpc` |
| `--click-cloaking` | No | `-1` the campaign's setting (the default), `0` off, `1` on |

Tracker utility subcommands:

```bash
p202 tracker get-url 56
p202 tracker get-url 56 --t202kw '{keyword}' --c1 '{placement}'
p202 tracker create-with-url --aff-campaign-id 42
p202 tracker bulk-urls --aff-campaign-id 42 --concurrency 5
p202 tracker list --all --resolve-names
p202 tracker check-links 'https://example.com/lp?utm_source=google&gclid=Cj0KCQiA'
pbpaste | p202 tracker check-links --platform google --file -
```

The link is the one **Get Links** builds: the tracking domain from Settings
(or this server's own address when none is set) and the install directory,
then the traffic source's custom variables, then the built-in tokens.
`get-url`, `create-with-url` and `bulk-urls` take a flag per built-in token —
`--c1` … `--c4`, `--utm-source`, `--utm-medium`, `--utm-campaign`,
`--utm-term`, `--utm-content`, `--t202ref`, `--t202b`, `--t202kw` — whose value
is written into the link as given, so pass the traffic source's macro. A value
containing `&`, `#`, `?`, whitespace or control characters is refused before
anything is sent; with `create-with-url` that means no tracker is created.

`tracker list` supports:
- `--all` fetches all pages.
- `--resolve-names` adds resolved FK labels (for example `campaign_name`) while preserving original ID fields.

### Landing page (`p202 landing-page`)

`p202 landing-page list --url-contains <text>` returns every landing page whose
`landing_page_url` or `leave_behind_page_url` contains the text (case-insensitive, all pages;
not combinable with `--page`/`--limit`/`--offset`).

| Flag | Required | Description |
|------|----------|-------------|
| `--landing-page-url` | Yes | Landing page URL |
| `--aff-campaign-id` | Yes | Campaign ID; `0` for an advanced landing page |
| `--landing-page-nickname` | Yes | Landing page nickname |
| `--leave-behind-page-url` | No | Leave-behind page URL (on update, `""` clears it) |
| `--landing-page-type` | No | `0` simple (one campaign, the default) or `1` advanced (several offers, `--aff-campaign-id 0`) |

The page's tracking code, as Setup › Get LP Code hands it out:

```bash
p202 landing-page code 12                                      # a simple page
p202 landing-page code 14 --offer campaign:3 --offer rotator:2  # an advanced page's offers, in order
p202 landing-page code 12 --json                               # every snippet as data
```

It prints the loader script for the page (above `</body>` of only the page
visitors arrive on), then the way out: for a simple page the outbound link
(`go.php?lpip=`), a PHP redirect page and a JavaScript redirect page; for an
advanced page each offer's outbound link (`go.php?acip=` / `go.php?rpi=`) and
PHP redirect. The links are scheme-relative (`//host/...`), as the page writes
them. An advanced page needs at least one `--offer`; the public id the code
carries (`lpip=`) is accepted too.

### Text ad (`p202 text-ad`)

| Flag | Required | Description |
|------|----------|-------------|
| `--text-ad-name` | Yes | Text ad name, up to 100 characters |
| `--text-ad-headline` | Yes | Headline, up to 100 characters |
| `--text-ad-description` | Yes | Description text, up to 100 characters |
| `--text-ad-display-url` | Yes | Display URL, up to 100 characters |
| `--aff-campaign-id` | For type 0 | The campaign the ad is for |
| `--landing-page-id` | For type 1 | The advanced landing page the ad is for |
| `--text-ad-type` | No | `0` a campaign's ad (the default) or `1` an advanced landing page's |

As Setup › Text Ads does, `create` refuses a campaign's ad without
`--aff-campaign-id` and an advanced landing page's ad without
`--landing-page-id`, before any request: Get Links offers an ad only on the
links of its campaign or advanced landing page. `update` holds the ad as it
will be (the flags given over the stored ad, read when a flag sets the type or
a link) to the same rule, so `--text-ad-type 1` needs the ad to have, or be
given, its landing page. A tracker carries the ad its links show:

```bash
p202 text-ad create --text-ad-name "Spring" --text-ad-headline "Spring sale" \
  --text-ad-description "Up to 40% off." --text-ad-display-url example.com/spring --aff-campaign-id 3
p202 tracker update 12 --text-ad-id <text_ad_id from the create>
```

## Clicks

Clicks are read-only.

### List clicks

```bash
p202 click list
p202 click list --limit 100 --time-from 1700000000 --time-to 1700100000
p202 click list --aff-campaign-id 5 --click-lead 1
p202 click list --all
p202 click list --follow                         # the Spy page: newest 10, then each new click
p202 click list --follow --ndjson --stop-after 10m
```

| Flag                | Default | Description                          |
|---------------------|---------|--------------------------------------|
| `-l, --limit`       | 50      | Maximum results                      |
| `-o, --offset`      | 0       | Pagination offset                    |
| `--page`            |         | Page number (maps to offset)         |
| `--time-from`       |         | Start: unix seconds, a date (`2026-10-01`, account timezone) or a time with offset |
| `--time-to`         |         | End, inclusive: the same forms (a date runs through its last second) |
| `--aff-campaign-id` |         | Filter by campaign                   |
| `--ppc-account-id`  |         | Filter by traffic source account            |
| `--landing-page-id` |         | Filter by landing page               |
| `--click-lead`      |         | 0 = clicks only, 1 = conversions only |
| `--click-bot`       |         | 0 = human, 1 = bot                   |
| `-p, --period`      |         | A named window in the account's timezone: `today`, `yesterday`, `last7`, `last14`, `last30`, `last90`, `thismonth`, `lastmonth`, `thisyear`, `lastyear`, `alltime` |
| `--keyword`, `--referer` | | The keyword, or the referring URL, contains this text |
| `--ip`              |         | One address, IPv4 or IPv6            |
| `--show`            | all     | `all`, `real`, `filtered`, `filtered_bot`, `leads` |
| `--device-type`, `--method-of-promotion`, `--aff-network-id`, `--ppc-network-id`, `--text-ad-id`, `--country-id`, `--region-id`, `--isp-id`, `--browser-id`, `--platform-id` | | The rest of the Visitors page's filters, as `p202 report` takes them |
| `--all`             | false   | Fetch all rows across pages          |
| `--follow`          |         | Print the newest `--limit` clicks (default 10), then each new click as it arrives |
| `--interval`        | 5s      | With `--follow`: how often to poll (at least 1s) |
| `--stop-after`      | 0       | With `--follow`: stop after this long (`0` follows until interrupted); the last read is at the deadline, so a click from the final interval is shown |

`--follow` is the Spy page. It prints each click once, in time order: JSON
output (`--json`, `--ndjson`, or chosen for an agent) is one object per line.
Each poll re-reads the 15 seconds behind the newest click it has seen, so a
click whose row is written a moment after a later click's still appears. A
failed poll ends it with that error's exit code (2–4); `--all`, `--offset`,
`--page`, `--time-from`, `--time-to` and `--csv` are refused with it.

### Get a click

```bash
p202 click get 12345
```

`click list` and `click get` carry the ad platforms' click ids the click
arrived with — `gclid`, `gbraid`, `wbraid` (Google Ads' iOS click ids),
`ttclid` (TikTok's), `msclkid` (Microsoft Advertising's), `fbclid`
(Meta's) and `oppref` (OpenAI's, from ChatGPT ads) — each `null` when it
came with none. Direct links, redirector links and landing pages record
them; a redirector click recorded before 1.9.80 has none, and any click
recorded before 1.9.79 has only its gclid. In the table they are
columns like any other (cut at 42 characters unless `--wide`); `--json` gives
them whole.

A click a redirector link re-clicked (`rtr.php?lpr=`) has a row for each
visit: `click list` lists each, and `click get` answers the latest, the visit
the reports count and a conversion credits. Every row carries the first
visit's traffic source and cost (a row written before 1.9.79 once the cron
job has reached its click).

### Explain a click's value

```bash
p202 click conversions 12345
p202 --json click conversions 12345
```

Every conversion recorded on the click — counted, unpaid, superseded, deleted
and reversals alike — with its amount, whether it counts toward the click's
value (and the reason when it does not: `deleted`, `unpaid`, `superseded
(replace|batch|pre_ledger|legacy_non_lead|replay|reevaluation)`, `not_netted`), its source,
what that is (a goal and version, an upload, the sale a reversal nets, the API
key that wrote it), how its click was found (`matched_by`: `click_id`,
`ad_click_id`, `cookie`, `visitor_id`, `visitor_cookie`, `same_ip`, `unknown`), its transaction id and event. The table ends with the
click's value and says so if the counted rows do not add up to it. `--json`
prints the API's answer unchanged (`GET /clicks/{id}/conversions`). The PHP
CLI's `click:conversions <id>` prints the same.

### Set what past clicks cost

```bash
p202 click update-cpc --from 2026-10-01 --to 2026-10-07 --cpc 0.25 --aff-campaign-id 12 --dry-run
p202 click update-cpc --from 2026-10-01 --to 2026-10-07 --cpc 0.25 --aff-campaign-id 12
p202 click update-cpc --from 2026-10-07 --to 2026-10-07 --cpc 0.00125 --ppc-account-id 3 --method-of-promotion directlink --force
```

The UI's Update CPC. The clicks are the account's between `--from` 00:00:00
and `--to` 23:59:59 in the account's time zone, narrowed by `--aff-network-id`,
`--aff-campaign-id`, `--ppc-network-id`, `--ppc-account-id`,
`--landing-page-id`, `--text-ad-id` (0 = every one) and
`--method-of-promotion`. It counts them first and asks (`--force` skips the
question, `--dry-run` stops after the count); the update changes only the
clicks it counted, and writes nothing if they changed in between (run it
again). A click a redirector link re-clicked is chosen by its first visit
(its time and the filters) and every visit of it gets the new cost. Needs the
`access_to_update_section` role permission; cannot be staged. Reports show
the new cost once the data engine rebuilds the hours.

## Conversions

### List conversions

```bash
p202 conversion list
p202 conversion list --campaign-id 3 --time-from 1700000000
p202 conversion list --click-id 12345
p202 conversion list --source goal --goal 7
p202 conversion list --match-method same_ip --campaign-id 3
p202 conversion list --all
```

| Flag            | Default | Description            |
|-----------------|---------|------------------------|
| `-l, --limit`   | 50      | Maximum results        |
| `-o, --offset`  | 0       | Pagination offset      |
| `--campaign-id` |         | Filter by campaign     |
| `--time-from`   |         | Start: unix seconds, a date (`2026-10-01`, account timezone) or a time with offset |
| `--time-to`     |         | End, inclusive: the same forms |
| `--click-id`    |         | Only this click's conversions |
| `--source`      |         | Only this source's: `pixel`, `postback`, `universal_pixel`, `api`, `subid_upload`, `revenue_upload`, `legacy_pixel`, `clickbank`, `paykickstart`, `jvzoo`, `shopify`, `zaxaa`, `stripe`, `digistore24`, `app_install`, `goal`, `legacy_baseline` |
| `--match-method` |        | Only conversions whose click was found this way: `click_id`, `ad_click_id`, `cookie`, `visitor_id`, `visitor_cookie`, `same_ip`, `unknown` |
| `--goal`        |         | Only this goal's outcomes (every version) |
| `--all`         | false   | Fetch all rows across pages |

Each row carries its provenance: `source`, `source_ref`, `match_method`, `event_name`,
`payable`, `reverses_conv_id`, `superseded_by`, `superseded_reason`, and a
goal row's `goal_id` and `goal_version`. A filter value that is not one of
these is refused before any request, with the command that finds a right one.

### Conversions by how their click was found

```bash
p202 conversion match-methods --period last30
p202 conversion match-methods --aff-campaign-id 3 --time-from 2026-10-01
```

Each campaign's conversions by `match_method`, how the click they credit was
found: `click_id` (the postback, pixel, API call, upload or app install named
it), `ad_click_id` (a global postback with no SubID sent back an ad click id,
such as a gclid, that a click carries), `cookie` (a tracking cookie did),
`visitor_id` (a landing page's
`p202.track()` visitor id), `visitor_cookie` (nothing named a click, so the
latest click in 30 days of the visitor whose `p202vid` cookie came with the
pixel: inferred), `same_ip` (nothing named a click, so the latest
click from the visitor's address: a guess) or `unknown` (recorded before
1.9.79). A pixel that names a campaign is credited by the last two only with a
click of that campaign. `conversions` leaves out reversals, `counted` is how many count
toward their click's value and `income` what those add up to. The window is
the conversions' time (`--period`, `--time-from`, `--time-to`). The table ends
with every method's totals over the campaigns it lists; `--json` is
`GET /conversions/match-methods`. The PHP CLI's `conversion:match-methods`
prints the same.

### Postback authentication: the token, the signing secret and the mode

```bash
p202 conversion postback-auth get
p202 conversion postback-auth readiness
p202 conversion postback-auth set --mode token
p202 conversion postback-auth rotate --credential signing_secret --grace-hours 168
```

Once required, authentication refuses postbacks and pixels that carry
neither your account's token nor a valid signature. The postback and pixel
URLs (`conversion
postback-url`, `conversion pixel`) carry the account's token as
`p202_token`; a sender that can sign sends `p202_ts` + `p202_sig` instead,
keyed with the signing secret, which no URL carries (`get` prints both, and
the [Setup API](../documentation/api/27-setup.md#postback-authentication)
says how to sign). `--mode off` accepts requests without credentials,
`token` needs the token or a signature, `signed` only a signature: the
token alone is refused, and so is a pixel that is not signed (a browser
cannot sign). Under
`token` and `signed` a wrong token or signature is refused; `off` checks
nothing. Accounts from before 1.9.80
start at `off`, later ones at `token`. `rotate` replaces the token (the
default) or the signing secret; the old one keeps working for
`--grace-hours` (0 stops it at once). `conversion simulate` sends the token
with its postback, or signs it when the account accepts only signed ones.

### Saved postbacks: one per network

```bash
p202 conversion saved-postback create --name "MaxBounty"
p202 conversion postback-url --postback-id 3 --subid '{aff_sub}' --amount '{payout}'
p202 conversion saved-postback rotate 3 --grace-hours 0
p202 conversion saved-postback apply-mode --dry-run
```

A saved postback has an id its URLs carry (`p202_postback`) and its own mode,
token and signing secret, so one network's can be required, replaced or
stopped without touching the others. A request naming one is checked against
that one alone, and a deleted or unknown id is refused. Without `--mode` a new
one takes the account's mode; `--mode account` makes one take it again.
`apply-mode` puts the account's mode on every one not set individually and
lists the ones it leaves alone; name those with `--override-ids` to change
them too. `list`, `get`, `update`, `readiness` and `delete` do the rest, and
`conversion inbound-log --postback-id 3` lists the requests that named it. See
the [Setup API](../documentation/api/27-setup.md#saved-postbacks).

### Delivery log: what was sent to webhooks, Slack, Telegram, traffic sources and destinations

```bash
p202 delivery list --status failed
p202 delivery list --channel postback --limit 20 --json
p202 delivery replay postback 4812
```

One log over the six channels (`webhook`, `postback`, `destination`, `slack`,
`telegram`, `export`), newest first: where each went, its event, status, tries, the
receiver's last answer, when it first failed and when the next try is. A delivery that fails is tried up to 21 times over
about three days, no sooner than the receiver's `Retry-After` asks; one that
still fails stays `failed`, and `delivery replay <channel> <delivery_id>` sends
it again under the same id (rows with `can_replay`). A stopped webhook is
revived first (`p202 ltv webhooks revive`), which sends what it missed; the
row's `replay_note` says so. An attribution export sends the file it wrote,
without running again. Slack and Telegram notices are kept 30 days, by name and never with
their text. Same as Setup › Outbound Log.

`--endpoint-id` with `--channel webhook` or `destination` lists one receiver's
deliveries alone.

### Connections: how each one is doing

```bash
p202 integration list
p202 integration get webhook-3 --json
p202 integration test postbacks
```

`list` has every connection in one table: providers that notify this install,
postbacks and pixels, traffic sources, destinations, webhooks, ad accounts,
apps and offer networks, each with its status, its last event and how many of
its newest 100 failed. `get <key>` adds its newest 10 events with why each
failed, the URLs its provider is given and whether its secret is stored (never
the secret). `test <key>` walks a sample through and records nothing; for a
webhook, destination, ad account or chat webhook it sends one test to the real
address, which `get` says first (`test.sends`). It is not staged: `--staged` is
refused. Same as Account › API integrations › Your connections.

### Inbound log: postbacks, pixels and payment notifications received

```bash
p202 conversion inbound-log --outcome refused
p202 conversion inbound-log --endpoint jvzoo --limit 20 --json
p202 conversion inbound-log --search ORD-20391
p202 conversion inbound-log record 4812
```

Every request the postback (`pb`, `gpb`), pixel (`px`, `gpx`, `upx`) and
payment notification endpoints (`--help` lists `--endpoint`'s values)
answered, newest first: the HTTP status the sender got, the outcome
(`recorded`, `duplicate`, `unknown_click`, `unverified`, `no_click`, ...)
and why. `--outcome refused` lists only the requests that recorded
nothing. Each row keeps the request's fields with signatures, keys, tokens,
addresses, emails and names redacted. An admin's key also lists the
requests no account could be found for (`user_id` null). The newest 5,000
per account are kept. `--json` is `GET /conversions/inbound-log`; page with
`--before` set to the previous answer's `next_before`.

`--search` finds the requests for one subid (click id), conversion id or
transaction id, given whole. Each refused row says what to do about it and
whether its conversion can be recorded now (`can_record`). `record
<inbound_id>` records what a refused postback or pixel (`pb`, `gpb`, `px`,
`gpx`, `upx`) would have recorded, from the request the log kept: for one
refused for its token or signature, or by an error on the server. A request
that carries an event is handed to the click's goals. The click must be your
account's, a transaction id already on file is a duplicate, and without one
a click converts once, so running it twice records once.

### Shopify refunds left to settle

```bash
p202 conversion shopify-refunds list
p202 conversion shopify-refunds record 9100001 --amount 12.50
p202 conversion shopify-refunds record 9100001 --amount 12.50 --click-id 4821
p202 conversion shopify-refunds close 9100001 --force
```

A Shopify refund that is waiting for its transaction to settle, or that was
refused for good, is still counted in its order's sale. `list` shows them,
oldest first, with the amount each returns (less any transaction Shopify
reported as failed), whether it has waited more than a day, and the clicks
the order's sale is on; it says so when Shopify's Transaction creation
webhook has never arrived. `record` takes `--amount`, in the account's
currency, back from the order's sale, at most what is left of it, and closes
the refund; an order on more than one click needs `--click-id`. Nothing
converts money: for a refund Shopify states in another currency
(`other_currency` in `list --json`), pass the amount converted and
`--currency` with the account's currency. `close`
removes a refund with nothing recorded and asks first (`--force` skips the
question). These are the panel above Setup › Inbound Log; `list` needs a role
with access to the Setup section or to Account › API Integrations, `record`
and `close` the Setup and Update sections together, or API Integrations
alone (the role that runs the Shopify connection).

### Offline conversion files for Google Ads and Microsoft Advertising

```bash
p202 conversion offline-export --format google --output google-ads.csv
p202 conversion offline-export --format google_uploads --days 30 --ad-user-data granted --ad-personalization granted
p202 conversion offline-export --format microsoft --days 7 --summary
```

The account's conversions as an ad platform's offline conversion import
file, to upload so its bidding learns which clicks converted: `google` is
Google Ads Data Manager's (gclid, gbraid and wbraid, each in its column),
`google_uploads` Google's classic Conversions › Uploads template (a
`Parameters:TimeZone` line, gclid only) and `microsoft` Microsoft
Advertising's (msclkid, times in UTC). A conversion is a line when it counts
now, at the value it counts for net of partial refunds, in the account's
currency, and only when it named its click (`match_method` `click_id` or
`cookie`); a click found by a visitor id or guessed from an IP address is
left out, as is a click with no id from the platform, one more than 90 days
old or less than 6 hours old. Each line is sent under its campaign's
conversion name, set on Setup › Offline Conversions (`--conversion-name`
names every line instead). `--summary` prints how many conversions the file
holds and why each other one is left out (`GET
/conversions/offline-export/summary`); without it the file goes to
`--output`, or to stdout.

| Flag | Default | Description |
|------|---------|-------------|
| `--format` | required | `google`, `google_uploads` or `microsoft` |
| `--days` | 90 | Conversions from the last this many days, 1 to 90 |
| `--aff-campaign-id` | | Only this campaign's conversions |
| `--conversion-name` | | Send every conversion under this conversion action (Google) or goal (Microsoft) |
| `--ad-user-data`, `--ad-personalization` | empty | Google's consent columns on every line: `granted` or `denied`, as your consent banner collected it |
| `--output` | stdout | Write the file here |
| `--summary` | false | Print the counts and the reasons instead of the file |

A file the platform fetches by itself on a schedule is a fetch URL made on
Setup › Offline Conversions; the CLI does not make one, because its key is
shown once, on that page. The CLI downloads at most 64 MB: a larger file is
refused whole, nothing written, and the hint names `--days` and
`--aff-campaign-id` for a smaller one (a fetch URL has no such limit).

### Get a conversion

```bash
p202 conversion get 789
```

### Create a conversion

```bash
p202 conversion create --click-id 12345
p202 conversion create --click-id 12345 --payout 4.50 --transaction-id "TXN-001"
```

| Flag               | Required | Description              |
|--------------------|----------|--------------------------|
| `--click-id`       | Yes      | Click ID to attribute    |
| `--payout`         | No       | Payout amount            |
| `--transaction-id` | No       | Transaction ID (dedup)   |
| `--conv-time`      | No       | When it converted, unix seconds (default now) |
| `--status reversed`| No       | Record a reversal of the click's conversion with this `--transaction-id` instead |
| `--reversal-id`    | No       | The network's id for the reversal (with `--status reversed`) |
| `--customer-id` / `--customer-ref` | No | The LTV customer (one of them); `--customer-ref-type` says what the ref is, `--customer-crm '{…}'` seeds a customer the ref creates |
| `--item` / `--items-file` | No | Product line items (JSON objects) on the customer's revenue event; they need a customer — named here, already linked to the click, or the account's customer c-param — or the server refuses them (`422` naming `items`) and records nothing |

```bash
p202 conversion create --click-id 12345 --payout 49 --transaction-id ORD-1 \
    --customer-ref CUST-77 --item '{"sku":"PRO-1","quantity":1,"unit_price":49}'
p202 conversion create --click-id 12345 --status reversed --transaction-id ORD-1
```

A transaction id the click already has records nothing: the answer is that
conversion, with `"duplicate": true` beside `data` under `--json`. One whose
conversion was deleted is refused (exit 1) and never recorded again; a
different sale needs its own transaction id.

### Import a network's conversions

When a network's postback was never wired up, its conversion report still
carries the subid your offer URL sent it (`...&subid=[[subid]]`). Export that
report and import it:

```bash
p202 conversion import network-feb.csv --dry-run                  # the plan; no request at all
p202 conversion import network-feb.csv --dry-run --check-clicks   # + which clicks exist / already have it
p202 conversion import network-feb.csv                            # asks before writing
p202 conversion import network-feb.csv --force --json             # agents
p202 conversion import export.csv --subid-column 'Sub ID 2' --time-column 'Sale Date' --timezone America/New_York
```

The file is a CSV with a header row (comma, semicolon or tab, detected from
the header line) or a JSON array of objects. The columns are found by their
header; case, spaces and punctuation are ignored, so `Sub ID` is `sub_id`:

| Column | Headers recognised | Override | If absent |
|--------|--------------------|----------|-----------|
| subid (required) | `subid`, `sub_id`, `aff_sub`, `sub1`, `click_id`, `clickid`, `s2` | `--subid-column` | refused |
| payout | `payout`, `commission`, `amount`, `revenue` | `--payout-column` | the campaign's default payout |
| transaction id | `transaction_id`, `order_id`, `txid` | `--txid-column` | none |
| time | `date`, `time`, `conversion_date`, `created_at` | `--time-column` | the server's now |

The chosen columns are printed on stderr (`Columns: subid="Sub ID" (auto), ...`)
and returned in `meta.columns`. If two headers could be the same column (a
network's own `click_id` beside `aff_sub`), the command refuses and asks for
the flag rather than guessing.

How each cell is read:

- **subid**: exactly as the postback (`tracking202/static/gpb.php`) and the
  subid uploads read it: the click id, digits only, no sign, no leading zero,
  within bigint (`Prosper202\Click\ClickId::parse`). Surrounding spaces are
  trimmed, as the uploads do.
- **payout**: `$`, thousands separators (`1,234.50`, a comma between groups of
  three digits) and spaces are dropped, as the revenue upload does; any other
  comma is not a number, so a decimal comma (`12,50`, `1.234,56`) makes the row
  invalid rather than a payout a hundred times too large. More than five
  decimals are rounded the way the ledger stores them. A negative payout needs
  a transaction id: it reverses the sale with that id, as a postback would.
- **transaction id**: up to 255 bytes.
- **time**: unix seconds (10 digits) or milliseconds (13), `YYYYMMDD`,
  `2026-02-03`, `2026-02-03 14:05[:00]` (with or without `T`), or RFC 3339.
  Times without a zone are read in `--timezone` (default `UTC`; an IANA name
  or an offset such as `-05:00`). `--time-format` takes any Go layout, e.g.
  `'01/02/2006 3:04 PM'`. Slash dates are refused without it, because
  `02/03/2026` could be either month first or day first.

Each row gets a status and, where it is not imported, a `reason`:

| Status | Meaning |
|--------|---------|
| `ready` | (dry run) would be sent |
| `invalid` | a cell could not be read; `reason` names each one |
| `duplicate_in_file` | an earlier row has the same click and transaction id, or, without a transaction id, the same click. Like the postback, an id-less conversion converts its click once. |
| `created` | recorded; `conv_id` and `recorded_payout` are the server's |
| `duplicate` | already on the click (same transaction id, or an id-less row on a click that already converted), or the server matched or replayed an earlier one. Nothing new was recorded. |
| `conflict` | the click already has the row's transaction id with another payout or time; `reason` names the conversion and what differs. Not sent (or refused by the server), nothing recorded, exit 5: correct the row, or reverse the recorded sale and give the row its own transaction id. |
| `click_not_found` | no click with that id in this account |
| `failed` | `reason` is the server's error, or `not sent: ...` after a lost connection |
| `staged` | under `--staged`: a proposal; `change_id` is what `p202 change apply` takes |

```text
$ p202 conversion import network-feb.csv --dry-run
Columns: subid="Sub ID" (auto), payout="Commission" (auto), transaction id="Order ID" (auto), conversion time="Date" (auto).
row  subid  click_id  transaction_id  payout   conv_time   status             reason
---  -----  --------  --------------  -------  ----------  -----------------  ------------------------------------------
2    12345  12345     A-1001          45.00    1770127500  ready
3    12346  12346     A-1002          1200.50  1770196350  ready
4    abc              A-1003          10.00    1770199200  invalid            subid "abc" is not a Prosper202 click id …
5    12345  12345     A-1001          45.00    1770285600  duplicate_in_file  same subid and transaction id as row 2
6    12347  12347                              1770375600  ready
Dry run: 5 row(s): 3 ready, 1 duplicate_in_file, 1 invalid; the ready rows carry 1245.50 in payouts (1 at the campaign's default payout). Clicks were not checked (add --check-clicks) and nothing was written; drop --dry-run to import.
```

Under `--json` the rows also carry `idempotency_key`, and `meta.summary`
counts every status and totals `payout_imported` (`ready_payout` in a dry run).

**Re-running is safe.** Without `--dry-run` the command first reads each
click's conversions (`GET /clicks/{id}/conversions`, once per click). Rows the
click already has are `duplicate` and are not sent. Every other row is sent as
`POST /conversions` with an `Idempotency-Key` computed from its click,
transaction id, payout and time, so the same row always has the same key and
a retry replays instead of recording again. A row the server answers as a
duplicate (`duplicate: true`, or a 409 for a deleted conversion's transaction
id) is `duplicate` too, even when the read did not show it. Rows with a negative payout go
after the sales, so a newest-first report reverses the right sale. After a
partial failure (exit 5), fix the cause and run the same command again: only
the rows not yet recorded are sent. The read needs a server with that endpoint
(1.9.76 or later); against an older one the command refuses before writing.

| Flag | Description |
|------|-------------|
| `--dry-run` | Show the plan; no request unless `--check-clicks` |
| `--check-clicks` | With `--dry-run`: also read each click's conversions |
| `--force`, `-f` | Skip the confirmation prompt |
| `--subid-column`, `--payout-column`, `--txid-column`, `--time-column` | Choose a column by its header |
| `--time-format` | Go layout of the time column |
| `--timezone` | Zone of times written without one (default `UTC`) |

### Compatibility aliases

The CLI accepts the following legacy flags for backward compatibility:

| Legacy flag            | Preferred flag |
|------------------------|----------------|
| `--click-id-public`    | `--click-id`   |
| `--conversion-payout`  | `--payout`     |

### Delete a conversion

```bash
p202 conversion delete 789
p202 conversion delete 789 --force
p202 conversion delete --ids 789,790,791 --force
```

`--ids` performs bulk delete in one CLI command and returns non-zero when any ID fails.

### Get the postback URL and the conversion pixel

```bash
p202 conversion postback-url --subid '{aff_sub}' --amount '{payout}'   # stdout: the URL alone
p202 conversion postback-url --campaign 12 --subid '#s2#'              # the advanced postback (cid)
p202 conversion pixel                                                 # the image pixel for the thank-you page
p202 conversion pixel --type universal [--iframe]                     # the smart pixel
p202 conversion pixel --json                                          # every pixel and postback the page shows
```

What Setup › Postback / Pixel shows, on this install's tracking domain.
`--subid` is your network's sub id macro and `--amount` a number or its
payout macro (empty pays the campaign's payout), written in as given;
`--sid` names the parameter `sid` instead of `subid`, for a network whose
postback form takes only that;
`--campaign` fills the advanced pixel's `cid`; `--scheme http|https` overrides
the protocol. Stdout is the URL or pixel alone, the guidance on stderr, and
`-q` prints the same where JSON would otherwise be chosen (for an agent): the
image or iframe pixel is one line, the universal JavaScript pixel the page's
several-line `<script>` block. `landing-page code -q` prints the page's id.

### Update subids and upload revenue reports

```bash
p202 conversion mark-subids subids.txt --dry-run      # Update Subids: one subid per line (- reads stdin)
p202 conversion mark-subids subids.txt
p202 conversion delete-subids wrong.txt               # Delete Subids: previews, then asks
p202 conversion reset-subids --aff-network-id 3 --aff-campaign-id 12   # Reset Campaign Subids
p202 conversion upload-revenue march.csv --dry-run    # Upload Revenue Reports
p202 conversion upload-revenue march.csv --subid-column 'Sub ID 2' --amount-column Commission --force
p202 conversion uploads                               # the upload batches, newest first
p202 conversion undo-upload 7 --dry-run               # what undoing batch 7 would delete
```

The rest of the UI's Update section, over the same code the pages run.
`mark-subids` records each subid's click as converted at its campaign's payout,
once per click; `delete-subids` clears each subid's conversions (the clicks
stay); `reset-subids` clears every converted click of a category or one of
its campaigns. Each answers every line of the list with its line number and a
status (`marked`/`cleared`, `already_converted`, `not_found`, `not_a_subid`,
`duplicate_in_list`). `upload-revenue` records a commission report as one
batch: a click's lines are summed and the newest report replaces earlier
uploads' values (unlike `conversion import`, which records each sale with its
transaction id); its table lists the lines not recorded, with the reason (the
first 1,000; the summary counts every skipped line by reason).
`undo-upload <batch-id>` takes an upload back: it deletes the batch's
conversions and recomputes each click, so it reads as before the upload.
`delete-subids`, `reset-subids`, `upload-revenue` and `undo-upload` ask before writing
(`--force` skips). All need the `access_to_update_section` role permission
(`delete-subids` also `delete_individual_subids`), refuse `--staged`, and are
safe to run again.

### Record and read ad platform spend

```bash
p202 spend import spend.json --dry-run
p202 spend import spend.json
p202 spend list --period yesterday --platform openai_ads --interval hour
```

The spend ledger: what each ad platform billed per ad per hour, which the
reports read as cost. `spend import` sends a JSON list of rows (or
`{"rows": [...]}`, up to 2000; `-` reads stdin) in one write; sending an hour
again replaces it, so a retry is safe, and any refused row (`rows.3.spend`,
counted from 0) writes nothing. `--dry-run` answers the counts and writes
nothing. It needs `access_to_update_section` and `spend-ledger:write`, and
refuses `--staged`. `spend list` sums the ledger per day (the account's time
zone) or `--interval hour`, over `--period` or `--time-from`/`--time-to`, with
the clicks each ad matched and the spend no click carried.

## Destinations

Send each new conversion to your ad platforms from your own server as it is
recorded: Google Analytics 4 (Measurement Protocol), Google Ads (click
conversions, with your own developer token and OAuth client), ChatGPT Ads,
and Meta, TikTok and LinkedIn (their conversions APIs, with an access
token). The same
as Setup › Destinations and `/api/v3/destinations`; the full guide is
`documentation/features/destinations.md`.

```bash
printf %s "$GA4_API_SECRET" | p202 destination create --name "Online store GA4" \
    --measurement-id G-ABC123 --api-secret-file - --param campaign=utm_campaign
p202 destination test 1
p202 destination deliveries 1 --status failed
p202 destination update 1 --campaign-id 12 --send-user-data
p202 destination update 1 --disable
p202 destination delete 1 --dry-run
p202 destination create --type google_ads --name "Search campaigns" --customer-id 123-456-7890 \
    --conversion-action 987654 --credentials-file google-ads.json
p202 destination connect 2
p202 destination create --type meta_capi --name Meta --pixel-id 123456789012 \
    --access-token-file token.txt --send-user-data
p202 destination check-payload --file body.json
```

| Command | Description |
|---------|-------------|
| `destination list` / `get <id>` | Destinations and their settings; credentials are never shown, only `credentials_set` |
| `destination create` | Add a GA4 destination: `--name`, `--measurement-id`, `--api-secret-file` (a file, or `-` for piped stdin; never a flag value) |
| `destination update <id>` | `--enable` / `--disable`, `--name`, any setting flag, or a new `--api-secret-file`; only the flags given change |
| `destination create --type google_ads` | Add a Google Ads destination: `--name`, `--customer-id`, `--conversion-action`, `--credentials-file` (JSON with `developer_token`, `oauth_client_id`, `oauth_client_secret`; a file or `-`) |
| `destination create --type openai_ads` | Add a ChatGPT Ads destination: `--name`, `--pixel-id`, `--conversions-api-key-file` (a file or `-`); `--event-type`, `--custom-event-name`, `--scope oppref\|source\|all` (default `oppref`), `--ppc-account-id` (with `--scope source`), `--campaign-event-type N=TYPE` |
| `destination create --type meta_capi\|tiktok_events\|linkedin_capi` | Add a Meta, TikTok or LinkedIn destination: `--name`, `--access-token-file` (a file or `-`) and `--pixel-id` (Meta), `--event-source-id` (TikTok) or `--conversion-rule-id` (LinkedIn); Meta `--action-source` (left out, chosen from the recent sales of the campaigns it sends: `website` only when user data is on and nearly every sale came from a pixel in the visitor's browser, else `system_generated`), TikTok `--event-source web\|offline\|crm`, Meta and TikTok `--event-name` and `--test-event-code` (the test fire's alone: real sales always go as real events) |
| `destination check-payload` | What Meta, TikTok, Google or LinkedIn would refuse in a conversions API payload: `--file` (a file or `-`) or `--payload`; prints `verdict` and `findings`. Nothing is stored or sent to a platform |
| `destination hash-match` | Which platform's clean-up of an email or phone number gives a SHA-256 hash: `--value` or `--value-file`, `--hash`, `--calling-code` |
| `destination connect <id>` | Google Ads: prints `authorisation_url` (open it signed in as the same user, within 10 minutes) and the `redirect_uri` to register on the OAuth client |
| `destination test <id>` | Send a made-up conversion to the platform's validation endpoint (GA4's `/debug/mp/collect`, Google Ads `validateOnly`), which records nothing; prints `valid` and the `messages` |
| `destination deliveries <id>` | The delivery log: `--status pending\|sent\|failed\|withheld\|cancelled`, `--kind conversion\|test`, `--conv-id`, `--limit`, `--offset` |
| `destination delete <id>` | Delete it (`--dry-run` previews, `--force` skips the prompt); what it has not sent is cancelled |

| Setting flag | Description |
|------|-------------|
| `--event-name` | GA4 event name, `purchase` by default |
| `--client-id-source` | `click` (sends `p202.<click id>`) or `c1`–`c4`, the click variable your landing page puts the `_ga` client id in |
| `--user-id-source` | `customer` sends `p202c.<customer id>` as `user_id`, never the customer's reference |
| `--param name=field` | An extra event parameter from a click field (repeatable) |
| `--campaign-id N` | Only this campaign's conversions (repeatable); none for every campaign |
| `--send-user-data` | Send SHA-256 hashes of the customer's normalised email and E.164 phone, never the raw values |
| `--all-campaigns` | Every campaign again (clears `--campaign-id`) |
| `--ip-address full\|truncated\|none` | With `--send-user-data`, how much of the visitor's IP address goes: as stored (the default), its network only (/24, /48; never counted as an identifier a platform requires), or none |
| `--ad-user-data`, `--ad-personalization` | Google's consent signals as you state them for visitors placed outside Europe: `granted`, `denied`, or `unset` to stop sending one |
| `--customer-id`, `--login-customer-id` | Google Ads: the account the conversions go to, and the manager account your access goes through |
| `--conversion-action` | Google Ads: the conversion action ID (`ctId`), or `customers/<id>/conversionActions/<id>` |
| `--campaign-conversion-action N=ACTION` | Google Ads: the conversion action for one campaign (repeatable). On `update` it is merged with the stored ones; `N=` removes campaign N's |

A flag of the other type is refused, not ignored: `--credentials-file`, `--customer-id`, `--login-customer-id`, `--conversion-action` and `--campaign-conversion-action` are Google Ads' (`create` needs `--type google_ads`); `--measurement-id`, `--api-secret-file`, `--event-name`, `--client-id-source`, `--user-id-source` and `--param` are GA4's. `--pixel-id`, `--conversions-api-key-file`, `--event-type`, `--custom-event-name`, `--campaign-event-type`, `--scope` and `--ppc-account-id` are ChatGPT Ads', which takes no `--ad-user-data` or `--ad-personalization`; `--access-token-file`, `--action-source`, `--test-event-code`, `--event-source-id`, `--event-source` and `--conversion-rule-id` are Meta's, TikTok's or LinkedIn's (`--pixel-id` is Meta's too, `--event-name` GA4's, Meta's and TikTok's), and none of the three takes a consent flag. `update` checks them against the destination's stored type, and refuses more than one of `--api-secret-file`, `--credentials-file`, `--conversions-api-key-file` and `--access-token-file`.

A conversion goes out with the minutely cron job and is retried with backoff,
8 tries in all. A conversion whose click was guessed (same IP, visitor id), a
visitor your privacy setting holds back, and a visitor who may be in Europe
with no yes of their own recorded for the click are `withheld`, never sent
(one is queued again when that yes is recorded). ChatGPT Ads, Meta, TikTok and LinkedIn take no
consent signal, so a visitor who may be in the EEA, the UK or Switzerland is
never sent to them.

## Reports

All report commands (`report summary|breakdown|timeseries|daypart|weekpart|crosstab|breakeven|losers|winners`,
`analytics`, `dashboard`, `rotator stats`, `campaign optimize`) share the window and the Analyze pages' filters.

### Common report flags

| Flag                | Description              |
|---------------------|--------------------------|
| `-p, --period`      | Preset: today, yesterday, last7, last14, last30, last90, thismonth, lastmonth, thisyear, lastyear, alltime. Calendar presets start at the account's midnight (its timezone); lastN is today and the N whole days before it, from that day's midnight |
| `--time-from`       | Start: unix seconds, a date (`2026-10-01`, account timezone) or a time with offset (`2026-10-01T09:30:00Z`) |
| `--time-to`         | End, inclusive: the same forms (a date runs through its last second) |
| `--aff-campaign-id` | Filter by campaign       |
| `--ppc-account-id`  | Filter by traffic source account|
| `--aff-network-id`  | Filter by category       |
| `--ppc-network-id`  | Filter by traffic source |
| `--landing-page-id` | Filter by landing page   |
| `--country-id`      | Filter by country        |
| `--text-ad-id`      | Filter by text ad        |
| `--region-id`       | Filter by region (the id of a `--breakdown region` row) |
| `--isp-id`          | Filter by ISP/carrier (the id of a `--breakdown isp` row) |
| `--browser-id`      | Filter by browser (the id of a `--breakdown browser` row) |
| `--platform-id`     | Filter by platform/OS (the id of a `--breakdown platform` row) |
| `--device-type`     | Filter by device type: 1 Desktop, 2 Mobile, 3 Tablet, 4 Bot |
| `--method-of-promotion` | `directlink` or `landingpage` |
| `--show`            | Which clicks count: `all` (default), `real` (not filtered), `filtered`, `filtered_bot`, `leads` (converted) |
| `--keyword`         | Keyword contains this text (case-insensitive; `%` and `_` are literal) |
| `--ip`              | One IPv4 or IPv6 address, exactly |
| `--referer`         | Referring URL contains this text (case-insensitive) |
| `--publisher-id`    | Clicks a publisher link credited to this publisher (the id of a `--breakdown publisher` row), or `none` for clicks on no publisher link |
| `--agent-id`        | Clicks from this AI agent (the id of a `--breakdown agent` row), or `none` for clicks from no AI agent |
| `--agent-kind`      | Clicks from AI agents of a kind: `person` (acting for a person), `crawler`, `unknown`; several separated by commas |
| `--chatgpt`         | Visits from ChatGPT: `paid` (your ChatGPT ads) or `unpaid` (links in its ordinary answers) |

A filter the server does not know, or a malformed value (`--ip 999.1.1.1`), is a
validation error naming it; `--show`, `--method-of-promotion` and `--period` are
checked before anything is sent. An id of `0` is no filter.

### Dashboard

Dashboard summary is a shortcut to `reports/summary`.

```bash
p202 dashboard
p202 dashboard --period last7 --aff-campaign-id 42
p202 dashboard --all-profiles
p202 dashboard --profiles prod,staging
p202 dashboard --group env:prod
```

If `--period` is omitted, dashboard defaults to `today`.

### Summary

Aggregate totals for the selected time period and filters.

```bash
p202 report summary --period today
p202 report summary --time-from 1700000000 --time-to 1700100000
p202 report summary --time-from 2026-09-01 --time-to 2026-09-30
p202 report summary --all-profiles --period today
p202 report summary --profiles prod,staging --period today
p202 report summary --group env:prod --period today
```

Summary/dashboard multi-profile selectors:

| Flag | Description |
|------|-------------|
| `--all-profiles` | Query all configured profiles |
| `--profiles <p1,p2,...>` | Query explicit profile list |
| `--group <tag>` | Query all profiles tagged with `tag` |

Multi-profile output is one row per profile, then a `TOTAL` row (also under
`aggregated`), the profiles that failed in `errors`, and `meta`. The TOTAL is
what `reports/summary` would answer for every profile's traffic at once:

- `total_clicks`, `total_click_throughs`, `total_leads` and the money
  (`total_income`, `total_cost`, `total_net`) are summed.
- `epc`, `avg_cpc`, `conv_rate`, `roi` and `cpa` are computed again from those
  sums by the server's formula, to the decimals the server answers them in
  (`conv_rate` to 4, the others to 9; MySQL's division, truncated where it stops
  and rounded half away from zero). Profiles at ROI 200% and 0% on equal cost
  total ROI 100%, not 200%. A ratio whose denominator sums to 0 is 0, as the
  server answers it.
- Money is added only when every profile's server states the same currency
  (`currency` in each row; servers before 1.9.79 do not state one). Otherwise
  the TOTAL leaves out `total_income`, `total_cost`, `total_net`, `epc`,
  `avg_cpc`, `roi` and `cpa`, and keeps the counts and `conv_rate`. With one
  profile nothing is added, and its money stays.
- A field this CLI does not know (a newer server's) stays in each profile's row
  and is left out of the TOTAL: it may be a ratio, and a ratio is not summed.

What the TOTAL leaves out is in `meta.not_totalled` (field: why) and
`meta.warnings` under `--json`, and printed as `Warning:` lines on stderr
otherwise; `meta.currencies` gives each profile's currency (`null` where its
server does not state one). A profile whose request fails, whose role sees
masked figures, or whose answer holds a count or amount that is not a number is
named in `errors` (and on stderr) and left out of the TOTAL; when every profile
fails, the command fails naming each (in profile order), with the failure's
category, exit code and hint only when every profile failed with the same three
(every server unreachable: `network`, exit 3). An answer that is not one JSON
summary (malformed, or with anything but whitespace after it) is a failed
profile, `server`.

### Breakdown

Performance broken down by a dimension.

```bash
p202 report breakdown --breakdown campaign --period last7
p202 report breakdown --breakdown country --sort total_net --sort-dir ASC --limit 10
p202 report breakdown --breakdown referer --period lastmonth --show real --device-type 2
p202 report breakdown --breakdown ip --keyword "running shoes" --period thismonth
p202 report groups --by ppc_network,campaign,keyword --period last7   # the Group Overview: nested, each group with its totals
```

| Flag               | Default       | Description                |
|--------------------|---------------|----------------------------|
| `-b, --breakdown`  | campaign      | Dimension (see below)      |
| `-s, --sort`       | total_clicks  | Sort column                |
| `--sort-dir`       | DESC          | Sort direction: ASC or DESC |
| `-l, --limit`      | 50            | Maximum results (1–500)    |
| `-o, --offset`     | 0             | Pagination offset          |
| `--goals`          |               | Goal ids in funnel order, comma separated (up to 10): each row's goal funnel |

**Breakdown dimensions:** campaign, aff_network, ppc_account, ppc_network, landing_page, keyword, country, city, region, browser, platform, device, isp, text_ad, ip, referer (the referring domain), referer_url (the whole URL), device_type (Desktop/Mobile/Tablet/Bot), c1, c2, c3, c4, utm_source, utm_medium, utm_campaign, utm_term, utm_content, rotator, rotator_rule, rotator_rule_redirect, publisher (the publisher a publisher link credited the click to), publisher_link (the link such a click came on, by its t202id), agent (the AI agent a click came from), agent_kind (person, crawler or unknown), agent_proof (declared or verified), chatgpt (a visit from ChatGPT: your ad, or a link in an ordinary answer), goal, match_method, transaction, or var:<parameter> for a traffic source's custom variable (var:ad_id, spelled as its URL parameter; the answer's `available_variables` lists yours) (aliases: lp, source, network, offer, geo, referrer, referrer_url, rule). The server advertises its own list as `features.report_breakdowns` in `/capabilities`; a value missing from the CLI's list is sent when the server lists it.

goal (the goal, or the source of a conversion no goal recorded), match_method and transaction split a click by its conversions, as the Group Overview's levels do: a row's income is its own conversions', and the click, its lead and its cost are counted once, in the row of its latest conversion. They need a key that may read conversions, and `report waste`, `losers`, `winners` and `breakeven` refuse them.

A row is one stored value; clicks with no value for the dimension (no referer, no c1, no rotator rule, no conversion) are in `report summary` only. A rotator's default is not a rule: `p202 rotator stats <id>` shows it.

**Sort columns:** total_clicks, total_click_throughs, total_leads, total_income, total_cost, total_net, epc, avg_cpc, conv_rate, roi, cpa (aliases: clicks, conversions, revenue, profit, cost, …). An unknown sort is refused by name; older servers ranked it by clicks.

Rows tied on the sort column come back in id order, so paging with `--offset` neither skips nor repeats a row.

A page with rows after it says so: `--json` carries the server's `"truncated": true` with the page's `limit` and `offset`, each `--ndjson` line carries `"truncated": true`, and a table (or `--csv`, `--quiet`) gets one line on stderr naming the next page, e.g. `Note: more rows remain after rows 1-50; --offset 50 reads the next page (--limit takes up to 500).` Don't total the rows of a truncated page as the dimension's figures: read on with `--offset` until `truncated` is false, or use `report summary` for the totals. `--min-clicks`, `--min-cost`, `--zero-leads` and `--having` filter only the page read, and the note says so; under `--json` (and to an AI app over MCP) a filtered page with rows after it carries the same note as `note`. A server from before the flag says nothing; a page it filled to `--limit` gets the note as "does not say whether rows remain".

`--goals 12,13,14` adds a goal funnel, first step first (`p202 goal list` gives the ids): for each step, the row's clicks that reached the goal (`reached`), that reached it and every step before it (`continued`), `rate` (per 100 clicks), `step_rate` (per 100 of the step before) and `drop_off`. `--json` carries the server's nested `goals` per row, the steps' names and `goal_totals` (every click the filters select); a table or `--csv` shows the steps as `goal_01_reached`, `goal_01_rate`, `goal_01_step_rate`, `goal_01_drop_off`, ... and says on stderr which goal each step is and the totals. A list that is not distinct goal ids, or more than 10, is refused before any request.

```bash
p202 report breakdown --breakdown ppc_network --aff-campaign-id 316 --period last30 --goals 12,13,14
```

The commands built on a breakdown say the same:

- `report breakeven` reads one page as `report breakdown` does (`-l, --limit`, default 50, at most 500; `-o, --offset`), most clicks first, and ranks that page by margin; `--json` carries `truncated`, `limit` and `offset`, and a table's note names the next `--offset`.
- `report losers`, `report winners` and `campaign optimize` classify or rank every row: they read page after page, 500 rows a request, up to the 5000 with the most clicks (`campaign optimize`: the most revenue). Their `--json` always has `truncated`; `true` means the answer covers only those 5000, and a table's note says so.
- `report crosstab` asks the server for the `--limit-rows` (default 20; `0` for up to 5000) row values with the highest `--metric`, ranked over every row, and reads every column value of each, up to 5000. `"truncated": true` means rows remain past `--limit-rows` or a row's columns past 5000; the note says which. A cell whose revenue in another currency is not 0 is `null` for profit, EPC and ROI, and `cells_in_other_currencies` lists it.

`report losers`, `report winners`, `report crosstab` and `campaign optimize` (its offers' `epc`) read these rows, and
a figure they list under a breakdown column's name (`total_cost`, `avg_cpc`, `total_net`, `epc`, …) is the breakdown's
as the server sent it: a $0.00125 CPC is 0.00125 in `--json` and `--csv`, and only the table rounds it, as it does for
every report. A figure a command computes has a name of its own: with `--payout`, losers and winners add `payout_net`
(sales × payout − `total_cost`, what the rows are classified and sorted on) beside the breakdown's `total_net`.

### Analytics shorthand

```bash
p202 analytics --group-by country --period last30 --sort conversions
p202 analytics --group-by campaign --days 14 --sort roi --limit 10
```

`analytics` wraps `report breakdown` with friendly aliases:
- `--group-by` takes the breakdown dimensions above; `lp`, `source`, `network`, `offer` and `geo` map to `landing_page`, `ppc_account`, `aff_network`, `campaign` and `country`
- `--sort conversions` maps to `total_leads`
- `--period` takes precedence over `--days`
- `--min-clicks N`, `--min-cost N` (at least that total cost), `--zero-leads` (no conversions) and
  `--having '<metric><op><number>'` keep only the rows that match, as in `report breakdown`. They
  filter the rows that were read, and the note says so when the server had more. They are refused
  with `--split-at`, which compares every row
- a page with rows after it carries `truncated` and gets the same note as `report breakdown`

#### Before/after a date (`--split-at`)

```bash
# Which countries changed over the last 30 days? (default window: --days 90)
SPLIT_AT="$(($(date -u +%s) - 30 * 86400))"
p202 analytics --group-by country --split-at "$SPLIT_AT"

# Rank by the change in clicks per day, since the two sides differ in length
p202 analytics --group-by campaign --split-at "$SPLIT_AT" --days 120 --sort clicks_per_day --limit 20 --json
```

`--split-at` takes a date `YYYY-MM-DD` (read as 00:00 UTC) or unix seconds. It splits the window into
`[start, split)` and `[split, end]`, reads the breakdown for each side (every page, 500 rows a request,
so the server's row cap drops nothing) and returns one row per value:

| Columns (for `clicks`, `conversions`, `revenue`) | Meaning |
|------|-------------|
| `<m>_before`, `<m>_after` | Totals on each side; a value seen on one side only gets `0` on the other |
| `<m>_change`, `<m>_change_pct` | `after − before`, and that as a percent of `before` (`null` when `before` is 0) |
| `<m>_per_day_before`, `<m>_per_day_after` | Each total divided by its side's length in days |
| `<m>_per_day_change`, `<m>_per_day_change_pct` | The same comparison on the per-day rates |

The sides are rarely the same length, so compare the `_per_day` columns: 6,500 clicks over 63.5 days
against 2,080 over 26.5 days is −68% in total but −23% per day. The table shows the clicks columns and
the percent changes; `--json` and `--csv` carry every column, and `--fields` picks any of them.
A value that earned an amount that is not 0 in another currency than the account's on either side has `null`
revenue changes and, under `--json`, `other_currencies_before` and `other_currencies_after`: its revenue
leaves them out.

- **Window**: `--days N` (the last N×24 hours, ending now), or `--time-from <unix>` with an optional
  `--time-to <unix>` (default now); with none of them, `--days 90`. Every `--period` is refused: each
  starts at a midnight in the account's timezone (`last7` is today and the 7 whole days before it, as
  the report pages count Last 7 Days), which the CLI cannot see, and `alltime` has no start. For the
  window `--period last7` reads, pass that midnight as `--time-from <unix>`. `--time-to` alone is
  refused too.
- **Order**: by the absolute change in clicks, largest first. `--sort clicks|conversions|revenue` ranks
  by another metric's change, `--sort clicks_per_day` (or `conversions_per_day`, `revenue_per_day`) by
  the change in its per-day rate; `--sort-dir ASC` reverses; `--limit`/`--offset` apply to the ranked rows.
- **Summary**: both sides' exact bounds, lengths and totals go to stderr, and under `--json` to `meta`
  (`split_at`, `window.{source,time_from,time_to}`, `before`/`after` with `time_from`, `time_to`,
  `seconds`, `days`, `rows` and the totals and per-day rates, `sort`, `rows`, `returned`).
- **Recent days**: a sale is counted on its click's day, so a side that ends in the last 30 days may
  still be collecting sales, and its conversions and revenue read low until they arrive. Each side's
  `sales_still_coming` says so, and when the after side is one, `meta.note` and the stderr summary do
  too. Compare clicks there, or read each day's expected final count with `p202 report late-sales`.
- The split must fall inside the window with both sides non-empty; that, the window and the sort flags
  are checked before any request.

### Timeseries

Performance data over time intervals.

```bash
p202 report timeseries --period last30 --interval day
p202 report timeseries --interval hour --time-from 1700000000
```

| Flag            | Default | Description                   |
|-----------------|---------|-------------------------------|
| `-i, --interval` | day    | Interval: hour, day, week, month |

Invalid `--interval` values now return a validation error from the API (`422`) instead of silently defaulting.

Buckets come oldest first, at most 2000 per response. When the window holds more, the server cuts the newest ones and says so (`"truncated": true`, `"limit": 2000` in `--json` output), and the CLI prints a warning to stderr naming the last bucket returned, with a hint: narrow `--time-from`/`--time-to` (or use a shorter `--period`), or use a coarser `--interval` (`week` or `month`). A server from before the flag cuts at 2000 without saying so; 2000 buckets from one of those get the same warning, as "may be missing".

### Daypart

Performance aggregated by hour-of-day (`0`-`23`) across the selected date range.

```bash
p202 report daypart --period last30
p202 report daypart --sort roi --sort-dir DESC --country-id 223
```

| Flag            | Default      | Description |
|-----------------|--------------|-------------|
| `-s, --sort`    | hour_of_day  | Sort by: hour_of_day, total_clicks, total_click_throughs, total_leads, total_income, total_cost, total_net, epc, avg_cpc, conv_rate, roi, cpa |
| `--sort-dir`    | ASC          | Sort direction: ASC or DESC |

### Weekpart

Performance aggregated by day-of-week (`0` = Monday ... `6` = Sunday) across the selected date range.

```bash
p202 report weekpart --period last30
p202 report weekpart --sort roi --sort-dir DESC --country-id 223
```

| Flag            | Default      | Description |
|-----------------|--------------|-------------|
| `-s, --sort`    | day_of_week  | Sort by: day_of_week, total_clicks, total_click_throughs, total_leads, total_income, total_cost, total_net, epc, avg_cpc, conv_rate, roi, cpa |
| `--sort-dir`    | ASC          | Sort direction: ASC or DESC |

### Target bids from lifetime value

```bash
p202 report bids --aff-campaign-id 12 --period last30
p202 report bids --aff-campaign-id 12 --model subscription --order-value 49 --monthly-churn-pct 4 --gross-margin-pct 80
p202 campaign economics set 12 --gross-margin-pct 80 --keep-profit-pct 25 --platform "Google Search,5.5" --platform "Meta,1.2,70"
p202 campaign economics set 12 --clear gross-margin-pct
p202 campaign economics get 12 --json
```

`report bids` works out what a campaign's new customer is worth over a
horizon (a subscription's monthly price kept by churn, or an order and its
repeats) after margin, payment fees, refunds and a cost per customer, and the
CPC, cost per customer and CPM per ad platform that keep `--keep-profit-pct`
of it (30% by default; the "most" figures keep none). Each figure is measured
from the campaign's clicks, leads and customers in the window, or defaulted,
and the table's notes and `--json`'s `inputs` say which. A measured rate is
read with care: the conversion rate is weighed with the account's other
campaigns and taken at its 20th percentile, churn (the last 90 days'
cancellations per subscriber-month, past-due ones still at risk) at its 80th,
and with fewer than 10 sales no CPC is called under or over its target
(`too_few_sales`). The order value is the first sale per lead (under the
subscription model the price, or the average payment), with refunds taken off
once; later revenue is discounted at 10% a year, repeat orders halve every 12
months, and a refunded customer buys nothing after. No ad platform's CTR is assumed: the CPM rows
are for the platforms saved with `--platform`. The figure flags
override one for this answer only; `campaign economics set` saves them for
the campaign, and Analyze › Target Bids edits the same record. With no order
value or no leads to measure, the command fails as a validation error whose
hint names the flags to give.

These commands take one campaign ID on one install. Select the install with
`--profile` when you have multiple profiles.

### Break-even, losers and winners

```bash
p202 report breakeven --aff-campaign-id 12 --breakdown keyword --period last30
p202 report losers --payout 160 --breakdown ppc_account --period last30
p202 report winners --aff-campaign-id 12 --breakdown country
```

Each prices the breakdown's rows against a break-even CPC: `--max-cpc`, or a payout × the row's conversions per
click. The payout is `--payout` (losers and winners) or the payout of the campaign `--aff-campaign-id` names, read
with `GET /campaigns/{id}` unless `--max-cpc` or `--payout` is given. A payout that cannot be read (a 5xx, a key or
role the server refuses, no such campaign, an unreachable server, an answer with no `aff_campaign_payout`) fails the
command with that error's category, exit code and hint before any row is read; it is never read as 0, which would
price every click at nothing. A campaign whose payout is 0 is priced at 0. Rows that JSON cannot carry (a figure the
server sent too large to compute with) fail the command with exit 4 and a hint, and nothing is printed.

## Forecasting

`p202 forecast` projects any tracked metric forward from its history, entirely on the client, with calibrated prediction bands. Full guide with worked examples: [documentation/cli/11-forecasting.md](../documentation/cli/11-forecasting.md).

```bash
p202 forecast --metric revenue --horizon 7
p202 forecast --metric clicks --interval hour --horizon 24
p202 forecast --all-metrics --horizon 14 --json
p202 forecast --metric profit --seasonal --events
```

| Flag | Default | Meaning |
|------|---------|---------|
| `--metric`, `-m` | required unless `--all-metrics` | clicks, leads/conversions, revenue/income, cost, profit/net, epc, avg_cpc, conv_rate, roi, cpa |
| `--all-metrics` | off | Clicks, leads, income, cost, net together, kept consistent (`net = income − cost`, `leads = clicks × click_conv_rate ÷ 100`; `click_conv_rate` is leads ÷ clicks × 100, as in `report breakeven`, not the reports' `conv_rate`, leads ÷ click-throughs, which `--metric conv_rate` forecasts) |
| `--horizon`, `-n` | 7 | Periods to forecast (max 365) |
| `--interval`, `-i` | day | hour, day, week, month |
| `--history` | last90 (last30 hourly) | Training window |
| `--method` | auto | auto/ensemble, linear, sma, wma, holtwinters |
| `--confidence` | 0.95 | Band selection: <0.65 → p25–p75 (50%), <0.85 → p10–p90 (80%), else p05–p95 (90%) |
| `--seasonal` | off | Weekday profile learned from the fetched history (plus hour-of-day for hourly), applied only when the data repeats at that lag |
| `--seasonal-monthly` | off | Day-of-month profile (day interval, non-negative metrics) |
| `--events`, `--event-tag` | off | Fold in stored forecast events (day interval) |
| `--no-level-shift` | off | Do not fit only the newest regime after a detected level shift |
| `--no-anomaly-mask`, `--anomaly-sigma`, `--anomaly-cycles` | off / 5 / 4 | Transient (outage/spike) masking controls |

Each row carries the point forecast, `lower_bound`/`upper_bound`, and quantile columns; the meta reports the method and ensemble `weights`, `bounds`/`bounds_source`, rolling `mae`/`rmse`, `data_points_used`, `anomalies_masked`, `level_shift_at`, `composition`, and `seasonal_applied`. In `--json`, `--csv` and `--ndjson` predictions, bounds, quantiles, `mae` and `rmse` carry 5 decimals, the precision money is stored at (a $0.004 CPC forecast is 0.00422, not 0); only the table rounds for display, as it does for every report. Forecasts are read-only and deterministic for the same history.

## Rotators

### List/get/create/update/delete rotators

```bash
p202 rotator list
p202 rotator list --all
p202 rotator get 5
p202 rotator stats 5 --period last30          # totals, each rule, and the default
p202 rotator create --name "Geo Split"
p202 rotator update 5 --name "Geo Split v2" --default-url "https://fallback.example.com"
p202 rotator delete 5
p202 rotator delete --ids 5,6 --force
```

| Flag                 | Required (create) | Description             |
|----------------------|-------------------|-------------------------|
| `--name`             | Yes               | Rotator name            |
| `--default-url`      | No                | Default destination: an http(s) URL |
| `--default-campaign` | No                | Default destination: one of your campaign ids |
| `--default-lp`       | No                | Default destination: one of your landing page ids |

The default is one destination: give at most one of the three. On `update`,
giving one replaces the default whatever its kind (a campaign default becomes a
URL default), as the Redirectors page does.

### Rotator stats

`p202 rotator stats <id>` is the Overview's Rotator Breakdown for one rotator
(`GET /rotators/{id}/stats`): `totals`, one row per rule (`rule_id`,
`rule_name`, `status`, `deleted`) and `default` (the clicks no rule matched),
each with every report metric. It takes the report window and filters
(`--period`, `--show real`, `--keyword`, …). The rules and the default add up
to the totals; a rule deleted since, with clicks in the window, is listed with
`deleted: true`. A click counts for the rule that matched it — the Overview
page counted by the chosen redirect's id, so its per-rule rows can differ.
Needs read scope on rotators and reports. `--breakdown rotator_rule` gives
every rule of every rotator in one breakdown, without the defaults.

### Set the whole rule set

```bash
p202 rotator get 5 --json | jq '.data.rules' > rules.json   # edit rules.json
p202 rotator set-rules 5 --file rules.json --dry-run          # what would change; writes nothing
p202 rotator set-rules 5 --file rules.json
p202 rotator set-rules 5 --rules '[{"rule_name":"Mobile","criteria":[{"type":"device","value":"mobile"}],"redirects":[{"redirect_campaign":12}]}]'
```

`set-rules` is Setup › Redirector's save as one command (`PUT
/rotators/{id}/rules`): the set is every rule the redirector is to have, in the
order the redirects try them (the first active rule whose criteria all match
sends the visitor), and it is written in one transaction or not at all. A rule
sent with its `id` keeps it (its clicks stay its own), and so do criteria and
destinations sent with theirs; a rule without an `id` is added; a rule left out
is removed (the role needs `remove_rotator_rule`). A rule needs a `rule_name`,
at least one criterion (`ALL` matches everyone) and at least one destination,
and a rule with more than one destination a `weight` on each, at least one
above 0: the redirects split its visitors by weight whatever its `splittest`
says (`splittest` 1 shows the rule as a split test on Setup › Redirectors). A
kept rule sent without `splittest` or `status` keeps its own. An empty set
(`--rules '[]'`) removes every rule, so every visitor goes to the default. An
object may carry the redirector's own fields beside `"rules"` (`name`,
`default_url`, `default_campaign`, `default_lp`, as `rotator get --json` shows
them under `data`): they are written with the set, in the same transaction.
Both need a server from 1.9.81 (`features.rotator_with_rules`); an older one
refuses an empty set, and the hint says how to remove the rules there.

| Flag        | Description |
|-------------|-------------|
| `--rules`   | The set as JSON: an array of rules (as `rotator get --json` shows them under `data.rules`), or `{"rules": [...]}` |
| `--file`, `-F` | Read the set from a file (`-` for stdin) |
| `--dry-run` | Answer the set as it would be stored and each rule's change (`add`, `update` with what changed, `keep`, `remove`), writing nothing |

Everything is checked before anything is written, and every problem is named
by its place (`rules.1.redirects.0.redirect_campaign`). Under `--staged` the
set becomes a proposal; `--dry-run` is a read and is never staged.

### Create a rule

```bash
p202 rotator rule-create 5 \
  --rule-name "US Traffic" \
  --criteria-json '[{"type":"country","statement":"is","value":"United States(US)"}]' \
  --redirects-json '[{"redirect_url":"https://us.example.com","weight":"100","name":"US Offer"}]'
```

| Flag               | Required | Description                |
|--------------------|----------|----------------------------|
| `--rule-name`      | Yes      | Rule name                  |
| `--splittest`      | No       | Enable split test (0 or 1) |
| `--status`         | No       | 1 active (default), 0 created paused |
| `--criteria-json`  | Yes, or `--country` | Criteria as JSON array: `type` country, region, eu, city, isp, fraud, ip, iprange, browser, platform, device, visitor, c1-c4, t202kw, referer or utm_source/medium/campaign/term/content; `statement` is or is_not; `value` comma-separated, countries as `United States(US)`, `ip` as single IPv4/IPv6 addresses (`iprange` for ranges), `ALL` for every visitor |
| `--country`        | Yes, or `--criteria-json` | An ISO country code (`US`): a country `is` criterion |
| `--redirects-json` | Yes, or `--redirect-campaign` | Redirects as JSON array: each with exactly one of `redirect_url`, `redirect_campaign`, `redirect_lp`, plus `weight` (0-100) and `name` |
| `--redirect-campaign` | Yes, or `--redirects-json` | A campaign id: one redirect to it at full weight |

Both JSON fields are checked for syntax before sending, and the server checks
the rest before writing anything: an unknown criterion type, a country written
as a bare code (`US` never matches), a device in capitals (the redirects compare
it in lower case), a redirect with no destination or two, or a campaign or
landing page that is not yours is refused naming the entry. A value list is
stored as the Redirector page stores it: each value trimmed, the empty ones
dropped. A rule created here is tried after the redirector's others; to put it
anywhere else, use `set-rules`.

A rule needs a criterion and a destination, as on the Redirectors page and in
`set-rules`, and the server refuses it in the same words. The redirects read a
rule with no criterion as every visitor, so a rule created without
`--criteria-json` took all of the redirector's traffic before 1.9.79; the
command now refuses one, and an empty list, before any request. To send every
visitor to the rule, say so: `--criteria-json
'[{"type":"country","statement":"is","value":"ALL"}]'`.

### Delete a rule

```bash
p202 rotator rule-delete 5 12        # rotator_id rule_id
p202 rotator rule-delete 5 12 --force
p202 rotator rule-delete 5 --ids 12,13 --force
```

### Update a rule

```bash
p202 rotator rule-update 5 12 --rule-name "US Traffic v2"
p202 rotator rule-update 5 12 --status 0
p202 rotator rule-update 5 12 \
  --criteria-json '[{"type":"country","statement":"is","value":"United States(US)"}]' \
  --redirects-json '[{"redirect_campaign":"4","weight":"100","name":"US Offer"}]'
```

| Flag               | Description                |
|--------------------|----------------------------|
| `--rule-name`      | Rule name                  |
| `--splittest`      | Enable split test (0 or 1) |
| `--status`         | Rule status (0 or 1)       |
| `--criteria-json`  | Criteria as JSON array     |
| `--redirects-json` | Redirects as JSON array    |

What the command does not send, the rule keeps. The rule it would leave is
checked as `set-rules` checks one: a rule left with two redirects needs a
weight on each, whatever `--splittest` says, and an empty `--criteria-json` or
`--redirects-json` list is refused before any request. A rule stored with no criterion by an older
`rule-create` matches every visitor; any update that would leave it with none,
a rename included, is refused until it has one (the value `ALL` keeps it on
every visitor), or it is deleted.

`--redirects-json` (and `--criteria-json`) is the rule's whole list, written as
`set-rules` writes a rule it keeps: an entry sent with its `id`, as
`p202 rotator get <rotator_id> --json` shows it, keeps the id its clicks and
reports name; one left out is removed; one without an `id` is added. To change
one redirect's URL, send every redirect with its id and the new URL on that one.

## Attribution

Multi-touch attribution spreads each conversion's value over the visitor's
journey — their clicks, linked by first-party identity signals (the
tracking-domain cookie, the landing-page id, a signed customer id), across
campaigns — under every active model. A worker (`202-cronjobs/attribution-worker.php`,
also run by the minutely cron) computes credits from the conversion outbox.

### Models

```bash
p202 attribution model list
p202 attribution model create --model-name "Decay 24h" --model-type time_decay \
  --weighting-config '{"half_life_hours": 24}' --lookback-days 60
p202 attribution model update 3 --default
p202 attribution model update 3 --status inactive
p202 attribution model delete 3
```

| Flag                 | Required (create) | Description |
|----------------------|-------------------|-------------|
| `--model-name`       | Yes | Model name (unique per account) |
| `--model-type`       | Yes | last_touch, first_touch, linear, time_decay, position_based |
| `--weighting-config` | No  | JSON object: time_decay `{"half_life_hours":48}`; position_based `{"first_weight":0.4,"last_weight":0.4}`; the others take none |
| `--lookback-days`    | No  | 1–365, default 30: how far before a conversion a click can earn credit |
| `--status`           | No  | active or inactive |
| `--default`          | No  | Make it the account default (every account has exactly one; the default cannot be deleted or deactivated) |

### Reports

```bash
p202 attribution breakdown --group-by campaign
p202 attribution breakdown --group-by traffic_source --model 3 --compare-model 4 --period last7
p202 attribution breakdown --group-by campaign --model last_touch --compare-model first_touch --sort compare_attributed_revenue
p202 attribution breakdown --group-by c1 --ppc-network-id 3        # one traffic source's clicks only
p202 attribution journeys --period last30
p202 attribution journeys list --touched-by ppc_account:7 --limit 5   # the last five sales a source was part of
p202 attribution journey 1234
p202 attribution queue
p202 attribution retry
```

`queue` lists what is waiting and what is failing, each failing conversion,
visitor merge and model change with its `last_error`. `retry` makes the
account's failed ones due at once and runs the attribution worker once: it
answers `made_due` (how many of each), `worker` (`ran`, `busy` when another
run held the lock and takes them next, `failed` when the run itself failed
and the cron job's next run takes them, `idle` when nothing was waiting on a
failure, `waiting` when it was asked less than 30 seconds ago, with
`retry_after_seconds`) and `queue`, the backlog after.

| Flag              | Default  | Description |
|-------------------|----------|-------------|
| `--group-by`      | campaign | campaign, traffic_source, landing_page, keyword, c1–c4, country, device, day |
| `--model`         | effective | A model id, or a type such as `first_touch` for its first active model; without it each conversion uses its campaign's override, else the account default |
| `--compare-model` |          | A second model, side by side: an id or a type |
| `--ppc-network-id`, `--ppc-account-id` | | Only this traffic source's, or traffic source account's, clicks (`--traffic-source` and `--traffic-source-account` mean the same) |
| `--keys`          |          | Only these rows, by `key` |
| `--sort`, `--sort-dir` | attributed revenue | Orders the rows before `--limit`. The CLI sorts the 1,000 rows with the most attributed revenue and says so when there are more |
| `--period`        | last 30 days | today, yesterday, last7, last14, last30, last90, thismonth, lastmonth, thisyear, lastyear, alltime |
| `--time-from/--time-to` |    | A date, unix seconds or a time with its offset (exclusive with `--period`) |
| `--limit`, `--offset` | 100, 0 | Rows, 1–1000, and where they start |

Each row has attributed conversions (Σ credit), attributed revenue, the
dimension's own clicks and cost, ROI, and assisted conversions.

### Exports

```bash
p202 attribution export create --group-by campaign --model 3 --period last30
p202 attribution export create --group-by day --run-at 1790000000 \
  --webhook-url https://hooks.example.com/p202
p202 attribution export list --status failed
p202 attribution export download 7 --output export.csv
p202 attribution export retry 7
p202 attribution export delete 7
```

An export writes every group of a breakdown to a CSV (the minutely cron runs
it), downloadable, and optionally POSTs it to an https webhook signed the
Standard Webhooks way (`webhook-id`, `webhook-timestamp`, `webhook-signature`;
through 1.9.82 also `X-P202-Signature: sha256=<hex>` over `<X-P202-Timestamp>.<body>`).
The create response carries `webhook_secret` once. Webhooks go only to public
addresses (every resolved address is checked, the connection is pinned to it,
redirects are not followed); a refused URL is a validation error naming the
address. A webhook that does not take the file is sent the same file again for
about three days (`webhook_delivery` in `export get`), and `export retry` sends it
once more after that.

| Flag | Default | Description |
|------|---------|-------------|
| `--group-by` | campaign | A breakdown dimension |
| `--model`, `--compare-model` | the default model | Model ids |
| `--period`, `--time-from/--time-to` | last 30 days | As for `breakdown` |
| `--run-at` | now | Unix seconds |
| `--webhook-url`, `--webhook-secret` | none, generated | https only |
| `--output` / `-O` (download) | stdout | Write the CSV to a file |

## Customer lifetime value (LTV)

Reads:

```bash
p202 ltv summary --period last30
p202 ltv customers --search acme --segment repeat          # repeat | subscribers | at_risk
p202 ltv customers --cf plan=pro --cf score.min=50 --all   # custom-field filters; every page
p202 ltv customers 42                                      # one customer in full
p202 ltv breakdown --by product --cf plan=pro
p202 ltv predict --by campaign
p202 ltv cohorts --months 12
p202 ltv products --limit 100
```

`--cf key=value` matches a custom field; `--cf key.min=N` and `--cf
key.max=N` bound a number or date field (at most 3 filters, on summary,
customers, breakdown and predict). `p202 ltv fields list` shows the keys.

Customer records. A record flag (`--first-name`, `--last-name`, `--email`,
`--phone`, `--company`, `--address-line1`, `--address-line2`, `--city`,
`--region`, `--postal-code`, `--country`) given `""` clears that field; one
not given is left as it is. `--field key=value` sets a custom field (`key=`
clears it), `--alias type=value` adds an identifier.

```bash
p202 ltv customer upsert --customer-ref CUST-77 --email ada@example.com --field plan=pro
p202 ltv customer update 42 --phone "" --city London
p202 ltv customer merge 42 --from 57 --force          # 57's history moves to 42; not reversible
p202 ltv customer erase 42 --dry-run                  # what goes, what stays
p202 ltv customer erase 42 --force
p202 ltv customer alias add 42 --type esp_id --value 48213
p202 ltv customer alias remove 42 7 --force
```

`erase` is a GDPR-style erasure, not a delete: name, email, phone, company,
address, aliases, custom-field values and personalization tokens are removed
and the record is anonymized, while its revenue events and subscriptions stay
(LTV totals do not change).

Companies:

```bash
p202 ltv company create --name "Acme Corp" --domain acme.com   # 409 when the name or domain is taken
p202 ltv company update 3 --domain ""                          # clear the auto-attach domain
p202 ltv company merge 3 --from 9 --force
p202 ltv company delete 9 --dry-run                            # `refused` says why it would not delete
```

Data from other systems (each names its customer with `--customer-id` or
`--customer-ref`):

```bash
p202 ltv revenue record --customer-ref CUST-77 --amount 49.00 --idempotency-key ORD-1001 \
    --item '{"sku":"PRO-1","quantity":1,"unit_price":49}'
p202 ltv revenue record --customer-id 42 --amount 10 --event-type refund
p202 ltv engagement-event record --customer-ref CUST-77 --event demo_requested
p202 ltv subscription upsert --external-sub-id sub_123 --customer-ref CUST-77 --amount 29 --interval month
p202 ltv subscription event sub_123 --type renewal --transaction-id ch_889
p202 ltv product upsert --sku PRO-1 --name "Pro plan" --price 49
p202 ltv next-offer impression 42 --campaign-id 7
```

Catalog products by id (`p202 ltv products` lists the ids):

```bash
p202 ltv product update 12 --name "Pro plan (annual)" --price 490
p202 ltv product update 12 --sku ""          # clear the sku ("" clears --price too)
p202 ltv product delete 12 --dry-run          # `refused` says why while order line items name it
p202 ltv product delete 12 --force
```

Settings:

```bash
p202 ltv fields create --key plan --type select --option free --option pro
p202 ltv fields update 3 --label "Plan tier" --required
p202 ltv fields delete 3 --dry-run                     # and how many customers' values go with it
p202 ltv webhooks create --url https://hooks.example.com/p202 --events revenue.recorded,subscription.changed
p202 ltv webhooks deliveries 4 --status failed   # status, attempts, next retry, last response or error
p202 ltv webhooks rotate-secret 4 --overlap-hours 48   # a new secret, shown once; the old one signs for 48 more hours
p202 ltv webhooks delete 4 --force
p202 ltv integrations create --provider klaviyo --config '{"list_id":"XyZ"}'
p202 ltv integrations delete 2 --force
```

`webhooks create` and `webhooks rotate-secret` print the signing secret once;
it cannot be read back.
Every LTV write refuses the global `--staged` flag before sending anything
(the server stages none of them); every LTV delete takes `--dry-run`,
`--force` and `--ids`.

## Users

### List and manage users

```bash
p202 user list
p202 user get 1
p202 user create --user-name admin2 --user-email admin2@example.com
p202 user update 1 --user-fname "Jane" --user-lname "Doe"
p202 user delete 2
```

When creating a user without `--user-pass`, the CLI asks for the password without echo (twice, so a typo is caught), or reads it as one line of stdin when piped. To change a password on update, use `--set-password` (the same prompt or pipe); changing your **own** password also needs `--current-password`, read first. A new password ends every browser the user is signed in on, those kept signed in ("Keep me signed in") included: their sessions end at their next request and their remember-me keys are deleted with it. A `--user-pass` value works on both but stays in shell history.

| Flag              | Required (create) | Description         |
|-------------------|-------------------|---------------------|
| `--user-name`     | Yes               | Username            |
| `--user-email`    | Yes               | Email address       |
| `--user-pass`     | Yes (prompted or piped) | Password, 8-72 characters |
| `--user-fname`    | No                | First name          |
| `--user-lname`    | No                | Last name           |
| `--user-timezone` | No                | Timezone (default: UTC) |
| `--user-active`   | No                | 1 = active, 0 = inactive (cannot sign in; signed out of every browser at its next request; its remember-me keys deleted; API keys answer 401) |

### Roles

```bash
p202 user role list                    # List all available roles
p202 user role assign 2 --role-id 1   # Assign role to user
p202 user role remove 2 3             # Remove role 3 from user 2
```

### API keys

```bash
p202 user apikey list 1               # List keys for user 1
p202 user apikey create 1             # Generate new key (shown once)
p202 user apikey create 1 --name "Nightly store sync"   # Named for what will use it
p202 user apikey delete 1 <key>       # Delete a specific key
p202 user apikey rotate 1 <old-key>   # New key, same scope and label; the old one works 24 hours more
p202 user apikey rotate 1 <old-key> --update-config
p202 user apikey delete 1 <old-key>   # End the old key now
```

The full API key is displayed only once at creation time. Store it securely.

`rotate` prints the replacement key (`--quiet` prints it alone); `--update-config` also saves it to the CLI's profile when that holds the old key. If a step after the replacement fails, such as saving the config, the new key is still printed, with `config_updated: false` and `error`, and the command exits 5.

### Identity linking key

```bash
p202 user identity-key get 1          # the key your server signs customer ids with
p202 user identity-key sign 1 --cust user-42   # the cust_sig your server should make for one id
p202 user identity-key rotate 1       # asks first; --force skips the prompt
```

A `cust` on a tracking link, pixel or postback joins a person's journeys across
browsers and devices only when it carries `cust_sig`, computed on your own server:

```
cust_sig = hex(HMAC-SHA256(linking_key, "<cust_type>:<cust>"))
```

The key is hex: decode it to its 32 bytes and sign with those, not with the text.
`cust_type` defaults to `custom`; `email_md5` and `email_sha256` digests are signed
in lower case. `sign` prints the signature `tests/fixtures/app-sdk-contract/customer-id.json`'s vector
is held to, so your own code can be checked against it. Rotating the key stops every signature made with the old one from
linking; clicks already linked stay linked.

### Preferences

```bash
p202 user prefs get 1
p202 user prefs update 1 \
  --user-tracking-domain "trk.example.com" \
  --user-account-currency "USD"
```

Every preference the settings pages set has a flag; `p202 user prefs update --help`
lists each with the values it takes, and a value outside them is refused before any
request. A free-text flag given `""` clears it.

| Flag | Values |
|------|--------|
| `--user-tracking-domain` | host, e.g. `trk.example.com`; `""` uses the install's own domain |
| `--user-daily-email` | `never`, `00`-`23`; no effect since 1.9.79, when Tracking202 switched the hosted daily email report off. Still accepted and stored, so existing scripts run |
| `--user-account-currency` | 3-letter code; re-prices every campaign's payout into it |
| `--user-keyword-searched-or-bidded`, `--user-pref-referer-data`, `--user-pref-dynamic-bid`, `--user-pref-privacy`, `--user-pref-cloak-referer`, `--user-pref-ad-settings` | Personal settings' choices |
| `--user-pref-same-ip-fallback` | `1`: a pixel that names no click credits your latest click from the visitor's IP address, on the pixel's campaign when it names one (a guess, `same_ip`); `0`: none. New accounts start at `0` |
| `--user-pref-click-id-params` | The postback parameters your networks send an ad click id back in, comma-separated (`aff_sub3`): read when a global postback's SubID is empty or unfilled, and matched among your clicks (`ad_click_id`). `""` for none |
| `--user-pref-time-predefined`, `--user-pref-limit`, `--user-cpc-or-cpv`, `--chart-time-range` | report and chart defaults |
| `--cb-key`, `--digistore24-passphrase`, `--ipqs-api-key`, `--jvzoo-ipn-secret-key`, `--paykickstart-ipn-secret-keys`, `--shopify-webhook-secret`, `--user-slack-incoming-webhook`, `--stripe-webhook-secrets`, `--user-telegram-bot`, `--zaxaa-api-signature` | Integrations: each one's secret (a value here stays in shell history) |
| `--user-ltv-customer-cparam`, `--user-ltv-personalization-fields`, `--user-ltv-score-weights`, `--user-ltv-rec-fatigue` | LTV › Settings |

`--paykickstart-ipn-secret-keys` takes one key for each PayKickstart campaign,
separated by commas. The list replaces every stored key, so send them all;
`system integrations` shows how many are stored.

An integration secret is never read back: `prefs get` (and the answer `prefs update`
prints) shows each one as `cb_key: (stored)` or `(not stored)`, and as
`{"stored": true}` under `--json`.

## Export and import

```bash
p202 export campaigns --output /tmp/campaigns.json
p202 export all --output /tmp/full-export.json

p202 import campaigns /tmp/campaigns.json --dry-run
p202 import campaigns /tmp/campaigns.json --skip-errors
```

`export` supports: `campaigns`, `aff-networks`, `ppc-networks`, `ppc-accounts`, `rotators`, `trackers`, `landing-pages`, `text-ads`, `all`.

`import` currently supports one entity at a time and strips immutable fields before create requests.
It sends linked ids (`aff_network_id`, `aff_campaign_id`, …) as they are in the file, and the server
takes only ids of the importing account's own live records, so a file exported from another
account or server is refused row by row with the field named. To copy between servers use
`p202 sync`, which maps each linked id to the target's. Without `--skip-errors` the first
refused record stops the import with that record's number, how many were imported before it,
and the API error's category, exit code and hint (a bad key exits 2; a 5xx, 4; a 429, 7). When
records were imported before it, the hint names the records to send next (a file of the stopped
one to the last, and any `--skip-errors` refused before it, each named with its error), since the
whole file again would create the first ones twice; a record whose create failed with a 5xx or on
the connection may exist already, so the hint says to check `p202 <entity> list` first. Every item
of the file must be an object: one that is not is refused before anything is sent, naming it. With
`--skip-errors` the rest are sent, the summary lists each refusal under `errors`, and the command
exits 5 when any record failed; a 401, 403 or 429 still stops it, since every later record would
fail the same way.

## Multi-server workflows

### Diff

```bash
p202 diff campaigns --from prod --to staging --json
p202 diff all --from prod --to staging --json
```

`diff` reports per-entity `only_in_source`, `only_in_target`, `changed`, and `identical_count`.
When server capabilities expose `sync_plan`, the CLI uses `POST /api/v3/sync/plan` automatically and falls back to client-side diff when unavailable.
The plan is computed by the `--from` profile's install, which calls both profiles' URLs. A profile URL it refuses on its field (`source.url` or `target.url`) is the same validation error (exit 1, same hint) as for `p202 sync` below, and the CLI does not then diff from this machine; any other failure of the plan request (a server without the route, an entity it does not know) still falls back to the client-side diff.

### Sync and re-sync

```bash
p202 sync all --from prod --to staging --dry-run --json
p202 sync campaigns --from prod --to staging --json
p202 sync campaigns --from prod --to staging --force-update --json

p202 sync status --from prod --to staging --json
p202 sync history --from prod --to staging --json
p202 re-sync --from prod --to staging --json
p202 re-sync --from prod --to staging --force-update --json
```

| Flag | Description |
|------|-------------|
| `--dry-run` | Compute actions without writes |
| `--skip-errors` | Continue on record-level errors; exits 5 when any record failed (a 401, 403 or 429 still stops the sync) |
| `--force-update` | Update mismatched target records instead of skipping |

Sync state is stored in `~/.p202/sync/<source>-<target>.json`.
When server capabilities expose `async_jobs`, the CLI routes sync execution through server endpoints (`/sync/jobs`, `/sync/re-sync`, `/sync/status`, `/sync/history`) and falls back to local client-side sync when unavailable.
Server-side jobs are queue-driven; run the worker endpoint or cron worker (`202-cronjobs/sync-worker.php`) in environments where asynchronous processing is enabled.
`p202 sync` starts the worker itself while it waits for the job. When every request to start it fails and the job is still queued, the command fails with that request's error and exit code and names the job, which stays queued until the worker next runs; when the server is already running the job, it is a warning and the command prints the job as it stands.
A server-side sync is run by the `--from` profile's install, which calls both profiles' URLs: only public `https://` addresses, with no redirect followed. A profile URL it refuses (`localhost`, a private or loopback address, plain `http://` to the internet, a link-local or metadata address) is a validation error (exit 1) whose hint names the profile to repoint with `p202 --profile <name> config set-url https://…`; the CLI does not then run the sync itself. Two installs on one machine or one private network sync once that install's `202-config.php` admits the other's address with `P202_WEBHOOK_ALLOW_NETWORKS` (write it as `http://127.0.0.1:8001`, not `localhost`), which also allows `http://` there. A job stopped by a refusal, a host that does not resolve, or one of the sync's caps (8 MiB of one answer, 200 pages of 500 records of one list, 900 seconds in all) carries `error_code` (see [the Sync API](../documentation/api/16-sync.md)) and exits 5 with that reason's next step.
Server-side rotator rule re-sync after updates can be controlled with the server environment variable `SYNC_ROTATOR_RULE_RESYNC_ENABLED=0|1` (enabled by default).
A server-side sync writes a redirector's rules on the target as one set (`PUT /rotators/{id}/rules`), which the target takes whole or refuses with nothing written; the refusal names the source rule. The set carries the target's own ids for what it keeps (a rule by its name, else by the same criteria and destinations, so a renamed rule keeps its id; a destination by its URL, campaign or landing page; a criterion by its type and statement), so the target's clicks keep their rule and destination; a source rule paired with no target rule is added, and a target rule left unpaired is removed. A target that advertises `features.rotator_with_rules` (1.9.81 and later) takes the redirector's own fields and its rules in one write, `PUT /rotators/{id}/rules` with both, and a new redirector with its rules in one `POST /rotators`: a refused rule leaves the target's redirector as it was, or creates none, and a source redirector with no rules clears the target's with an empty set. An older target is written in two steps, the redirector and then its rules, and a failure in the second is reported as `update (applied; its rules then failed)`. A target from before 1.9.79, which has no such route, has its rules replaced one at a time.

### Server-side sync capabilities not yet exposed in CLI

The backend API supports additional sync features that are not yet available as CLI flags:

| Feature | API parameter | Description |
|---------|---------------|-------------|
| Prune | `prune=true` | Delete records in target that don't exist in source |
| Prune preview | `prune_preview=true` | Preview what prune would delete without acting |
| Collision mode | `collision_mode=warn\|manual` | Control behavior on natural-key collisions |
| Max attempts | `max_attempts=1-10` | Max retry attempts per job (default: 3) |
| Idempotency | `Idempotency-Key` header | Prevent duplicate job creation on retries |

The backend also provides endpoints for direct job management (`/sync/jobs/{id}`, `/sync/jobs/{id}/cancel`, `/sync/jobs/{id}/events`) and audit logging (`/audit/sync-jobs`). These are accessible via direct API calls but have no CLI commands yet.

### Exec across profiles

```bash
p202 exec --all-profiles -- campaign list --limit 5
p202 exec --profiles prod,staging -- report summary --period today
p202 exec --group env:prod -- dashboard --period last7
p202 exec --profiles prod,staging --concurrency 2 -- campaign list --limit 5
p202 --json exec --profiles prod,staging -- campaign list
```

`exec` table mode prints `=== profile ===` sections. JSON mode returns per-profile exit codes/output. The command exits non-zero if any profile run fails.
Use `--concurrency <n>` to limit parallel profile executions (default: `5`, minimum: `1`).

## System

```bash
p202 system health       # Health check (unauthenticated) and TLS certificate check
p202 system health --cert-warn-days 30
p202 system version      # Prosper202 + PHP + MySQL versions
p202 system db-stats     # Database table sizes
p202 system diagnostics > prosper202-diagnostics.json   # what support asks about this install, for a ticket; no keys, no visitor data
p202 system partitions   # Large tables that are not partitioned here (MySQL 8 installs from before 1.9.82)
p202 system partitions --sql > partitions.sql   # the SQL that partitions them; its first lines say what it costs
p202 system cron         # Is cron ticking? Rows and last run per job type
p202 system cron --raw   # Every 202_cronjobs row, as the server returns them
p202 system errors       # Recent system errors
p202 system errors --limit 5
p202 system dataengine   # Data engine job status
p202 system metrics      # Sync counters, job queue and active alerts
```

| Command              | Auth required |
|----------------------|---------------|
| `p202 system health` | No            |
| `p202 system info`, `diagnostics`, `partitions`, `release-notes`, `login-log`, `retention …`, `isp-lookup …`, `licence …`, `autocron …`, `host-survey …`, `traffic-source-owners …` | Admin, and a role with `access_to_settings` |
| `p202 system integrations` | Admin, and a role with `access_to_api_integrations` |
| All others           | Admin         |

### Account › Settings

What the Administration page shows and changes for this install. A key whose
user is not an Admin or the Super user is refused with `Admin access
required.` (exit 2; the hint names the role and `p202 whoami`); an Admin whose
role lacks the page's permission is refused naming it.

```bash
p202 system release-notes           # what changed in the installed version
p202 system release-notes --since 1.9.76   # and in every version after that one

p202 system info                    # versions (and database_upgrade_needed), PHP limits, memcache,
                                    # clicks recorded, database size, cron last ran, DataEngine,
                                    # geoip_database (state, built_on, age_days) and geoip_refresh
                                    # (credentials stored or not, last_outcome, last_error)
p202 system login-log --limit 100   # sign-in attempts: user name, time, IP, status (default 50)
p202 system login-log --status not_completed  # right password, but a database failure stopped the
                                    # sign-in (the throttle counts failed attempts alone)
p202 system integrations --wide     # the notification URLs to paste into each provider;
                                    # secret_stored, never the secret
p202 system integrations --json     # also held_notifications: sales held because they state
                                    # another currency than the account counts in
p202 system integrations record-held shopify   # record the held ones now stated in the account's
                                    # currency (--help names the integrations); safe to run twice

p202 system retention show          # auto_delete_days, request_headers_days, and any scheduled one-off deletion
p202 system retention set --days 180          # asks when it keeps less than now; --force skips
p202 system retention set --request-headers-days 30   # days to keep clicks' request headers (1-36500; 60 unless changed)
p202 system retention delete-before --date 2026-01-01 --dry-run   # what would go, per table
p202 system retention delete-before --date 2026-01-01             # previews, then asks

p202 system host-survey show        # whether Tracking202 learns what this server runs, and the values
p202 system host-survey share       # say yes: shows the values and asks; --panel / --container fill in an unknown one
p202 system host-survey decline     # say no
p202 system isp-lookup show         # on/off, and whether the MaxMind ISP database is in place
p202 system isp-lookup enable       # refused while GeoIP2-ISP.mmdb / GeoIPISP.dat is missing
p202 system isp-lookup disable

p202 system licence show                          # licensed or not, until when, and what to do
p202 system licence renew                         # ask my.prosper202.com for the licence now
p202 system licence install --file licence.json   # for a server that cannot reach it; - reads stdin

p202 system autocron show           # on/off, and when a cron job or AutoCron last ran the cron
p202 system autocron enable         # left off when a cron job ran here in the last five minutes
p202 system autocron enable --no-own-cron-job   # that run was not your own cron job's: turn it on
p202 system autocron disable
```

The AutoCron switch asks the hosted AutoCron service first and saves the
setting here only once the service has taken the change. A refusal names which
of the two stopped it and what to do next; when the service switched and the
setting could not be saved, it says so, and running the command again puts the
two back in line.

Retention applies to every account's clicks on the install (the cron job
reads it from user 1's preferences). `delete-before` deletes nothing itself:
it schedules the cron job to delete, in batches, every click all of whose
visits were recorded before midnight that begins `--date` (the account's time
zone), from every click table; a click visited again on or after the day is
kept whole, conversions and setup data are kept, and it cannot be undone. It
always previews first (counts per table) and asks before scheduling;
`--force` skips the question, never the preview, and the write carries the
cutoff time the preview named, so it never schedules a different cutoff than
was shown. None of these writes can be staged: `--staged` is refused before any
request. "update available" is not here: the page asks a remote Prosper202
service for it.

`retention set --days N` makes the cron job delete every click recorded
before midnight that began the day N days ago (server time), from every
click table, in batches over its next runs; N whole days and today are kept.
`--request-headers-days N` does the same for each click's request headers
alone, in the hourly run; a click deleted sooner takes its headers with it.

### Traffic sources taken before 1.9.79

Before 1.9.79, renaming a traffic source on Setup › Traffic Sources also moved
it into the account of the user who saved the rename, and nothing checked whose
source it was: a user who could open Setup could take another user's source.
Its traffic source accounts stayed with their user, whose reports then lost the
source. 1.9.79 stops new takeovers; these find and move back the old ones.

```bash
p202 system traffic-source-owners show                  # each source other users' accounts name: who has it,
                                                        # whose accounts name it (accounts, clicks, conversions),
                                                        # repair_to, and why it is ambiguous
p202 system traffic-source-owners repair 12             # says what moves where, then asks; --force skips
p202 system traffic-source-owners repair 12 --to-user-id 3   # an ambiguous source, to a user you name
p202 system traffic-source-owners repair --all          # every source the report names a user for, one by one
p202 system traffic-source-owners split 9               # a copy of its own for each user whose accounts name it
```

A source with custom variables shows `not recorded` under `variables`, and a
note under the table says why: a click records only the variables of a source
in its own user's account, so clicks on the other users' accounts store no
value of them until the source is moved back or split (`variables_unrecorded`
and `variables_note` in `--json`).

Nothing is moved by itself, the upgrade included, because the same rows have
other origins: before 1.9.77 the API put a traffic source account under
whatever source it was sent, and an admin may have moved a source on purpose.
`show` marks a source `ambiguous` when its own user has accounts on it too
(`owner_has_accounts`), accounts of several users name it (`several_users`),
an account was saved after the source was, or in its second
(`saved_after_rename`, the shape the API made), a user has no record
(`no_such_user`), or a user is deleted (`deleted_user`); such a source moves
only with `--to-user-id`, naming one of the users whose accounts name it, and
`--all` leaves it. No source moves into a deleted user's account; a
switched-off user's is shown as such and still repaired. A repair changes only the source's user: the name stays as
the rename left it and a removed source stays removed. Its accounts' clicks are
queued for the cron job's report rollup, and the move is logged on the server.
Each request sends back the user the source was in and the user it was going
to as the report showed them, so a source that has changed since (another
admin's repair, an account added or moved) is refused and left as it is;
under `--all` it is listed as skipped with the reason `changed`, and a failure
of any other kind stops the run and names the sources already moved.
It needs a key whose user may act on both users, as Account › Users allows
(only user 1 moves a source into or out of user 1's account). A source taken
with no traffic source account under it leaves no sign and is not listed.
No move clears a source accounts of more than one user name
(`owner_has_accounts`, `several_users`): wherever it is, another user's accounts
still name it. `split` leaves it where it is and gives each user `show` lists
under `named_by` a copy of their own, with its name, its custom variables and
its removed mark; their accounts move onto the copy, a report filter of theirs
set to the source follows, and the accounts' clicks are queued for the report
rollup. It says what it copies and asks (`--force` skips), sends back the owner
and the users it showed (a source that changed since is refused), refuses a
source a deleted user's accounts name, and needs a key whose user may act on
the user the source is in and on each who gets a copy. To have the source end
up with another user, `repair --to-user-id` it there first, then split it.

From 1.9.80 the server's cron job makes that split by itself, once an hour,
for a source every other user's accounts were put on after it was last saved:
a copy is right for those whatever made the mismatch, and nothing is taken
from the source's user. `show` says so under `automatic` (`split within the
hour`, or `no:` and why: `may_be_theirs`, `same_name`, `no_such_user`,
`deleted_user`), and lists under its table every split of the last 30 days:
which source, who kept it, who got a copy for which accounts, when, and
whether the cron job or a user made it (`auto_split`, `auto_split_blocked_by`
and `splits` in `--json`). New clicks on the moved accounts record their
custom variable values again, within three minutes of the split, and the values
recorded earlier read under the copy in Analyze › Variables.
Account › Settings shows the same list to the same admins, as a notice whose
Review link opens a panel that moves or splits each source through the same
code and the same checks.

For an https base URL, `system health` checks the host's TLS certificate before it calls the API:
a verified handshake on its own connection, with no HTTP request. It adds `tls_status`,
`tls_detail`, `tls_not_after`, `tls_days_left` and `tls_issuer` to the health output.
`tls_status` is `ok`, `expiring` (expires within `--cert-warn-days`, default 21; 0 turns it off),
`expired`, `hostname_mismatch`, `unknown_authority`, `invalid` (any other certificate or handshake
failure) or `unreachable`; an `http://` base URL reports `not_used`.

Like `p202 rotator check`, it exits 5 (`partial_failure`) when `tls_status` is anything but `ok` or
`not_used`, with the health output still on stdout. An expired certificate is reported as one, with
the fix, even though the API call behind it then fails on the same certificate:

```
$ p202 system health
api_error:      network error (send_request): Get "https://tracker.example.com/api/v3/system/health": tls: failed to verify certificate: x509: certificate has expired or is not yet valid: …
status:         unknown
tls_days_left:  -3
tls_detail:     expired: tls: failed to verify certificate: x509: certificate has expired or is not yet valid: …
tls_issuer:     CN=R11,O=Let's Encrypt,C=US
tls_not_after:  2026-09-02T23:59:59Z
tls_status:     expired
Error [partial_failure]: the TLS certificate for tracker.example.com:443 expired on 2026-09-02 (3 day(s) ago): browsers refuse every https tracking link on this host
Hint: Renew the certificate on the server that answers for tracker.example.com (Let's Encrypt: `sudo certbot renew`, then reload nginx or Apache), and find out why auto-renewal stopped with `sudo certbot renew --dry-run`. Re-run `p202 system health` to confirm.
```

Run it from cron or an uptime monitor to hear about a certificate before it lapses. When only the
API call fails, the exit code is that error's (3 network, 4 server).

`system cron` summarizes `202_cronjobs` instead of printing every row (an install can hold
thousands): per job type, its row count and last run with its age, then the last execution
recorded in `202_cronjob_logs`. The column is `char(5)`: `hour` is the hourly tier and `secon` the
per-minute one, which records a row every minute by design (the daily prune keeps one day).

```
$ p202 system cron
type                  rows  last_run                 age
--------------------  ----  -----------------------  ---------
daily                 1     2026-10-03 12:00:00 UTC  in 11h42m
hour (hourly)         1     2026-10-03 00:00:00 UTC  17m49s
secon (every minute)  1     2026-10-03 00:17:01 UTC  48s
Last cron execution: 2026-10-03 00:17:49 UTC (0s ago); 3 row(s) in 202_cronjobs.
```

Development builds between 1.9.55 and 1.9.76 wrote the hourly type as `hourly` (1.9.55 wrote
`hour`), which the column stores as `hourl`: their already-ran check never found that row, so the
hourly tier ran, and added a row, every minute. Those rows are labelled `hourl (hourly, truncated)`,
and when they number more than 100 a note says so. Upgrading the server fixes it; the leftover rows
go with the next daily prune.

Rows record the slot a job ran for: the daily row is noon of its day, the hourly row the start of
its hour. When the last execution is older than 5 minutes (cron is not ticking) or none is
recorded, it exits 5 (`partial_failure`) with the summary still on stdout and a hint to check the
crontab line for `202-cronjobs/index.php`. `--json` returns the summary as one object (`status`,
`last_execution`, `types`, `warnings`, `notes`, …); `--raw` prints the server's rows as before, and
with `--json` adds them to that object as `jobs` and `recent_logs`.

## Output modes

### Table mode (default)

Human-readable tables. Lists show column headers with rows; single objects show key-value pairs.

```
$ p202 campaign list --limit 3
aff_campaign_id  aff_campaign_name  aff_campaign_url
1                Q1 Offer           https://example.com/q1
2                Summer Sale        https://example.com/summer
3                Retarget US        https://example.com/retarget
```

Pagination metadata is displayed below the table when present.

### JSON mode (`--json`)

Raw API response, pretty-printed with 2-space indentation. Suitable for piping into `jq` or other tools.

```bash
p202 campaign list --json | jq '.data[].aff_campaign_name'
p202 report summary --period today --json > report.json
```

### CSV mode (`--csv`)

CSV output is available for list/object responses:

```bash
p202 campaign list --csv
p202 report daypart --period last30 --csv
```

## Exit codes

| Code | Category | Meaning |
|------|----------|---------|
| 0    |          | Success |
| 1    | validation | Bad input, missing flags, invalid arguments |
| 2    | auth     | Authentication or authorization failure |
| 3    | network  | Connection timeout, DNS failure, unreachable server |
| 4    | server   | API returned a 5xx error |
| 5    | partial_failure | Bulk operation completed with some failures, or a check found a problem (its rows stay on stdout) |
| 6    | licence  | The install refuses the Go CLI: its ClickServer API key is not an active free ClickServer licence (HTTP 402). No paid subscription is needed; the hint says what a free licence needs |
| 7    | rate_limited | The server answered 429; nothing in the request is wrong. Wait `retry_after_seconds` (in the `--json` envelope and the hint). A single request: run it again. `p202 import` stopped part-way: send only the records its hint names |

Errors go to stderr; stdout stays empty on failure. In human mode:

```
Error [auth]: fetching historical data: API error (401): invalid api key
Hint: Verify your API key: run `p202 config show`, then `p202 config set-key <key>` if it's wrong.
```

With `--json` or `--ndjson` the same failure is one JSON envelope:

```json
{"error":{"category":"auth","message":"...","hint":"...","exit_code":2,"command":"p202 forecast","http_status":401}}
```

`field_errors` is added for 422 responses. Exit codes hold through error wrapping, and nearly every error carries a `hint` naming the next step (the command that yields the right value, the flag to change, or the order to follow); validation errors without a specific hint point at `<command> --help`. See the agent guide's [Error handling](cli-agent.md#error-handling) for the decision procedure.

A key refused for a scope it lacks exits 2, and the hint names the scope and what grants it. A key's scope cannot be changed, so for a REST API key the hint is a new key with this key's scope plus the missing one, made with a key that may (a full-access key from My Account › Personal Settings › API keys):

```
Error [auth]: API error (403): Insufficient API key scope for this operation: requires 'ppc-networks:write' (key has: campaigns:read). A key's scope cannot be changed: …
Hint: A key's scope cannot be changed. Make one whose scope includes 'ppc-networks:write' with a key that may (a full-access key from My Account › Personal Settings › API keys): `p202 user apikey create <user_id> --scope campaigns:read,ppc-networks:write` (`p202 whoami` shows the user id), then use it: `p202 config set-key <new key>`.
```

For a key an AI app's connection made (the install says so from 1.9.79 on, and on Tracking202's hosted MCP server every key is one), the hint is to connect the AI app again and choose the access the install names on its approval page ("Read and change", or "Read, and propose changes"): a connection keeps the access it was approved with, so one approved before a release added to what connections may do is refused there until it is approved again. When no connection's key can hold the scope (users, system, sync), the hint says so instead. An install older than 1.9.79 names the scope only in its message; the hint reads it from there.

## Telemetry

Set `P202_METRICS=1` to enable structured JSON telemetry on stderr. Each operation emits a single-line JSON event:

```
[metrics] {"op":"diff","entity":"rotators","duration_ms":1234,"success":true,"fields":{"ts":"2026-02-16T12:00:00Z"}}
```

Telemetry is off by default and adds no overhead when disabled.
