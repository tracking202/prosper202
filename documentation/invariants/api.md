# Invariants: the v3 API's contract machinery and the Go CLI's reading of it

Scope: `api/v3/index.php`, `api/v3/Support/**`, `api/v3/Controller.php`,
`go-cli/internal/api`, `go-cli/internal/output`, `go-cli/cmd` (errors and
flags). Verdict words are those of the brief: PROVED-EXHAUSTIVE,
PROVED-MODEL, PROVED-ARGUMENT, TESTED, COUNTEREXAMPLE, ALREADY-HELD,
UNDECIDED.

How to run what is cited:

- PHP unit tests: `php phpunit-9.phar --bootstrap vendor/autoload.php <file>`.
- PHP integration tests (`@group integration`): the same with `--group
  integration` and `P202_TEST_DB_HOST`, `_PORT`, `_USER`, `_PASS`, `_NAME`
  naming a scratch database.
- Go: from `go-cli/`, `go test ./internal/output/ ./cmd/`; a fuzz target with
  `-run '^$' -fuzz '^<name>$' -fuzztime 30s`.
- `tests/proofs/api/*.php` are reproductions of the counterexamples that are
  not fixed. CI does not run them. Each exits 1 while its invariant is broken.

## Strict readers

### API-01 A path id is the canonical text of a positive integer
For every string s, `PathId::of(['id' => s])` returns n when s is the decimal
text `(string) n` of an n in 1..PHP_INT_MAX, and throws NotFoundException for
every other s. Relied on by every `{id}` route (`api/v3/index.php:500-508`).
Verdict: PROVED-EXHAUSTIVE for the 16,105 strings of up to four characters
over `0 1 9 - + space . e x \n \0` and 24 edge texts (the 64-bit boundary,
leading zeros, a hex prefix, full-width and Arabic digits).
Evidence: `StrictReadersAcceptOnlyWhatTheyStateTest::testAPathIdIsTheCanonicalTextOfAPositiveInteger`.

### API-02 A posted id is the canonical text of a positive integer
The same statement for `Prosper202\Http\PostedId::read()`, which answers null
instead of throwing, and null for every value that is not a string.
Verdict: PROVED-EXHAUSTIVE for the same domain.
Evidence: `…::testAPostedIdIsTheCanonicalTextOfAPositiveInteger`.

### API-03 A whole-number query parameter is 1 to 18 digits inside its range
For every string s and range [min, max], `QueryInt::param()` returns the
default for `''`, the value of s when s is 1 to 18 ASCII digits whose value is
in the range, and throws a ValidationException naming the parameter
otherwise. Relied on by every `limit`, `offset` and time bound
(`api/v3/Controller.php:774-786`).
Verdict: PROVED-EXHAUSTIVE for the same domain and four ranges.
Evidence: `…::testAQueryIntIsDigitsInsideItsRange`.
Note: leading zeros are the one way two texts name one number (`007` is 7).
Nothing documents it; nothing is lost by it.

### API-04 A flag is one of fifty texts
`RequestFlag::read()` answers true for `1` and the 16 spellings of `true` by
letter case, false for `0` and the 32 of `false`, and null for every other
string; of non-strings only the booleans and the integers 1 and 0 are flags.
Verdict: PROVED-EXHAUSTIVE for every string of up to five characters over the
19 characters `t r u e f a l s` in both cases, `0`, `1` and space.
Evidence: `…::testAFlagIsOneOfFiftyTexts`.

### API-05 An integer body field stores the number written
For every string s, an `'i'` field of the base controller accepts s exactly
when it is an optional sign and digits whose value fits a signed 64-bit
integer, and stores that value; a float is accepted exactly when it is
integral and at least -2^63 and below 2^63 (`Controller.php:426`).
Verdict: PROVED-EXHAUSTIVE for the strings of API-01; the float rule is
TESTED at its edges (2^63, the double below it, -2^63, the double below that,
NaN, the infinities, -0.0).
Evidence: `…::testAnIntegerFieldReadsASignedDecimalTextAsItsValue`,
`…::testAnIntegerFieldReadsAFloatOnlyWhenItIsThatInteger`.

