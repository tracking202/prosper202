# Audit Log API

One log of every change made in the pages and through the API: who made it,
from where, which record, and the names of the fields that were written. It
never holds a value: no names, addresses, passwords or keys, only identifiers
and field names.

Entries are only ever added. Each carries a hash of the one before it, so a
change made to the log later shows in `GET /audit/verify`.

The same log is in the Go CLI: `p202 audit list`, `p202 audit verify`,
`p202 audit retention`. It is kept from 1.9.83; changes made before that are
not in it.

## Who reads it

| | Needs |
| --- | --- |
| Your own account's entries | `audit:read` |
| Another account's entries, or every account's | An Admin's key with `audit:read` |
| The check, and how long entries are kept | An Admin's key with `audit:read` |
| Changing how long entries are kept | An Admin's key with `audit:write` |

An AI connection's key does not reach the log.

## GET /audit

| Parameter | |
| --- | --- |
| `entity` | A kind of record, by its API name: `campaigns`, `trackers`, `users`, `api-keys`, ... A name the log does not know is refused with all of them listed |
| `entity_id` | One record |
| `action` | `create`, `update`, `delete`, or another action the log names (`stage`, `apply`, `discard`, `cancel`, `remove`, `upgrade`) |
| `surface` | `ui`, `api_v3`, `api_v1`, `cron` or `cli` |
| `actor_user_id` | Changes this user made |
| `time_from`, `time_to` | Unix seconds, a date in the account's timezone (`time_to` takes in the whole day) or an ISO 8601 time |
| `user_id` | Another account's id, or `all` (Admin) |
| `order` | `desc` (newest first, the default) or `asc` |
| `cursor` | The `seq` of the last entry read |
| `limit` | 1 to 500, 100 unless given |

```json
{
  "data": [
    {
      "seq": 18,
      "audit_id": 18,
      "user_id": 1,
      "created_at": 1798024210,
      "actor": {"kind": "api_key", "user_id": 1, "ref": "apikey:9ad6579bf69fd6fd"},
      "surface": "api_v3",
      "operation": "PUT /campaigns/{id}",
      "entity": "campaigns",
      "entity_id": "12",
      "action": "update",
      "fields": ["aff_campaign_payout"],
      "rows": 1,
      "details": {},
      "nonce": "71addb558bb0665fc85b11fabea75342",
      "commitment": "4086be2ab4822b3dc37c3cd2b24d4c4ee9e668a736f2f9a3ba2f5fda8afccd11",
      "sealed_at": 1798024210,
      "entry_hash": "32d87126bc691de54eca288f448f00ceb752c071936ca9917bd1fb036e258438"
    }
  ],
  "next_cursor": "18",
  "complete": true,
  "recording": true
}
```

- `user_id` is the account the change belongs to; `actor.user_id` is who made it.
- `actor.kind` is `user` (signed in), `api_key`, `system` (the cron job, an
  upgrade) or `public`. `actor.ref` tells sessions and keys apart. It is a
  shortened hash, not the session id or the key.
- `entity_id` is null where one statement wrote several records; `rows` says how many.
- `next_cursor` is null on the last page.
- `complete` is false when some new entries have no place in the log yet; ask again shortly.
- `recording` is false when this install does not keep the log at present (see below).

**Exporting.** `seq` is an entry's place in the log: it follows the order the
changes were committed in, has no gaps and never changes. Keep the highest one
you have and ask for `order=asc&cursor=<that seq>`: you get every later entry
once. `p202 audit list --order asc --cursor <seq> --all --ndjson` does it.

## GET /audit/verify

Reads the whole log and computes every hash again.

```json
{"data": {"intact": true, "entries": 18, "records": 18, "removed": 0, "unsealed": 0,
  "head": "32d87126...", "problems": [], "recording": true}}
```

`intact` is false when an entry or its place was changed, added or removed, and
`problems` names the entries. `removed` counts the entries that retention
removed: their hashes stay, so what is left can still be checked.

Somebody who can write to the database could write the whole log again from
the start. To show that as well, keep `entries` and `head` somewhere else, and
send them back later as `seq` and `hash`: `intact` is then false unless the
entry with that `seq` still has that hash.

## GET /audit/settings, PUT /audit/settings

`retention_days` is how long entries are kept, on the whole install: `0` (the
default) keeps every entry, or 30 to 36500 days. The hourly cron job removes
older ones, and adds an entry saying how many. Nothing else removes an entry;
deleting a user does not.

## What is logged

Every write to the setup, users, keys, integrations, LTV and settings tables,
from a page, the version 1 and 3 APIs, the cron job or an upgrade, whether
or not the code that made it knows about the log: the database connection the
pages and the API use reads each statement. Staged changes and sync jobs, which
are kept in files, are logged as well.

Not logged:

- what the tracking links, pixels, postbacks and payment notifications record.
  Those are in the clicks, the conversion ledger and the inbound log;
- conversions, customers and events that no signed-in person or key wrote;
- tables the app keeps for itself: rollups, caches, queues, locks and other logs;
- a change made in the database by hand;
- an install whose `202-config.php` sets its database connection up in its own
  way, such as TLS, a port or a session setting. That connection is left as it
  is, `recording` is false, and the PHP error log says so. To keep the log,
  open the connection with the class `P202_DB_CLASS` names, as the `DB` class in
  `202-config-sample.php` does.

## When an entry cannot be stored

The change is not made. The entry is stored in the change's own transaction,
so neither is there without the other, and the page or the API answers an
error. An entry for a staged change or a sync job is stored first; if the
change then fails, a second entry with `details.status` = `not_made` follows.

There is one exception: between copying the files of 1.9.83 and running its
database upgrade the log's tables do not exist. Changes go through then, and
the PHP error log names each one.

## The hashes

`H(label, f1, f2, ...)` is SHA-256 over the label and the fields, each with its
length in front as four bytes, big-endian. Numbers are decimal text.

- `commitment` = H(`p202.audit.record.v1`, the entry's stored parts and its `nonce`)
- `entry_hash` = H(`p202.audit.entry.v1`, `seq`, `audit_id`, `user_id`, `sealed_at`, `commitment` as 32 bytes, the previous `entry_hash` as 32 bytes)

The first entry follows 32 zero bytes.
