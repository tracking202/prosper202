# Rotators API

Manage traffic rotators with rules, criteria, and weighted redirects for split testing.

## Endpoints

| Method | Path | Description |
| ------ | ---- | ----------- |
| `GET` | `/rotators` | List rotators (paginated) |
| `GET` | `/rotators/{id}` | Get rotator with all nested rules |
| `GET` | `/rotators/{id}/stats` | The rotator's totals, each rule and its default over a window (needs `reports:read` too; see [Reports › Rotator stats](11-reports.md#rotator-stats)) |
| `POST` | `/rotators` | Create a rotator, with its rules if `rules` is sent ([below](#a-redirector-and-its-rules-in-one-write)) |
| `PUT` | `/rotators/{id}` | Update a rotator |
| `DELETE` | `/rotators/{id}` | Delete rotator and all rules (cascading) |
| `GET` | `/rotators/{id}/rules` | List rules for a rotator, in the order they are tried |
| `PUT` | `/rotators/{id}/rules` | Replace the whole rule set, in order, in one transaction, with the rotator's own fields if sent ([below](#replace-the-rule-set)) |
| `POST` | `/rotators/{id}/rules` | Create a rule (tried after the others) |
| `PUT` | `/rotators/{id}/rules/{ruleId}` | Update a rule |
| `DELETE` | `/rotators/{id}/rules/{ruleId}` | Delete a rule |
| `GET` | `/rotators/{id}/rules/{ruleId}/split-test` | How the rule's destinations compare: each one's chance of converting best, its expected loss, whether visitors split as the weights say, and how many more days the test needs (needs `reports:read`; see [Split tests › Reading the results](../features/split-tests.md#reading-the-results)). Takes the report window and filters, `confidence`, `mde` and `control` (a destination's id). Counts from when the rule's split was last set (`split_set_at`, which moves too when the URL of a campaign or landing page it sends to changes; null for a rule last changed before 1.9.82, whose `verdict.summary` says its result is not certain: send `time_from` for that one). A rule with one destination is a `404` that says so. Up to 10 destinations at a weight above 0 are compared; a rule with more answers `analysis: null` with that in `problems`, and setting the others to weight 0 leaves them out. A role without access to campaign data gets no counts, and nothing read from them until the destinations have 30 conversions each between them |
| `POST` | `/rotators/{id}/rules/{ruleId}/split-test/winner` | Send every visitor to the destination that won: its weight becomes 100 and the others' 0, with nothing removed (needs a role that may use Setup and `reports:read`; see [Split tests › Send everyone to the winner](../features/split-tests.md#send-everyone-to-the-winner)). The body is `winner` and `state` from the split test's `send_to_winner` (the destination's id), with the `time_from` the test was read with, if any. Setting the weights again brings them back, not the results so far: they count from each change on. The test is worked out again: a result that is no longer certain, another winner or a split changed since is a `409` that changes nothing (`details.reason`, one of `split_changed`, `other_winner` and the `reason_code`s listed there). A rule with a null `split_set_at` needs a `time_from` since which its visitors split as its weights say (`split_not_steady` names the day). Takes `dry_run` and `staged` |
| `GET` | `/rotators/{id}/rules/{ruleId}/test-plan` | How big the rule's split test has to be, read like the landing page's (`GET /landing-pages/{id}/test-plan`; see [Split tests › Planning a test](../features/split-tests.md#planning-a-test)): the destinations and weights are the rule's, the rate and traffic its clicks'. Takes the report window and filters and the plan's figures. A rule with fewer than two destinations sending visitors is a `409`. A role without access to campaign data is a `403`: the plan is the test's traffic in another form |
| `GET` | `/rotators/{id}/rules/{ruleId}/price-test` | The rule's destinations read as a price test, as `GET /landing-pages/{id}/price-test` reads a page's (needs `reports:read`; see [Split tests › Which price wins](../features/split-tests.md#which-price-wins)). A rule with one destination is a `404` that says so. A role without access to campaign data gets no counts, and nothing read from them until the destinations have 30 buyers each between them |

## Rotator Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `name` | string | Yes | Rotator name (1-255 characters) |
| `default_url` | string | No | Default destination: an `http://` or `https://` URL |
| `default_campaign` | integer | No | Default destination: one of your live campaigns |
| `default_lp` | integer | No | Default destination: one of your live landing pages |
| `public_id` | integer | No | Public ID: on create, honoured when no redirector has it (auto-generated otherwise); fixed after, so an update accepts only the redirector's own |
| `auto_monetizer` | string | Read-only | `"true"` when the default is the auto-monetizer (set on the Redirectors page) |

A body may carry only these fields; any other key is a `422` naming it.
`id`, `user_id`, `auto_monetizer` and `rules` (written through
`/rotators/{id}/rules`) are what `GET` answers beside them: an update accepts
them only with the redirector's own values, so a `GET` body can be sent back,
and a create refuses them.

**The default is one destination**, as on Setup → Redirectors: send at most one
of `default_url`, `default_campaign` and `default_lp`. On an update, naming any
of them replaces the whole default and clears the others (and the
auto-monetizer), so a redirector whose default was a campaign can be switched
to a URL in one request. A body that restates the default the redirector holds
(a GET body sent back with a new name) changes nothing, the auto-monetizer
included, and a campaign or landing page it already names is kept even if it
was deleted since. Sending two is a `422`; so is naming a campaign or landing
page that is not yours or is deleted, and a URL that is not http(s). `null`,
`0` and `""` mean "not this kind".

## Rule Structure

Rules contain criteria (conditions a visit must all match) and redirects
(destinations with weights). Everything in the payload is checked before
anything is written: a refused rule creates nothing, and a refused update
leaves the rule as it was.

The redirects try a redirector's active rules in order, and the first whose
criteria all match sends the visitor; one no rule matches goes to the default.
`GET` answers the rules in that order. A rule created with `POST` is tried
after the others; `PUT /rotators/{id}/rules` sets the order.

## Replace the rule set

`PUT /rotators/{id}/rules` is Setup → Redirectors' save as one call. The body
lists every rule the redirector is to have, in the order they are tried, and
the set is written in one transaction: all of it, or nothing.

```json
{
  "rules": [
    {
      "rule_name": "Office split",
      "splittest": 1,
      "criteria": [{ "type": "ip", "statement": "is", "value": "203.0.113.10" }],
      "redirects": [
        { "redirect_url": "https://a.example.com", "weight": 70, "name": "A" },
        { "redirect_url": "https://b.example.com", "weight": 30, "name": "B" }
      ]
    },
    {
      "id": 12,
      "rule_name": "Everyone else",
      "criteria": [{ "type": "country", "statement": "is", "value": "ALL" }],
      "redirects": [{ "redirect_campaign": 4 }]
    }
  ]
}
```

- **Read, edit, send back.** `GET /rotators/{id}/rules` answers the set in
  this shape (under `data`); a `GET` body sent back as `{"rules": ...}` changes
  nothing, the read-only keys included (they are held to the redirector's own
  values, as on a rule update).
- **A rule sent with its `id` is kept**: it is that rule, changed to what is
  sent, and keeps its id, so its clicks and its report rows stay its own. Its
  criteria and redirects sent with their ids are updated in place, keeping
  theirs (a click's report row names its redirect). An `id` that is not one of
  the redirector's rules, or one listed twice, is a `422`.
- **A rule without an `id` is added**, and **a rule left out is removed**,
  with its criteria and redirects. Removing one needs the role permission
  `remove_rotator_rule`, as the page asks; without it the call is a `403` and
  nothing is written.
- A kept rule sent without `splittest` or `status` keeps its own; a new rule's
  are `0` and `1`.
- **The rules keep the order sent; their criteria and redirects do not.** A
  rule's criteria and redirects come back in id order, the new ones after the
  kept, whatever their order in the body (every criterion has to match, and a
  redirect is drawn by weight, so their order decides nothing). Reordering
  them alone changes nothing.
- As on the page, each rule needs a `rule_name`, at least one criterion (the
  value `ALL` matches every visitor) and at least one redirect. Each redirect
  of a rule with more than one needs a `weight`, and at least one weight above
  0: the redirects split such a rule's visitors by weight, whatever its
  `splittest` says (see Rule Fields). A set has at most 200 rules, a rule at
  most 100 criteria and 100 redirects.
- **An empty set removes every rule**: `{"rules": []}` sends every visitor to
  the default, in one write, which needs `remove_rotator_rule` (since 1.9.81;
  before, it was a `422`). A body without `rules`, or with anything but a
  list there, is still a `422`.
- Every problem in the set is refused in one `422`, each named by its place
  (`rules.1.redirects.0.redirect_campaign`), with nothing written.

`?dry_run=1` writes nothing and answers the set as it would be stored (a new
rule, criterion or redirect has `id: null`), in the order the write reads it
back, with what changes. The answer of a write is the same, with the set as
stored:

```json
{
  "data": {
    "dry_run": false,
    "rotator_id": 5,
    "rules": [ "...as GET /rotators/5/rules answers them..." ],
    "changes": {
      "added": 1, "updated": 1, "unchanged": 0, "removed": 1,
      "rules": [
        { "action": "add", "id": null, "rule_name": "Office split", "position": 1 },
        { "action": "update", "id": 12, "rule_name": "Everyone else", "position": 2, "changed": ["position"] },
        { "action": "remove", "id": 9, "rule_name": "Old rule", "position": null }
      ]
    }
  }
}
```

`changed` names what differs: `rule_name`, `splittest`, `status`, `position`
(the rule's place in the set, from 1), `criteria`, `redirects`. The call can
be staged (`?staged=1`). A `PATCH` is a `405`: the set is replaced whole, and
a PATCH naming one rule would remove the others.

Every key is checked, inside each criterion and redirect too: a key a
criterion or redirect does not take is a `422` naming it by its place
(`redirects.0.weigth`, `criteria.1.valeu`), with the keys it does take.
Only the top-level keys used to be checked, so `"weigth": 40` was dropped
and the redirect stored at the default weight of 100.

**A rule read with `GET` can be sent back whole** (`PUT
/rotators/{id}/rules/{ruleId}` with one of `GET /rotators/{id}/rules`): the
rule's `id` and `rotator_id`, and each criterion's `id`, `rotator_id` and
`rule_id` and each redirect's `id`, `rule_id` and `auto_monetizer`, are
accepted with the rule's own values and refused with any other. An entry's
`id` must be one of this rule's (another rule's, or one a later write
removed, is a `422`; re-read the rule). A create refuses all of them. A
redirect that Setup → Redirectors made the auto-monetizer (no destination,
`auto_monetizer` set) stays the auto-monetizer when it is sent back that way;
sending a destination beside it is a `422`.

### One rule: `POST` and `PUT /rotators/{id}/rules/{ruleId}`

`POST /rotators/{id}/rules` adds one rule, and `PUT
/rotators/{id}/rules/{ruleId}` changes one. Both check the rule as the set
does and refuse it in the same words: a `rule_name`, at least one criterion
and at least one redirect, and a `weight` on each redirect of a rule with
more than one, at least one above 0, whatever its `splittest` says.

- **A `PUT` writes the criteria and redirects it sends as the set does.** One
  sent with its `id` is that entry, changed to what is sent: it keeps the id,
  which its clicks and their report rows name (Group Overview's Redirect
  level). One the list leaves out is removed, and one sent without an `id` is
  added. Send the redirects `GET` answers, edited, to keep them: before
  1.9.79 a `PUT` with `redirects` deleted the rule's redirects and inserted
  them again, each with a new id, and the clicks on them were listed under no
  redirect.
- **A `PUT` keeps what it leaves out**, as stored and unchecked: a rule
  renamed keeps its criteria and redirects. The checks of the rule as a whole
  are made of the rule the write would leave, kept parts included, so
  `{"criteria": []}` is a `422`, and so is a rename of a rule stored with two
  redirects both weighted 0. `{"splittest": 0}` on a rule with two redirects
  is taken: the redirects split them by weight either way.
- **A rule with no criterion matches every visitor.** These two calls wrote
  one before 1.9.79 when `criteria` was left out (`p202 rotator rule-create`
  without `--criteria-json`), and that rule took all of the redirector's
  traffic. Such a rule is left as it is: the redirects go on reading it as
  every visitor, `GET` answers it with `"criteria": []`, and Setup →
  Redirectors lists it as "If any visitor (no criteria)". A write that would
  leave it with none, a rename included, is a `422` that says so: send its
  criteria (`[{"type": "country", "statement": "is", "value": "ALL"}]` keeps
  it on every visitor) or delete the rule.

### Create/Update Rule Payload

```json
{
  "rule_name": "US Desktop Traffic",
  "splittest": 1,
  "status": 1,
  "criteria": [
    { "type": "country", "statement": "is", "value": "United States(US)" },
    { "type": "device", "statement": "is", "value": "desktop" }
  ],
  "redirects": [
    { "redirect_lp": 10, "weight": 60, "name": "Variant A" },
    { "redirect_url": "https://lp2.example.com", "weight": 40, "name": "Variant B" }
  ]
}
```

### Rule Fields

| Field | Type | Required | Description |
| ----- | ---- | -------- | ----------- |
| `rule_name` | string | Yes | Rule name (1-255 characters) |
| `splittest` | integer | No | `1` shows the rule on Setup → Redirectors as a split test, each redirect with its weight; `0` (default). The redirects do not read it: a rule with one redirect sends every visitor it matches there, and one with more splits them by weight either way (every weight 0 sends them all to the first). The page shows a rule with more than one redirect as a split test whatever this says, and saves it with `1` |
| `status` | integer | No | `1` active (default), `0` paused |
| `criteria` | array | Yes, on a create | At least one; every criterion has to match |
| `redirects` | array | Yes, on a create | At least one; with more than one, each needs a `weight`, at least one above 0 |

### Criteria Object

| Field | Type | Description |
| ----- | ---- | ----------- |
| `type` | string | `country`, `region`, `eu`, `city`, `isp`, `fraud`, `ip`, `iprange`, `browser`, `platform`, `device`, `visitor`, `c1`-`c4`, `t202kw`, `referer`, `utm_source`, `utm_medium`, `utm_campaign`, `utm_term` or `utm_content` — the types the redirects evaluate; any other is a `422`, since it would never match. `eu` takes `true`, `false` or `Unknown` (GeoIP's answer); `fraud` `true` or `false` (an IPQualityScore score of 80 or more, with the key in Settings › API Integrations; with no key or no answer the criterion matches neither `is` nor `is_not`, so the rule is skipped); `visitor` `filtered` or `unique` (whether the click is recorded as filtered). `iprange` takes ranges as `203.0.113.0/24`, `203.0.113.0/255.255.255.0`, `203.0.113.*` or `203.0.113.10-203.0.113.20` (IPv6 blocks and spans too); `is` matches an address in any of them. `c1`-`c4`, `t202kw` and the `utm_*` types compare the link's value exactly; a `c1`-`c4` criterion never matches a link without that value, whatever the statement. `referer` values are case-insensitive patterns found anywhere in the referer (the link's `t202ref` when the account prefers it). On a landing page's offer link (`go.php?rpi=`, `offrtr.php?rpi=`) the visitor's link values and referer are not in the request, so a `c1`-`c4`, `t202kw`, `referer` or `utm_*` criterion there reads them from the click the landing page recorded, comparing regardless of case (the stored value keeps the casing it was first stored with); when that click cannot be read, the criterion matches neither `is` nor `is_not`, and the rule is skipped. A value outside a type's fixed set, or that is no range, is a `422` |
| `statement` | string | `is` (default) or `is_not` |
| `value` | string | Comma-separated values, compared exactly, and stored as the Redirectors page stores them: each value trimmed, the empty ones dropped (`United States(US), Canada(CA)` was stored with the space, and Canada never matched). `ALL` among the values, in any case (`all`, `All`), matches every visitor whatever the statement, and is stored `ALL`. The redirect links read a value stored before 1.9.79 the same way: each value trimmed, and `ALL` in any case; a landing page's offer link (`offrtr.php`) read only `ALL`, so a rule stored as `all` sent its visitors to the default there. A country is stored as `Name(CC)`, e.g. `United States(US)`, and may be sent that way, as its two-letter code (`US`, `us`) or as its name (`United States`); a device is stored in lower case (`desktop`, `mobile`, `tablet`, `bot`) however it is sent. The answer's `meta.normalized` lists each value stored in another form than sent (`field`, `sent`, `stored`). The redirects match a country by its code and a device in any case, so a rule stored as `US` or `Mobile` before 1.9.80 matches its visitors without being saved again. A rule or criterion that sends no visitor anywhere is written and named in `meta.warnings` (`field`, `message`), on the write and on `GET /rotators/{id}`: a country value with no code, a region or city without its `(CC)`, a `fraud` rule on an account with no IPQualityScore key, and a rule that comes after an active rule matching every visitor. An `ip` value lists single IPv4 or IPv6 addresses, compared as addresses (`2001:DB8::1` matches `2001:db8::1`) and stored in canonical form; anything else, a range such as `203.0.113.0/24` included, is a `422` naming it, since it would never match. A value holding `ALL` is taken for any type, since it matches every visitor whatever the type: an `ip` criterion of `ALL` was refused as no address, and a country or device list beside `ALL` is not held to its form |

### Redirect Object

| Field | Type | Description |
| ----- | ---- | ----------- |
| `redirect_url` | string | Destination: an http(s) URL |
| `redirect_campaign` | integer | Destination: one of your live campaigns |
| `redirect_lp` | integer | Destination: one of your live landing pages |
| `weight` | integer | Traffic weight, 0-100 (default 100). A rule with more than one redirect needs it on each: each takes its weight over the total of the rule's visitors, and a weight of 0 takes none |
| `name` | string | Variant name for reporting |

Each redirect has exactly one destination; the other two are stored as NULL.
Earlier versions stored `0` there, which the redirect read as a campaign with
no campaign: a URL or landing-page redirect made through the API sent the
visitors its rule matched to an empty `Location`. The redirect now treats `0`
as "none", so redirects saved that way work as written.

### A redirector and its rules in one write

Since 1.9.81 (advertised as `features.rotator_with_rules` in
`GET /capabilities`):

- `PUT /rotators/{id}/rules` also takes the redirector's own fields beside
  `rules`: `name`, `default_url`, `default_campaign`, `default_lp`, and the
  read-only `id`, `public_id`, `user_id` and `auto_monetizer` with the
  redirector's own values, so `GET /rotators/{id}`'s `data`, edited, can be
  sent back whole. The fields and the set are written in one transaction: the
  redirector and its rules change together or not at all, and a problem in
  either is refused in the same `422`. The answer adds `rotator`, the
  redirector as written (or, with `?dry_run=1`, as it would be), without its
  rules.
- `POST /rotators` takes `rules`, a set as above with no ids: the redirector
  and its rules are created in one transaction, and a rule refused creates no
  redirector.

A sync (`p202 sync`, the sync jobs) writes a redirector this way when the
target advertises the feature, and in two steps (the redirector, then its
set) when it does not.

## Example: Create Rotator with Rules

```bash
# 1. Create the rotator
curl -X POST https://your-domain.com/api/v3/rotators \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{ "name": "Geo Split Test", "default_url": "https://fallback.example.com" }'

# 2. Add a rule (using the returned rotator ID)
curl -X POST https://your-domain.com/api/v3/rotators/1/rules \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "rule_name": "US Traffic",
    "splittest": 1,
    "criteria": [{ "type": "country", "statement": "is", "value": "United States(US)" }],
    "redirects": [
      { "redirect_url": "https://lp-a.example.com", "weight": 50, "name": "A" },
      { "redirect_url": "https://lp-b.example.com", "weight": 50, "name": "B" }
    ]
  }'
```
