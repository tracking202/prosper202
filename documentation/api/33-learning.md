# Learning API

Prosper202 starts every tunable setting from an expert default. For a setting
that can be learned, it fits a value to the account's own data and uses it
only when it did better than the expert default on the account's past
results: a paired backtest over at least 8 past units (weeks, days or
records, as the setting says) whose mean gain is at least twice its standard
error. Otherwise the expert default stays. Nothing is sent outside the
install, and no language model is involved.

The same list is on **My Account › What Prosper202 Learned**, in
`p202 learning` and in the local connector's `learning_*` tools.

Every route needs the role permission `access_to_campaign_data`, because the
evidence comes from cost and income. They sit under the `learning` scope area
(`learning:read` for the list, `learning:write` for the rest), which an AI
connection's key does not reach.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/learning` | Every setting and subject: the value used now and why. Takes no parameters |
| `POST` | `/learning/refresh` | Learn now: every setting and subject that is not held, or only `key` and `subject` |
| `POST` | `/learning/hold` | Use the expert default for one setting and subject until it is released |
| `POST` | `/learning/release` | Undo a hold and learn that setting and subject again now |

None of them is stageable or takes `dry_run` (it is refused with 422).

## When values are learned

The hourly cron spends up to 45 seconds learning, one subject at a time and
one account at a time, under a per-account lock, starting with the account
checked least recently. A subject is learned again 7 days after its last
finished check, at once when the setting's learner version changes, and
never while it is held. A learner that fails is tried again after 1, 6, 24
and then 72 hours; a value it learned before stays in use for at most 14
days after it was fitted, then the expert default is used until a run
succeeds.

A check that runs out of time is counted only when it was the first the
cron started that hour, so it had the whole 45 seconds: it keeps what the
last finished check found, is tried again after the same 1, 6, 24 and 72
hours, and after 3 in a row it is `failed` (with the 14 days above). Its
account goes after the others next hour. A check cut short because others
used the time is not counted and stays due. Either way a learned value is
used for at most 21 days (7 plus 14) after it was fitted unless a later
check finishes.

A refresh or a release does the same work at once, for up to 25 seconds;
subjects that time did not reach, or that ran out of it, come back as
`left_for_later`, are not counted, and the cron takes them. When the cron or another refresh is learning for the account at
that moment, a refresh answers 409 and a release answers `relearned: false`
(the hold is still undone, and the cron learns it).

## An entry

`GET /learning` answers `{"data": [entry, ...]}`, one entry per setting and
subject (an empty list on an install whose version has no learned settings).

| Field | Meaning |
| ----- | ------- |
| `key`, `label`, `version` | The setting, its name, and the learner version |
| `subject` | `{"kind", "id", "name"}`: `account` (id 0), `ppc_network`, `ppc_account`, `aff_campaign` or `landing_page` |
| `source` | `learned` or `default` (the expert default): which value readers get now |
| `status` | `learned`, `default` (not reliably better, or with `failures` and no `verdict`: no check has finished yet), `thin` (too little data), `failed`, `held_default`, or `unchecked` (never run) |
| `held` | `true` while the expert default is held |
| `value`, `describe` | The value used now, and in words |
| `expert_default`, `expert_default_describe` | The expert default, and in words |
| `evidence`, `verdict`, `summary` | What the value was learned from, the backtest's verdict, and both in a sentence |
| `failures`, `failure_reason` | Checks in a row that failed or were counted as out of time, and the last one's reason |
| `checked_at`, `fitted_at`, `next_check_at`, `stale_until` | Unix times: last check (finished or not), when the value in use was fitted, the next check, and, while checks do not finish or the one due has not come for two hours, when the value in use stops being used (14 days after the fit once failed, 21 before) |

A row that cannot be read carries `error` and is learned again by the next
run.

## Refresh, hold and release

```json
{"key": "<a key from GET /learning>", "subject": {"kind": "ppc_network", "id": 3}}
```

`refresh` takes `key` and `subject`, both optional; `hold` and `release`
need both. `key` is one of the settings `GET /learning` lists, and `subject`
one of that setting's subjects in this account (another is 404; a
refresh given only `subject` learns that subject of every setting that has
it). Any other
key, or a subject that is not `{"kind", "id"}` with an `id` that is a JSON
whole number, is refused with 422 naming the field.

`refresh` answers `{"results": [{"key", "subject", "outcome"}], "learning": [entry, ...]}`.
An outcome is `learned`, `default`, `thin`, `failed`, `held`,
`left_for_later` or `error` (with `reason`). `hold` answers the entry with
`changed`; `release` answers it with `changed`, `relearned` and `outcome`.
