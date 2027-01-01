# Update API (CPC, subids, revenue reports)

The UI's **Update** section as REST: set what a set of past clicks cost,
mark subids converted, delete subids, reset a campaign's subids, and upload a
network's revenue report. Each endpoint runs the page's own code (the same
classes behind `tracking202/update/`), so a request here and a form there do
the same thing.

## Endpoints

| Method | Path | The page | Writes |
| ------ | ---- | -------- | ------ |
| `POST` | `/clicks/cpc` | Update CPC | `click_cpc` of the clicks a check counted |
| `POST` | `/clicks/delete` | (none) | deletes clicks with their conversions and goal outcomes |
| `POST` | `/conversions/subids` | Update Subids | a `subid_upload` conversion per click, once |
| `POST` | `/conversions/subids/delete` | Delete Subids | clears each click's conversions |
| `POST` | `/conversions/subids/reset` | Reset Campaign Subids | clears a category's or campaign's converted clicks |
| `POST` | `/conversions/uploads` | Upload Revenue Reports | a `revenue_upload` conversion per CSV line, as a new batch |
| `GET` | `/conversions/uploads` | Upload Revenue Reports | nothing: the account's upload batches, newest first |
| `POST` | `/conversions/uploads/{id}/undo` | (none) | deletes the batch's conversions; each click goes back to its value before the upload |

## What every one of them shares

- **Permission.** The role permission the pages ask for:
  `access_to_update_section` on every endpoint, and
  `delete_individual_subids` as well on `/conversions/subids/delete` and
  `/clicks/delete` (a Campaign manager has the Update section but not that). A role without it is
  a `403` naming the permission — on a dry run too.
- **Scope.** `clicks:write` for `/clicks/cpc`, both `clicks:write` and
  `conversions:write` for `/clicks/delete`, `conversions:write` for the
  rest. A preview needs the write scope, as a `DELETE ?dry_run=1` does.
- **Preview.** `?dry_run=1` answers what the write would do
  (`"dry_run": true`) and writes nothing. It goes in the query string; in the
  body it is refused. `dry_run=tru` (any value but `1/true/yes/0/false/no`)
  is a `422`, never the write.
- **Strict input.** An unknown field is a `422` naming it (a misspelled
  filter must not widen an update to every click); an id that is not a whole
  number, a subid list item that is not a string or integer (named by its
  position, `subids.3`), a CPC with more than five decimals — each is refused
  under its field, never cast.
- **Not stageable**, but for undoing an upload: `?staged=1` is a `422`. Run
  the dry run, then the write. A staged undo's `preview` counts what it would
  delete, without the rows.
- **Safe to send again.** Marking a converted subid adds nothing, clearing a
  cleared one clears nothing, a CPC confirm that no longer counts the same
  writes nothing, and a report uploaded twice records it as a newer batch
  that replaces the first's values.
- **Stopped part-way.** The subid and upload endpoints write one click (one
  line) per transaction. If one fails, those before it stay written, and the
  answer is a `500` whose message says how many, and that sending the same
  request again is safe:

  ```json
  {"error": true, "status": 500, "message": "Marking stopped at line 13 (subid 940013): 12 subids were marked before it and stay marked. Sending the same list again is safe: a subid already marked is left as it is, so only the rest are marked."}
  ```

## Update CPC — `POST /clicks/cpc`

Sets the cost of past clicks: every click of the account between `from`
00:00:00 and `to` 23:59:59 **in the account's time zone** (`user_timezone`,
answered as `timezone`), narrowed by any filter. Two steps.

