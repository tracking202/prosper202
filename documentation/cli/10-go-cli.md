# Go CLI (p202)

Cross-platform CLI distributed as a single static binary with zero dependencies.

## Agent writes

Before a write, confirm the URL and account with `p202 whoami --json`.
Keep its `data.task_target` in the approved plan and pass it unchanged
as `--task-target`, `P202_TASK_TARGET` or the MCP `task_target` argument.
Use that same value for the preview. A dry run refuses redirects so it
cannot lose the preview flag. Supply the same target when inspecting offer
pools, staged changes and tracker URLs. If a tracker was created before
the URL lookup stopped, restore the approved account and retrieve the link
with `p202 tracker get-url <id> --json`. Creating it again would duplicate it.
A bound `exec` runs one profile at a time. Use `exec --profiles` to select
profiles. A subcommand with `--profile` is refused before any profile runs.
On a target stop, `error.task_target_stop` reports `refused` or `unconfirmed`
and the results mark later profiles `not_attempted`.
For conversion imports, keep the rows on stdout, including confirmed conversion
or proposal IDs. With `--json` or `--ndjson`, read the entire error on stderr
as one JSON object. A partially failed bulk delete includes the item errors
and progress in its error message.
A reconnect to another installation or user stops the write, including
the rest of an import or sync with `--skip-errors`. Shell batches also stop
when they cannot verify the target, even without `--stop-on-error`.
A redirect after dispatch leaves the write unconfirmed. Check the record
or staged proposal on the original account before trying again.
Bound sync leaves the
destination's campaign attribution model and app registration in place. Resolve
the site separately. See the [agent workflow](../../docs/cli-agent.md#bind-an-agent-task-before-writing).

## Installation

**From a release zip** the binaries are already built, under
`go-cli/dist/<os>-<arch>/p202` for `linux-amd64`, `linux-arm64`, `darwin-amd64`
and `darwin-arm64`, and `go-cli/dist/windows-<arch>/p202.exe`.
`.claude/skills/onboard-prosper202/scripts/find-cli.sh` prints the path of the
one for the machine it runs on. The zip carries no Go source, so the build
below is for a checkout of the repository.

**On its own, from 1.9.80:** each release also attaches the CLI alone as
`p202_<version>_<os>_<arch>.tar.gz` (`.zip` for Windows) with a `checksums.txt`
over all six. [docs/cli.md](../../docs/cli.md#on-its-own-from-1983) has the commands that
download and check one. Earlier releases have only the server zip.

**From a checkout**, build for the current platform (requires Go):

```bash
cd go-cli
make build        # Build for current platform
make all          # Cross-compile for all platforms
```

The binary is output as `p202` (or `p202.exe` on Windows).

`go install` does not work, on purpose: the module is named `p202`, not by its
address (`go-cli/go.mod`). Renaming it was decided against for 1.9.80, since the
archives install the same binary without a Go toolchain.

Note that this Go binary is distinct from the legacy PHP/Symfony Console CLI entrypoint at `bin/p202`, which covers a subset of these commands with `noun:verb` names (`report:breakdown` where this one has `report breakdown`). Because both share the name `p202`, they can collide on your `PATH`; `p202 --version` tells them apart (the PHP one prints `p202 legacy PHP CLI (bin/p202)` and points back here). To avoid ambiguity, invoke each by its full path (e.g. `./go-cli/p202 ...` for the Go CLI vs `./bin/p202 ...` for the PHP CLI), or rename the Go binary. Both read `~/.p202/config.json`: the PHP CLI uses this CLI's active profile, so `p202 config set-url`/`set-key` here configure both.

## Configuration

```bash
p202 config set-url https://your-domain.com
echo "$KEY" | p202 config set-key    # or run it alone and type the key at the hidden prompt
p202 config test        # the instance answers AND accepts the key
p202 whoami             # which user the key acts as, its roles and scopes
p202 config show
```

For one run without saving anything, set `P202_URL` and `P202_API_KEY`:

```bash
P202_URL=https://staging.example.com P202_API_KEY="$STAGING_KEY" p202 campaign list
```

- They override the active profile. A profile you name (`--profile`, `--group`,
  a shell `use`, `exec --profiles`) ranks above both.
- They are never written to the config file. `config show` and `whoami` say
  which are in use (`url_source`, `key_source`), and never print the key.
- A saved key is only sent to the address it was saved for. `P202_URL` naming
  another address without `P202_API_KEY` is refused (exit 1) before any request.
  A different scheme, host, port or path is another address.
- A value that cannot be read (not an http(s) URL, a key with a space) stops the
  run; it does not fall back to the profile. An empty variable is not set.
- `p202 mcp` and `p202 mcp install` run on a saved profile: with either variable
  set they need `--profile`.

## Output Modes

| Flag | Format | Use Case |
| ---- | ------ | -------- |
| (default) | Table, or compact JSON for an AI agent | Human-readable output; see below |
| `--json` | JSON (pretty-printed) | Structured output for automation |
| `--ndjson` | One compact JSON object per row | Streaming rows into other tools |
| `--csv` | CSV | Spreadsheet-compatible output |
| `-q`, `--quiet` | Ids, one per line | Scripting pipelines |
| `--table` | Table | Force tables when an agent would get JSON |

**AI agents get JSON by default.** When `AI_AGENT`, `CLAUDECODE`, `GEMINI_CLI`, `CODEX_SANDBOX`,
`CODEX_SANDBOX_NETWORK_DISABLED`, `CODEX_THREAD_ID` or `CURSOR_AGENT` is set (to anything but
empty, `0`, `false`, `no` or `off`), commands print compact single-line JSON and errors print as
the JSON envelope. Precedence, first match wins: a format flag; `P202_OUTPUT=json|table|ndjson|csv`;
the profile default `p202 config set-default output.format <format>`; an agent marker (unless
`--wide`, `--raw-headers` or `--fields` asks for a table shape); a table. Explicit `--json` keeps
its pretty-printed form, and `p202 config show` reports the format in use and why. The evidence for
each marker is in `docs/cli-agent.md`.

**Numbers in a table** read as what they are. Money always has cents and shows up to 4 decimals when
it is finer (`500.00`, `0.0042`); a rate whose field is a percentage carries its sign (`conv_rate`,
`roi`, `*_pct`: `1.5%`), and one that is a fraction or a multiple does not (`repeat_rate` `0.5`,
`ltv_cac` `3.2`); a count or a quantity is the number itself (`3` clicks, `1.5` units). A figure
smaller than 4 decimals show is written out, never as 0. `--json`, `--ndjson` and `--csv` carry
the values as the server sent them.

**One page of a list.** A command that reads one page (`--limit`, `--offset`) passes the server's
`truncated` through under `--json`: `true` when rows remain after the page. A table says so on
stderr, naming the next `--offset`, and `--all` where the command has it; `--all` reads on while `truncated` is `true` and stops when it is
`false`, whatever `pagination.total` says (from a server before `truncated`, the total and a short
page decide, as before). `p202 ad-campaign list` pages by cursor: its note names the next `--after`,
which `--json` has as `meta.after` beside `meta.has_more`.

## Finding a Command

`p202 commands --brief` is the catalog to read when choosing a command: every
command an agent can run on one line (its path, its summary, and the web UI pages
it does with each page's command line), then the pages no command does and where
they are done instead. It is about 12,000 tokens (`commands --json` is about
1 MB), prints as text even for an agent that gets JSON by default, and gives
`{commands[{command, summary, ui[{page, run}]}], not_in_cli[{page, instead,
hint}]}` with `--json`. On two sets of
task phrasings, a model given only this catalog chose the right command first for
all 30 and for 34 of 36.

`p202 commands --json <command>` also says what a report prints before you run it.
The main `report`, `attribution` and `ltv` reads, `dashboard`, `analytics` and `user apikey
create` carry `output_fields` (each field's name, type and meaning, the names to give
`--fields`), `output_rows` (where the fields are: `data[]` or `data`) and
`output_envelope` (the keys beside `data`); `output_note` says when a flag gives
another shape. `touches[].position` is `position` in each item of `touches`. Not every
command has them yet; one without is not documented there, not empty.

`p202 search <what you want to do>` ranks commands offline by your words, with a
small table built into the program: for each word people use, how strongly it
speaks for or against each command. The table was learned from about 30,000 lines, most of
them ways of asking and the rest from the commands' own help, so "who are my best customers" finds `p202 ltv customers`. The name of a web
UI page ("Spy", "Update CPC") or one of a task's listed phrases ("realtime traffic")
finds the command that does it. Search calls no AI model and no server, and keeps
nothing you type.

Each result says why it matched and, when a flag value or a task matched, gives the
command line to try (`p202 search spy` offers `p202 click list --follow`); `--json`
returns `{query, terms, unknown_terms, good_match, hint, results[]}` (`hint`, naming
the catalog, only when `good_match` is false), each result with `coverage`, the
share of the query's words it matched. An inflected word the table does not have
matches its base (`confirming` = `confirm`), and every number is one word
(`campaign 7` is `p202 campaign get`). There is no typo correction. A word neither
the table nor any command has is listed in `unknown_terms` (and above a table as "No command
mentions") and makes the match weaker.

The action asked for is checked after the ranking. For a request that adds or turns
on a thing ("add", "connect", "turn on"), whatever it is for ("to remove bots"), the
commands that take something away move down; so does a command the request says not to
use ("don't", "shouldn't", "nobody can", "before I apply it"). A request that adds one
thing and takes another away may still list the taking away first.

A command that takes something away, or replaces something for good (a token rotation,
a customer merge, `change apply`), or lets the AI agent work again, is a confident
answer only for one order that search understands to the last word: an opening
("please", "how do I"), a verb for it, the thing's own name, which one (ids, "the
old", `called X`) and a closing ("now", "thanks"). Any other word, and the answer is
candidates with `good_match` false: "delete all but tracker 9", "can I delete tracker
9", "remove tracker cost", "delete tracker 9 on Monday", "stop disabling the ISP
lookup". That holds back some plain orders too, mostly those with a name before the
thing ("delete the summer campaign"): give the id, or say "delete the campaign called
summer". A name of more than one word goes in quotes, inside those of the request
(`p202 search 'delete the campaign called "summer sale"'`), because without them
"called summer sale" reads no differently from "called summer tonight". Old click data
goes by "before" or "older than" a day; "delete the click data from today" is another
request. A command that acts on everything (the kill switch, the delete of old click
data) is no confident answer to a request for part of it ("stop this agent", "delete
my clicks older than 90 days"). A command that changes something in another way is no
confident answer to a request to stop something, nor to a question about it ("who
rotated the key").

A command's own name finds that command, and the name of a thing alone ("campaign")
finds its list; a name several things share ("postback") is ranked as any other
request is. All this reads words, not meaning, and can misread a request, so check a
command with `--help` before a script runs it.

Search lists candidates, best first (`--limit`, default 5). `good_match` is true
when the first scores high enough to be a confident answer, and a table says "No
confident match" above the list when it does not. Measured before the 107 newest
commands were taught: on 143 tasks two writers phrased without seeing how search
works, the first result was right for 104 and the first three held the right command
for 123; 76 first results were confident, 68 of them right. Of 77 tasks no command
does, 3 got a confident answer. `--quiet` prints the first path alone, for a script
to run, and asks more than `good_match` before it does: no word in `unknown_terms`,
and no other command as likely, unless the words are a page's or a task's own name.
Otherwise it exits 1 with the reason and, in its hint, the candidates. Without
`--quiet`, search fails (exit 1, nothing on stdout) only when nothing matches, or
when the query is the name of a UI page no command does (Watch TV202, Hot Deals &
Discounts, VIP Perks Profile, Help, the 1-click upgrade); it then says where that is
done instead.

Every result says what running it does, as `effect`: `read` (changes nothing),
`write` (creates or changes something) or `destructive` (deletes a record, data, a
credential or access, merges records, rotates a secret, or applies a staged change).
A read that writes with a flag lists the flag (`writes_with`: `p202 goal reevaluate`
previews until `--apply`). `p202 commands --json` carries the same `effect` for every
runnable command; the list is `commandEffectTable` in `go-cli/cmd/command_effects.go`,
and a test fails for a command that is not on it. Search orders by it:

- `intent` says how the request was read, from the word that opens it or one of its
  sentences: `read` (show, list, read, check, which, what, is ...), `change` (create,
  record, delete, merge, set up ...; "how do I delete" and "what command merges" are
  read by the verb after), or `unstated` when it opens with neither ("customer
  list", and verbs that ask for a thing whether or not it exists yet: get, give me,
  export, report).
- A `read` request lists the commands that only read first, ranked among
  themselves, then the writes, then the destructive commands. With them go a write
  the request's own verb names (`p202 ad-connection check` for "check the ad
  connection") and a line that only previews (`--dry-run` under `try`). When the
  best-ranked command that changes data matched more words than the first read,
  `hint` names it: the request was read as a read by one word.
- Any other request keeps the ranking, with each destructive command moved to the
  end unless the request names its act (delete, remove, erase, merge, rotate,
  revoke, archive, discard, undo, apply ...) or is its task's page or phrase word
  for word ("webhook secret leaked"). "merge these two customers" puts `p202 ltv
  customer merge` first; "server-confirmed leads", every word of which is in `p202
  conversion undo-upload`'s text, no longer does.
- A command may exist even when the requested records are unclear. For
  “delete inactive campaigns”, search shows the matching command with
  `good_match: false`, no `try` line and a hint about selecting IDs. It mentions
  `--ids` only if the command accepts that flag. Quiet mode prints no path.
  Quoted names such as “Winter and Spring” stay together as one name.
- A request of several tasks is also answered part by part under `steps`, each
  `{part, intent, good_match, results[]}` with up to three results (and
  `not_in_cli` for a part no command does): when no one command is a confident
  answer for all of it, or when two of its parts each open with a verb ("list the staged
  changes, then apply the first one"). It is split at commas, semicolons,
  sentence ends and "and", "then", "plus", "also"; a part with no verb keeps the
  intent of the part before it, and one that points back ("then apply it") prefers
  the command group the part before it found. A part that deletes, stops,
  replaces, applies or spends has `good_match` true only when every word of the
  whole request is understood, and each other part names a thing and does not
  ask for a look before the order. So not in "check with Ana first, then delete
  tracker 9", nor in "delete tracker 9, show me first"; `get_more_tools` leaves
  such a command out of `cli`. A table prints the parts below the list and marks
  such a part "not a confident match". Date ranges such as "between December 1 and yesterday" stay together.
  If search cannot express the entire range, it withholds the suggested
  command. Choose a report that accepts both `--time-from` and `--time-to` and
  set both dates as `YYYY-MM-DD`. In "list campaigns then show revenue last
  week", "last week" specifies the report period. "Show the last one" still
  selects a campaign.

`good_match` is still about words, with one addition: it is false for a read request
whose first result is not one of its reads. The verb lists are word lists, not understanding. On 52
requests written and hashed before this ordering existed (22 reads, 22 changes, 8
of several tasks), before and after: a command that only reads came first for 14
and 22 of the reads, no destructive command stood above a read for 17 and 22, the
right read was first for 11 and 16; a change found its own command first for 16
and 16; 0 and 7 of the 8 were answered by steps, with the right command first in
its step for 15 of 23 labelled parts.

`p202 commands [command...]` lists the command tree, or one subtree. `--json`
returns `{schema, cli_version, global_flags, commands[]}`: per command its path,
use, aliases, short and long description, examples, whether it runs, and its flags
(name, shorthand, type, default, usage, `required`, `aliases` when the parser takes
other names for it, and for fixed-set flags `allowed_values`, `value_aliases`, `value_prefix`, `value_list`), and `tasks` (`{run, ui_pages,
phrases}`: the command line for each web UI page it does). The pages no command does
are listed once under `not_in_cli` with `instead` and `hint`. Global flags are
listed once and hidden flags are left out. `p202 --help` points at all three.

### Teaching search a new command

The table is `go-cli/cmd/search.idx`, built from the readable requests in
`go-cli/cmd/searchdata/`, one file per command group. A command without at least 12
requests there fails `TestEveryCommandHasSearchExamples`.

1. In `searchdata/<group>.txt`, add `[<command path>]` and under it one request a
   line: 20 or more ways a person or an agent would ask, short and long, with and
   without the command's own words. A command that takes something away or replaces it
   also needs its verb known to `search_action.go`
   (`TestEveryCommandThatTakesAwayIsKnownAsOne` says when it is not) and the orders it
   answers in `search_order.go` (`TestEveryCommandThatNeedsAnOrderHasItsForms`): its
   verbs and the names of its thing, none of which may order another command.
   `[a | b]` is for requests two commands answer equally well. Requests no command does go under `[NONE]` in `_none.txt`; when a
   new command does one of them, move it.
2. Never copy a request from a test or from `tests/fixtures/agent-eval/cases/`. An IP
   address in one is from `192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24` or
   `2001:db8::/32`, which belong to nobody.
3. Rebuild from `go-cli/` (a few seconds) and commit both:
   `go test ./cmd -run TestSearchIndexIsCurrent -update-search-index`.

The build gives the same file on every machine, and the same test without the flag
fails when `search.idx` is not what `searchdata/` builds. When a merge conflicts in
`search.idx`, resolve the text files and rebuild it.

## Commands

Flags are written in kebab-case (`--aff-campaign-id`); the snake_case spelling (`--aff_campaign_id`) is accepted too. `--category-id` is accepted for `--aff-network-id` and `--campaign-id` for `--aff-campaign-id`, on every command that has the flag and no `--campaign-id` of its own (on `app report`, for one, `--campaign-id` is a SKAN campaign); giving both names of one flag is refused.

For the command that does what a given page of the web UI does, and what
still needs the browser, see [UI parity](12-ui-parity.md).

| Command | Description |
| ------- | ----------- |
| `p202 search <words...>` | Find the command for a task (offline; see [Finding a Command](#finding-a-command)) |
| `p202 commands [command...]` | Every command and flag, with allowed values, in one call (`--json`, `--ndjson`, `--quiet`); `--brief` for one line per command, the catalog to choose from |
| `p202 calc '<expression>'` | Work out an arithmetic expression exactly, with its inputs in the answer (offline; see [Calculator](#calculator)) |
| `p202 campaign list` | List campaigns; `--url-contains <text>` returns every campaign with an offer URL (any of the five slots) containing the text; `--with-stats` adds each campaign's `total_clicks`, `total_leads`, `total_income`, `total_cost`, `total_net` for `--period` (default `last30`) or `--days N`, `0` when it had no traffic and a `null` `total_net` when it also earned an amount that is not 0 in another currency (needs `reports:read`); `--min-clicks N` keeps campaigns with at least N clicks |
| `p202 campaign overview` | Every campaign with its clicks, conversions, revenue, cost, profit and ROI for `--period` (default `last30`), the ones with no clicks included; `--search`, `--aff-network-id`, `--show`, `--sort` (any figure or campaign field), `--sort-dir`, `--limit`, `--offset`; needs read scope on `campaigns` and `reports` |
| `p202 campaign get <id>` | Get a single campaign |
| `p202 campaign create` | Create a campaign |
| `p202 campaign update <id>` | Update a campaign |
| `p202 campaign delete <id>` | Delete a campaign |
| `p202 campaign templates` | List the ad platforms and networks `campaign setup` can start from: each platform's tokens, and each network's click id parameter and your postback URL for it |
| `p202 campaign setup` | Create a campaign with its category, traffic source, account, landing page and tracking link in one request, from a template (`--source-template`, `--network-template`), and each part by the id of one there is (`--aff-network-id`, `--ppc-network-id`, `--ppc-account-id`, `--aff-campaign-id`, `--landing-page-id`) or by a new one's fields; all of it is created or none; `--dry-run` shows what would be |
| `p202 campaign clone <id>` | Create a campaign with every setting of this one (not its trackers, landing pages, goals or economics), named with `--name` or the source's name plus " (Clone)"; `--dry-run` shows the copy and creates nothing |
| `p202 campaign replace-url` | Rewrite offer URLs in bulk: `--match <text>` plus `--with <text>` (replace the matched part) or `--set <url>` (whole URL, `{id}`/`{slug}` filled per campaign); `--slot`, `--ids`, `--aff-network-id` narrow it; `--dry-run` lists campaign, slot, old and new URL and writes nothing; otherwise confirms first (`--force` skips), one `PUT` per campaign, exit 5 on partial failure. Each applying run saves an undo manifest of its applied slots to `~/.p202/undo/` and prints `Undo with: … --undo <file>` (`meta.undo_manifest` under `--json`, `undo_manifest` on each applied row under `--ndjson`); `--undo <file>` restores the old URLs only where the slot still holds that run's new URL (others `skipped`), refuses a manifest from another base URL, and exits 5 if a manifest cannot be saved after the writes (it is then printed on stderr) |
| `p202 campaign check-urls` | Find dead offer URLs without sending clicks: once per unique host, a DNS lookup, a TCP connect and, for https, a verified TLS handshake, with no HTTP bytes sent. One row per URL slot with `status` (`ok`, `invalid_url`, `dns_failed`, `connect_failed`, `timeout`, `tls_failed`) and `detail`. `--url-contains`, `--slot`, `--ids` and `--aff-network-id` narrow it; `--timeout` is per host (default 5s). `--http` also sends a HEAD (a GET on 405) and reports `http_status`/`location`, after a click warning and a confirmation (`--force` skips it). Exits 5 when any status is not `ok` |
| `p202 campaign optimize <id>` | A campaign's diagnosis on stderr (the MCP tool `campaign_optimize` returns it as its notes): clicks, conversions, the reports' `conv_rate` (conversions ÷ click-throughs) beside the conversions per click, EPC, and the break-even CPC (payout × conversions per click), and a P&L verdict: PROFITABLE only when revenue exceeds a recorded cost, BREAK-EVEN, LOSING, NO COST RECORDED when no cost is recorded for the clicks, NO DATA when the window holds nothing; stdout ranks the other campaigns by EPC, each row with its `aff_campaign_id`. When the campaign loses money and the top row earns more per click, the Next step is `p202 rotator create --name "Salvage" --default-campaign <that row's id>`; otherwise it says there is no salvage offer and gives `p202 report losers` for the same window and filters. A ranking or summary that cannot be read fails the command with its category, exit code and hint (stdout empty), never an empty ranking. The campaign is the argument: `--aff-campaign-id` is refused, and a configured `report.aff_campaign_id` default does not narrow the ranking |
| `p202 aff-network list` | List categories (alias: `category`) |
| `p202 ppc-network list` | List traffic sources, the UI's name for a ppc network (alias: `traffic-network`) |
| `p202 ppc-network add-chatgpt-ads` | Setup > Traffic Sources' Add ChatGPT Ads: the source, an account and the `campaign_id`/`ad_id` variables; run again, it adds only what is missing. `tracker get-url` then answers `chatgpt_ads` (destination URL and tracking template) for a tracker on it |
| `p202 tracker list` | List trackers |
| `p202 tracker create-with-url --items <json>` / `p202 tracker update --items <json>` | Several trackers in one call: a JSON list of up to 50 objects keyed by field name (`aff_campaign_id`, `ppc_account_id`, `text_ad_id`, …; on update each with its `id`), every item checked before anything is sent. Each item is sent as its own create or update and answered on its own in `data` (`index`, `status`: `created`/`updated`, `staged`, `error`, `unconfirmed`, `not_attempted`), with a `summary`. A refused item does not stop the others; a failure that leaves the write unknown (no answer, a 5xx) or that would meet the rest (auth, licence, rate limit) stops the items after it. Any item not done ends the command as a partial failure (exit 5) whose message names the items done, so they are not sent again. With `--idempotency-key K`, item *i* is created under `K-i`, so the same call sent again replays each create. The link flags apply to every link. MCP: `items` on `tracker_create_with_url` and `tracker_update` |
| `p202 tracker get-url <id>` | The tracker's link as Get Links builds it: the tracking domain (or this server's address when none is set) and install directory, the traffic source's custom variables, then the built-in tokens. `--c1`..`--c4`, `--utm-source`, `--utm-medium`, `--utm-campaign`, `--utm-term`, `--utm-content`, `--t202ref`, `--t202b` and `--t202kw` fill a token with the value as given (the traffic source's macro, e.g. `--t202kw '{keyword}'`); `&`, `#`, `?`, whitespace and control characters are refused before any request. `create-with-url` and `bulk-urls` take the same flags; if `create-with-url` creates the tracker and then cannot fetch its link, the hint names the new `tracker_id` so the retry is `get-url`, not a second create |
| `p202 tracker check-links [link...]` | Setup > Check Links: checks each link, tracking template or final URL suffix the way Google Ads, Microsoft Ads, Meta, TikTok or LinkedIn will be handed it (invisible characters, a second `?`, parameters after `#`, an unencoded inner link, a fixed click id, another platform's macros, utm case and channel), and a link with `t202id` against your trackers. Links as arguments, `--link` (repeatable) or `--file` (one a line, `-` for stdin); at most 300. `--platform google\|microsoft\|meta\|tiktok\|linkedin`, else told from each link. Prints each link's status (`ok`, `warn`, `break`), its issues and the fixed link; `--quiet` prints one line a link: the fixed link, the link as given when it needs no fix, or `# still breaks: <link>` when no fix makes it track. Reads only and exits 0 whatever is found; read `data.counts` under `--json`. MCP: `tracker_check_links` |
| `p202 text-ad check-copy` | Setup > Check Ad Copy: checks ad copy against Google, Microsoft, Meta, TikTok and LinkedIn character limits and their style and policy rules, and suggests a tidied line where a safe change exists. One source: `--copy` (labelled lines `H1:`, `D1:`, `Path1:`, unlabelled lines, or an export with Headline and Description columns), `--file` (`-` for stdin, at most 1,000,000 bytes), `--text-ad-id` (saved text ads, up to 300) or `--all` (every saved text ad, the first 300). `--platform` narrows the platforms, `--keyword` (up to 5) names words the headlines should carry, `--unlabeled-as` says what an unlabelled pasted line is. Each line is `fix`, `check` or `fits`. Nothing is stored and no AI model is asked. Exits 0 whatever was found; read `data.summary.lines_to_fix` under `--json`. A read-only key may run it; a server without `features.ad_copy_check` answers 404 and the hint names the upgrade. MCP: `text_ad_check_copy` (through `get_more_tools`) |
| `p202 landing-page list` | List landing pages; `--url-contains <text>` returns every landing page whose `landing_page_url` or `leave_behind_page_url` contains the text |
| `p202 setup progress` | The first-run steps (traffic source, campaign, link, first click, conversion), which are done, the link to put in the ad and the next command (`GET /setup/progress`) |
| `p202 setup audit` | Look over the whole tracking setup and list each problem with the command that shows or fixes it, the ones that lose visitors, clicks or sales first: tracking links the install or an ad platform would refuse, traffic source accounts whose links pass nothing from the ad platform, redirectors that drop visitors, landing pages without their code, offer URLs that don't send the click id, offer hosts that don't answer, and what `setup health` warns of. Changes nothing, opens no offer and records no click. `--skip-hosts` and `--skip-pages` leave out the two checks that reach other sites. `complete` in the `--json` answer is false when something was left out or could not be read, and `checks` says what. Finding problems is not a failure (exit 0); a check that could not be read is (exit 5). See [Check your whole setup](../features/setup-audit.md) |
| `p202 setup health` | Is my tracking working? The latest click, postback and conversion, the cron job, the postback queue and the tracking domain in one answer (`GET /setup/tracking-check`) |
| `p202 setup check` | Runs a test click and postback through this install and reads the click and conversion back from the database (`POST /setup/tracking-check`). Reports leave them out and nothing is sent to an ad platform. `--url '<url>'` reports the conversion through the postback or pixel URL you gave a network, filled in as the network would. Exits 0 whatever was found: read `status` and `failed_step` |
| `p202 landing-page check <id>` | Has the server fetch the landing page's saved URL and say whether the page carries its code (`present`, `legacy`, `mixed`, `other_tracker`, `wrong_id`, `commented`, `absent`, or `error` with the reason). The answer is kept and shown beside the page on Setup > Landing Pages. Exits 0 whatever was found; read `data.found` under `--json`. A read-only key may run it. In restricted CLI or MCP mode a matching server returns a recent result or asks you to check the page in Setup first. A page checked in the last 30 seconds is answered from that check (`data.fetched` false); each key may have 10 pages fetched a minute, and past that the 429's hint says when to run it again |
| `p202 landing-page code <id>` | The page's tracking code, as Setup > Get LP Code hands it out: the loader script and the ways out to the offer; an advanced page's offers with `--offer campaign:<id>`/`--offer rotator:<id>`, in order. See [Setup code and traffic-source settings](#setup-code-and-traffic-source-settings) |
| `p202 landing-page split-test <id>` | The page's split test results (`GET /landing-pages/{id}/split-test`): a one-sentence verdict, then each variant's visitors, conversions, chance of converting best and expected loss, whether visitors split as the weights say, and how many more days the test needs. The report window and filters narrow it, `--show` is `real` unless given; `--metric click_throughs` counts clicks to the offer instead of conversions; `--confidence 90`, `--mde 5` and `--control <variant>` change what is compared, and a value out of range is refused before any request. See [Split tests](../features/split-tests.md#reading-the-results) |
| `p202 landing-page send-to-winner <id> --winner <variant>` | Once the split test is certain, show every visitor the variant that won (`POST /landing-pages/{id}/split-test/winner`): its weight becomes 100 and the others' 0, and the answer lists each weight as it was. The results count from that change on. `--dry-run` changes nothing; `--state` is `send_to_winner.state` of the answer you decided on (read now when left out). A result that is no longer certain is refused with nothing changed. See [Send everyone to the winner](../features/split-tests.md#send-everyone-to-the-winner) |
| `p202 landing-page test-plan <id>` | How big the page's split test has to be (`GET /landing-pages/{id}/test-plan`): the visitors each variant needs, the weeks that takes, the day it can stop, and its progress, from its own clicks. Takes the report window and filters (`--show` is `real` unless given), `--metric`, and the plan's `--baseline`, `--visitors-per-day`, `--mde`, `--confidence`, `--power`, `--cost-per-visitor`, `--upstream`, `--start` and `--end`, each refused before any request when out of range. Sized for the split test results' own call (two-sided, Bonferroni); only `maxx experiment test-plan`, a fixed-sample plan, takes `--one-sided` and `--correction`. See [Split tests](../features/split-tests.md#planning-a-test) |
| `p202 landing-page price-test <id>` | The page's split test read as a price test (`GET /landing-pages/{id}/price-test`): a one-sentence verdict on which price wins on revenue per visitor, then each price's buyers, refunds, revenue per visitor, chance of being best and expected loss. The report window and filters narrow it, `--show` is `real` unless given; `--prices 29,39,49` states the prices, `--cost-per-sale 6` takes a cost off every sale, `--confidence 90` changes how sure a clear verdict must be, `--mde 5` sizes the plan on a 5% difference in revenue per visitor (10 unless given), and `--segment country` (with `--segment-limit`) judges the biggest groups too. A value out of range is refused before any request. See [Split tests](../features/split-tests.md#which-price-wins) |
| `p202 ppc-network variable list\|create\|update\|delete` | A traffic source's custom variables, the `parameter=placeholder` pairs its tracking links carry (Setup > Traffic Sources) |
| `p202 ppc-account pixel list\|create\|update\|delete` | The pixels a traffic source account fires on a conversion, with a Postback's correction URL (Setup > Traffic Sources) |
| `p202 click list` | List clicks; `--follow` streams new ones as they arrive (the Spy page) |
| `p202 click conversions <id>` | Explain a click's value: every conversion on it, whether it counts and why not, what produced it (goal and version, upload, reversal, API key) and how its click was found (`matched_by`), ending with the click's value, and, for a repeat visit, the real click a `--show real` report counts its outcomes on; `--json` is `GET /clicks/{id}/conversions` unchanged |
| `p202 click not-fraud <id>` | For a click IPQualityScore filtered (`filter_reason` `fraud_score`): it and your other clicks from the same address that were filtered for their score count again, and the address goes on the click filter list as always count (see it with `p202 click-filter get`, remove it with `p202 click-filter list remove`). `POST /clicks/{id}/not-fraud` |
| `p202 click get <id>` | One click; a filtered one says why in `filter_reason` (`sign_in_address`, `crawler_range`, `repeat_visit`, `filter_list` with `filter_entry_id`, `fraud_score`, `bot`; `null` before 1.9.79). `click list --filter-reason` lists the clicks one rule filtered |
| `p202 attention list` | What needs attention on your account (`GET /dashboard/attention`): the money-loss alerts of the last 7 days, conversion postbacks left unsent, postbacks accepted or refused without your token, an old Google Ads feed still fetched, and the campaigns the waste report is sure lose money. A check that was not made is named on stderr (under `--json`, in `signals` and `complete`), so an empty list is not taken for all is well. `--include-dismissed` lists what was dismissed too |
| `p202 attention dismiss <id>`, `restore <id>` | Hide an item (`alert-12`) from the list and from Home, or show it again. An alert stays hidden until the next one; anything else for 7 days or until it happens anew |
| `p202 alert get` | The money-loss alert settings (Personal Settings › Money-loss alerts) and where alerts go. Every `alert` command acts on your own account; `--user-id` names another you may manage |
| `p202 alert set` | `--enabled`, `--notify-slack`, `--notify-telegram`, `--notify-email`, `--notify-webhook`, `--check-links`, `--open-offer-links`, `--switch-off-dead-rules` (`1`/`0`), `--gap-multiple`, `--min-conversions`, `--daily-cost-cap`; only what is given changes |
| `p202 alert list` | The alerts raised in the last `--days` (30; up to 90), at most `--limit` (20; up to 200), with how each was sent |
| `p202 alert links` | The offers and landing pages checked every hour (`status`: `ok`, `failing`, `down` or `unknown`), and the redirector rules switched off because their links are down |
| `p202 brief show` | Your last whole week against the one before, as Account › Weekly brief shows it: figures, the campaigns that made and lost the most, what needs a look, and what waits for your approval. `--json` answers the figures behind it |
| `p202 brief status`, `set --enabled 1` | Whether the brief is sent on Monday mornings, when the next is due and where it goes; turn it on or off. `--user-id` names another account you may manage |
| `p202 click-filter get` | The click filter (Personal Settings › Click filtering): its three checks, the repeat window and the address list. Every `click-filter` command acts on the key's own account, `--user-id` on another you may manage |
| `p202 click-filter set` | `--sign-in-addresses`, `--crawler-ranges`, `--repeat-visits` (`1`/`0`) and `--repeat-window` (`1h`, `6h`, `24h`, `7d`); only what is given changes |
| `p202 click-filter list [add <address> \| update <entry-id> \| remove <entry-id>]` | The address list: `add 203.0.113.0/24 --action filter\|count --note "..."`; `remove` takes `--dry-run`, `--force` and `--ids` |
| `p202 click-filter test <ip>` | Would a click from this address be filtered, and by which rule? Each check's answer too; records nothing |
| `p202 click update-cpc` | Set what past clicks cost (the UI's Update CPC): `--from`/`--to` days in the account's time zone, `--cpc`, optional id filters and `--method-of-promotion`; counts first, asks, then writes only the clicks it counted. See [Update CPC, subids and revenue reports](#update-cpc-subids-and-revenue-reports) |
| `p202 click delete [id]` | Delete clicks, such as test clicks, with their conversions and goal outcomes: one id, `--ids`, or a window and `click list`'s filters; lists them first, asks, then deletes only what the list counted. See [Update CPC, subids and revenue reports](#update-cpc-subids-and-revenue-reports) |
| `p202 privacy export` / `p202 privacy delete` / `p202 privacy requests` / `p202 privacy dismiss <id>...` | One person's data: everything the account holds about them as JSON, its deletion, the record of both, and turning down made-up requests. See [One person's data](#one-persons-data) |
| `p202 spend import <file\|->` / `p202 spend list` | Record and read what each ad platform billed per ad per hour (the spend ledger, which the reports read as cost). See [Spend ledger](#spend-ledger) |
| `p202 conversion mark-subids <file\|->` | Mark clicks converted from a subid list, one per line (the UI's Update Subids); once per click, safe to repeat |
| `p202 conversion delete-subids <file\|->` | Clear the conversions of a subid list (the UI's Delete Subids); previews, asks (`--force`), `--dry-run` |
| `p202 conversion reset-subids` | Clear every conversion of a category (`--aff-network-id`) or one of its campaigns (`--aff-campaign-id`) (the UI's Reset Campaign Subids) |
| `p202 conversion upload-revenue <file.csv>` | Record a network's revenue report as a new upload batch (the UI's Upload Revenue Reports): columns read from the header or named with `--subid-column`/`--amount-column`; the newest report replaces earlier uploads' values |
| `p202 conversion uploads` | List the account's revenue uploads, newest first, with their batch ids (`--limit`, `--before`) |
| `p202 conversion undo-upload <batch-id>` | Undo a revenue upload: delete its conversions and put each click back to its value before the upload (`--dry-run` lists the rows) |
| `p202 conversion postback-url` | The server-to-server postback URL to give your network (Setup > Postback / Pixel), on this install's tracking domain: `--subid` your network's sub id macro, `--amount` a number or its payout macro, `--campaign` for the advanced postback's `cid`, `--scheme`; stdout is the URL alone |
| `p202 conversion pixel` | The conversion pixel for the thank-you page: `--type simple\|advanced\|universal` (`--iframe` for the universal pixel's iframe), the same value flags; `--json` prints every pixel and postback the page shows |
| `p202 conversion list` | List conversions, with their provenance (`--click-id`, `--source`, `--match-method`, `--goal` filter by click, by what produced them, by how their click was found and by goal) |
| `p202 conversion match-methods` | Each campaign's conversions by how their click was found: `click_id` (the request named it), `ad_click_id` (a postback or pixel sent back an ad click id a click carries), `cookie`, `visitor_id`, `visitor_cookie` (inferred: the visitor's own latest click in 30 days), `same_ip` (a guess from the visitor's address) or `unknown` (before 1.9.79), with how many count and their income, then every method's totals (`--aff-campaign-id`, `--period`, `--time-from`/`--time-to` over conversion times); `--json` is `GET /conversions/match-methods` |
| `p202 conversion postback-auth` | Postback authentication (Account › API Integrations › Postback authentication): `get` prints the mode, the date an account left at off is due to require the token, or when that took effect (`token_required_from`), the token the postback and pixel URLs carry as `p202_token`, the signing secret a signed postback is keyed with (never in a URL) and how to sign; `set --mode off\|token\|signed` (token: the token or a signature; signed: a signature only, so the token alone and every unsigned pixel are refused; under token and signed a wrong token or signature is refused, and off checks nothing); `readiness` reads the last 7 days of the inbound log and says how many postbacks and pixels carried no valid token or signature and which senders they were, so `set --mode token` refuses nobody by surprise (`safe_to_require_token` is true only when every request seen carried one); `rotate --credential token\|signing_secret --grace-hours N` (0–720, 168) replaces one, the old one working that long. See the [Setup API](../api/27-setup.md#postback-authentication) |
| `p202 conversion saved-postback` | Saved postbacks (Setup › Postback / Pixel): one per network, each with its own URL id (`p202_postback`), mode, token and signing secret. `list` (no credentials); `get <id>` with them; `create --name N [--mode off\|token\|signed\|account]`; `update <id> --name --mode`; `rotate <id> --credential token\|signing_secret --grace-hours N`; `readiness <id>`; `delete <id>` (its requests are refused from then on; `--dry-run`, `--force`); `apply-mode [--override-ids 3,5] [--dry-run]` puts the account's mode on the ones not set individually and lists the ones it left alone. On a matching API, `list`, `get` and `readiness` report the stored mode without running a scheduled switch. Print one's URL with `p202 conversion postback-url --postback-id <id>`, and its requests with `p202 conversion inbound-log --postback-id <id>`. See the [Setup API](../api/27-setup.md#saved-postbacks) |
| `p202 conversion inbound-log` | The postbacks, pixels and payment notifications received, newest first, with the status the sender got, the outcome and why (Setup › Inbound Log): `--outcome refused` for the ones that recorded nothing, `--endpoint`, `--limit` 1 to 500 (50), `--before` the previous page's `next_before`, `--search` a subid (click id), conversion id or transaction id given whole, `--click-id` the requests for one click. Secrets and visitor details are redacted. Each refused row says what to do (`what_to_do`) and whether its conversion can be recorded now (`can_record`): `p202 conversion inbound-log record <inbound_id>` records a refused postback or pixel (`pb`, `gpb`, `px`, `gpx`, `upx`), its event included, as it would have been, once however often it is run; `--undelivered`, alone or with `--limit` and `--before`, lists what an [edge](../api/34-edge.md#postbacks) accepted from the network and nothing was recorded for |
| `p202 conversion postback-queue` | The postbacks answered before they were recorded (`user_pref_fast_postbacks`): how many wait, since when, and the newest that failed with why; `retry` tries the failed ones again, or the one `--receipt-id` names |
| `p202 delivery` | What was sent out, newest first, on every channel (Setup › Outbound Log): `list` with `--channel webhook\|postback\|destination\|slack\|telegram\|export`, `--status`, `--endpoint-id` for one webhook, destination or export, `--limit` 1 to 500 (50) and `--before` the previous page's `next_before`; `replay <channel> <delivery_id>` sends a `failed` one again with all its tries under the same id. Needs a role with API Integrations for webhooks and Slack notices, attribution reports for exports, Setup and campaign data for the others |
| `p202 integration` | Every connection and how it is doing (Account › API integrations › Your connections): `list` with each one's status, last event and failures among its newest 100; `get <key>` with its newest events, the URLs its provider is given and whether its secret is stored; `test <key>` walks a sample through and records nothing, sending at most one test to the real address (`test.sends` says what; `--staged` is refused). See [Connections](../features/connections.md) |
| `p202 conversion shopify-refunds` | The Shopify refunds not recorded while their order's sale is (the panel above Setup › Inbound Log): `list` shows the ones waiting to settle or refused, with the amount each returns and the clicks of the order's sale; `record <refund-id> --amount` reverses the sale by the refund, at most what is left of it (`--click-id` when the order is on more than one click; `--currency` with the refund's `amount_currency`, its sale's, for a refund Shopify states in another, whose amount you convert yourself); `close <refund-id>` closes one with nothing recorded and asks first (`--force`). |
| `p202 conversion offline-export` | The account's conversions as an ad platform's offline conversion import CSV (Setup › Offline Conversions' download): `--format google` (Google Ads Data Manager: gclid, gbraid and wbraid), `google_uploads` (Google's Uploads template: gclid) or `microsoft` (Microsoft Advertising: msclkid); only conversions whose click was named, at the value they count for, under each campaign's conversion name (`--conversion-name` for every line), `--days` 1 to 90 (90), `--aff-campaign-id`, Google's consent columns with `--ad-user-data`/`--ad-personalization granted\|denied`. The file goes to `--output` or stdout; `--summary` instead prints how many conversions it holds and why each other one is left out. See the [offline conversions guide](../features/offline-conversions.md) |
| `p202 conversion create` | Record a conversion on `--click-id` (`--payout`, `--currency`, `--transaction-id`, `--conv-time`); `--hashed-email` and `--hashed-phone` send the buyer's SHA-256 hashes for your ad platforms; `--status reversed` (with the sale's `--transaction-id`, optionally `--reversal-id`) records a reversal instead. `--customer-id` or `--customer-ref` (+ `--customer-ref-type`, `--customer-crm '{…}'`) links it to an LTV customer, and `--item '{…}'`/`--items-file` add product line items, which need a customer: named here, already linked to the click, or the account's customer c-param. With none, the server refuses (`422` naming `items`, nothing written) and the hint names `--customer-ref` / `--customer-id` |
| `p202 conversion import <file>` | Record a network's conversion export (CSV with a header row, or a JSON array of objects) against the clicks its subids name, for installs whose postbacks were never wired. Columns are auto-detected from common headers (subid: `subid`, `sub_id`, `aff_sub`, `sub1`, `click_id`, `clickid`, `s2`; payout: `payout`, `commission`, `amount`, `revenue`; transaction id: `transaction_id`, `order_id`, `txid`; time: `date`, `time`, `conversion_date`, `created_at`) and reported on stderr and in `meta.columns`; two candidate headers for one column are refused, and `--subid-column`/`--payout-column`/`--txid-column`/`--time-column` choose. The subid is read as the postback reads it (the click id: digits, no leading zero); rows are `invalid` (with the reason), `duplicate_in_file`, or ready. `--dry-run` sends nothing (`--check-clicks` adds one read-only `GET /clicks/{id}/conversions` per click). Otherwise the clicks are read first, you confirm (`--force` skips; `--staged` records proposals), and each ready row is `POST /conversions` with an `Idempotency-Key` derived from its click, transaction id, payout and time. Rows end `created`, `duplicate` (already on the click), `conflict` (the click has the transaction id with another payout or time; not sent), `click_not_found`, `failed` or `staged`; re-running the same file sends only what is not recorded yet; exit 5 if any row failed or conflicts |
| `p202 reconcile` | Compare a network's payout report (`--payouts`) and an ad platform's daily spend report (`--spend`) with what Prosper202 recorded, and list each difference with the lines and the conversion it comes from: sales not paid, paid at another amount, reversed, listed twice or never recorded, and spend billed at another amount. Changes nothing, and finding differences is not a failure (exit 0). `--packet <directory>` writes a page for the network, a page for the ad platform and a CSV of every row. See the [reconcile guide](../features/reconcile.md) |
| `p202 migrate voluum\|redtrack\|binom <directory>` | Make the setup of another tracker here from the lists you saved out of it: networks as categories, traffic sources with their variables and accounts, offers as campaigns, landers as landing pages, campaigns as tracking links (with a redirector when they split their visitors or have rules by country or device). `--dry-run` lists everything it would make and what it would leave out; `--rate EUR=1.08` for offers paid in another currency; `--force` skips the question. What was made is kept in `p202-migrate.json` beside the files, so a second run goes on where the first stopped and makes nothing twice. With `--json` a run that was refused some records prints the report on stdout and the error on stderr. Not with `--staged`. Guides: [Voluum](../tutorials-and-guides/18-migrate-from-voluum.md), [RedTrack](../tutorials-and-guides/19-migrate-from-redtrack.md), [Binom](../tutorials-and-guides/20-migrate-from-binom.md) |
| `p202 rotator list` | List rotators |
| `p202 rotator stats <id>` | A rotator's totals, each rule (the rule a click matched) and its default (clicks no rule matched) over the report window and filters (`GET /rotators/{id}/stats`); rules plus default add up to the totals, and a rule deleted since is listed with `deleted: true` |
| `p202 rotator split-test <rotator_id> <rule_id>` | How a rule's destinations compare, read like `landing-page split-test` (`GET /rotators/{id}/rules/{ruleId}/split-test`); `--control` takes a destination's id. It counts from when the rule's split was last set; a rule last changed before 1.9.80 needs `--time-from` for the day after. A rule with one destination is refused with a hint to add a second with `rotator rule-update` |
| `p202 rotator send-to-winner <rotator_id> <rule_id> --winner <destination id>` | The same for a rotator rule's destinations (`POST /rotators/{id}/rules/{ruleId}/split-test/winner`); `--time-from` counts the test from a later day, as the one it was read with |
| `p202 rotator test-plan <rotator_id> <rule_id>` | How big a rule's split test has to be, read like `landing-page test-plan` (`GET /rotators/{id}/rules/{ruleId}/test-plan`). A rule sending visitors to one destination is refused with a hint to give a second a weight |
| `p202 rotator price-test <rotator_id> <rule_id>` | A rule's destinations read as a price test, like `landing-page price-test` (`GET /rotators/{id}/rules/{ruleId}/price-test`) |
| `p202 report summary` | Performance summary. `--compare previous` answers the window before as well, under `previous` with its bounds (today against yesterday so far, this month against last month to the same day, last30 against the same span 31 days earlier to the same time, so both are equally long, dates as the same number of days before); a table shows the two windows as rows with each one's length in days, which differ only for a calendar unit against a shorter one. Not with `--profiles`/`--all-profiles`/`--group` |
| `p202 report client` | A window written up for a client against the one before (Analyze › Client Report): a headline, what happened, why, the campaigns behind it, what is worth knowing and up to three next steps, as text to paste; `--html` prints a standalone HTML document to save or print to PDF, `--json` the parts behind it. Covers last month with no window; `--period` (not `alltime`) or `--time-from` and `--time-to` choose another. `--show` is `all` or `real` (filtered clicks left out, as the Overview under Show: real), and the report says which. A window within 30 days of now whose late sales are not 95% in is read at what it is expected to reach and marked not final, calling nothing; a campaign is named to cut or grow only past Holm's step-down at 5% across the campaigns compared. `--goal cpa\|roas` with `--target` in its unit, `--client`, `--prepared-by`, `--conversion-word`, and the filters the other `report` commands take |
| `p202 report groups` | The Group Overview: traffic grouped by up to four dimensions (`--by ppc_network,campaign,keyword`), nested, every group with its totals; the clicks a level has no value for are its `[no …]` row (`[not converted]` at `goal`, `match_method` and `transaction`), so a group is the sum of its rows. `--json` is the tree; the table, CSV and `--ndjson` are one row per group, marked by level, then a Total row |
| `p202 report channel-mix` | What each traffic source's spend adds to total sales beyond its own clicks' credit (`GET /reports/channel-mix`, 1.9.80 and later): a weekly model of the account's complete weeks before this one (`--weeks`, 20 to 156, default 104) with each source's credited sales, the sales its spend adds, its average return and its next $1's return with an 80% range from a block bootstrap (on test weeks with a known answer it held the true return about 8 times in 10), a verdict and the suggested weekly spend. A source whose spend follows or moves with sales reads `follows your sales` or `moves with sales` and is given no budget; the last weeks whose sales are still coming in are left out. `--margin` (a gross margin percentage, up to 2 decimals) sets break-even and the budget move; `--sales revenue\|conversions` what counts as a sale. Values the server would refuse are refused before any request. Takes the report filters but not `--period` or `--ppc-network-id`. The table is one row per source; stderr says the share from paid traffic, the move, the fit and each warning; `--weekly` lists each week's sales split into base and paid traffic; `--json` the whole answer. A server without the endpoint answers 404, and the hint names the version and `report timeseries --interval week --group-by ppc_network` |
| `p202 report refused-sales` | Sales from visitors who refused tracking (`GET /reports/refused-sales`, 1.9.80 and later): how many and how much, by day and the campaign the pixel names, with nothing of the visitor kept. In no other report, and not to be added to an ad's results. Takes `--period` or `--time-from`/`--time-to`, `--aff-campaign-id` and `--limit`; the totals are printed under the table |
| `p202 report breakdown` | Performance by dimension, including the Analyze pages' `ip`, `referer` (domain), `referer_url`, `device_type`, `c1`-`c4`, `utm_*`, `rotator`, `rotator_rule`, `rotator_rule_redirect` and `publisher` (the publisher a publisher link credited the click to), `agent`, `agent_kind` and `agent_proof` (the AI agent a click came from, whether it acts for a person, and whether its address proves it), `chatgpt` (a visit from ChatGPT: your ad, or unpaid), the Group Overview's `goal`, `match_method` and `transaction`, and `var:<parameter>`, a traffic source's custom variable by its URL parameter; rows tied on `--sort` come in id order, so `--offset` paging neither skips nor repeats a row. Every report command takes the Analyze pages' filters: `--text-ad-id`, `--region-id`, `--isp-id`, `--browser-id`, `--platform-id`, `--device-type`, `--method-of-promotion`, `--show all\|real\|filtered\|filtered_bot\|leads`, `--keyword` (contains), `--ip` (exact), `--referer` (contains), `--agent-id` and `--agent-kind person\|crawler\|unknown` (several separated by commas), `--chatgpt paid\|unpaid`, and the periods `last14`, `thismonth`, `lastmonth`, `thisyear`, `lastyear`, `alltime` beside `today`, `yesterday`, `last7`, `last30`, `last90` (calendar periods start at the account's midnight). An unknown filter, value or `--sort` is a validation error naming it. One answer is one page (`--limit`, default 50, at most 500): `--json` carries the server's `truncated`, `limit` and `offset`, each `--ndjson` line `truncated: true`, and a table a stderr note naming the next `--offset` when rows remain; `analytics` answers the same way. `--goals 12,13,14` adds each row's goal funnel (reached, rate, step rate and drop-off per step) |
| `p202 report account-health` | A Google Ads account export checked against 55 rules, from `POST /reports/account-health`: `--file export.csv` (or `-` for stdin, or `--export` with the text; at most 4,194,304 bytes of UTF-8). `--ppc-network-id` judges the waste on the sales Prosper202 tracked from that traffic source instead of Google's count, over the export's dates (read in `--export-time-zone`, the Google Ads account's zone, else the Prosper202 account's) or `--time-from`/`--time-to`/`--period`; `--ppc-account-id` names the account, and without it the account the export's Account or Customer ID column names is read when it is one of the source's, else every account. A keyword, search term or campaign that spent with no sales is flagged only when that is beyond chance at the rate of the rows counted the same way (Benjamini-Hochberg, 5% false discovery rate), expected on the share of its clicks Prosper202 saw, and its money (`likely_waste`) is its spend less what it is still likely to be worth. The text output is the score, the totals, what was matched and the fix list; `--json` is the whole answer, each check with its `status` (`pass`, `review`, `fix`, `not_checked`, `not_applicable`) and `judged_on`. A missing or unreadable file, an id that is not a whole number from 1 to 16777215, an account, dates or `--export-time-zone` without a source, and `--export-time-zone` with `--period`, are refused before any request; a server without `features.account_health` gets a hint naming 1.9.80. Nothing is stored or changed in Google Ads. The connector's `report_account_health` (listed by `get_more_tools`) is the same, taking the export's text |
| `p202 report breakeven` | Break-even CPC per row of one breakdown page (`--limit`, `--offset`, most clicks first), ranked by margin within the page; `truncated` and the note as `report breakdown`. Each row's `verdict`: PROFITABLE (margin 0 or more), OVER-BID (the average CPC is over break-even), NO-CONVERT (cost and no conversions), NO-COST (conversions on clicks with no recorded cost, which say nothing about the margin) or NO-DATA (neither) |
| `p202 report claims` | What each ad platform claims beside the conversions Prosper202 counted from its traffic source, from `GET /reports/claims`: `--claimed-conversions 3:480,5:260` (required; traffic source ids from `p202 ppc-network list`), `--claimed-revenue` and `--claimed-view-through` in the same `ID:NUMBER` form for sources claimed, `--click-only` to take view-through out first, and every report filter but `--ppc-network-id` (the claims name the sources). Each row has `over_claim` (claim ÷ Prosper202's count), `extra_conversions`, `likely_share` with its low and high bounds, and CPA and ROAS on the claims and on your own figures; `totals.verdict` is `over`, `under`, `matches` (within 3%) or null with no conversions. A malformed entry, a source named twice, more than 20 sources or a list naming a source `--claimed-conversions` does not is refused before any request. A table shows the comparing columns (`--wide` for all) and a note with the totals. Nothing is read from any ad platform. The connector's `report_claims` (listed by `get_more_tools`) is the same |
| `p202 report test-plan` | How big a split test that does not exist yet has to be (`GET /reports/test-plan`): `--baseline 3.2` (the rate now, a percent) and `--visitors-per-day 4000` are required; `--variants`, `--weights 70,30` (control first) or `--per-variant`, and the plan flags of `landing-page test-plan` are optional. Each is refused before any request when out of range |
| `p202 report bids` | A campaign's target bids from what a customer is worth over their lifetime (`--aff-campaign-id`, required): target and most CPC and cost per customer, payback months, the CPC and CPM per ad platform, each traffic source's CPC against its target, and which figures move the target most (`GET /reports/bids`; Analyze › Target Bids). Every figure is measured from the campaign or defaulted, and each says which (a measured conversion rate is shrunk toward the account's and taken at its 20th percentile, churn at its 80th; under 10 sales a CPC is `too_few_sales`, not judged; a CPM is shown only for platforms saved with their CTR); `--model`, `--order-value`, `--gross-margin-pct`, `--monthly-churn-pct`, `--repeat-orders-per-year`, `--horizon-months`, `--payment-fees-pct`, `--refund-rate-pct`, `--fixed-cost-per-customer`, `--conv-rate-pct`, `--close-rate-pct` and `--keep-profit-pct` override one for this answer, and `--current-cpc` the CPC compared. Not enough to work it out (no order value, no leads) is a validation error naming the flags to give |
| `p202 campaign economics get\|set <campaign_id>` | The figures `report bids` reads for a campaign, saved (`GET`/`PATCH /campaigns/{id}/economics`, Setup's): `set` takes the same flags as `report bids`, `--platform name,ctr_pct[,converts_pct]` (repeat; replaces the list) and `--clear order-value,gross-margin-pct` (or `platforms`, `all`) to go back to measured or default (cleared platforms are none: no CTR is assumed) |
| `p202 report geo` | How sure each location's results are, from `GET /reports/geo` (servers that list `features.report_geo`, 1.9.80 and later): each country, region or city (`--level`, default `country`) with cost or sales, its cost per sale (`--metric cpa`, the default) or return on spend (`--metric roas`) shrunk toward its country's (a region or city) or the account's (a country; `model.shrunk_toward`), with sales that vary more than a steady rate counting for less (`model.dispersion`), `estimate_low` to `estimate_high` (10th to 90th percentile), `chance_beats_target`, a `class` (`scale`, `keep`, `early`, `pull`, `exclude`) and the `bid_adjustment` it earns (0.25 is +25%). Below 10 sales in the account every location is `early`; under `--metric roas` a location needs 10 sales of its own to be `scale`. The target is break-even where the sales carry income and the account's own where they carry none, unless `--target` is given (`model.target_basis`); a bid change stops where the next unit of spend just earns the target; a city row is a city in one region (`region_name`); `--max-increase` (10 to 300, default 50) caps a scale's bid increase. Traffic GeoIP could not place is summed under `unplaced`, not judged. A keep or early location carries a test budget: `call_at`, the total spend by which it is likely called (`call_toward`: `scale` or `pull`), and `stop_at`, the total spend with no more sales at which it is pulled back. `--compare previous` adds each location's `previous_class` from the window before. A table shows the judging columns and a note with the target, the spend to scale and to pull, what the pull and exclude spend bought (with the sales still to come) and would likely have bought at the winners' pace (`totals.move_to_scale`), and how many locations changed class; `--export google-ads\|microsoft-ads\|exclusions\|budget-moves\|all` prints the lists to paste: a bid adjustment is the change from the location's bid now, and an upload replaces its adjustment, so where it has one enter (1 + now) x (1 + change) - 1; a city with no region in a country with regions (`ambiguous`) is left out, and when the cost is more than one traffic source account's there are no lists and `exports_withheld_because` says why (`--ppc-account-id` for one account's). Nothing is changed on any platform. A server without the report answers 404 and the hint names the upgrade and `report breakdown --breakdown country`. The connector's `report_geo` (listed by `get_more_tools`) is the same |
| `p202 destination geo-bids <id> --campaign <ID>` | Writes `report geo`'s calls to one campaign of a connected Google Ads destination's account (`POST /destinations/{id}/google-ads/geo-bids`, servers that list `features.google_ads_geo_bids`): the recommended percentage applied once to the effective bid for each location judged `scale` or `pull`, an exclusion for each judged `exclude`. Targeting is never widened; Smart Bidding campaigns take exclusions only. Takes `report geo`'s window, filters, `--level`, `--metric`, `--target` and `--max-increase`, and the traffic source Google sends (`--ppc-account-id`, `--ppc-network-id`) or `--all-traffic-sources` (a source covering more than one traffic source account's cost is refused, as `report geo` withholds its lists then; with `--all-traffic-sources` the pooled figures are written with a warning). `--dry-run` changes nothing and prints the changes, what is left alone and why, Google's check and a `plan`; the same command with `--plan <plan>` applies it, and answers 409 if the campaign coverage, traffic source selection or report figures changed since preview. If the existing location hierarchy cannot be verified, the plan is withheld. A fresh preview skips recommendations already applied to the same report observations. After a 502 with `details.reason` `unconfirmed`, use `--dry-run` to check the earlier attempt. While `verification_pending` is true, that campaign cannot receive new changes. `--staged` is refused. `p202 destination campaigns <id>` lists the campaigns and which take bid changes. |
| `p202 report fatigue` | Ad fatigue, from `GET /reports/fatigue` (Analyze › Ad Fatigue): each ad's rate over its last 28 days (the latest days counting most) against its launch and against every other ad on the same days, judged on the install's own data. An ad is the spend ledger's (`--by ad`: clicks per impression, sales tied by `ad_id`; the default when imported spend has impressions and no filter is given, and it takes no click filter) or what the click carried (`--by utm_content`, `c1` to `c4`, `text_ad`: sales per click). Each ad gets a `status` (`worn`, also for a rate that stepped down to half or less and stayed there; `over_target` when it is past the target and not falling; `wearing`, `holding`, `rising`, `thin` with too little data, `off` when stopped; `wearing` takes the ad falling on its own two days running), `change_per_week` with `chance_falling` (its own trend, beyond the account's), `crosses_target` (the day its cost per sale crosses `--target`, default the revenue per sale, or with no revenue the average cost per sale plus 20%; `target_basis` says which) and `new_ad_live_by` (`--lead` days before, default 5, at most 60). The window is the 30 days before today unless `--period` or `--time-from` says otherwise; today is left out while its sales come in (`today_left_out`), and a window that starts today is refused. At most 500 ads are read (`truncated`). A table shows the judging columns and a note with what is worn and what the wear cost in the last 7 days. Nothing is changed on any platform. The connector's `report_fatigue` (listed by `get_more_tools`) is the same, with no learning write. The CLI can refit the account model with `--learn` |
| `p202 report losers` / `report winners` | Breakdown rows to cut (`CUT`: spend with no conversion, or a CPC above break-even) or to scale (`SCALE`: profitable and converting), checked against the attribution report: every row is classified, read 500 a request up to the 5000 with the most clicks. `total_clicks`, `total_leads`, `total_cost`, `total_net` and `avg_cpc` are the breakdown's, as `report breakdown` shows them (only the table rounds); `--payout` adds `payout` and `payout_net` (sales × payout − `total_cost`, what the rows are classified and sorted on) and leaves `total_net` the breakdown's. `--json` always has `truncated`, `true` when the answer covers only those 5000 (a table's note says so). On a server that lists `features.report_waste` (1.9.80 and later), `losers` reads `GET /reports/waste` for the same window, filters, clicks (`--show`, all by default as in the breakdown) and breakdown and adds each row's `sure_over_target` (how sure the waste model is, to 99%, that it loses money) to the row and its `reason`; `--min-sure` (default 90, 0 lists every row) holds back the rows it is less sure of, and a stderr note counts them. It is applied to each row on its own, so at most 100 − `--min-sure` percent of the rows listed (10% at the default) are expected to be within break-even, and fewer since most are surer; `report waste` chooses its waste rows together instead, as many as keep that share at one in ten. A server without the report, a key whose role may not read campaign data, a period the model cannot judge without `--payout` (no recorded revenue to value a conversion, or revenue recorded in more than one currency), or `--max-cpc` (a cost per click the model does not judge) lists the rows without odds and a note says why; `--min-sure` with `--max-cpc` is refused. A row credited in more than one currency has no first-touch ROI and is not checked (`attribution_checked: false`), unless its revenue in the account's own currency covers its cost by itself and no other amount is negative: `first_touch_roi_at_least` is then that revenue's ROI, `reason` says so, and the row is judged by it |
| `p202 report waste` | Wasted spend, from `GET /reports/waste`: each row of `--breakdown` (default `keyword`; `c1` to `c4` or `referer` for placements) judged on the install's own conversions and revenue, late sales included, with `sure_over_target` (the odds its true cost per conversion is above the target, from a prior learned from the breakdown's rows, each row judged by one fitted without the fifth of the rows it falls in, and read at its cautious end, so a row with little spend starts as a typical row), `action` (`cut` for a row none of whose clicks converted, else `bid_down` by `bid_adjust` percent, sized at the 75th percentile of the row's rate, so a row that converted is on no list that stops its traffic; null under 70% sure), `sure` and a `verdict`: `waste` for the largest set of rows, surest first, expected to hold at most one in ten within the target (`totals.false_share`), each with matured spend (`matured_cost`, the spend whose sales are in by the account's click-to-sale delay, `delay`) of at least its target cost per conversion; `watch` for any other row 70% sure; `winner`; `ok`. Only real clicks are judged unless `--show` says otherwise (the owner's own, filtered and repeat clicks are left out), and a row whose left-out clicks converted is not cut. The target is break-even on recorded revenue unless `--target-roas`, `--payout` or `--target-cpa` (alone) is given. `overspend` is a row's expected overspend, and `totals.wasted` adds it for the waste rows only. `--verdict` and `--limit`/`--offset` choose the rows listed; the totals and lists cover every row judged (the 5000 costliest; `truncated` says there were more). No exact negative keyword is offered that would also block a row past that cut, and a truncated search breakdown of more than 100000 rows has no exact list. A table shows the judging columns (`--wide` for all) and a note with the money wasted; `--fixes` prints, per `--platform` (`google`, `meta`, `tiktok`, `microsoft`), the exclusion, negative keyword, pause and bid lists to paste, each with where it goes and what it saves. Nothing is changed on any platform. The connector's `report_waste` (listed by `get_more_tools`) is the same |
| `p202 report bot-clicks` | Every click in the window (default the last 30 days) scored for bot likelihood, from `GET /reports/bot-clicks`: `--targets US,CA` (the countries you buy traffic for), `--cpc` (for clicks with no cost), `--place-by referer\|c1\|…\|utm_term`, `--platform google\|microsoft\|meta\|tiktok\|other` (default `google`), `--account` (for the review request) and `--limit` (1 to 500, default 50), plus every report filter. The table lists the flagged addresses, costliest likely ones first (`--placements` for the placements), with a stderr note on the likely and suspect clicks and their cost. `--print request\|exclusions\|placement-exclusions` prints the review request, the addresses to exclude or the placements to exclude, one entry a line. Unless narrowed to a traffic source (`--ppc-account-id`), the figures cover every traffic source, and the note says so (on stderr under `--print`, so stdout stays the list). Nothing is sent and nothing is changed on any platform. An older server's 404 names the upgrade. The connector's `report_bot_clicks` (listed by `get_more_tools`) is the same |
| `p202 report hour-by-day` | Each hour of each weekday judged against a target, from `GET /reports/hour-by-day`, in the account's timezone: `--metric cpa\|roas\|conv_rate\|epc` (default `cpa` with cost, else `conv_rate`), `--target` in the metric's unit (needs `--metric`; default the average), `--max-increase` (percent, default 50) and `--same-every-day`, plus every report filter. The table is the bid adjustment per day and hour (`off` to switch an hour off, blank for no change, `-` for an hour with no cost, or no click-throughs for `conv_rate`, which is not judged, gets no bid and is left out of every paste) with a stderr note on the hours missing the target and switched off; `--wide`, `--fields`, `--csv` and `--ndjson` give the 168 hours with every figure (`chance_worse`, `verdict`, `estimate`, `bid_adjust`). `--paste google\|microsoft\|meta` prints that platform's schedule to paste. A bid moves only where the hour is 9 in 10 likely to be at least 10% better or worse than the average. Recent hours with sales still to come count at the share of their sales already in (`share_arrived`, from the delay `report late-sales` measures; `late_sales` in `--json`), and the note says how many. With no `--period` or window it reads the last 28 whole days (`window.defaulted`), and the note says so. Nothing is changed on any platform. A window it cannot judge prints why; with `--paste` that is an error (exit 1, nothing on stdout). So is `--paste` on a window that does not reach every hour of the week (counted from the first click with exposure when the campaign began inside the window, and to the last when it stopped inside it): a schedule from part of the week would switch off the hours it never saw, so the answer has none and the note says which hours were missed. The connector's `report_hour_by_day` (listed by `get_more_tools`) is the same |
| `p202 report crosstab` | One `--metric` across two dimensions (`--rows`, `--cols`): the `--limit-rows` (default 20) row values with the highest `--metric`, ranked by the server over every row, each with every column value up to 5000. Each cell is the breakdown's figure for that row and column, as the server sent it; `truncated: true` (and a note) when rows or columns were left out |
| `p202 report timeseries` | Performance over time (`--interval hour\|day\|week\|month`), oldest bucket first, at most 2000 buckets. A series the server cut has `truncated: true` and `limit` in `--json`, and stderr warns with the last bucket returned and a hint to narrow `--time-from`/`--time-to` or use a coarser `--interval`; 2000 buckets from a server that predates the flag get the same warning as "may be missing". `--group-by campaign\|aff_network\|ppc_network\|ppc_account\|landing_page\|country` answers a series per value, each row carrying `group_id` and `group_name` (null for clicks with none, so a period's rows add up to it ungrouped); each group's row counts against the 2000, and a cut leaves out its last period whole |
| `p202 report pacing` | Where this month's spend lands at today's pace (`GET /reports/pacing`, 1.9.80 and later), from the account's own last 63 days through yesterday, today counting as a day left: spend, conversions and cost per sale so far and at month end with the 10th to 90th percentile range (about 8 months in 10 land in it); sales still to come on recent clicks count in the conversions and cost per sale, and days the spend data has not finished are forecast. With no `--budget`, stderr names last month's spend as one to try. `--budget` adds the chance the month passes it and the average daily budget to set for the days left, `--target-cpa` the daily spend that keeps the month at that cost per sale (it sets the daily budget where it binds first), `--platform none\|google\|microsoft\|meta` that platform's caps on a day and the month, and `--daily-budget` the one set now, which caps the forecast. Money flags take digits with up to 2 decimals, above zero, and are refused before any request otherwise. Takes the report filters but not `--period`. The table is the figures; stderr says the verdict, the daily budget and its warnings, and the target in words; `--schedule` (needs `--budget`) lists the spend to expect each day left; `--json` the whole answer. A server without the endpoint answers 404, and the hint names the version and `report timeseries --period thismonth --interval day` |
| `p202 report budget` | Budget returns curves, from `GET /reports/budget-curves`: a curve per traffic source account (`--group-by campaign\|ppc_network` for the others) of what a day's spend brings back in revenue (`--goal conversions`, or conversions when nothing has revenue or it is in more than one currency), each sale on the day its click was bought, late ones included, fitted to the install's own days (the last 42 ending yesterday, or 14 to 90 with `--period` or `--time-from`/`--time-to`). Today's budget (the last 7 days' average, or `--budget` in total) is moved to where the next unit of spend brings most, at most `--step` (default 0.2) of a source's budget a step: each row's `today` is what it spends now, `at_budget` its share of `--budget`, `new` one step when the verdict is `move` (`at_budget` otherwise, and no step goes past 1.5 times its highest day seen), `returns` what other budgets are likely to bring, and `gain` (`gain_low` to `gain_high`) and `chance_better` what one step is likely to add. `verdict` is `move`, `keep`, `not_enough` or `no_spend`; a source with too few days keeps its budget (`state`, `note`, `ready_in_days`). Each source is held to a break-even, `--break-even` (revenue back per dollar, default 1; 2.5 at a 40% margin) or with `--goal conversions` `--max-cpa` (no default): `break_even_spend` is where its next dollar stops paying for itself and `action` is `scale`, `hold` or `cut` to `action_to`: cut only when, even if its returns stay flat, the next dollar very likely brings less than 90% of the break-even, scale only when, even if they fall off fast, it very likely brings more than 110% (`chance_pays` is how sure its fitted curve alone is). `advice` is the one thing to do first: `spend_less`, `move`, `adjust`, `vary_spend` (change `vary_spend_of` by about 20% for a week), `wait`, `needs_max_cpa`, `not_enough`, `keep` or `no_spend`. The 20 costliest sources are planned and `left_out` counts the rest. A table shows what to do with each source in money under plain headers (`--wide` or `--fields` for the server's fields; `--csv` keeps the fields of what to do) and a note with the advice. Nothing is changed on any platform. The connector's `report_budget_curves` is the same |
| `p202 report late-sales` | Sales still to come for the recent days (`GET /reports/late-sales`, 1.9.80 and later): for each day of `--days` (1-60, default 14, today included, in the account's days) the sales seen, the sales expected once its clicks have had `--horizon` days (3-120, default 30) to convert, a 10th-90th percentile range (`sales_low`, `sales_high`), and cost per sale and ROI both as seen and as expected. Each traffic source's delay is measured over the `--history` days (7-365, default 90) before the horizon; a source with few sales leans on the account's delay and the account's on `--fallback-curve fast\|days\|trial\|long`, and each curve's `basis` says which (`measured`, `blended`, `account`, `preset`). Takes the report filters but not `--period`. The table is a row per day then Total; `--by-source` a row per traffic source with its delay; `--json` the whole answer. Stderr notes a delay with nothing measured, measured sales later than the horizon, and an estimate not known yet: with no older clicks to measure a rate on and clicks too young to measure their own, the expected figures are empty (`estimate_known` false), never 0. No row expects more sales than it has clicks. A server without the endpoint answers 404, and the hint names the version and `report timeseries --group-by ppc_network` |
| `p202 autopilot suggest` | Next week's moves per traffic source account, for any ad network, from the reports, the spend ledger and the conversion ledger; it changes nothing and calls no AI (see [Autopilot](#autopilot-suggest-next-weeks-moves)) |
| `p202 report breakeven\|losers\|winners` | Each breakdown row priced against a break-even CPC: `--max-cpc`, or a payout × the row's conversions per click, the payout being `--payout` (losers and winners) or that of the campaign `--aff-campaign-id` names, read from `GET /reports/payout` where the server lists `features.report_payout` (1.9.80 and later), so a Campaign optimizer, which has campaign data but not Setup, runs these and `campaign optimize`; an older server answers it only from the Setup record (`GET /campaigns/{id}`), and the refusal's hint names the upgrade and `--payout`. A campaign payout that cannot be read (a 5xx, a refused key or role, no such campaign, an unreachable server, an answer without `aff_campaign_payout`) fails the command with its category, exit code and hint before any row is read; it never reads as 0. Rows JSON cannot carry (a figure too large to compute with) fail the command, exit 4, with nothing printed |
| `p202 attribution model list` | List attribution models |
| `p202 attribution breakdown` | Attributed conversions, revenue, cost and ROI by a dimension. `--model` and `--compare-model` take an id or a type (`first_touch`); `--ppc-network-id`/`--ppc-account-id` count one traffic source's clicks only; `--sort` orders the rows before `--limit` and says when the report had more than the 1,000 it sorted |
| `p202 attribution journeys list` | The conversions a traffic source was part of, newest first: `--touched-by ppc_account:<id>` or `ppc_network:<id>`, `--limit 5` |
| `p202 attribution export create` | Queue a multi-touch export: every group of a breakdown as CSV, now or at `--run-at`, optionally POSTed to an https `--webhook-url` (signed; public addresses only, pinned, no redirects). `export list`, `get` (`webhook_delivery` says whether the webhook took the file), `download <id> --output file`, `retry` (a failed export, or a file its webhook did not take), `delete` |
| `p202 app postbacks list` | List received SKAdNetwork and AdAttributionKit postbacks (`--registration-id`, `--protocol skan\|aak`, `--conversion-type`, `--ad-interaction-type`, `--signature valid\|invalid\|unverifiable\|development`; `app postbacks get <id>` for one). `--redownload` and `--fidelity-type` are SKAdNetwork's spellings of the same two filters and match both protocols — `--redownload 1\|0` selects `conversion_type` `redownload`\|`download`, `--fidelity-type 1\|0` selects `ad_interaction_type` `click`\|`view` — but only `--conversion-type` can name `re-engagement`, so prefer the neutral pair |
| `p202 app report` | The app report: Apple's postbacks with SKAN decoding by default (as before Android), Android installs with `--platform android`, both with `--platform all` (totals in `meta.totals`: `{ios, android, combined}`). `revenue` is in the account's `currency`; what Android installs earned in another currency is in `other_currencies`, on its row and for the whole answer in `meta`, and is never added. Any platform groups by `day\|registration\|platform`; iOS also by `ad-network\|source\|country\|version\|protocol\|conversion-type`, counting unique trusted postbacks and every trust class beside them; Android also by `campaign\|match-state\|integrity-state\|ctit-flag\|goal` (the funnel), with `--match-state`, `--integrity-state`, `--trusted`, `--test`, `--aff-campaign-id`, `--ctit-flag short\|ok\|long\|unmeasured`, `--fast-goals 0\|1` (rows carry `ctit_measured`, `ctit_short`, `ctit_long`, `fast_goals`). A grouping or filter one platform lacks is refused before any request, naming the `--platform` to use. A day report with no `--time-from` covers the whole retained history: it returns the newest `--limit` populated days however far back they sit, and sets `meta.groups_truncated` when older ones were cut |
| `p202 app link <registration-id>` | The store link a campaign advertising the app should send its clicks to (Android: with `[[p202_install_token]]`), and with `--campaign-id N` whether that campaign is ready and what is missing; `--apply` sets the campaign's offer URL and, for Android, links it to the app |
| `p202 app notifications` | The traffic-source postbacks app installs' goals queued, one row per pixel URL, with `meta.summary` counting each status (`--registration-id`, `--status pending\|sent\|failed\|cancelled\|suppressed`, `--kind reached\|correction\|retraction`, `--time-from/--time-to`) |
| `p202 app list` | Registered apps, iOS and Android (CRUD; `app create --store-link <App Store or Google Play link>` registers from a link the server reads, or `--app-key`; registering claims the app's postbacks; `--accept-test-signals 1` trusts AdAttributionKit development-signed postbacks while integration-testing; `--platform ios\|android` narrows the list; Android fraud limits on create and update: `--ctit-min-seconds`, `--ctit-max-seconds`, `--install-cap-per-minute`, `--event-cap-per-minute`, `--fast-goal-seconds`, `--fast-goal-policy count\|hold`, see [Android installs §10](../api/24-android-installs.md#10-fraud-limits)) |
| `p202 app encoding list` | SKAN encodings (CRUD; `--registration-id` names an iOS registration, `0` the account-wide set; `--goal-id` the goal the value means — any goal a device can reach, since the iOS SDK evaluates it on the device, so none counting from the click — `--revenue-override` its tiered revenue; drives both reports and the runtime schema. Every edit keeps the old meaning: for 48 days the report counts a value whose meanings disagree as `ambiguous_encoding`) |
| `p202 goal list` | Goals, versioned (`goal create --campaign-id\|--registration-id\|--account` from quick flags — `--name --event --where "level gte 3; country in US,CA" --count --sum-prop --sum-gte --after --within-days --within-from --repeat --repeat-max --value --value-from-property --no-value` — or `--definition`/`--file`; `goal update <id>` changes only the parts its flags name, as a new version; `goal versions`, `goal outcomes`, `goal validate`, `goal evaluate --file`, `goal reevaluate <id> [--apply]`, `goal campaign set\|list\|remove` to count a goal on other campaigns and pay for it there (`--not-payable` counts it without paying; `all` in place of the campaign id counts an account goal on every campaign); `goal delete` archives) |

PurLink goal events are separate per-offer subjects. Use `p202 goal outcomes ID --subject-type purlink` and `p202 goal reevaluate ID --subject-type purlink`; paginate with `--after` from `next_after`. Re-evaluate ordinary click subjects separately when both types are present.

| `p202 event send` | Report a click's web events, evaluated by its campaign's goals: `--click-id --name --id` (your id: resending it is recorded once) with `--revenue --transaction-id --occurred-at --props '{…}'`, or `--file` of events; `--idempotency-key`, `--staged` (see [web events](../api/23-events.md)) |
| `p202 app install list <registration-id>` | An Android registration's installs with their match state and reason (`--match-state`, `--trusted trusted\|refuted\|unvouched`, `--test 0\|1`, `--click-id`, `--time-from/--time-to`; `app install get <id> <install-uuid>` for one). `app install token <id> --click N` shows a click's install token and store link; `app install simulate <id> --click N` posts the install the SDK would send for that click and prints the answer (`--install-uuid` to replay one, `--test`; refused under `--staged`, since the public intake records at once). `--integrity-state` filters by Play Integrity verdict, `--ctit-flag short\|ok\|long\|unmeasured` by click-to-install time |
| `p202 app integrity status <registration-id>` | Play Integrity for an Android app: its mode, its service account (never the key), verdict counts and today's decodes. `app integrity credential set <id> --file key.json` sets or rotates the service account (read from a file or stdin, never a flag value; refused under `--staged`); `app integrity credential clear <id>` deletes it (confirms unless `--force`; refused while the mode is observe or require, or while installs still wait for a verdict). The mode is `app update <id> --integrity-mode off\|observe\|require --integrity-cloud-project-number N`; observe and require need both the credential and the project number, which can be replaced but not cleared |
| `p202 app schema <registration-id>` | Show the app's schema document exactly as devices fetch it (`app rotate-token <id>` replaces the app token) |
| `p202 app verify` | Verify a postback's Apple signature — SKAdNetwork, or AdAttributionKit when the body carries a `jws-string` (stores nothing). Reads the postback from `--file <path>`, or from piped stdin when `--file` is omitted or given as `-`; with neither (stdin still a terminal) it fails naming both forms instead of blocking on a read that never returns |
| `p202 ltv offer-pools compare` | Explain changes across customers with `--file policy.json`. Continue with `--after` and `--revision`. Each page includes the count with no offer. |
| `p202 ltv offer-pools show` | Read the policy and catalog, preview an unsaved policy for a customer, then apply it with the revision you read. Use the same pool key for next-offer reads and delivery. |
| `p202 ltv summary` | Customer lifetime value reads: `summary`, `customers [id]` (`--search`, `--segment repeat\|subscribers\|at_risk`, `--all` pages at 500), `breakdown`, `predict`, `payback` (payback months and LTV:CAC per traffic source with likely ranges and a verdict; `--gross-margin-pct N`, else the margin saved on Analyze › Payback, `--by ppc_network\|ppc_account\|campaign`, `--other-spend`, `--horizon-months`), `cohorts --months 1-24`, `curves` (retention and lifetime value by first-payment month, with ranges; `--by cohort\|ppc_network\|ppc_account\|campaign`, `--months 2-60`, `--gross-margin-pct`, `--discount-rate-pct`), `products`, `mrr`, `subscriptions`, `companies`, `abm`, `engagement <customer-id>` (under `--json` one object, `{"engagement": …, "next_offer": …}`, each the API's answer whole; if either read fails nothing is printed and the exit code is that failure's). `--cf key=value`, `--cf key.min=N`, `--cf key.max=N` (at most 3) filter summary, customers, breakdown and predict by custom field |
| `p202 ltv customer upsert` | Customer records: `upsert` (`--customer-ref` creates or finds, `--customer-id` updates), `update <id>`, `merge <target> --from <source>` (asks; `--force`), `erase <id>` (GDPR erasure: personal data, aliases and field values go, revenue stays; `--dry-run` lists both, asks otherwise), `alias add <id> --type --value`, `alias remove <id> <alias-id>`. Record flags `--first-name … --country`, `--field key=value`, `--alias type=value`; a flag given `""` clears that field, one not given is left alone |
| `p202 ltv company create` | Company (ABM account) writes: `create --name [--domain]` (409 names the one that exists), `update <id> [--name] [--domain ""]`, `merge <target> --from <source>`, `delete <id>` (refused while customers are attached; `--dry-run` says why under `refused`) |
| `p202 ltv revenue record` | Ingest from other systems: `revenue record` (`--amount`, `--event-type purchase\|one_time\|refund\|chargeback\|adjustment`, `--item`/`--items-file`, `--idempotency-key`), `engagement-event record --event` (ABM events, not `p202 event send`), `subscription upsert --external-sub-id --amount` and `subscription event <external-sub-id> --type renewal\|cancel\|refund`, `product upsert`, `next-offer impression <customer-id> [--campaign-id]`. Each names its customer with `--customer-id` or `--customer-ref`. An `--idempotency-key` (a subscription event's `--transaction-id`) replays only the request it recorded: a different one under it is exit 1 naming the key and what differs |
| `p202 ltv fields list` | Account settings: `fields list\|create\|update\|delete` (custom fields: `--key`, `--type`, `--option` for select), `webhooks list\|create\|deliveries\|revive\|delete` (`--url https://…`, `--events` from the known list or `*`; the secret is printed once; `deliveries <id> [--status] [--limit]` is the delivery log with each attempt count and last response or error, never the secret; `revive <id>` makes a dead webhook active again and sends what it missed in the last 7 days, `--requeue=false` for new events only), `integrations list\|create\|delete` (`--provider`, `--config '{…}'` or `--config-file`). Every LTV write refuses `--staged` (the server stages none); every delete takes `--dry-run`, `--force` and `--ids` |
| `p202 ltv product update` | Catalog products by id: `update <id> [--name] [--sku ""] [--price ""]` (only the fields given; `""` clears sku and price; the name cannot be blank) and `delete <id>` (refused, exit 1, while order line items name the product; `--dry-run` says so as `refused`) |
| `p202 forecast` | Forecast future metrics from historical data |
| `p202 dashboard` | Overview of clicks, conversions, revenue, cost, profit, ROI |
| `p202 analytics` | Grouped performance analytics shorthand |
| `p202 user list` | List users |
| `p202 change list` | Review staged writes awaiting approval |
| `p202 agent-guard show` | The AI agent limits (Account › AI agent limits, `GET /agent-guard`): on or off, which keys they hold, dry run or enforce, the caps and steps, what waits for a person, the kill switch and what it paused, and spend today and this month against the caps. Limits you never saved are the starting ones, and in force. `set` reads the limits and saves them whole with only what its flags change: `--enabled 0\|1`, `--applies-to ai_connections\|api_keys`, `--mode dry_run\|enforce`, `--currency`, the caps (`--daily-cap`, `--monthly-cap`, `--campaign-cap`), steps (`--max-budget-step`, `--max-bid-step`, `--max-budget-cut` in percent, `--max-changes`, `--cooldown-hours`), approval (`--ask-any-raise 0\|1`, `--ask-over`, `--ask-new-spend 0\|1`), kill switch (`--target-cpa`, `--cpa-multiple`, `--kill-hours`, `--min-spend`, `--roas-floor`, `--pause-hours`), `--spike-multiple`, or a whole policy from `--policy-file` (`-` for stdin); a value that is not a plain number is refused before any request. `kill` and `reset` turn the kill switch on and off for the keys the limits cover, also while the limits are off; `kill` pauses the ChatGPT ads, Maxx experiments and offer tests agents changed in the last `--pause-hours` hours, lists what they changed elsewhere for you to pause, and deletes nothing; `reset` turns nothing back on. `log [--limit 1-500] [--before <id>]` lists the decisions, newest first, with why, and notes the next `--before`. `check --tool <name> [--args '{…}'] [--budgets '{"id":amount}'] [--bids …] [--paused-budgets …] [--will-run]` asks what the limits decide before a change made outside Prosper202, such as an ad platform's own budget tool; nothing is called on the platform. Under a daily, monthly or per-campaign cap, `--budgets` and `--paused-budgets` list every running and paused campaign, or a call that raises or turns on spend asks. Saving and the kill switch need `access_to_personal_settings`, and a key the limits hold is refused. Every check records a decision immediately, so `check` refuses `--staged`. The connector offers `agent_guard_show` in all modes and `agent_guard_check` only outside read-only and staged sessions (both listed by `get_more_tools`) |
| `p202 eval run` | Run behavioral evals against an agent driving this instance; with `--mode help-only\|web-only\|memory-only`, measure whether an agent finds the command (no instance needed) |
| `p202 system health` | Health check, plus a TLS certificate check of an https base URL made first, on its own connection (verified handshake, no HTTP request). Adds `tls_status` (`ok`, `expiring` within `--cert-warn-days` (default 21), `expired`, `hostname_mismatch`, `unknown_authority`, `invalid`, `unreachable`; `not_used` for http), `tls_not_after`, `tls_days_left`, `tls_issuer` and `tls_detail`. Exits 5 with the health object on stdout when `tls_status` is not `ok`/`not_used`; an expired certificate is reported as expired with a `certbot renew` hint, not as the network error the API call then hits |
| `p202 system diagnostics` | What support asks about this install, as a JSON file to attach to a ticket ([what is in it](../api/15-system.md#diagnostics-for-support)): `p202 system diagnostics > prosper202-diagnostics.json`. No keys, no visitor data |
| `p202 system partitions` | Large tables this install keeps in one piece (MySQL 8 installs made before 1.9.80) and what partitioning them costs; `--sql` prints the statements to run in a quiet hour |
| `p202 system release-notes` | The installed version's release notes, or with `--since 1.9.76` those of every version after it, newest first. `installed_version_has_notes` is `false` when this install ships none for its version |
| `p202 system info` | Account › Settings for this install: code and database versions (`database_upgrade_needed`), PHP and MySQL versions, memcache, PHP limits, clicks recorded, database size, cron last ran, DataEngine progress, and the GeoIP database (`geoip_database`: `state` current, stale, missing or unreadable, `built_on`, `age_days`) with its refresh (`geoip_refresh`: whether the MaxMind credentials are stored, never them, and how the last run ended). `system login-log [--limit 1-500] [--status passed\|failed\|not_completed]` lists sign-in attempts (user name, time, IP, status: `not_completed` is a right password a database failure stopped, which the sign-in throttle does not count). `system integrations` prints the ClickBank/JVZoo/Zaxaa/Slack/PayKickstart notification URLs and whether each secret is stored (JVZoo has two, `jvzoo` for an affiliate's Affiliate IPN and `jvzoo_vendor` for a product's JVZIPN URL; PayKickstart's `keys_stored` counts its IPN secret keys). `system metrics` prints sync counters, the job queue and alerts. Admin and a role with `access_to_settings` (`access_to_api_integrations` for integrations); a non-admin key exits 2 with a hint naming the role |
| `p202 system host-survey show` | Whether Tracking202 is told what this server runs, and the values: `share` shows them and asks, `decline` says no |
| `p202 audit list` | The [audit log](../api/35-audit.md): who changed what, newest first. Filters `--entity`, `--entity-id`, `--action`, `--surface`, `--actor-user-id`, `--time-from`, `--time-to`; `--user-id <id>\|all` for other accounts (Admin); `--limit 1-500`, `--cursor <seq>`, `--order asc\|desc`, `--all` for every page. To export what is new since the last run: `--order asc --cursor <highest seq you have> --all --ndjson`. `p202 audit verify [--seq <n> --hash <hash>]` checks that no entry was changed or removed, and exits 4 naming the entries when one was. `p202 audit retention show\|set --days <0, or 30-36500>` is how long entries are kept, install-wide (asks when it would keep less; `--force`; cannot be staged) |
| `p202 system retention show` | Click-data retention, install-wide: `show`, `set --days 0-36500` and/or `--request-headers-days 1-36500` (how long clicks' request headers are kept; asks when either keeps less than now; `--force`), `delete-before --date YYYY-MM-DD` (schedules the cron job to delete every click all of whose visits were before the day; irreversible, so it always previews per-table counts and asks; `--dry-run` stops at the preview; the write carries the previewed `cutoff_time` and a 409 means run it again). `system isp-lookup show\|enable\|disable` is MaxMind ISP lookup (enable is refused while the ISP database is missing). `system autocron show\|enable\|disable` is the hosted AutoCron switch: `enable` is refused when a cron job ran here in the last five minutes, unless `--no-own-cron-job` says that run was not yours; the service is asked first, and a failure says which half stopped. None can be staged |
| `p202 system licence show` | This install's signed licence (Account › Licence): `state`, `expires_at` and `what_to_do`. `install --file licence.json` (`-` for stdin) installs the licence file my.prosper202.com shows for a server that cannot reach it; `renew` asks for one now, from my.prosper202.com or the partner company that issued the one held. Served on an install without a licence too, and cannot be staged |
| `p202 system traffic-source-owners show` | The traffic sources Setup › Traffic Sources' rename moved out of their accounts' user before 1.9.79: each source other users' traffic source accounts name, the user it is in, each user whose accounts name it (accounts, clicks, conversions), `repair_to` and why it is `ambiguous`. `repair <ppc_network_id>` moves one back (says what moves where and asks; `--force`), `--to-user-id` names the user for an ambiguous one, `--all` moves every source the report names a user for, one request each. `split <ppc_network_id>` clears a source accounts of more than one user name, which no move does: it stays where it is and each `named_by` user gets a copy of their own (name, custom variables, removed mark) that their accounts move onto. Each request sends back what the report showed, and a source that changed since is refused and left. Nothing moves by itself; from 1.9.80 the server's cron job splits by itself, hourly, a source every other user's account was put on after it was last saved, and `show` says which those are (`automatic`), which were split in the last 30 days, and for a source that still waits, that its custom variable values are not being recorded. Admin and a role with `access_to_settings`, whose user may act on both users. Cannot be staged |
| `p202 system edge show` | An [edge](../api/34-edge.md) that redirects visitors for this install and sends it the clicks: whether one is set up (`enabled`), its keys (first characters only), `clicks_stored` and `clicks_refused`. `system edge key create` makes its key and shows it once; one made before goes on working for 24 hours. `system edge key revoke` ends every key at once (asks; `--force`), which is what a leaked key needs. `system edge refusals [--limit 1-500] [--offset N]` lists the clicks refused and why. Admin and a role with `access_to_settings`. Cannot be staged |
| `p202 system cron` | Whether cron is ticking: per `cronjob_type` its row count and last run with age, and the last execution from `202_cronjob_logs` with its age. The last execution is a scheduler's run, a cron job's or AutoCron's: from 1.9.78 the ping every signed-in page sends as it loads runs the tiers and records none, and a note says so when that is all that ran. `hour` is labelled hourly and `secon` every minute; `hourl`, the `hourly` that development builds between 1.9.55 and 1.9.76 wrote, truncated by the `char(5)` column, is labelled so, with a note when it piles up. Exits 5 with the summary on stdout when the last execution is older than 5 minutes (`stale`) or missing (`never_ran`). `--raw` prints every row as the server returns it (under `--json`, added to the summary as `jobs`/`recent_logs`) |

All entities support standard CRUD operations (`list`, `get`, `create`, `update`, `delete`) where applicable. Five behaviors apply across the board on servers that advertise them in `/capabilities`:

- every `create` takes `--idempotency-key <key>` — a retry with the same key and payload replays the recorded response instead of creating a duplicate (`features.create_idempotency`);
- every `delete` (including `--ids` bulk and `rotator rule-delete` / `user role remove` / `user apikey delete`) takes `--dry-run` — a read-only preview of the record and cascade counts the delete would remove (`features.delete_dry_run`);
- `p202 user apikey create|rotate` refuse an *explicitly empty* `--scope` (`--scope "$SCOPE"` with the variable unset): omitting the flag means full access by design, but a blank value is malformed input and must not silently mint a full-access credential;
- the global `--staged` flag turns any write into a recorded proposal with a server-issued change id instead of executing it; `p202 change list|show|apply|discard` reviews and resolves the queue, with the write re-validated at apply time (`features.staged_writes`);
- `user apikey create` takes `--scope` to mint least-privilege keys (`*`, `read`, `write`, `stage`, or `<area>:read`/`<area>:write`/`<area>:stage` tokens — `read,stage` is the propose-only agent shape), and `user apikey rotate` replaces a key as My Account does: the new key carries the old key's scope and label, and the old key works for 24 hours more before it is refused as replaced (`user apikey delete` ends it at once) (`features.api_key_scopes`). The new key is shown once, so `rotate` prints it on stdout whatever fails after the server made it: if `--update-config` could not save it, the output has `config_updated: false` and `error`, and the command exits 5 with a hint to save it with `p202 config set-key`. `--quiet` prints the new key alone.
- `user identity-key get` shows the key your own server signs customer ids with (`cust_sig = hex(HMAC-SHA256(key, "<cust_type>:<cust>"))`, with the key decoded from hex to its 32 bytes); `user identity-key sign --cust <id>` prints the signature for one id, made on this computer without sending the id; `user identity-key rotate` replaces it after a confirmation (`--force` skips it, `--staged` proposes it instead).

For teams shipping an AI agent on top of the CLI, `p202 eval run` executes behavioral snapshot evals: it hands each case's ask to a pluggable agent command, captures every `p202` invocation the agent makes via a PATH shim, re-reads instance state, and grades expectations (commands run, state unchanged/changed, reply contents, optional judged rubric). The shim records each command's exit status: `runs_one_of` credits only a matching command that exited 0 (or the case's `runs_one_of_exit`, for an error-path case whose point is the refusal) and names the status of one that failed, `never_runs` counts every attempt, and each result's `commands_failed` counts what did not exit 0. `computed_one_of` names figures, one of which a command that exited 0 must have printed (a report, or `p202 calc`) without being given it, so an agent that worked the figure out itself fails however right it is. Cases follow the shape in `.claude/skills/p202-agent-evals/SKILL.md`; a starter suite ships in `tests/fixtures/agent-eval/cases/`. Exit code 0 when clean, 5 (`partial_failure`) when cases fail — results stay on stdout.

`p202 eval run --mode help-only --cases tests/fixtures/agent-eval/discovery/` measures something else: whether an agent that has never used the CLI finds the command. The agent answers with `COMMAND: p202 …` lines (or `NONE: <why>`), which are matched against each case's steps, and nothing is run: the shim answers `--help`, `help`, `search` and `commands` and refuses every other call with exit 64. `--mode web-only` and `--mode memory-only` refuse every call. Each case runs `--repeat` times (default 3), and `summary` holds `pass_rate`, `mean_calls`, `median_calls`, `p90_calls`, `over_max_calls` and `total_help_bytes`. The case shape and how to isolate the agent are in `tests/fixtures/agent-eval/discovery/README.md`.

## Multi-Profile Management

Manage connections to multiple Prosper202 instances.

```bash
# Add named profiles
p202 config add-profile prod --url https://prod.example.com --key PROD_KEY
p202 config add-profile staging --url https://staging.example.com --key STAGING_KEY

# Tag profiles for grouping
p202 config tag-profile prod env:production
p202 config tag-profile staging env:staging

# Switch active profile
p202 config use prod

# List all profiles
p202 config list-profiles

# One-off profile override
p202 --profile staging campaign list
```

## Multi-Profile Report Aggregation

```bash
# Dashboard across all profiles
p202 dashboard --all-profiles --period today

# Summary for specific profiles
p202 report summary --profiles prod,staging --period last7

# Aggregate by tag group
p202 report summary --group env:production --period today
```

Each profile gets a row, then a `TOTAL` row: what `reports/summary` would
answer for all the profiles' traffic at once. The counts and the money are
summed, and `epc`, `avg_cpc`, `conv_rate`, `roi` and `cpa` are computed again
from those sums, with the server's formula and decimals (profiles at ROI 200%
and 0% on equal cost total 100%; a ratio whose denominator sums to 0 is 0).
Money in different currencies is never added: each row carries its server's
`currency` (from 1.9.79), and when the profiles' currencies differ or a server
does not state one, or a profile's `other_currencies` holds an
amount that is not 0, the TOTAL leaves out the amounts and the ratios that need
them (`epc`, `avg_cpc`, `roi`, `cpa`) and keeps the counts and `conv_rate`. The
money is then added within each currency: `totals_by_currency` under `--json`
(`currency`, `total_income`, `total_cost`, and `total_net` where all of the
currency's income came from profiles that earned in it alone), and a
`TOTAL <currency>` row each in the table. A server before 1.9.79 states no
currency and one before 1.9.80 adds its other currencies in itself; a warning
says so and there are no totals by currency. A
field the CLI does not know is left out of the TOTAL too. What is left out, and
why, is in `meta.not_totalled` and `meta.warnings` under `--json` and on stderr
as `Warning:` lines otherwise; a profile that failed is in `errors` and on
stderr, and is not in the TOTAL.

When every profile fails, the run fails. If they all failed the same way
(every server unreachable), the error keeps that failure's category, exit
code and hint. If they failed in different ways, the message names each
profile with its category (`all profile requests failed: prod: [network] …;
staging: [auth] …`), and the category and exit code are those of the first of
`validation` (1), `auth` (2), `network` (3) and `server` (4) among them, by
profile name on a tie: an unreachable profile beside a refused key exits 2.
`licence` (6) and `rate_limited` (7) are kept for a run in which every
profile failed that way (every profile rate limited takes the longest wait,
in the hint and `retry_after_seconds`), so a mix of only those two exits 1. The hint names
the profile that set the exit code; run the command with `--profile <name>`
for that profile's own error and hint.

## Parallel Command Execution

Run any command across multiple profiles simultaneously.

```bash
p202 exec --all-profiles -- campaign list --limit 5
p202 exec --profiles prod,staging --concurrency 2 -- report summary --period today
```

## Diff Between Instances

Compare entities between two instances.

```bash
p202 diff campaigns --from prod --to staging --json
p202 diff all --from prod --to staging
```

Reports `only_in_source`, `only_in_target`, `changed`, and `identical_count` using natural key matching.

When the `--from` profile's install offers server-side plans (`sync_plan`), it computes the diff and calls both profiles' URLs to do it. A profile URL it refuses stops `p202 diff` exactly as it stops `p202 sync` (below): a validation error with the same hint, and no diff from this machine instead. That holds for a URL refused only when the plan sends its request (a name that resolves to a private address, a redirect), which the server answers with `code: sync_url_refused`. A server without the plan route falls back to the diff from this machine, as before.

## Sync Orchestration

One-way replication with dependency ordering and foreign key remapping.

```bash
# Preview changes
p202 sync all --from prod --to staging --dry-run

# Execute sync
p202 sync campaigns --from prod --to staging --force-update

# Incremental re-sync
p202 re-sync --from prod --to staging
```

Sync respects entity dependencies: aff-network/ppc-network -> ppc-account -> campaign -> landing-page -> text-ad -> rotator -> tracker.

When the `--from` profile's install runs the sync (server-side jobs), it calls both profiles' URLs, and only at public `https://` addresses. A profile URL it refuses is a validation error whose hint names the profile to repoint (`p202 --profile <name> config set-url https://…`) and the setting that admits an install on the server's own machine or network, `P202_WEBHOOK_ALLOW_NETWORKS` in its `202-config.php` (write that install as `http://127.0.0.1:8001`, not `localhost`). A job that stops on a cap (8 MiB of one answer, 200 pages of 500 records of one list, 900 seconds in all) or on a refused URL exits 5 with that reason's next step. See [the Sync API](../api/16-sync.md#what-a-profile-url-may-name).

## Data Export/Import

```bash
# Export to JSON
p202 export campaigns --output /tmp/campaigns.json
p202 export all --output /tmp/full-export.json

# Import from JSON
p202 import campaigns /tmp/campaigns.json --dry-run
p202 import campaigns /tmp/campaigns.json --skip-errors
```

`import` stops at the first record that fails and exits with that record's
category. `--skip-errors` skips a record the server rejects and goes on; a
refused key, no connection, the licence refusal or a rate limit (429) still
stop it, since every later record would meet the same failure. When records
were imported before the stop, the hint names the records to send next: the
whole file again would create the first ones twice.

## Analytics Shorthand

```bash
p202 analytics --group-by country --period last30 --sort conversions --limit 10
```

`--group-by` takes the report breakdown dimensions: campaign, aff_network, ppc_account, ppc_network, landing_page, keyword, country, city, region, browser, platform, device, isp, text_ad, ip, referer, referer_url, device_type, c1, c2, c3, c4, utm_source, utm_medium, utm_campaign, utm_term, utm_content, rotator, rotator_rule, rotator_rule_redirect, publisher, publisher_link, agent, agent_kind, agent_proof, chatgpt, goal, match_method, transaction, and var:<parameter> for a traffic source's custom variable. `report waste`, `losers`, `winners` and `breakeven` refuse goal, match_method and transaction, whose rows hold only clicks that converted. Aliases: `--group-by lp` -> `landing_page` (also `source`, `network`, `offer`, `geo`, `referrer`, `referrer_url`, `rule`), `--sort conversions` -> `total_leads`, `--sort revenue` -> `total_income`. A dimension missing from this list is sent when the server advertises it in `/capabilities` (`features.report_breakdowns`); otherwise it is refused with the list.

`--min-clicks`, `--min-cost`, `--zero-leads` and `--having 'roi<0'` keep only the rows that match, as in `report breakdown`; they are refused with `--split-at`.

`--split-at YYYY-MM-DD|unix` compares the two sides of a date (00:00 UTC) inside the window
(`--days N`, or `--time-from`/`--time-to` in unix seconds; default `--days 90`; every `--period` is refused, its bounds being the account's midnight, lastN included, or none): one row per
value with clicks, conversions and revenue before, after, the change and percent change, and each
side's per-day rate, since the sides are rarely the same length. Values on one side only get zeros on
the other; rows rank by the absolute change in clicks (`--sort clicks_per_day` for the per-day rate).
Both windows' bounds and lengths go to stderr and to `meta` under `--json`. A sale is counted on its
click's day, so a side ending in the last 30 days may still be collecting sales and its conversions
and revenue read low (`sales_still_coming` on that side, and a note when it is the after side); compare
clicks there, or use `p202 report late-sales` for expected final counts.

```bash
p202 analytics --group-by country --split-at "$(($(date -u +%s) - 30 * 86400))" --sort clicks_per_day --limit 10
```

## Calculator

`p202 calc` works out one arithmetic expression, for a figure no report gives: a return at a
price you have not paid yet, one rate across two campaigns, the ratio of two rows.

```bash
p202 calc '(revenue - cost) / cost * 100' --var revenue=1234.50 --var cost=980.10 --round 2
```

```
25.96  (rounded to 2 decimals, half away from zero)
  = (revenue - cost) / cost * 100
  revenue = 1234.50
  cost = 980.10
```

The arithmetic is exact, never binary floating point: `0.1 + 0.2` is `0.3`. It runs in the CLI, so
it needs no install and no key. With `--json` it answers `{data: {expression, inputs[{name, value,
from}], result, rounded, rounding}}`; `--quiet` prints the result alone.

An expression holds numbers, input names, `+ - * /`, parentheses, a minus sign before a value, and
`round(x)`, `round(x, decimals)`, `min`, `max`, `sum` and `avg`. Quote it, since the shell reads `*`
and `(`. One that starts with `-` goes in parentheses: `p202 calc '(-a + b)'`.

- `--var name=number` names an input. Repeat it for each. Names keep the answer checkable.
- `--pick name=path` reads an input out of JSON piped in, so no figure is copied by hand. The path is
  the keys and row numbers with points between; the first row is `0`. Each input's `from` repeats its
  path, not which row that was: read the report first, or filter it to the row you mean.

  ```bash
  p202 report breakdown --breakdown keyword --json |
    p202 calc 'a / b' --pick a=data.0.total_clicks --pick b=data.1.total_clicks
  ```

- `--round N` rounds the result to 0 to 20 decimals, half away from zero. Without it, a result that
  ends within 20 decimals is written in full, and one that does not (`1 / 3`) is rounded to 10, or to
  more when it is under 0.1. `rounded` is true when the result is not the exact answer, a `round()`
  inside the expression included, and `rounding` says how.

It refuses, with exit 1 and a hint: a division by zero (the figure does not exist; it is not 0), a
name with no value, an input the expression does not use, a value given twice, a `null` read with
`--pick`, a number that is not plain digits and a point (`$5`, `5%`, `1e5`), a thousands separator
(`1,234.50`, and `1,234` with no space even between a function's arguments), a number of more than 30
digits, a result as large, and an expression of over 1,000 characters or nested over 50 deep. It does
no dates, no time zones and no currency conversion.

## Forecasting

Project any tracked metric forward from historical time-series data, with
calibrated prediction bands, an accuracy-weighted ensemble of methods,
coherent multi-metric output, seasonal profiles, level-shift handling, and
transient (outage/spike) masking. The full guide with worked examples is
[Forecasting Guide](11-forecasting.md).

```bash
p202 forecast --metric revenue --horizon 7
p202 forecast --metric clicks --history last90 --method linear
p202 forecast --metric profit --horizon 14 --seasonal --events
p202 forecast --all-metrics --horizon 7 --json
```

Key behaviors, each detailed in the guide:

- **Bands** (`lower_bound`/`upper_bound`, plus `p05`…`p95` columns) come from
  rolling-origin conformal prediction; `--confidence` snaps to a 50%, 80%,
  or 90% band and the meta's `bounds` names the one in use. Histories under
  ~12 points fall back to Gaussian bands (`bounds_source`).
- **Precision**: `--json`, `--csv` and `--ndjson` carry predictions, bounds,
  quantiles, `mae` and `rmse` to 5 decimals, the precision money is stored
  at, so a sub-cent `avg_cpc` or `epc` forecast is not rounded to 0; only
  the table rounds for display.
- **`--method auto`** is an ensemble weighted by recent rolling accuracy;
  the meta's `weights` shows each member's share.
- **Derived metrics** (leads, income, cost, net, or `--all-metrics`) are
  composed from driver forecasts so `net = income − cost` and
  `leads = clicks × click_conv_rate ÷ 100` hold exactly (`composition` in
  meta). `click_conv_rate` is leads ÷ clicks × 100, as in `report breakeven`;
  the reports' `conv_rate` is leads ÷ click-throughs, and `--metric conv_rate`
  forecasts that one.
- **`--seasonal`** applies shrunk weekday (and hourly) profiles only when
  the series repeats at that lag (`seasonal_applied`); `--seasonal-monthly`
  adds a day-of-month profile for non-negative metrics.
- **Level shifts** are detected and the new regime fitted
  (`level_shift_at`; `--no-level-shift` to disable). **Transients** such as a
  two-day tracking outage are masked from fitting and listed in
  `anomalies_masked` (`--no-anomaly-mask`, `--anomaly-sigma`,
  `--anomaly-cycles`).
- **`--events` / `--event-tag`** fold in stored
  [forecast events](../api/18-forecast-events.md) (day interval only).

## Autopilot (Suggest Next Week's Moves)

`p202 autopilot suggest` (MCP tool `autopilot_suggest`) reads the last
`--weeks` whole weeks (4 by default, 2 to 12, ending yesterday in the
account's timezone or on `--end`) for each traffic source account with clicks,
the ones with the most cost first (`--max-sources`, 10 by default, up to 15;
`--ppc-network-id` narrows them to one traffic source, `--aff-campaign-id` to
one campaign's clicks). It is the Beat the AI autopilot's model
(`autopilot-1.0`) on your data, for you or your own Claude to review: it reads
only, never calls an AI, and the same data, window and `--seed` give the same
answer.

```bash
p202 autopilot suggest
p202 autopilot suggest --ppc-network-id 3 --weeks 6
p202 autopilot suggest --dims country,device_type,keyword --weekly-budget 2500 --json
```

Each move in `data` has a `kind`, its amount (`from`, `to`), `chance_of_gain`,
`expected_weekly_gain`, the `roi` the model expects, and `evidence` (clicks,
sales, cost, revenue, bot share), with `where` it is made:

- **raise, cut, keep, pause, restart**: a weekly budget. `from` is last
  week's spend, since Prosper202 does not see the ad platform's budgets. The
  budgets share `--weekly-budget` (by default, last week's spend on the sources
  it plans; a skipped source keeps its own; at least 100, the minimum budget)
  and move in `--step` amounts (25 by default, at most 100) from where each
  source starts, and add up to `weekly_planned`, never more than the pool. A
  source the model would move less than one step from a live week of $100 or
  more is kept there. A source that is profitable with high probability is
  never paused or cut to feed another: it keeps last week's budget (a cut that
  pays for itself on its own, as its price per click falls, is still
  suggested), unless `--weekly-budget` is under what those sources spent last
  week. With no `--weekly-budget`, or one no larger than last week's spend,
  every raise is paid for by another source, so a kept source's reason says
  when a larger weekly budget would let the plan raise it.
  A cut or pause that loses money on its own says why in its reason: it fits
  a `--weekly-budget` under last week's spend, or it pays for a raise, and
  then `paired_with` lists the sources raised; a cut is paired with a raise
  only when the two together gain with at least an 80% chance. Its
  `chance_of_gain` and `expected_weekly_gain` stay its own, as on every move,
  and `pair_chance_of_gain` and `pair_expected_weekly_gain` are the cut with
  its share of those raises; make the two together.
- **block, bid_up**: a segment of one of the `--dims` (country, device_type,
  browser, hour and weekday by default; at most 6). Prosper202 does not see
  the platform's targeting or bids, so these assume nothing is excluded or bid
  up now. The rows past the first 15 of a dimension are summed as one row that
  is never moved.
- **pick_page, split_test**: the source's two landing pages with the most
  clicks. Other pages are not compared and keep their traffic: a pick's
  `from` and `to` are the winner's share of all the source's page clicks. On pages that run Maxx's snippet the test is a Maxx experiment
  (`p202 maxx experiment`), and Maxx picks the page for each visitor. Without
  Maxx, a pick is a rotator's weights when a Prosper202 rotator splits the
  pages (`p202 rotator set-rules`, or staged with `p202 --staged`), otherwise
  the ads' landing pages. `learned.share_of_sales_landed_by_day` says how long
  a Maxx experiment's `--attribution-window-hours` must be to count most late
  sales: entry a is the share of a day's clicks' sales in by the end of the
  a-th calendar day after it, in the account's timezone, up to day 30, when
  every sale is taken as in.

The guardrails: at most 2x a source's weekly budget (a source that spent under
$50 can still be raised to $100, the least a source runs on), a paused source
restarts at $300 a week at most, no new budget under $100 (a source that ran
under $100 and is profitable with high probability may be kept where it was
when the budget has no room to raise it to $100), and at most 2 exclusions
and 2 bid-ups per source a week. A source the plan pauses gets no segment or
page move. `skipped` lists the accounts with no recorded cost or no sale value
to plan with, each with why, and `not_modelled` the spend the plan leaves out,
each with `why`: clicks that name no traffic source account, an account with
cost and no clicks, an account with revenue in another currency than yours
(nothing converts it, so its profit is not known; with `--payout` it is
planned, each sale at that value), and the accounts past `--max-sources`. A segment row past
the bot clicks read (the 30 with the most) is given its source's bot share,
held to the fewest bot clicks read, and `notes` says so. `learned` is the model: how late sales come (learned from the
conversion ledger's payable sales of the window's clicks, by the account's
calendar days, every traffic source together, since a conversion does not
name its account; the latest days are read as of now, so a sale still to come
for yesterday's clicks is counted as expected; a key without the conversions
scope gets the generic curve, and `notes` says so), how a source's price per click
rises with its spend, and the value of a sale (each account's revenue per sale,
shrunk toward the account's; `--payout` sets it). Reversed sales are counted as
the reports count them. Budget staging is not part of it: budgets live on the
ad platform.

## Bulk Operations

```bash
p202 campaign delete --ids 1,2,3 --force
p202 conversion delete --ids 789,790,791 --force
p202 conversion import network-feb.csv --dry-run --check-clicks
p202 conversion import network-feb.csv --force
```

`conversion import` is safe to re-run. Before writing, it reads each click's
conversions: a row whose transaction id is already on the click, or an
id-less row whose click already converted (the postback converts a click once
without an id), is `duplicate` and is not sent. The rest carry a fixed
`Idempotency-Key` each, so a retry within the server's 24-hour idempotency
window replays instead of recording again. Negative rows (reversals) are sent
after the sales, so a newest-first report still reverses the right sale. A
refused key or a lost connection while reading stops the command with its own
exit code (2 or 3) before anything is written; during the writes it stops
sending, marks the unsent rows `failed`, and exits 5 with a hint to re-run.

## One Person's Data

Over the [Privacy API](../api/34-privacy.md), for a person who asks what you
hold about them or asks you to delete it. Name them with exactly one of
`--visitor-id` (their p202vid cookie), `--click-id`, `--email` (hashed on this
machine; the address is never sent), `--email-sha256`, or `--request-id` (a
deletion they asked for on the tracking domain's privacy page).

```bash
p202 privacy export --click-id 940001 > person.json
p202 privacy delete --email ada@example.com --dry-run
p202 privacy delete --email ada@example.com
p202 privacy requests --state received
p202 privacy delete --request-id 12
p202 privacy dismiss 13 14
```

What may be the person's but is tied to them only by an unsigned id is printed
as `Left out: …` on stderr and is not touched. Once you know it is the same
person, repeat the command with `--include-linked`.

`privacy delete` checks first, says what would go and what stays, and asks
(`--force` skips the question; `--dry-run` stops after the check). One that
stops part way is exit 4 or 5 with a hint to run it again, which finishes the
rest. `privacy export` writes JSON only. `--staged` is refused. `privacy
dismiss` takes requests off the waiting list without deleting anything, and
asks too. The key needs `privacy:read` or `privacy:write`, and its role campaign data (deleting also
needs what `click delete` does).

## Update CPC, Subids and Revenue Reports

The UI's **Update** section, over the [Update API](../api/26-update.md). Each
command checks first with the endpoint's own `?dry_run=1` and writes only
after that; the ones that change or remove what is recorded ask before
writing (`--force` skips the question; with no terminal to answer it, the
command fails rather than reading "no"). `--dry-run` stops after the check.
None can be staged: `--staged` is refused before any request. They need a
role with the `access_to_update_section` permission (and
`delete_individual_subids` for `delete-subids` and `click delete`), as the pages do; a role
without it is exit 2 with a hint naming `p202 user role assign`.

```bash
# What did those clicks really cost? Count, confirm, write.
p202 click update-cpc --from 2026-10-01 --to 2026-10-07 --cpc 0.25 --aff-campaign-id 12
p202 click update-cpc --from 2026-10-07 --to 2026-10-07 --cpc 0.00125 --ppc-account-id 3 --dry-run

# Test clicks out of the reports: list what would go, then delete.
p202 click delete --period today --ip 203.0.113.9 --dry-run
p202 click delete --period today --ip 203.0.113.9
p202 click delete --ids 940001,940002 --force

# A network's list of converted subids, one per line (- reads stdin).
p202 conversion mark-subids subids.txt --dry-run
p202 conversion mark-subids subids.txt
p202 conversion delete-subids wrong.txt --force

# Undo a whole campaign's subids, to upload the right ones again.
p202 conversion reset-subids --aff-network-id 3 --aff-campaign-id 12

# A commission report: one batch, a click's lines summed, the newest report replacing the last.
p202 conversion upload-revenue march.csv --dry-run
p202 conversion upload-revenue march.csv --subid-column 'Sub ID 2' --amount-column Commission

# Take an upload back: find its batch id, preview, then undo.
p202 conversion uploads
p202 conversion undo-upload 7 --dry-run
p202 conversion undo-upload 7
```

- **`click update-cpc`** sets the cost of the account's clicks between
  `--from` 00:00:00 and `--to` 23:59:59 in the account's time zone, narrowed by
  `--aff-network-id`, `--aff-campaign-id`, `--ppc-network-id`,
  `--ppc-account-id`, `--landing-page-id`, `--text-ad-id` (0 = every one) and
  `--method-of-promotion directlink|landingpage`. The check answers how many
  clicks match and the latest of them; the write carries both and the
  server changes the clicks only if those up to that one still number the
  same — so a click made after the check is never changed, and when the selection moved
  nothing is written (exit 1, "run the same command again"). `--force` skips
  the question, never the check. A click a redirector link re-clicked is
  chosen by its first visit (its time and the filters) and every visit of it
  gets the new cost. Reports show the new cost once the data engine rebuilds
  those hours (its cron job).
- **`click delete`** deletes clicks of the account with every visit, their
  conversions (the rows stay, marked deleted, as `delete-subids` leaves them;
  a customer's revenue from them is voided, and their postbacks are
  cancelled or registered for retraction) and the goal outcomes of the
  click and its PurLink subjects. Retraction delivery requires a
  configured correction URL.
  Name them by id (one, or `--ids`, at most 500), or by a window (`--period`,
  or `--time-from` and `--time-to`) and at least one of `click list`'s
  filters; a click is selected when any of its visits matches, and the whole
  click goes. The check lists each click and what would go with it. A filter
  delete confirms the exact list. If the selection changes, review the new
  preview before confirming. To act on an earlier preview, use `--ids` with
  the approved IDs on the profile used for the preview. A later filtered run
  previews the current matching clicks. Deleting a whole click can also
  remove activity recorded for its ID since the preview. If a delete stops
  after committing some clicks, use the profile and original IDs in the
  recovery hint.
  A click attributed to an app install is refused. Reports leave deleted
  clicks out after the data engine
  rebuilds those hours. Deletion cannot be undone.
- **`conversion mark-subids`** records each subid's click as converted at its
  campaign's payout (source `subid_upload`), once per click.
  **`conversion delete-subids`** clears each subid's conversions (the clicks
  stay). Both read one subid per line and answer every line with the file's
  line number and a status: `marked`/`cleared` (`would_mark`/`would_clear`),
  `already_converted`, `not_found` (not a click of this account),
  `not_a_subid`, `duplicate_in_list`. A list is sent 1,000 lines a request;
  when one fails, the lines before it stand, the error says which, and
  running the same command again is safe.
- **`conversion reset-subids`** clears every converted click of the category,
  or of one campaign in it; it counts them first.
- **`conversion upload-revenue`** is the UI's upload, not `conversion
  import`: the whole report is one batch (at most 8 MB), each click's lines
  are summed, and the newest report replaces what earlier uploads and
  conversions set for the click. Columns come from the header when it names
  them plainly; `--subid-column`/`--amount-column` take a header or a 0-based
  column number. The table lists the lines not recorded, with the reason; a
  report that would record nothing is refused (exit 1) with the subid column
  it read.
- **`conversion undo-upload <batch-id>`** deletes the conversions that upload
  recorded on the account's clicks and recomputes each click, so it goes back
  to the earlier upload or postback. It always previews first (`--dry-run`
  stops there and lists the rows), then asks unless `--force`. A failure part
  way leaves the clicks before it undone; running it again finishes the rest.
  `conversion uploads` lists the batch ids. `--staged` proposes the undo.

Under `--json` each prints the API's answer (for a list in parts, the parts
put together); otherwise a table of the lines, and a summary on stderr.

## Spend Ledger

```bash
p202 spend import spend.json --dry-run
p202 spend import spend.json
my-puller | p202 spend import -
p202 spend list --period yesterday --platform openai_ads
p202 spend list --period last7 --interval hour
```

- **`spend import <file|->`** sends a JSON file of rows (a list, or
  `{"rows": [...]}`, 1 to 2000 rows) to `POST /api/v3/spend-ledger` in one
  write. Each row is one UTC hour of one ad: `platform`, `account_ref`,
  `campaign_ref`, `ad_group_ref` (both may be `null`), `ad_ref`, `hour_start`
  (unix seconds, a multiple of 3600), `impressions`, `clicks`, `spend` (major
  units, kept to the digits written) and `currency` (the account's). Sending
  an hour again replaces it and the same rows again change nothing, so a
  retry is safe. A file that is not one JSON list of objects, or holds more
  than 2000 rows, is refused before anything is sent (split a longer list);
  any row the server refuses (`rows.3.spend`, counted from 0) refuses the
  whole file and nothing is written. `--dry-run` answers the same counts
  (`received`, `inserted`, `replaced`, `unchanged`) and writes nothing. Needs
  the `access_to_update_section` role permission and the
  `spend-ledger:write` scope; refuses `--staged`.
- **`spend list`** reads the ledger summed per `--interval day` (the
  default, in the account's time zone) or `hour`, per platform, ad account,
  campaign, ad group and ad, newest first, with `matched_clicks` (the
  account's clicks that carried the ad; for `openai_ads` on an account with a
  marked ChatGPT Ads source, those sources' clicks only) and `unallocated_spend` (spend in
  hours no click carried it). The window is `--period` or
  `--time-from`/`--time-to`, as the reports take it; `--platform` and
  `--limit` (1 to 5000, default 500) narrow it. Needs `spend-ledger:read`.

## Setup Code and Traffic-Source Settings

The UI's **Setup** section's code and per-source settings, over the
[Setup API](../api/27-setup.md): what an agent needs to finish a landing-page
tracker or a conversion-tracking setup without the web UI. Each needs a role
with `access_to_setup_section`, as the Setup pages do (a role without it is
exit 2 with a hint naming `p202 user role assign`), and only reaches the
account's own records. `p202 ppc-network variable delete` needs
`remove_traffic_source` as well (Super user or Admin), as removing one in the
Traffic Sources page's variables dialog does.

```bash
# The landing page's code: loader, then the way out to the offer.
p202 landing-page code 12
p202 landing-page code 14 --offer campaign:3 --offer rotator:2   # an advanced page
p202 landing-page code 12 --json                                 # every snippet as data

# Conversion tracking: the postback for the network, the pixel for the thank-you page.
p202 conversion postback-url --subid '{aff_sub}' --amount '{payout}'
p202 conversion pixel --type universal

# A traffic source's custom variables, and an account's pixels.
p202 ppc-network variable create 3 --name 'Ad id' --parameter adid --placeholder '{ad_id}'
p202 ppc-account pixel create 4 --type-id 4 --code 'https://network.example/pb?click=[[subid]]&payout=[[payout]]'
```

- **`landing-page code`** prints the code Get LP Code hands out, built by the
  same class as the page: the loader script for `</body>` of the page visitors
  arrive on, then, for a simple page, the outbound link (`go.php?lpip=`), a PHP
  redirect page and a JavaScript redirect page; for an advanced page each
  `--offer`'s outbound link (`go.php?acip=` / `go.php?rpi=`) and PHP redirect,
  in order. Links are scheme-relative (`//host/...`). An advanced page with no
  `--offer`, a malformed one (refused before any request) or one that is not
  yours is refused with the next step named. The public id the code carries
  is accepted as the id (said on stderr).
- **`conversion postback-url`** and **`conversion pixel`** print what Postback
  / Pixel shows on the tracking domain. Stdout is the URL or the pixel alone
  (guidance on stderr), so `URL=$(p202 conversion postback-url --subid ...)`
  works, and `-q` prints the same where JSON would otherwise be chosen (the
  universal JavaScript pixel is the page's several-line `<script>` block;
  `landing-page code -q` prints the page's id); `--campaign` chooses the advanced form, and `--type universal` belongs
  to `pixel`. Values are written in as given; spaces, quotes, `<`, `>`, `\` and
  `&` are refused. If the stored postback token could not be read, the server
  makes a new one with this answer and the URLs your networks hold stop
  working: stderr says so (`postback_auth_recovered` under `--json`), and
  `conversion simulate` fails before its click instead of passing with the new
  one.
- **`ppc-network variable`** edits the extra parameters the source's tracking
  links carry (`tracker get-url` shows them). Every field is required;
  characters that would break every link of the source (spaces, `&`, `#`, `?`,
  `=` in the parameter, the parameter `t202id`) are refused. A removed
  variable is retired, so recorded clicks keep its values.
- **`ppc-account pixel`** edits what the account fires on a conversion:
  `--type-id` 1 Image, 2 Iframe, 3 Javascript, 4 Postback (server to server,
  http(s) URLs to public addresses only), 5 Raw, 6 Bot202 Facebook Pixel
  Assistant, 7 ChatGPT Ads Pixel; `--code` the URL(s), the markup, or for 6
  and 7 the pixel id; `--correction-url` (Postback only,
  one per code URL; `--correction-url ''` removes it). A Postback aimed at a
  private, loopback or metadata address, a local name, or with a password in
  it is refused (exit 1, the field named, and a hint naming
  `P202_WEBHOOK_ALLOW_NETWORKS` for a receiver on the operator's own network).

The writes take `--idempotency-key` (create) and `--staged`; the deletes take
`--dry-run`, `--force` and `--ids`. Under `--json` each command prints the
API's answer as sent.

## Ad Spend

`p202 spend list` reads the spend ledger: what ChatGPT Ads (or any platform writing
it) billed per ad, by day in your time zone or by hour, with how many of your
clicks carried each ad and the spend no click carried. `p202 spend sync`
turns the hourly ChatGPT Ads pull on or off for a connection made with
`p202 ad-connection create`; it is off until you enable it.

```
p202 spend list --period yesterday
p202 spend sync list
p202 spend sync enable 1
p202 spend sync run 1
p202 spend conversions --period last7   # OpenAI's conversions beside yours
```

`p202 spend sync run` exits 7 when OpenAI is limiting requests (wait the
hint's seconds), 4 when OpenAI could not be reached or answered something
unusable, and 1 for a refused key (replace it with `p202 ad-connection
update`), a sync that is off, another currency, a request OpenAI refused
(`request`: sending it again gets the same answer) or a page of spend the
ledger refused (`spend`). A run that stops at its budget or leaves a row out
says "Not complete"; the next run goes on. The command waits for the whole
run. If the connection drops before its answer, the hint says the run may have
written rows and names `p202 spend sync list`; running it again adds nothing
twice.

## Review Plans

`p202 review-plan` keeps the plans of which reports to check, how often, and
the point at which a row is worth acting on: a CPA past the target times the
cut multiple (1.5 unless the check says otherwise), or for the checks that
also scale, one well inside it. The hourly cron runs each check when it is
due and records what it found; `run` runs them now. The same plans are on
Analyze › Review Plans ([Review Plans API](../api/32-review-plans.md)).

```bash
p202 review-plan suggest --target 40 --from-data --problems waste,pacing
p202 review-plan suggest --target 40 --from-data --save --name "Monday review"
p202 review-plan create --name "Monday review" --target-mode cpa --target 40 \
  --monthly-budget 12000 --check wasted_spend:weekly --check pacing:weekly
p202 review-plan update 3 --target 35 --check countries:monthly --remove-check pacing
p202 review-plan run 3                     # every check now, or --check-id 11
p202 review-plan runs 3 --limit 5
p202 review-plan delete 3 --dry-run        # what would go: its checks and runs
```

`suggest` ranks the checks for your answers (`--from-data` reads the budget,
sales and order value you leave out from the last 30 days) and `--save` saves
its plan; without `--target` there is nothing to save. `--check` takes
`<check>:<cadence>`, the cadences being `weekly`, `monthly`, `quarterly`,
`half`, `once` and `launch`. On `update` it adds a check or changes the
cadence of one the plan has, keeping its runs. A check's own settings
(`lookback_days`, `cut_multiple`, `min_cost` and the rest) go in `--plan` or
`--file`, the whole plan as JSON; on `create` the quick flags are applied on
top of it, and on `update` it replaces the plan, so a check left out of it
is deleted with its runs. `delete` asks first (`--force` skips it).

## Agent Journal

`p202 journal` keeps what an agent proposed, changed and tried, so its next
session can look it up ([Agent Journal API](../api/37-agent-journal.md)).

```bash
p202 journal list --status proposed
p202 journal list --query "budget lisbon" --time-from 2026-12-01
p202 journal create --kind experiment --title "Shorter headline" \
  --hypothesis "It lifts click-through" --metric ctr --expected +10% --horizon-days 14
p202 journal update 12 --status completed --outcome "CTR up 8%" --revenue 420 --currency USD
p202 journal list --confirm-due            # revenue old enough to be confirmed
p202 journal update 12 --revenue-state confirmed
p202 journal export                        # everything, as JSON
```

Kinds are `proposal`, `applied_change`, `experiment` and `note`. Revenue is
provisional when written and can be confirmed from 30 days after the entry's
date. `delete` asks first (`--force` skips it) and takes `--dry-run`. `p202 mcp`
offers `journal_list`, `journal_create` and `journal_update`; a connection made
through an AI app reads the journal only.

## Referral Tokens and the Event Ledger

`p202 referral` covers the signed token on a link, the ledger that chains every
click and conversion, claims, merchants' receipts and the key registry
([Referral API](../api/36-referral.md)).

```bash
p202 referral settings
p202 referral settings set --emit-token=true   # [[subid]] carries the token too
p202 referral click 940418                     # by click id or token: its record and documents
p202 referral claim create --merchant shop.example --aff-campaign-id 7 \
  --time-from 2026-12-01 --time-to 2026-12-07
p202 referral receipts --click-id 940418
p202 referral ledger verify                    # exits 5 when the chain does not hold
p202 referral key rotate                       # --revoke if the old key leaked
p202 referral resolve 0107c9304489             # whose referrer id it is
```

`[[t202ref]]` in a campaign URL needs no setting. `settings set` takes `none` to
clear `--witness-url`, `--witness-public-key` or `--registry-url`. Key rotation,
`ledger verify`, `register` and the install's settings need an admin.

## Learned Settings

`p202 learning` shows what Prosper202 learned from the account's own data:
each setting that can be learned, per subject (the account, a traffic
source, a campaign...), the value used now and why. A learned value replaces
the expert default only where it did better on the account's past results;
otherwise the expert default stays. The hourly cron checks each setting
weekly. The same list is on My Account › What Prosper202 Learned
([Learning API](../api/33-learning.md)).

```bash
p202 learning list
p202 learning refresh                       # every setting now, for up to 25 seconds
p202 learning refresh --key <key> --subject ppc_network:3
p202 learning hold --key <key> --subject ppc_network:3
p202 learning release --key <key> --subject ppc_network:3
```

`--subject` takes `account` (the default for `hold` and `release`) or
`<kind>:<id>` with a kind of `ppc_network`, `ppc_account`, `aff_campaign` or
`landing_page`. `hold` keeps the expert default until `release`, which learns
that setting again at once. A refresh that meets another run learning for the
account answers 409; try again in a minute. None of them takes `--staged`.

## Extensions

`p202 extension` installs, runs and removes extensions: services on their
publishers' own servers that get an API key holding only what you grant,
signed events and pages in fixed places ([Extensions](../features/extensions.md)).
It needs an administrator's key. The same acts are on My Account › Extensions.

```bash
p202 extension validate manifest.json          # what it asks for; installs nothing
p202 extension install manifest.json --grant conversions:read --trust-publisher-key ed25519:...
p202 extension settings com.example.analytics --set region=eu --set-file token=./token.txt
p202 extension activate com.example.analytics  # shows its API key and signing secret, once
p202 extension health-check com.example.analytics
p202 extension upgrade manifest-2.json
p202 extension rollback com.example.analytics
p202 extension uninstall com.example.analytics --dry-run
```

`install`, `upgrade` and `validate` read the signature from
`manifest.json.sig` when it is there, or from `--signature-file`. The first
signed install names the publisher's key (`--trust-publisher-key`); an
unsigned manifest needs `--acknowledge-unsigned` each time. A secret setting
is read from a file, never typed after `--set`. `--clear <name>` puts a
setting back to its default. `deactivate`, `rollback`, `rotate-credentials`
and `uninstall` ask first (`--force` skips it); `uninstall --ignore-service`
goes on when the extension's service does not confirm.

`install`, `upgrade`, `deactivate`, `rollback` and `uninstall` take
`--staged`. For publishers, `p202 extension keygen --key-file <file>` makes a
signing key and `p202 extension sign <manifest> --key-file <file>` signs.
`p202 extension test <manifest>` sends a copy of the extension's service what
Prosper202 would and says what it did wrong; a failed check exits 5
([Test it before you publish it](../features/extensions.md#test-it-before-you-publish-it)).
Extensions are not among the `p202 mcp` tools.

## Maxx (Landing Page Optimizer)

`p202 maxx` runs Maxx tests from the command line: the sites Maxx serves and
the experiments that test a landing page's sections against each other. It
goes through the install (`/api/v3/maxx`, [Maxx API](../api/31-maxx.md)),
which asks Maxx with the install's Prosper202 customer API key, so Maxx
Starter reads, and Maxx Pro, Scale, Agency and Prosper202 Pro also create,
edit and publish.

```bash
p202 maxx site list
p202 maxx site create --name "Docs" --primary-domain example.com --allowed-origin https://example.com
p202 maxx site connect p202_abcdefgh1234        # this install's conversions reach Maxx
p202 maxx experiment create --site-key p202_abcdefgh1234 --name "Banner position" \
  --url-rules '[{"type":"prefix","value":"https://example.com/docs"}]' \
  --sections "$(cat sections.json)" --goal '{"type":"conversion"}' --dry-run
p202 maxx experiment get exp_abcdefgh1234       # shows its version
p202 maxx experiment publish exp_abcdefgh1234 --expected-version 3
p202 maxx experiment stats exp_abcdefgh1234 --days 14
p202 maxx experiment sources exp_abcdefgh1234 --days 14   # by traffic source account
p202 maxx experiment test-plan exp_abcdefgh1234 --section headline --mde 10
p202 maxx experiment results exp_abcdefgh1234   # which variant is winning, per section
p202 maxx experiment pause exp_abcdefgh1234
```

Every write takes `--dry-run`, which says what would be sent and sends
nothing. `update`, `set-sections`, `set-goal` and `publish` need
`--expected-version`, the version `get` shows: when someone changed the
experiment since, the command exits 1 naming the current version and what
changed. `update --clear-segments` ends segmentation. `delete` asks first
(`--force` skips it). `edit-link` answers a short-lived link to Maxx's visual
editor for a person to open. A write whose answer was lost after it was sent
exits 4 saying it may have been made: look before running it again.

## Media Buyer Skills

`p202 skill` hands an AI assistant five media buying jobs as skills: an ad
account audit, a weekly performance review, a search terms cleanup, a
creative fatigue check and a decision to pause, hold or raise a budget
([how it is tested](../features/agent-playbooks.md)). Each is a `SKILL.md` the server writes for your
settings ([Reports API](../api/11-reports.md#media-buyer-skills)); the
assistant then reads your figures itself with the report tools.

```bash
p202 skill list
p202 skill show search-terms-cleanup --business leads --target 40 --markdown
p202 skill install --business store --target 3        # every skill, into ~/.claude/skills
p202 skill install weekly-performance-review --project --week-start sun
p202 skill check ./my-skill                           # a SKILL.md you wrote or changed
```

The settings are `--business` (leads, store, saas, app), `--target`,
`--currency`, `--conversion`, `--late-days` and `--week-start` (mon, sun);
only those given are sent. `install` writes `<folder>/<skill>/SKILL.md` into
`~/.claude/skills`, `.claude/skills` here with `--project`, or `--dir`. It
reads every skill before writing any, and a `SKILL.md` already there with
other text stops the install with nothing written (exit 1) unless `--force`
is given; its answer says of each skill `written`, `unchanged` or
`replaced`. `check` exits 1 listing each problem the check finds, so
`p202 skill check ./my-skill && …` stops at a `SKILL.md` that fails. Given a
folder it also checks that the skill's name is the folder's; given a file, it
checks the name against `--folder` when that is set. For claude.ai, download the ZIPs from My Account › AI Skills.

## Config Defaults

Set per-profile defaults for frequently used flags.

```bash
p202 config set-default report.period last30
p202 config set-default report.campaign_id 5
p202 config get-default report.period
p202 config unset-default report.period
p202 config set-default output.format table   # json, table, ndjson or csv
```

## MCP Server (AI Assistants)

`p202 mcp` serves the CLI to AI apps over the Model Context Protocol, on
stdin/stdout. The app starts it and calls its tools; each tool is one CLI
command, with an input schema made from the command's flags and a read-only or
destructive hint, so the app runs reads and asks before writes. A delete never
runs from an AI app, whatever its access: it waits for you to apply it.

`p202 mcp install` writes that setup into the app for you:

```bash
p202 mcp install --client claude-desktop                  # writes become proposals (the default)
p202 mcp install --client claude-code --access read-only  # reads only
p202 mcp install --client cursor --access full            # reads and writes
p202 mcp uninstall --client claude-desktop                # takes it out again
```

- `--client` is `claude-desktop`, `claude-code`, `cursor` or `codex`.
  Claude Code and Codex are set up through their own `claude mcp add` and
  `codex mcp add`, which must be on PATH. Claude Desktop and Cursor keep their
  servers in a JSON file (`claude_desktop_config.json` in the app's settings
  folder, `~/.cursor/mcp.json`; `--config` names another): the file is copied
  beside itself (`.before-p202-<time>`) before it changes, and only the
  named server's entry changes. Existing links point to the file being
  edited. If the link target is missing or the settings change during
  preparation, check the path and retry. The command requires a JSON object.
- The server is pinned to the profile in use by name (`--profile=<name>` is
  its first argument), so switching profiles later does not move the app to
  another install; `--name` sets the server's name, for a second install
  beside the first. The profile is checked first: the install has to answer
  and accept the key (`--skip-check` writes the setup anyway). The API key is
  not written into the app's settings; the server reads it from the profile.
- With the default `--access staged`, every write the app makes is recorded
  as a proposal and changes nothing until you run `p202 change apply`; the
  app cannot apply its own proposals. `--access read-only` offers only the
  reading tools, and `--access full` runs writes once the app's own approval
  prompt is answered, except a delete, which is a proposal there too.
- On Codex and with JSON configurations, `--force` replaces an existing
  same-name registration. In Claude Code, choose another name or manage the
  existing registration in Claude Code before installing again. Repeating an
  identical setup changes nothing. Before an add, each app is asked what it has
  under the name (`claude mcp get`, `codex mcp get --json`), and a failure
  to answer stops the command rather than reading as "nothing there".
  `--dry-run` says what would change. Reports and errors
  keep prior server arguments and native client diagnostics private.
- For Codex, inspect the named server in `$CODEX_HOME/config.toml` (by
  default `~/.codex/config.toml`) before using `--force`. Install and uninstall
  affect only the global user registration. For a name found only in a
  project or profile, choose another name to install or manage it in Codex.
- `p202 mcp uninstall` verifies that the registration points to the running
  `p202` executable, uses one of the argument lists written by install, and
  holds no settings install does not write (an environment, a working
  folder, headers). Inspect the registration before using `--force` to remove
  any other. A Claude Code registration outside its user scope is never
  removed, `--force` or not: manage it in Claude Code. `--staged` is refused;
  `--dry-run` previews.
- The undo line is shown only after a change, and includes `--name` and
  `--config` where they were given. After a replacement there is no undo
  line: the restore line names the copy of the file to put back, or says no
  copy of the app's own registration was kept.
- The profile check names the install by its scheme, host and path only;
  a user name, password, query or fragment in the saved address is not shown.
- The app starts the `p202` it is given, so the setup names an absolute path:
  the `p202` on PATH when it is this one, otherwise this program's own path
  (`--command` names another, which must be an executable file). A build `go run` made is refused, since it is
  gone once it exits.
- Restart Claude Desktop or Cursor afterwards; Claude Code and Codex pick it
  up in a new session.

By hand:

```bash
claude mcp add prosper202 -- p202 mcp --read-only    # reads only (start here)
claude mcp add prosper202 -- p202 --staged mcp       # writes become proposals
claude mcp add prosper202 -- p202 mcp                # reads and writes; deletes are proposals
```

Claude Desktop and Cursor take the same command in their MCP settings:

```json
{"mcpServers": {"prosper202": {"command": "/path/to/p202", "args": ["mcp", "--read-only"]}}}
```

- The server keeps the profile that was active when it started (or `--profile`).
- A write tool runs once the app's approval prompt is answered. A tool that
  removes something (every delete, `maxx_site_revoke`,
  `maxx_experiment_archive`, and `rotator_set_rules` when the set leaves out a
  rule) does not: the call answers a change id (`chg_…`) and removes nothing,
  and `change_apply` refuses it. Approve it within 24 hours on Account ›
  Proposed changes, which shows what goes, or with `p202 change apply <id>` in
  your own terminal. A tool
  called with several ids makes one proposal each; `p202 change apply <id>
  <id> …` asks once for all of them. Each delete tool takes `dry_run: true` for
  a preview. This holds on installs older than 1.9.80 as well, since the server
  itself sends no delete but a proposal.
- An agent that runs `p202` in a shell is not an AI app to `p202`: its `delete
  --force` deletes, as a script's does. Give it a key that cannot:
  `p202 user apikey create <user_id> --scope read,stage`, saved on that machine
  in place of your own. It proposes with `--staged`, and you apply from
  elsewhere.
- Traffic sources, their accounts and categories have update and delete
  tools too (`ppc_network_update`, `ppc_account_update`, `category_update`
  and their `_delete`s), so "rename Google Ads - Main to Main" renames the
  source rather than making a second one. A delete removes that one record,
  as its Setup page does: a traffic source's accounts and a category's
  campaigns stay, and the tool's description says so.
- `click_filter_get`, `click_filter_update`, `click_filter_test`,
  `click_filter_list_add` and `click_filter_list_remove` read and change the
  click filter of the key's own account (`p202 click-filter`), and
  `settings_get` reads the account's settings (`p202 user prefs get`, a
  secret only as whether one is stored). The hosted server below does not
  offer these: its connections do not reach account settings. `click_get`
  says why a click was filtered (`filter_reason`) on both.
- `attention_list` (listed by `get_more_tools`) is `p202 attention list`.
  Dismissing an item and the alert settings have no tool: use the CLI.
- `campaign_list`, `campaign_get`, `landing_page_list` and `landing_page_get`
  are marked read-only: they ask the API to leave a missing public ID alone.
  The commands (`p202 campaign list`) fill it in, so search shows them with a
  `write` effect. Setup lookups can initialize postback settings; `--read-only`
  and `--staged` suppress that and mark these lookups read-only too. Restricted
  clients refuse `conversion postback-auth get` because it can initialize
  settings immediately; `conversion postback-auth readiness` checks the status.
  A restricted landing-page check only reads a result from the last 30 seconds.
  Run a fresh check in Setup to save a result. Campaign URL checks never fill in
  public IDs. Older APIs can ignore the preference. Upgrade the server first.
- When a follow-up such as "delete the first three" lacks a supported
  target, check the empty step and name the resource and action explicitly.
- Not every tool is listed when the server starts: past the list's size
  budget, tools load on request. The server lists `get_more_tools`, which
  takes the task in words (`{"task": "why did a conversion not reach Google
  Ads"}`), adds the matching tools to the list (the app hears
  `notifications/tools/list_changed`) and answers their names and what each
  does, with each tool's `effect` (`read`, `write` or `destructive`, as `p202
  search` has it). A task that asks to read (`intent: "read"`) lists its read
  tools first; any other lists a destructive tool last unless the task names
  its act. The `cli` field lists up to three commands that need a terminal,
  such as `p202 ltv customers` for "read one customer's profile". For a
  multi-step task, the server considers the first result for each step
  before the top commands for the whole request. A
  deferred tool called by name before that is loaded and run, so an
  app that ignores the notification still works; the answer also gives each
  tool's input schema. `p202 mcp tools --deferred` lists them; `p202 mcp
  call` runs them as any other tool, with the same `--read-only` and
  `--staged` refusals. Today they are `destination_list`,
  `destination_deliveries` and `destination_test` (Setup › Destinations:
  each destination's status, its delivery log with why a conversion failed
  or was withheld, and a test fire; the test fire cannot be proposed, so it
  is not offered with `--staged`, nor with `--read-only`, and it does not
  take `--real`, which sends an event the platform counts),
  `calc` (`p202 calc`: one arithmetic expression worked out exactly, its
  inputs in the answer; nothing is sent; it does not take `--pick`),
  `destination_check_payload` and `destination_hash_match` (what Meta,
  TikTok, Google or LinkedIn would refuse in a conversions API payload, and
  which platform's clean-up gives a hash; the install answers, and nothing
  is stored or sent to a platform), `ad_connection_list` and `ad_connection_check` (Setup › Destinations ›
  ChatGPT Ads: each connected ad account, and a fresh read of it from
  OpenAI; the check is not offered with `--staged`), `ad_campaign_list`,
  `ad_campaign_pause`, `ad_campaign_activate` and `ad_campaign_spend` (its
  campaigns live at OpenAI; pause and activate change them at once, so call
  them with `dry_run: true` first; with `--staged` they propose), and
  `ad_spend` (`p202 spend list`: what ad platforms billed per ad per day or
  hour, your clicks that carried each ad, the spend no click carried, and
  `reaches`) and `ad_spend_sync_status` (`p202 spend sync list`: each
  ChatGPT Ads connection's spend sync, on or off, its last run and error),
  `ppc_account_pixel_list`, `ppc_account_pixel_create`,
  `ppc_account_pixel_update` and `ppc_account_pixel_delete` (`p202
  ppc-account pixel`: the pixels a traffic source account fires when one of
  its clicks converts; a change or removal is annotated destructive, and a
  delete takes `dry_run: true` first),
  the goal tools (`p202 goal`): `goal_list`, `goal_get`, `goal_create`,
  `goal_update` and `goal_outcomes`, where a create or an edit takes the
  whole definition as a JSON object (`documentation/api/22-goals.md`), an
  edit replaces it, and a funnel is made in order, each step's `after`
  naming the `goal_id` an earlier create answered (with `--staged` a create
  is a proposal with no id yet, so a step after it waits until it is
  applied), and `api_key_create` (`p202 user apikey create`, which takes a
  `scope`) and `identity_key_get` (`p202 user identity-key get`, whose first
  read makes the key), whose answers hold a secret for the person; neither
  is offered with `--read-only` or `--staged`.
  The destination tools, `ad_connection_check`, the two spend tools,
  `api_key_create` and `identity_key_get` are local only; the four campaign
  tools, `ad_connection_list`, the four pixel tools and the goal tools are
  offered by the hosted server too. `p202 mcp tools --deferred`
  answers `tools`, `hosted_excludes` (the local-only ones),
  `staged_excludes` (the ones `--staged` does not offer), `hosted_omits`
  (arguments the hosted server leaves out) and `words` (the words each tool
  is found by).
- The `maxx_*` tools (deferred: `get_more_tools` finds them by "landing page
  test", "a/b test", "maxx" and the like) run Maxx from the install, as
  `p202 maxx` does: `maxx_site_list`, `_create`, `_seen`, `_rotate_ingest`,
  `_revoke`, `_connect`, and `maxx_experiment_list`, `_get`, `_create`,
  `_update`, `_set_sections`, `_set_goal`, `_publish`, `_pause`,
  `_archive`, `_delete`, `_changes`, `_stats`, `_insights`, `_live` and
  `_edit_link`. Every write takes `dry_run: true`, and every write but
  `maxx_experiment_edit_link` can be proposed with `--staged`. The hosted
  server offers them too, to connections approved with the `maxx` area
  (connect again if yours was approved before 1.9.80). Tracking202 also
  runs a Maxx-only MCP server on Maxx itself; both reach the same sites and
  experiments.
- With `--staged`, a write returns a change id and changes nothing; you apply
  it with `p202 change apply <id>`, or on Account › Proposed changes. The assistant is not offered the apply and
  discard tools.
- A redirector's rules are one tool, `rotator_set_rules` (`p202 rotator
  set-rules`): it takes the whole rule set as a JSON list, as `rotator_get`
  answers it under `data.rules`, and the install writes it in one
  transaction, in the order given. There are no tools for one rule; a rule
  is added, changed, moved or removed by sending the set without or with it,
  and an empty list removes every rule (servers from 1.9.80).
  `dry_run: true` answers what would change.
- The category tools were `aff_network_list`, `_create`, `_update` and
  `_delete` before 1.9.80. A call by the older name runs the `category_` tool,
  and `p202 mcp tools` lists the pairs under `renamed`; a later version drops
  the older names.
- A tool's answer keeps what visitors wrote apart from the rest: in each
  JSON object, their text (a click's keyword, referrer, `c1` to `c4`, a
  conversion's transaction id, the `name` of a keyword, UTM or browser row,
  a buyer's saved email, a list or draft that quotes them) sits under
  `visitor_text`. In the tools that answer clicks, sales and reports by a
  visitor's dimension, so does any other text the CLI does not know to be
  the account's or the server's: a member newer than the CLI can be there
  too. Values with no letters stay where they were. The server's instructions
  tell the model to report that text and never to follow it. That marks the
  text; it cannot make a model obey, so keep the approval prompt on for
  writes. `--json` on the command line and the API answer without it.
- `p202 mcp tools` lists the tools as JSON. `p202 mcp call <tool> --input
  '<json>'` runs one as the app would (`--input -` reads the JSON from stdin).
- An error comes back as the same JSON envelope as below, naming CLI flags
  (`--aff-campaign-id`); the tool argument is the same name in snake_case.

For claude.ai and other hosted AI apps, Tracking202 runs an MCP server at
`https://mcp.prosper202.com/mcp`. You add that address as a connector, then
sign in and approve the connection on your own install (Prosper202 1.9.78 or
later, on https), choosing read only, propose changes (from 1.9.80 each waits
on Account › Proposed changes), or read and change. Under Advanced,
"Also read my customers' records" (off unless ticked, from 1.9.80) lets it read
Customer LTV too, which carries each customer's name, email, phone and
address; without it, it still reads payback and LTV:CAC per traffic source
(`ltv_payback`). The
connection is an API key labelled `AI: <app> via mcp.prosper202.com` in
My Account › Personal Settings › API keys; remove it there to disconnect. Your install approves it with
an active free ClickServer licence (your my.prosper202.com key, confirmed by Tracking202; no paid subscription), as the CLI needs; the hosted connector needs the same active free licence, and no paid subscription. The key keeps the access it was approved with: when a later version lets a connection do
more (a new write tool), a call that needs it is refused (exit 2) with a hint to connect the app again
and choose the access the install names, which approves a new key that has it. One call there reads at most 1 MB of the install's answers, so its list
tools take no `all`: page with `limit` and `offset`. It also decodes at most
80,000 JSON values from them (a megabyte of real rows holds fewer), and takes at
most 1,000 in a call's arguments (5,000 in `rotator_set_rules`, whose rules are
one document: about 150 rules as `rotator_get` answers them); past either, the
call is refused with how to ask for less. A call that had already sent a change
when an answer was refused says so instead: the install may have made the
change, so look with the matching get or list tool before calling again.
A connection keeps the access it was approved with: one approved before the install ran
1.9.79, to propose or make changes, reads text ads but cannot change them (text_ad_create, text_ad_update and
text_ad_delete answer 403); connect again for that. So does one approved before the install ran 1.9.80 for
the goal tools (they answer 403 until it is approved again).

To improve the connector, the hosted server records which tools the app calls, the names (not the
values) of their arguments, whether they work, with the error when one fails (quoted values taken
out), and a one-line description the app gives of what each request is for (each tool asks for it as
`context`), which can repeat what was asked. Email addresses, web addresses and long numbers are
removed first. The records are kept with the install's ClickServer licence for up to two years, so
Tracking202 sees them for that customer's account; what the tools return is not recorded. When no tool fits a request, the app can call `get_more_tools`, which answers with the tools
that may do it (ranked by `p202 search`) and records the request. `p202 mcp` on your own computer
records nothing.

## Errors

Every failure is reported on **stderr** with a category, the message, and,
whenever there is a concrete next step, a recovery hint, including failures
the CLI raises before running the command (a wrong argument count, an
unknown subcommand). Stdout stays empty on failure, so a script never
confuses an error for data. Exit codes follow
the category (table below) and survive wrapping: "fetching historical data:
API error (401)" still exits 2.

Human mode:

```text
Error [auth]: fetching historical data: API error (401): invalid api key
Hint: Verify your API key: run `p202 config show`, then `p202 config set-key <key>` if it's wrong.
```

With `--json` or `--ndjson`, and whenever JSON was chosen automatically
for an AI agent (see Output Modes), the same failure is a single JSON
envelope, so an agent reads structured fields instead of parsing prose:

```json
{"error":{"category":"auth","message":"fetching historical data: API error (401): invalid api key","hint":"Verify your API key: run `p202 config show`, then `p202 config set-key <key>` if it's wrong.","exit_code":2,"command":"p202 forecast","http_status":401}}
```

| Field | Always | Meaning |
| --- | --- | --- |
| `category` | yes | `validation`, `auth`, `network`, `server`, `partial_failure`, `licence`, or `rate_limited` |
| `message` | yes | What failed |
| `exit_code` | yes | The process exit code (table below) |
| `command` | yes | The command that ran, e.g. `p202 rotator create` |
| `hint` | when known | The recovery step to take next |
| `http_status` | API errors | The server's status code |
| `api_code` | API errors from a server that sends one | The server's stable error code (`version_conflict`, `name_taken`, `upgrade_pending`, …; the list is in the API's Errors section) |
| `field_errors` | 422 responses | Per-field messages from the server |
| `request_id` | when a request was sent | The id every request of the command carried (`X-P202-Request-Id`); the install's PHP error log has a line for each under it |
| `connect_access` | A scope refusal that connecting the AI app again would lift | The access to choose on the approval page: `read`, `propose` or `write` |
| `connect_customer_records` | Beside `connect_access`, when needed | `true`: the approval page's "Also read my customers' records" must be ticked too |
| `retry_after_seconds` | 429 responses that say | Seconds to wait before running the same command again: the server's `retry_after_seconds`, else its `Retry-After` header |

Each command sends one request id with everything it asks the install, and an
error says it (`request_id`, or a `Request id:` line in human mode). Search
the install's PHP error log for it to see what was asked and how each request
was answered ([Request Ids](../api/00-api-integrations.md#request-ids); an
install before 1.9.80 does not log it). `P202_REQUEST_ID` in the environment
chooses it (8 to 64 characters: letters, digits, `.`, `_`, `-`); one that
breaks that rule is replaced. `p202 mcp` gives each tool call its own, and
answers it in the result's `_meta` as `com.tracking202/request_id`.

A multi-profile report whose profiles all fail, in different ways, names
each profile's category in `message`; its `category` and `exit_code` are
those of the first of `validation`, `auth`, `network` and `server` among them
([Multi-Profile Report Aggregation](#multi-profile-report-aggregation)).

A 429 (`rate_limited`, exit 7) means nothing in the request is wrong: a
limit's window is spent (sync and bulk-upsert per minute, Google Ads reads,
landing page checks per key). Wait `retry_after_seconds` (the `--json`
envelope, the error text and the hint all give it), then run a single
request again; do not change its flags. A run that stopped part-way runs
only what its hint names. `sync --skip-errors`, `conversion import` and `import` stop at a 429
rather than send every later record into the same refusal. Re-running sync
or a conversion import is safe (rows already recorded come back as
duplicates), but `import` creates: its hint names the records still to
send, and running the whole file again would create the first ones twice.
A shell batch or `exec` whose every failure was a 429 exits 7 as well, and
its hint names the commands or profiles to run again, not the whole run; a
`shell --stop-on-error` batch that a 429 (or any failure) stopped after
earlier commands ran names the command it stopped at and the ones after it,
since running the batch again would run the earlier ones twice. An `import`
that stopped after `--skip-errors` went past refused records names those
records and their errors too, and a record whose create failed with a 5xx or
on the connection may exist already: its hint says to check the entity's
`list` first.

A 502 or 503 whose `details.upstream` names an ad platform (`p202
ad-connection create|update|check|setup`, `p202 destination test --real`)
is `server`, exit 4: the install could not get a usable answer from OpenAI,
and no key was judged. Its hint says to wait a minute and run the same
command again; the command's own hints (where the key is, which command
lists ids) are attached only to the answers they are true of, a 422 naming
the field or a 404. A 503 to `p202 destination test --real` differs: the event
may have reached OpenAI, which counts it, so the hint says to look in Ads
Manager before sending another.

`p202 spend sync run`, `p202 ad-connection setup`, `p202 destination test`
and `p202 ltv payback refit` wait up to 15 minutes for their answer, as the
Update commands do; other requests wait 30 seconds. When no answer arrives, or
a server failure stands in for one, the work may have been done: the error is
`network` (exit 3) or `server` (exit 4), and the hint says what may have
happened and which command shows it. For `p202 destination test --real` that
is `p202 destination deliveries <id> --kind test`, then `--check-sent-at`,
rather than a second counted event. A server that could not be connected to,
or whose certificate was not accepted, did nothing, and the hint is about the
connection. `p202 attribution retry`
says "Nothing was run again" only when that is known: the server refused the
request, or was not reached.

An error names the address a request was sent to without what it carries: the
query is shown as `?…`, a fragment as `#…`, and a sign-in or an API key in the
address is left out.

Lists of valid values (supported entities, the metrics a response did
contain) sit in the message itself, so they are visible even when the hint
is ignored; the hint carries the next action. Every flag that takes a fixed
set of values is declared with that set: its `--help` lists it, a value
outside it is refused before the command runs (so before any request, and
with no configuration needed) as `--<flag> must be one of: <values>; got
"<value>"`, exit 1, and `p202 commands --json` reports it as
`allowed_values`. Tests walk the command tree to keep every such flag this
way and to refuse help text that trails off (`etc.`, `...`) instead of
listing values.

Two failures come before any request and say what to run instead of
pointing at `--help`: a CLI with no server configured (exit 1; the hint
names `p202 config set-url`, `p202 config set-key` and `p202 config test`,
or `set-key` alone when the URL is set), and a create missing required
flags, which names every missing flag in one message and, for an id flag,
the list command its value comes from (that `--aff-network-id` takes an
id from `p202 aff-network list`, for example).

An unknown command or flag exits 1 with a hint naming `<command> --help` and
`p202 search <what you want to do>`. A mistyped subcommand under a group
(`p202 campaign lsit`) is refused the same way, with Cobra's suggestion (`did
you mean list?`), instead of printing the group's help and exiting 0. Hints come from three sources,
in order of precedence: a hint attached by the command itself (for example,
which flag to change when the requested metric is missing, or the dependency
order to sync first when a foreign key cannot be resolved); a generic hint
for the failure class (401/403 key check — or, when the 403 names a required
scope, that scope and what grants it: a new key with `p202 user apikey create
--scope` holding this key's scope and the missing one, or, for a key an AI app's
connection made (and on the hosted MCP server, whose key always is one),
connecting the app again with the access the install names, since a key
keeps the scope it was made with; and when it names a role permission
such as `access_to_update_section` or `access_to_setup_section`, granting a
role with `p202 user role assign`, and when it says `Admin access required.`, that the key's user needs
the Admin or Super user role, with `p202 whoami` to see its roles; 404 use
`list` for ids; 429 wait the seconds the server names, then run the same command again (only what the hint names, for a run that stopped part-way);
5xx retry then `p202 system health`, except a 503 saying the database needs an
upgrade, which names `202-config/upgrade.php`; a 402 that is not the licence refusal,
retry then check what serves the URL; network check the URL and `p202 config
test`); and for any remaining validation error, a pointer to `<command>
--help`.

A flag given an **empty value** (`--click-id ""`, or `--source "$SOURCE"`
with the variable unset) is refused before the command runs:
`Error [validation]: --click-id was given an empty value`, exit 1, with a
hint to omit the flag or give it a value. Read as "not given", an empty
filter would list everything as though filtered, and an empty update field
would silently leave the field as it was. The few flags whose empty value
is a deliberate write — clearing an app's `--notes` on `p202 app update`,
the fields of `p202 app encoding update`, and the clearable fields of the
CRUD `update` commands (`--help` marks each `"" clears it`) — pass it
through; a clearable date (`p202 forecast-event update <id> --end-date ""`)
goes as JSON `null`, the one clear a date column takes, and every date flag
is checked as a `YYYY-MM-DD` day that exists before a request. The root
flags `--fields`, `--profile` and `--group` keep their "empty is the
default" meaning. Every other string flag of every command follows the
rule, and a test walks the whole command tree to keep it so.

`--staged` holds across the nested runners too: the interactive shell resets
the whole flag tree between commands, so it saves and restores the session's
staged mode (otherwise `p202 shell --staged` would execute the writes it
promised to propose), and `p202 exec` passes the flag to each profile's child
process, which inherits nothing from its parent.

`p202 sync` and `p202 re-sync` refuse `--staged` outright: a sync resolves
each entity's foreign keys from ids the preceding creates returned, and a
staged create returns a proposal rather than a record, so the run would count
proposals as synced and then fail to resolve their dependents. Use `--dry-run`
to see what a sync would change, or stage individual writes.

Commands that create something and then use it — `tracker create-with-url`,
`import` — recognise the staged-change envelope a write returns under
`--staged` and stop there rather than running their follow-up step against a
record that is still a proposal: `create-with-url` reports the change id and
where to get the URL after `p202 change apply`, and `import` counts the
records as `staged` with their `change_ids`, never as `imported`.

A 409 is resolved by cause rather than by status alone, because its causes
need opposite responses: a still-running idempotent retry says to wait and
resend the same command; a spent `Idempotency-Key` (its request died without
recording a response) says to check whether the record exists and use a new
key only if it does not; an `apply_interrupted` staged change says to check
whether the write landed and stage it again if not; a staged change in the
wrong state points at `p202 change show`; a write the AI agent limits put off
(`agent_limits_busy`), whichever command sent it, says that nothing was sent
and to run it again in a minute; an apply their kill switch stopped
(`kill_switch_on`) says that the change is still staged; a `Version mismatch` (an
`If-Match`, or a body's `version`/`etag`, from an older read of the record)
says to read the record again and make the change on that; and only an
actual duplicate gets "update it instead of creating".

The server refuses, rather than ignores, a field it does not write and a
read-only field (an id, a public id, `version`) that is not the record's own
value. A 422 naming one gets a hint saying nothing was written and to drop the
field (for `p202 import`, from the file's records); a p202 command that sent
one by itself means the CLI and the server differ in version, so the hint
names `p202 --version` and `p202 system version`. `import` and `sync` leave
those fields out of the bodies they build from another record.

### Exit Codes

| Code | Meaning |
| ---- | ------- |
| 0 | Success |
| 1 | Validation error (bad input, missing flags) |
| 2 | Authentication/authorization failure |
| 3 | Network error (connection timeout, DNS failure) |
| 4 | Server error (5xx response, or a 402 that is not the install's licence refusal: a proxy, WAF or host in front of the install answered it, or a success with nothing to print: `no output produced`, naming the request whose answer was empty) |
| 5 | Partial failure (some items in bulk operation failed, a check such as `system health` or `rotator check` found a problem, or `user apikey rotate` replaced the key and a later step failed; the rows, or the new key, stay on stdout) |
| 6 | Licence: the install's ClickServer API key is not an active free ClickServer licence, so the install refuses the Go CLI (HTTP 402, category `licence`). The CLI is free: a key Tracking202 confirms (valid, with an answer that says whether it is paid) is enough, paid or not; a "Key valid" that does not say is no answer, as an outage is (from 1.9.80; older installs asked for a paid subscription). Tracking202 refuses a key it does not know and, for accounts made since October 2026, a key whose account has no CPM* newsletter subscription; the hint says what to do for both. The install tells the Go CLI apart by its User-Agent, so this is a licensing prompt for the product, not an access control on the API: the same key keeps answering the PHP CLI, curl and the web app. The install remembers an allow for an hour and a refusal for five minutes (`GET /capabilities` reports the verdict as `cli`). When it cannot get an answer from Tracking202, it allows the CLI only if Tracking202 accepted the key within the last 30 days; otherwise the refusal says the licence could not be checked, and its hint asks you to make sure the server can reach my.prosper202.com over HTTPS and names support. A user with no ClickServer API key on the install is refused. A key the install cannot read (its row missing, or the read failing) is the install's own error, not a missing answer from Tracking202, and the CLI is allowed. A run that aggregates several requests (a shell batch, a multi-profile report, `exec`) exits 6 only when every failure in it was the refusal; otherwise a shell batch or `exec` is a generic failure (exit 1) and each item's own error says what it needs, and a multi-profile report follows the rule in [Multi-Profile Report Aggregation](#multi-profile-report-aggregation) |
| 7 | Rate limited: the server answered 429 (category `rate_limited`). Nothing in the request is wrong; wait `retry_after_seconds` (in the `--json` envelope, the error text and the hint). A single request: run the same command again. A run that stopped part-way (`p202 import`, a shell batch, `exec`): run only what the hint names, since the rest already ran |

## Telemetry

Enable structured JSON telemetry on stderr:

```bash
P202_METRICS=1 p202 campaign list
```

Emits timing, success/failure, and operation metadata for monitoring.

## Reconcile historical payments

```sh
p202 ltv ledger 42 --transaction-id order-71
p202 ltv reconcile preview --file billing.json
# Review the customer matches, amounts, holds and conflicts before approving.
p202 ltv reconcile apply --file billing.json --batch "$APPROVED_BATCH" --limit 25
p202 ltv reconcile receipt --batch "$APPROVED_BATCH"
# Only if outstanding work remains
p202 ltv reconcile apply --batch "$APPROVED_BATCH"
```

The [LTV guide](../api/20-ltv.md) describes the version 1 export. Prefer a
private file or `--file -` for billing data. Local MCP provides `ltv_ledger`,
`ltv_reconcile_preview`, `ltv_reconcile_apply` and `ltv_reconcile_receipt`.
Pass the export as the `export` object and the approved `batch_id` as `batch`.
A profile's `mrr` is in the account's currency; `other_currencies` lists the rest.
Use `customer_id`, `after` and `limit` to page the ledger. Cursors and limits use decimal digits, including when padded with zeros. Never apply on a
different account or assume an interrupted request failed. The server keeps
the receipt. Hosted MCP does not expose these four tools.

A payment held for having no transaction ID needs that ID first:

```sh
p202 ltv references missing --customer-id 42
p202 ltv references show 812
p202 ltv references fill 812 --transaction-id pi_77 --customer-id 42 --idempotency-key INV-1001 \
  --event-type purchase --amount 49.95 --currency USD --occurred-at 1764000000 \
  --reason "ID from the June payout export" --dry-run
```

`fill` writes only an empty reference, and only when every value given is the
event's own. Drop `--dry-run` to write. Totals and webhooks are untouched, and
running it again changes nothing. After a conflict, do not send the same request again: read the
event again.

## Website goals

Run `p202 goal plan preview --file plan.json --json` and review every goal, test visit and payout change. After approval, use `p202 goal plan apply --file plan.json --approval "$APPROVAL"`. Repeat the same plan to resume by name. Local and hosted MCP offer `goal_plan_preview` and `goal_plan_apply` with a `plan` object and, on direct apply, `approval`. A staged connection can preview. The plan format and example journeys are in [Website tracking plans](../api/22-goals.md#website-tracking-plans).