### API-06 A decimal body field refuses what an integer field refuses
Implicit rule: the two number readers of one body agree on what is a number's
text. Verdict: COUNTEREXAMPLE. Input: `{"aff_campaign_payout": " 1.5\n"}` is
accepted as 1.5, where `{"aff_network_id": " 7"}` is a 422; `"1e1"`, `"10."`
and `".5"` are accepted too. The `'d'` reader is PHP's `is_numeric()`, whose
set is exactly: optional white space, an optional sign, digits with an
optional fraction or a fraction alone, an optional exponent, optional white
space (PROVED-EXHAUSTIVE for the strings of API-01 by
`…::testADecimalFieldReadsExactlyANumericText`, which pins the set).
Reachable from `POST /campaigns`. Impact: none measured; the value stored is
the number written. Not fixed: refusing these texts changes what the API
accepts.

### API-07 A date is a real day of the years 1000 to 9999
`CalendarDate::isValid(s)` is true exactly for `YYYY-MM-DD` naming a day that
exists in a year from 1000 to 9999.
Verdict: PROVED-EXHAUSTIVE for all 4,620,000 texts with a year 0000-9999, a
month 00-13 and a day 00-32, against a leap-year rule written in the test
(3,287,182 valid days), and for the strings of API-01.
Evidence: `…::testADateIsARealDayOfTheYears1000To9999`.

## Pagination

### API-08 A list cursor is only what the API handed out
(a) `decodeOffsetCursor(encodeOffsetCursor(o, e)) = o` for every offset o >= 0
and expiry e not yet passed. Verdict: TESTED (500 generated pairs and nine
edges up to PHP_INT_MAX).
(b) Every other text is a 422 naming `cursor`. Verdict: COUNTEREXAMPLE, fixed.
Input: `GET /campaigns?cursor=e30` (`e30` is base64 of `{}`); also
`{"offset":-50,…}`, `{"offset":"50abc",…}`, `{"offset":1e30,…}`, a cursor
with no expiry. Observed: each answered page one (`Controller.php:1837`, read
as `max(0, (int) ($decoded['offset'] ?? 0))`). Required: a 422, as
`Controller::list()`'s own comment says of `cursor=0`. Impact: a pager handed
a damaged cursor reads the list again from the top and counts rows twice.
Evidence: `CursorsAreOnlyWhatWasHandedOutTest` (19 shapes; all fail on the
code before the fix).

### API-09 A walk of the change feed yields every change once
(a) For every feed of up to 7 changes and every page size up to 8, the pages
of `ServerStateStore::listChanges()` joined are the feed in order, and a
cursor comes with a page exactly when a change follows; a change written
between two pages is on a later page once. Verdict: PROVED-EXHAUSTIVE for
that bound, on the real store.
Evidence: `CursorsAreOnlyWhatWasHandedOutTest::testAWalkOfTheChangeFeedYieldsEveryChangeOnce`.
(b) A cursor the feed did not hand out is the request's fault. Verdict:
COUNTEREXAMPLE, fixed. Input: `GET /changes/campaigns?cursor=!!!!` and an
expired cursor. Observed: DatabaseException, a 500 `server_error`; `e30`
started again from the first change. Required: a 422.
Evidence: `…::testAChangeFeedCursorNobodyHandedOutIsRefusedAsTheRequestsFault`.
(c) A walk that resumes is told when changes it never read are gone. Verdict:
COUNTEREXAMPLE, not fixed. The feed keeps the last 5,000 changes
(`ServerStateStore.php:14`). Input: read page one of three changes with
`limit=2`, write 5,001 more, read the next page with the cursor. Observed:
changes 5 and 6; changes 3 and 4 were never answered and the answer's keys
are `data, cursor, cursor_expires_at`. Reachable: eleven bulk-upserts of 500
rows between two polls. Impact: a mirror kept by `GET /changes` silently
misses records.
Evidence: `php tests/proofs/api/change_feed_retention.php` (exit 1).
Decision for the owner: answer a cursor older than the oldest kept change
with an error that says to read the full list again, or carry the oldest
kept sequence in every answer.