A click a redirector link re-clicked has a row for each visit, and every row
carries the cost of its first visit
([Clicks](09-clicks.md#a-click-a-redirector-link-re-clicked)). Such a click is
chosen by its first visit — that visit's time must be in the range, and its
campaign, traffic source and the other filters must match — and the new CPC
is written on every visit of it. Before 1.9.79 each visit was chosen by its
own time, so a range holding only a re-click repriced that visit of a click
that arrived on another day. A click re-clicked before 1.9.79 that the cron
job has not yet brought to one visit
([Upgrading](../tutorials-and-guides/05-upgrading-prosper202.md)) is taken at
each of its visits in the range, and written from that visit on.

**1. Check** (`?dry_run=1`): count the clicks, and name the latest of them.
A check of days that reach now takes up to a second: it counts the clicks of
the second it was asked in once that second is over.

```bash
curl -X POST "$P202/api/v3/clicks/cpc?dry_run=1" -H "Authorization: Bearer $KEY" \
  -d '{"from": "2026-10-01", "to": "2026-10-07", "cpc": "0.25", "aff_campaign_id": 12}'
```

```json
{
  "data": {
    "dry_run": true,
    "matching": 418,
    "through_click_id": 940418,
    "cpc": "0.25000",
    "from": "2026-10-01", "to": "2026-10-07",
    "from_time": 1790827200, "to_time": 1791431999,
    "timezone": "America/New_York",
    "filters": {
      "aff_network_id": {"id": 0, "name": "Every category"},
      "aff_campaign_id": {"id": 12, "name": "Hosting offer"},
      "ppc_network_id": {"id": 0, "name": "Every traffic source"},
      "ppc_account_id": {"id": 0, "name": "Every account"},
      "landing_page_id": {"id": 0, "name": "Every landing page"},
      "text_ad_id": {"id": 0, "name": "Every text ad"},
      "method_of_promotion": {"value": "", "name": "Direct links and landing pages"}
    }
  }
}
```

**2. Update**: the same body plus `expect_clicks` (the check's `matching`) and
`through_click_id`.

```bash
curl -X POST "$P202/api/v3/clicks/cpc" -H "Authorization: Bearer $KEY" \
  -d '{"from": "2026-10-01", "to": "2026-10-07", "cpc": "0.25", "aff_campaign_id": 12,
       "expect_clicks": 418, "through_click_id": 940418}'
```

In one transaction, the rows the range and the filters name are locked and
the clicks no later than `through_click_id`'s are counted again. Only if they still
number `expect_clicks` does every one of them get the new CPC, with the data
engine's dirty hours (every hour a visit of them is in, a visit after the
range included) and the attribution rollup marked. The answer adds
`updated`: the clicks whose cost changed (one every visit of which already
cost this much is not counted). It counted rows before 1.9.79, a re-clicked
click once per visit. A click made after the check is
later than that click and is never changed, however long the confirmation
took. Ids do not say which click is later: before 1.9.80 the selection was
bounded by the highest id.

When the count moved — a click edited into or out of the selection, or one
recorded since with an earlier time — nothing
is written and the answer is `409`, with the check done again:

```json
{"error": true, "status": 409, "message": "The clicks in this selection changed after they were counted: 418 were confirmed and 417 match now. Nothing was changed. ...",
 "details": {"expect_clicks": 418, "matching": 417, "through_click_id": 940418}}
```

Confirm the new numbers to go ahead. A write without `expect_clicks` and
`through_click_id` is a `422`.

| Field | Type | Description |
| ----- | ---- | ----------- |
| `from`, `to` | string | Required. Days, `YYYY-MM-DD`, in the account's time zone |
| `cpc` | string or number | Required. Dollars, up to 99.99999 and five decimals. A JSON number is read only when it is exactly a five-decimal value; send a string to be exact |
| `aff_network_id`, `aff_campaign_id`, `ppc_network_id`, `ppc_account_id`, `landing_page_id`, `text_ad_id` | integer | Optional filters; `0` or absent is every one. Each must be the account's (`422` otherwise, never widened) |
| `method_of_promotion` | string | `directlink`, `landingpage`, or `""` for both (default) |
| `expect_clicks`, `through_click_id` | integer | Required to write: what the check answered |

## Update Subids — `POST /conversions/subids`

Records each subid's click as converted through the conversion ledger
(`source: "subid_upload"`). A converting click is no longer filtered.

Each item is a line `SUBID, PAYOUT, TRANSACTION ID, TIMESTAMP`, as the page
and paid 1.9.56 take it. Every field after the subid is optional; leave one
empty to skip it (`"940003,,order-10"`).

- **Payout**: the line's, else the body's `payout`, else the campaign's. It
  may carry the sign or code of the account's currency before or after the
  number (`$12.50`, `12.50 USD`), as a network's report writes it: it is
  read as the number, and the line's answer keeps what was sent as
  `payout_written`. Another currency's sign is refused, since the amount is
  recorded in the account's currency. An amount written with the sign is in
  that currency also on a line dated before the account counted in it; one
  with no sign is in the currency the account counted in at the line's time.
- **Transaction id**: a line without one marks its click once (a click that
  is already a lead is `already_converted`). A line with one records that
  sale once: the same id on the same click again is `already_converted`,
  another id is another sale on the click. The same id sent with another
  payout or time than the sale recorded (or than an earlier line with that
  click and id) is refused like an unreadable line, naming both: a recorded
  sale is not changed here. Only what the line states is compared.
- **Time**: read in the body's `timezone` (a zone name such as
  `America/New_York`), else the account's zone; a line without one is
  recorded now. `11/03/2026 2:30:00 PM` (month first, two- or four-digit
  year, 12- or 24-hour), `2026-11-03 14:30:00` and a Unix timestamp are read.

A line whose payout, transaction id or time cannot be read is a `422` naming
it, and nothing in the request is written (a dry run refuses it the same
way): another currency's sign, a thousands separator or decimal comma in the payout
(`1,250` and `12,50` split into two fields; write `1250` or `12.50`; a
whole-number payout followed by a transaction id of up to three digits is
refused for the same reason, so write that payout as `12.00`), a payout
above 999999.99 (the most a click's report row holds), a negative amount, a date that does not exist, is in the future or is before
its click, more than four fields.

```bash
curl -X POST "$P202/api/v3/conversions/subids" -H "Authorization: Bearer $KEY" \
  -d '{"subids": ["940001", "940002, 12.50, order-9, 11/03/2026 2:30:00 PM", "abc", "940001"], "payout": "4.25"}'
```

```json
{
  "data": {
    "dry_run": false,
    "marked": 2, "already_converted": 0, "not_found": 0, "not_a_subid": 1, "duplicate_in_list": 1,
    "lines": [
      {"line": 1, "subid": "940001", "click_id": 940001, "status": "marked"},
      {"line": 2, "subid": "940002", "click_id": 940002, "status": "marked", "payout": "12.50", "transaction_id": "order-9", "conv_time": 1793734200},
      {"line": 3, "subid": "abc", "click_id": null, "status": "not_a_subid"},
      {"line": 4, "subid": "940001", "click_id": 940001, "status": "duplicate_in_list", "first_line": 1}
    ]
  }
}
```

```json
{"error": true, "status": 422, "message": "Invalid subid lines: nothing was recorded",
 "field_errors": {"subids.1": "payout \"€12.50\" carries \"€\", which is not how this account's currency (USD) is written: write the amount in USD as digits, such as 12.50"}}
```

`subids` is a list of strings or integers, at most 5,000; items are trimmed
and blank ones skipped (but `line` counts them, so sending a file's lines
gives back the file's line numbers). Statuses: `marked` (`would_mark` in a dry
run), `already_converted` (nothing is added), `not_found` (no click of this
account), `not_a_subid` (a subid is a click id: digits, no leading zero),
`duplicate_in_list` (the same click and transaction id as an earlier line).
Every status is counted, 0 included.

A click a redirector link re-clicked is marked on its latest visit's campaign,
at that visit's payout, and its lead flag is that visit's, as for every
conversion ([Conversions](10-conversions.md#a-click-a-redirector-link-re-clicked)).

A dry run reads each click's lead flag. The ledger can still answer
`already_converted` for a click the dry run called `would_mark`: one in an
accumulate-mode campaign whose conversion was deleted, because a deleted
conversion keeps its place in the click's ledger.

## Delete Subids — `POST /conversions/subids/delete`

The reverse: every live conversion of each subid's click is cleared through
the ledger — soft-deleted, its revenue voided, the click's value recomputed —
so the click is no longer a lead, and it is no longer filtered. The click
itself stays. A subid of another account is left alone (`not_found`).

Needs `delete_individual_subids` as well as `access_to_update_section`. Same
body and statuses as Update Subids, with `cleared` (`would_clear`). A dry run
also counts each click's live conversions (`conversions` per line and in
total), which is what the delete removes.

## Delete clicks — `POST /clicks/delete`

Deletes clicks of the account so that no report counts them, test clicks for
instance: every visit's row in every click table, each live conversion
(cleared as Delete Subids clears it: the row stays, marked deleted, its
customer revenue voided, its postbacks cancelled or retracted), and the goal
rows of the click and of its PurLink subjects (events, progress, outcomes).
The hours the clicks were in are queued for the data engine, so the reports
leave them out once its cron job rebuilds them. It cannot be undone. At most
500 clicks a request.

Name the clicks one of two ways:

- **`click_ids`**: a list of click ids, such as `[940001, 940002]`. An id that
  is not a click of the account is a `422` naming it, and nothing is deleted.
- **`filter`**: an object of `GET /clicks`'s filters (the reports' filters
  plus `click_lead`, `click_bot` and `filter_reason`; no paging), with a
  window (`period`, or `time_from` and `time_to`) and at least one filter
  besides it. A click is selected when any of its visits matches, and the
  whole click is deleted.

**1. Check** (`?dry_run=1`): what would go. Each click as it is now (its
latest visit), and the totals: `clicks`, `visits`, `conversions`,
`revenue_events_voided`, `goal_outcomes` (`goal_outcomes_live` of them
current), `goal_events`, `goal_progress`, `goal_subjects`,
`purlink_goal_subjects`, the postbacks a delete cancels
(`postbacks_unsent_cancelled`) or registers for retraction
(`postbacks_may_have_been_sent`). Delivery requires a correction URL
configured for the destination. The preview also includes
`rows`, counted per click table. By filter it answers the `matching` count,
`through_click_id` (the highest click ID or 0 for none), and a
`selection_hash` for the exact list.

```bash
curl -X POST "$P202/api/v3/clicks/delete?dry_run=1" -H "Authorization: Bearer $KEY" \
  -d '{"filter": {"period": "today", "ip": "203.0.113.9"}}'
```

```json
{
  "data": {
    "dry_run": true, "mode": "filter", "matching": 2, "through_click_id": 940007,
    "selection_hash": "f72ba6d87181f05e71b3746870ff9f5ec61e350fae9f990d587ab2f4a283dd32",
    "clicks": [
      {"click_id": 940003, "aff_campaign_id": 12, "click_time": 1797189130, "click_lead": 1, "visits": 1, "conversions": 1, "goal_outcomes": 2},
      {"click_id": 940007, "aff_campaign_id": 12, "click_time": 1797189190, "click_lead": 0, "visits": 2, "conversions": 0, "goal_outcomes": 0}
    ],
    "would_delete": {"clicks": 2, "visits": 3, "conversions": 1, "revenue_events_voided": 1, "goal_outcomes": 3, "goal_outcomes_live": 2,
                     "goal_events": 2, "goal_progress": 1, "goal_subjects": 1, "purlink_goal_subjects": 0,
                     "postbacks_unsent_cancelled": 0, "postbacks_may_have_been_sent": 0, "rows": {"202_clicks": 3, "...": 0}},
    "kept": {"conversions": "...", "revenue_events": "...", "customers": "...", "attribution": "...", "edge_receipts": "..."},
    "note": "..."
  }
}
```

**2. Delete**: the same body without `?dry_run=1`. By filter it also carries
`expect_clicks` (the check's `matching`), `through_click_id`, and
`selection_hash`. The server checks the exact click IDs up to that bound
against the preview. A different set returns `409` with `expect_clicks`,
`matching`, and `through_click_id` in `details`. Nothing is deleted, even
when the count stays the same. By IDs omit all three preview fields. A whole
click deletion can include activity added to that ID after the preview.
The answer has
`deleted`: `clicks_deleted`, `already_gone` (a click deleted since the check,
or by an earlier request), `conversions`, the goal counts and `rows`.

Each click is deleted in its own transaction, in ID order. If one fails
after others were deleted, those stay deleted. A filter is checked again
before each click is deleted. If it no longer matches, the batch stops.
Mixed-account click IDs are refused because deletion includes every visit.
After a partial write, the `500` reports
`details.clicks_deleted` and the unprocessed original IDs as decimal strings
in `details.remaining_click_ids`. Use `click_ids` to preview those IDs before
confirming a retry. If any were removed concurrently, check which of those
IDs are still present.

A click an app install is attributed to is refused (`422` at the check, `409`
if one arrived since), and nothing is deleted: the install's own goal
outcomes would keep counting what its conversions paid. Leave it out.

## Reset Campaign Subids — `POST /conversions/subids/reset`

Clears every conversion of a category, or of one campaign in it, so a report
uploaded by mistake can be uploaded again. Each converted click (a lead, or
one holding a live conversion) is cleared through the ledger, and the data
engine is told to rebuild the hours from the earliest of them to now. A click
a redirector link re-clicked is the campaign's when its latest visit is, as
every report counts it and its conversion.

```bash
curl -X POST "$P202/api/v3/conversions/subids/reset?dry_run=1" -H "Authorization: Bearer $KEY" \
  -d '{"aff_network_id": 3, "aff_campaign_id": 12}'
# {"data": {"dry_run": true, "matching": 57, "aff_network": {"id": 3, "name": "Hosting"}, "aff_campaign": {"id": 12, "name": "Hosting offer"}}}
```

`aff_network_id` is required and must be the account's; `aff_campaign_id` is
optional (absent or `0`: every campaign in the category) and must be a
campaign of that category. The write answers `cleared`.

## Upload Revenue Reports — `POST /conversions/uploads`

Records a network's commission report: every CSV line is a conversion of a new
upload batch on its subid's click (`source: "revenue_upload"`), at the line's
amount. A click's lines in one report are summed, and **the newest report
replaces** what earlier reports and conversions set for that click — so
uploading a corrected report fixes the old one. Upload lines write no LTV
purchase and emit no conversion event, as the page's never did.

```bash
curl -X POST "$P202/api/v3/conversions/uploads" -H "Authorization: Bearer $KEY" \
  -d "$(jq -n --rawfile csv march.csv '{file_name: "march.csv", csv: $csv}')"
```

```json
{
  "data": {
    "dry_run": false,
    "batch_id": 7,
    "recorded": 2,
    "skipped": 1,
    "columns": {"subid": {"index": 0, "header": "Sub ID"}, "amount": {"index": 2, "header": "Commission"}, "guessed": ["subid_column", "amount_column"]},
    "skipped_reasons": [{"reason": "the commission is not a number", "lines": 1}],
    "clicks": 1,
    "total": "3.75000",
    "totals": [{"click_id": 940001, "total": "3.75000"}],
    "totals_unlisted": 0,
    "lines": [
      {"line": 1, "subid": "Sub ID", "amount": "Commission", "status": "header", "reason": "read as the header row (not a subid)"},
      {"line": 4, "subid": "940002", "amount": "abc", "status": "skipped", "reason": "the commission is not a number"}
    ],
    "lines_unlisted": 0
  }
}
```

| Field | Type | Description |
| ----- | ---- | ----------- |
| `csv` | string | Required. The report's text: comma-separated, double-quoted fields, a header line |
| `file_name` | string | The name the batch is listed under (default `api-upload.csv`) |
| `subid_column`, `amount_column` | integer or string | The column by 0-based index, or by header (case ignored). Either may be left out when the header names it plainly — subid: `sub id`, `click id`, `t202…`, `aff_sub`, `sid`; commission, likeliest first: `commission`, `payout`, `earning`, `revenue`, `income`, `amount`, `sale`, never a header that also names an id, a date, a count, a rate or a status ("Sale ID", "Commission Rate") — and `columns.guessed` says which were |

Every line is accounted for, as the page accounts for it: `recorded`
(`would_record` in a dry run) counts the recorded lines, `clicks` counts the
clicks they are on and `total` sums them, and `totals` gives each click's sum.
`lines` lists each line that was not recorded — `skipped` with the reason (not
a subid, the commission is not a number or has characters beside it that are not
read as the account's currency, no click with this subid in your account), or `header` (line 1 when its subid cell is not a click id) — and
`skipped_reasons` counts every skipped line by its reason. The answer is
sized by what it lists, not by the report: `lines` holds the first 1,000
lines not recorded and `totals` the first 1,000 clicks (in the order the
report names them), and `lines_unlisted` and `totals_unlisted` say how many
more there were. A report whose subid column is the wrong one skips every
line; `skipped_reasons` then says why without listing them all. Amounts may carry the sign or code of
the account's currency (`$12.50` or `12.50 USD` on an account in US dollars),
spaces and a comma between groups of three digits (`1,234.56`); a line whose
amount has anything else beside the number (another currency's sign, brackets, `%`) is skipped with that reason; any other comma is not read as a number, so a report
written with a decimal comma (`12,50`, `1.234,56`) has those lines skipped
rather than recorded at a hundred times the amount. A header
name that matches no column or more than one, an index past the header, and
the same column for both are `422`s that list the header's columns.

The request body may be up to **8 MB** (every other endpoint takes 1 MB): a
larger one is a `413` with `max_bytes`. PHP's `post_max_size` (8M by
default) and the web server in front may set their own, lower limits.
A preview reads the report twice — once for the subids, once for the lines —
and holds neither in memory: a 440,000-line report previews within about 4 MB
(33 MB when every line names a different click), where holding it took 376 MB
and failed under PHP's default 128 MB limit (measured in-process, MariaDB
10.11).

## List uploads — `GET /conversions/uploads`

The account's upload batches, newest first: `batch_id`, `file_name`,
`uploaded_at`, `line_count`, `recorded_count`, `skipped_count`, and
`undone_at`/`undone_rows` (null until the batch is undone). `?limit=` takes
1–500 (default 50); `next_before` is the `before=` of the next page, or null.

```json
{"data": [{"batch_id": 8, "file_name": "april.csv", "uploaded_at": 1795000000, "line_count": 120, "recorded_count": 118, "skipped_count": 2, "undone_at": null, "undone_rows": null}], "next_before": null}
```

## Undo an upload — `POST /conversions/uploads/{id}/undo`

Deletes every live conversion the batch recorded and recomputes each of its
clicks from what is left, so a click goes back to the earlier upload or the
postback that the batch had replaced, and reports read as they did before the
import. Only the account's own batches and clicks are touched; another
account's batch id is a `404`, as one that never existed is. The body must be
empty.

`?dry_run=1` lists what the undo would remove and writes nothing:

```json
{
  "data": {
    "dry_run": true,
    "batch": {"batch_id": 7, "file_name": "march.csv", "undone_at": null, "undone_rows": null, "...": "..."},
    "would_remove": 2, "amounts": [{"currency": "USD", "amount": "11.00000"}], "clicks": 2,
    "reversals_stop_netting": 0, "postbacks_cancelled": 0, "postbacks_retracted": 0,
    "rows": [{"conv_id": 31, "click_id": 940001, "line": 2, "payout": "5.00000", "currency": "USD"}, {"conv_id": 32, "click_id": 940002, "line": 3, "payout": "6.00000", "currency": "USD"}],
    "rows_unlisted": 0,
    "click_values": [{"click_id": 940001, "before": {"lead": true, "value": "5.00000"}, "after": {"lead": true, "value": "9.00000"}}],
    "click_values_unlisted": 0
  }
}
```

`rows` are the conversions it would delete (with the report's line number),
`click_values` each click's value now and after. Both list the first 1,000;
`rows_unlisted` and `click_values_unlisted` count the rest, and the counts and
`amounts` are exact. A row's amount is in the currency it recorded, so
`amounts` sums the rows per currency (`currency` null where a row's was not
recorded), and each row names its own. A click that click retention has
removed is listed with `before` and `after` null. A reversal (refund, chargeback) of a removed row stays but
stops netting (`reversals_stop_netting`); a postback queued for a removed row
is cancelled, and one already delivered is retracted. The write answers
`removed`, `clicks`, the batch with `undone_at` and `undone_rows` set, and a
`message`.

Each click is undone in its own transaction. If one fails, the clicks before
it stay undone and the error says how many; undoing the batch again is safe
and deletes what is left. A batch already undone answers `removed: 0`.
`undone_at` records the undo; it does not stop a later one.

## From the CLI

```bash
p202 click update-cpc --from 2026-10-01 --to 2026-10-07 --cpc 0.25 --aff-campaign-id 12
p202 click delete --period today --ip 203.0.113.9 --dry-run
p202 conversion mark-subids subids.txt
p202 conversion delete-subids subids.txt --dry-run
p202 conversion reset-subids --aff-network-id 3 --aff-campaign-id 12
p202 conversion upload-revenue march.csv
p202 conversion uploads
p202 conversion undo-upload 7 --dry-run
```

See [the Go CLI guide](../cli/10-go-cli.md#update-cpc-subids-and-revenue-reports).
