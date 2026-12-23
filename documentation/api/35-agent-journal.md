# Agent Journal API

The journal is where an agent writes what it proposed, what it changed and what it
is trying, so the next session can look it up. It is kept on the install, and
`/reports/journal/export` hands all of it out.

Every route needs the role permission `access_to_campaign_data`: an entry can carry
revenue. They sit under the `reports` scope area, which an AI connection's key can
read and not write. An agent writes the journal with an API key that holds
`reports:write`, through this API, `p202 journal` or `p202 mcp`.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/reports/journal` | Entries that match every filter, the latest first |
| `POST` | `/reports/journal` | Write an entry (takes `Idempotency-Key`) |
| `GET` | `/reports/journal/{id}` | One entry |
| `PUT` | `/reports/journal/{id}` | Change the fields sent and leave the rest |
| `DELETE` | `/reports/journal/{id}` | Delete an entry (`?dry_run=1` previews) |
| `GET` | `/reports/journal/export` | Everything, in the order written, 1,000 at a time |

## An entry

```json
{
  "kind": "experiment",
  "title": "Bid up mobile evenings on campaign 7",
  "hypothesis": "Evening mobile clicks convert at the same rate and cost less",
  "metric": "roas",
  "expected": "1.4 or more",
  "horizon_days": 14,
  "subject_type": "campaign",
  "subject_ref": "7",
  "tags": ["mobile", "bids"]
}
```

| Field | Rule |
| ----- | ---- |
| `kind` | `proposal`, `applied_change`, `experiment` or `note`. Never changes |
| `status` | `proposal`: `proposed`, `accepted`, `rejected`, `withdrawn`. `applied_change`: `applied`, `reverted`. `experiment`: `running`, `completed`, `stopped`. `note`: `noted`. The first is the default |
| `title` | Required, up to 200 characters |
| `body`, `outcome` | Up to 16,000 characters each |
| `occurred_at` | When it happened: Unix seconds, a `YYYY-MM-DD` day in the account's time zone, or a time with its offset. Default now |
| `agent` | Who wrote it, up to 64 characters |
| `subject_type`, `subject_ref` | What it is about, such as `campaign` and `7` |
| `related_id` | Another entry: the proposal a change carried out, say |
| `tags` | Up to 20 |
| `hypothesis`, `metric`, `expected`, `horizon_days` | Required for an `experiment`; `horizon_days` is 1 to 365 |
| `revenue`, `currency` | What came of it, and the currency it is in |
| `revenue_state` | `provisional` or `confirmed` |

An answer adds `id`, `created_at`, `updated_at`, `ends_at` (the date plus the
horizon), and `confirm_from` and `confirm_by` while its revenue is provisional.

## Provisional and confirmed revenue

A sale can be reversed for weeks. Revenue is therefore `provisional` when it is
written, and can be `confirmed` from 30 days after the entry's date; `confirm_by`
is 60 days after it. `?confirm_due=1` lists the entries that can be confirmed now.
Writing a new amount makes it provisional again. The journal does not check the
amount against your reports.

## Finding entries

| Parameter | Matches |
| --------- | ------- |
| `kind`, `status`, `agent`, `subject_type`, `subject_ref`, `revenue_state` | Exactly |
| `tag` | One of the entry's tags |
| `time_from`, `time_to` | `occurred_at`, both ends included |
| `q` | Every word, up to 10, anywhere in the title, body, hypothesis, metric, expected result, outcome, tags, agent or subject |
| `confirm_due` | Provisional revenue at least 30 days old |
| `limit`, `offset` | 1 to 500, default 50. `truncated` is true while more remain |

`export` answers `next_after_id`; pass it back as `after_id` until it is null.