### API-10 Reading a CRUD list page by page answers every record once
For each of the nine CRUD resources, the default order and every `sort=`
field in both directions, every page size from 1 to one past the list's
length, by cursor and by offset: the pages joined are the list read whole,
`truncated` is true exactly on the pages a record follows, a cursor comes
exactly with `truncated`, and `total` is the list's length. The records tie
on every sortable column but the id.
Verdict: TESTED (over 1,000 walks on MariaDB 10.11; one dataset per
resource). `PageRows` alone is PROVED-EXHAUSTIVE for every list of up to 12
rows and page size up to 13
(`IdempotencyKeyRunsItsRequestOnceTest::testAWalkByPagesIsTheListForEveryLengthAndPageSize`).
Evidence: `PagedListWalkIntegrationTest`.
Not promised, and stated by the same test: a record created between two
pages of the default newest-first order repeats the record before the page
break and misses none. A record deleted between two pages moves one unread
record onto a page already read; the pagination section of
`documentation/api/00-api-integrations.md` says pages can disagree.

### API-11 Every paged read is ordered by a unique key
(a) `ListOrderIsTotalTest` holds the CRUD base's `listOrderBy()`:
ALREADY-HELD. What it does not read are the seven reads written by hand with
`LIMIT ? OFFSET ?`. For six of them (destination deliveries, app installs,
conversions, LTV products, app notifications, app postbacks) the ORDER BY
holds the table's primary key. Verdict: PROVED-ARGUMENT. Premises: the source
text of each ORDER BY and the installed schema's unique keys (both executed
by `PagedReadsOrderByAUniqueKeyIntegrationTest`); rows with different values
of a unique key do not tie. Not seen: a join that multiplies the driving
table's rows.
(b) `GET /clicks` orders by `click_time DESC, click_id DESC`
(`ClicksController.php:222`) and `202_clicks` has no unique key: one click
has one row per visit. Verdict: COUNTEREXAMPLE at the SQL level. Input: four
rows of one click id in one second with payouts 1, 2, 3, 4, read with the
controller's ORDER BY and `LIMIT 2 OFFSET 0, 1, 2, 3` on a copy of the
installed table. Observed first rows: 2, 3, 3, 4; payout 1 is on no page and
payout 3 on two. Reachability was not traced through the controller:
`Prosper202\Click\LatestVisit` says rows of one click in one second exist
when written before 1.9.79. Impact: a click export summed over pages counts
one visit twice and another not at all. Not fixed: the table has no column
that tells the two rows apart. Listed in the test's `NO_UNIQUE_KEY`.
(c) `GET /reports/breakdown` orders by the metric and then the breakdown's
id. Verdict: UNDECIDED. It is total if each breakdown's id column is unique
in its reference table and its GROUP BY adds nothing the id does not
determine; neither was executed.

## Records

### API-12 A value a create accepts is the value the record answers
For every writable field of the nine CRUD resources and every edge value of
its declaration (both ends of an integer range, a text of exactly
`max_length` characters of one, two, three and four bytes each, leading and
trailing space, a tab and a newline, a NUL, a combining mark, quote and LIKE
characters, each allowed value, null where nullable, the first and last DATE
and a leap day): the create either answers a 422 naming the field or stores
exactly the value sent, and a text of exactly `max_length` characters is
never refused for its length.
Verdict: TESTED (over 300 values stored and compared, over 40 refused).
`ControllerFieldsMatchSchemaTest` holds each declaration to its column:
ALREADY-HELD.
Evidence: `CreateThenGetAnswersWhatWasSentIntegrationTest::testEveryWritableFieldAnswersTheValueItAccepted`.
Three shapes do not hold and are listed in the test's `KNOWN`:
`aff_campaign_currency` loses trailing spaces (a CHAR(3) column; `"a "` is
answered `"a"`); `identity_signals` is API-16; `tracker_id_public` 0 is
answered as a chosen public id, as its field error documents.

### API-13 A money field keeps the number it accepted
Verdict: COUNTEREXAMPLE, not fixed. Input: `POST /campaigns` with
`aff_campaign_payout` 0.004, 0.005, 1.005, 2.675, 19.999. Observed: 201 with
0, 0.01, 1.01, 2.68, 20. The column is DECIMAL(8,2) and the field's `range`
bounds the magnitude only; `aff_campaign_foreign_payout`,
`expected_impact_pct` (two decimals) and a tracker's `click_cpc`/`click_cpa`
(five) round the same way. Reachable from the API and both CLIs. Impact:
money. A payout of 0.004 is stored as 0; the answer does carry the stored
number.
Evidence: `php tests/proofs/api/record_contract_drift.php`.
Decision for the owner: refuse a value with more decimals than the column
(a 422 where there is a 201 today), or document the rounding.

### API-14 A record sent back as it was read is accepted and unchanged
For every CRUD resource, `update(id, get(id).data)` succeeds and answers the
same record with the same version (`Controller::validatePayload()`'s
docblock: "a body read with GET can be sent back").
Verdict: COUNTEREXAMPLE, fixed; now TESTED on the nine resources. Input:
`PUT /apps/{id}` with the body `GET /apps/{id}` answered for a registration
with no Cloud project number. Observed: 422 "The Cloud project number cannot
be cleared" for the null the GET answered
(`AppRegistrationsController.php:448`). Impact: a full PUT or `p202 sync` of
such an app fails. Fix: the null is refused only when a number is stored.
Evidence: `CreateThenGetAnswersWhatWasSentIntegrationTest::testTheTagChangesExactlyWhenTheRecordDoes`.

### API-15 The version changes exactly when the record does
`version` is the SHA-1 of the answered record with its keys sorted, and
`etag` is that in quotes. For every CRUD resource: the create's answer is the
read's; a list row carries its record's version; a write of the values the
record holds leaves the version; a write that changes a field changes it and
changes nothing else; putting the value back gives the first version again.
Verdict: TESTED on the nine resources (eight for the change, the ones with a
name).
Evidence: the same test. Argument for "equal records, equal versions":
`computeVersionHash()` reads nothing but the row (`Controller.php:1778`).

### API-16 The record a GET answers is the record the OpenAPI schema describes
Verdict: COUNTEREXAMPLE, not fixed. 41 differences over the nine resources.
A type: `GET /campaigns/{id}` answers `identity_signals` as the integer 1 and
the schema says `type: string, enum: ["0", "1"]` (the column is TINYINT(1)
behind an `'s'` field). Nulls the schema does not allow:
`dni_network_id`, `aff_campaign_url_2` to `_5`, a tracker's `click_cpc` and
`click_cpa`, a forecast event's `tags` and `notes`. Fields answered and not
in the schema: `version` and `etag` on every resource, a forecast event's
`event_id` and `user_id`. Fields in the schema and never answered: every
`*_deleted`, `aff_campaign_time`, `tracker_time`, a forecast event's `id`,
`created_at`, `updated_at`, an app's `created_at`, `updated_at`. Impact: a
client generated from `docs/openapi.yaml` fails to decode, or reads a field
that is never there (CLAUDE.md #28).
Evidence: `php tests/proofs/api/record_contract_drift.php`;
`Tests\Support\OpenApiBlocks::typeOf()` reads a property's type.
Decision for the owner: which side is the contract for `identity_signals`
(an `'i'` field with `allowed` 0 and 1 would answer and accept what it does
today), and whether to correct the schemas.

### API-17 Of two updates sent with one If-Match, at most one is accepted
Verdict: COUNTEREXAMPLE, not fixed. `Controller::update()` reads the record,
compares If-Match (`Controller.php:1792`), and then writes with no lock held
and no version in the UPDATE's WHERE. Input: two `PUT /ppc-networks/{id}`
with the same `If-Match`, the second run whole between the first's check and
its write (forced on the real controller through `writeRow()`). Observed:
both answered 200; the record holds the first request's value and the
second's accepted write is gone. Reachable by any two concurrent writers.
Impact: a lost update, which is what If-Match is sent to prevent.
Evidence: `php tests/proofs/api/write_races.php`.
Decision for the owner: hold the row (`SELECT … FOR UPDATE` in the write's
transaction, as the controllers that override `writeRow()` do) or compare the
version again in the UPDATE.

## Idempotency keys

### API-18 A key runs its request at most once until it is released
On the real `ServerStateStore`, for every sequence of up to four operations
out of reserve (two fingerprints), put (two answers), release and mark
indeterminate (1,554 sequences): each reserve is answered as a model of the
documented states says, `claimed` is answered only for a key nothing holds,
a replay is the last answer put, and a different fingerprint under a held
key is `mismatch` in every state.
Verdict: PROVED-EXHAUSTIVE for that bound.
The fingerprint: for over 600 bodies of one or two keys over 24 values, the
fingerprint is the same for every key order, differs with the operation, and
no two different bodies share one (a whole float and its integer are one
number: `1.0` and `1` fingerprint alike). Verdict: PROVED-EXHAUSTIVE for that
set.
Evidence: `IdempotencyKeyRunsItsRequestOnceTest`.
Note: `releaseIdempotent()` also frees a key marked indeterminate. No caller
releases after marking.

### API-19 One key and one body store a bulk-upsert batch at most once
Verdict: COUNTEREXAMPLE, fixed. `bulkUpsert()` looked the key up at its start
and recorded the answer at its end, each under its own lock. Input: two
`POST /ppc-networks/bulk-upsert` with one Idempotency-Key and one body, the
second run whole while the first is about to write its first row. Observed:
both answered `created: 1`, `idempotent_replay: false`; two rows. Impact:
duplicate records from a retry that races the request it retries. Fix: the
key is claimed with `reserveIdempotent()`; the second request is answered 409
`idempotency_in_flight` and replays once the first has answered; a request
whose transaction could not begin releases the key; the answer is recorded
before the counters.
Evidence: `BulkUpsertKeyIsClaimedIntegrationTest`;
`php tests/proofs/api/write_races.php` prints both schedules.

### API-20 No route both previews and replays
A write that previews with `?dry_run=1` must not be wrapped by
`IdempotentCreate`, whose fingerprint does not hold the query string: a
preview's answer would replay for the real write.
Verdict: PROVED-ARGUMENT. Premises: the previewing routes are the ones
registered on `$writePreviewRouter` (`api/v3/index.php`, held to the handlers
by `DryRunRoutesTest`); the routes wrapped in `$idempotent(…)` are the CRUD
creates, postback-auth rotate, variables, pixels, conversions, rotators and
their rules' POST, attribution models and exports, SKAN encodings, goals,
events and users (read from the source); the two lists share no route. No
test holds the second list.

## Errors

### API-21 Every error answer carries a registered code
ALREADY-HELD: `ErrorAnswersCarryACodeTest` (the code is added at
`Bootstrap::jsonResponse()`), `ErrorCodesAreDocumentedTest`. A scan of the 11
`->coded(ErrorCode::…)` sites found each of the five codes thrown with one
status; no test holds that.

### API-22 The CLI's exit code is a function of the error's category
Every `CLIError{…}` literal in `go-cli/cmd` names a category of the taxonomy
and that category's exit code; and for every category carried by a CLIError,
an `api.RequestError` or an `api.APIError`, bare or wrapped with `%w` and
`withHint`, the envelope's `exit_code` is the code of the envelope's
`category`.
Verdict: PROVED-EXHAUSTIVE over the literals (read from the syntax tree) and
over categories x carriers x four wrappings.
Evidence: `TestEveryCLIErrorLiteralPairsItsCategoryWithItsExitCode`,
`TestTheEnvelopesExitCodeIsItsCategorys` (`go-cli/cmd/exit_code_category_test.go`).

### API-23 Every spelling of a flag names the one flag
For every flag of every command, the name is kebab-case and every way of
writing each separator as `-` or `_` resolves to that flag.
Verdict: PROVED-EXHAUSTIVE over the command tree.
Evidence: `TestEverySpellingOfAFlagNamesTheOneFlag`.

## Renderers

### API-24 A value printed into a table stays in its cell
`terminalCell()` returns text with no C0, DEL or C1 control, no invisible or
bidirectional format character, no run of spaces and no space at an end, and
is idempotent.
Verdict: PROVED-EXHAUSTIVE for every Unicode scalar value alone, between two
letters and doubled (1,112,064 characters); TESTED for strings
(`FuzzTerminalCellStaysInItsCell`).
The header was outside it. Verdict: COUNTEREXAMPLE, fixed. Input: a row whose
key is `a\tb`. Observed: a table with one more column; a key with a newline
opened a row, and one with an escape sequence reached the terminal
(`output.go:367`, `renderObject`). Reachable only if an answer's key holds
such a character. Fix: keys go through `terminalCell()` too.
Evidence: `TestTerminalCellIsInertForEveryCharacter`,
`FuzzTableRowsAndHeadersStayOnTheirLines` (`go-cli/internal/output/cells_test.go`).

### API-25 A CSV cell reads back as the value written
For values holding commas, quotes, CR, LF, tabs, a NUL and a BOM, the CSV
written by `renderCSVData()` parses into the same number of records and
fields, each field the value sent (a CRLF inside a value reads back as LF, as
RFC 4180 readers do).
Verdict: TESTED (441 pairs of a 21-value corpus; `FuzzCSVCellsReadBackAsWritten`).
A cell that a spreadsheet runs is a different matter. Verdict:
COUNTEREXAMPLE, not fixed. Input: a keyword
`=HYPERLINK("http://evil.example","x")` in `p202 report breakdown
--breakdown keyword --csv`. Observed: the cell is written as it is, and
`@SUM(1+1)*cmd|' /C calc'!A0` unquoted. Reachable: keywords, referrers and
sub-ids are written by whoever clicks a link. Impact: security, for an
operator who opens the export in a spreadsheet. Not fixed: `output.go` says
CSV keeps raw values for programs, and a prefix would change every cell that
starts with `-`.
Decision for the owner: prefix formula-leading text cells, or add a flag that
does.

### API-26 A whole number is printed as the digits the API sent
Verdict: TESTED for integers up to 2^53
(`TestIntegersUpTo2To53ArePrintedAsSent`); COUNTEREXAMPLE past it, not fixed.
Input: `{"data":{"n":9007199254740993}}`. Observed: the table and the CSV
print 9007199254740992; 18446744073709551615 prints as 18446744073709552000.
The renderers decode into float64. Reachable for a BIGINT field
(`integrity_cloud_project_number`, a click id past 2^53); none is that large
in practice. Impact: a wrong number in a table or an export. The PHP side
answers the digits exactly.

### API-27 The CLI's own JSON readers agree with a plain decode
ALREADY-HELD for the three hand-written readers:
`FuzzJSONValuesOverBoundsEveryDecoder`, `FuzzCanonicalCompactMatchesDecodeEncode`,
`FuzzTimeseriesTailMatchesDecode`. The conversion import's CSV reader
(`cmd/conversion_import.go`) and `parseDataObjectNumbers`
(`cmd/multi_report.go`) were not examined.
