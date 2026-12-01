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
- Every counterexample this catalogue found is fixed and held by a test run in
  CI; the reproductions that stood in for tests while they were open are gone.
  The coordinator's numbering for the second pass maps to these rows: its
  API-06 is API-17, API-07 is API-13, API-08 is API-09c, API-09 is API-16,
  API-10 is API-11b, API-11 is API-25, API-12 is API-26, API-13 is API-06,
  and the breakdown tie-break is API-11c.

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
text. Verdict: COUNTEREXAMPLE, fixed. Input: `{"aff_campaign_payout": " 1.5\n"}`
was accepted as 1.5, where `{"aff_network_id": " 7"}` is a 422; `"1e1"`,
`"10."` and `".5"` were accepted too: the `'d'` reader was PHP's
`is_numeric()`. Reachable from `POST /campaigns`. Fix: one reader,
`Api\V3\Support\DecimalText`, for the base controller's `'d'` fields,
`LtvBody`, the LTV controller's value, amount, price and filters, a
tracker's cost and a list's decimal filter: an optional sign, digits, and an
optional point followed by digits; a JSON number is read as the shortest
decimal that names its float.
Now: for every string of API-01's domain, a `'d'` field accepts it exactly
when it is `[+-]digits[.digits]`, and stores that number, and `LtvBody` reads
it alike. Verdict: PROVED-EXHAUSTIVE for that domain (294 accepted).
Evidence: `StrictReadersAcceptOnlyWhatTheyStateTest::testADecimalFieldReadsExactlySignedDigitsWithAnOptionalFraction`
(fails on the code before the fix);
`RequestDecimalsHaveOneReaderTest` holds every `is_numeric()` under `api/v3`
to a list of reads of stored values (a planted request read fails it).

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
COUNTEREXAMPLE, fixed. The feed keeps the last 5,000 changes
(`ServerStateStore::DEFAULT_RETENTION`). Input: read page one of three
changes with `limit=2`, write 5,001 more, read the next page with the
cursor. Observed: changes 5 and 6; changes 3 and 4 were never answered, and
nothing in the answer said so. Reachable: eleven bulk-upserts of 500 rows
between two polls. Impact: a mirror kept by `GET /changes` silently missed
records. Fix: a cursor that resumes before the oldest kept change is a 422
`changes_pruned` naming `cursor` and the changes that are gone (422, as an
expired cursor already is), and every page carries `oldest_seq`. Now: for
every resume point 1 to 12 and 5003 to 5005 over a feed holding 5 to 5004,
the cursor is refused exactly when it resumes before 5, and answers from its
point otherwise. Verdict: PROVED-EXHAUSTIVE for those points.
Evidence: `CursorsAreOnlyWhatWasHandedOutTest::testAWalkTheFeedOutranIsToldToReadTheListAgain`
(fails on the code before the fix). No client in the tree pages the feed:
neither CLI nor `SyncEngine` reads `/changes`.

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
(b) `GET /clicks` ordered by `click_time DESC, click_id DESC` and
`202_clicks` has no unique key: one click has one row per visit, and rows
written before 1.9.79 can share a click and a second
(`Prosper202\Click\LatestVisit`). Verdict: COUNTEREXAMPLE, fixed. Input:
six rows of one click in one second with payouts 1 to 6, read with that ORDER
BY and `LIMIT 2 OFFSET 0..4` on the installed table (MariaDB 10.11). Observed
pages 6,2 / 2,3 / 3,4 / 4,5 / 5,6: payout 1 on no page. Through the
controller the joins got a plan that kept ties in one order on this data;
nothing promises that plan. Impact: a click export summed over pages counted
one visit twice and another not at all. Fix: the order is
`ClicksController::LIST_ORDER`, time and click and then every other column
of `202_clicks`. A table with no unique key cannot be ordered totally, but
rows that tie on every column answer the same JSON (every joined table is
keyed by the click, its PRIMARY KEY, or by one of these columns), so the
pages joined are the list. The partition key (`click_time`) still leads the
order, and the list reads no table beyond the ones it read (CLAUDE.md #26,
#35). Verdict now: PROVED-ARGUMENT, premises held by
`PagedReadsOrderByAUniqueKeyIntegrationTest::testTheClickListOrdersByEveryColumnOfItsTable`
(the order names each column of the installed table once; the joined click
tables are keyed by `click_id`). Executed:
`ClickListWalkIntegrationTest::testTheListOrderWalksTiedRowsOnceWhateverThePlan`
(every page size 1 to 9 over eight tied rows, two of them equal in every
column; fails with the old order) and `…::testEveryPageSizeWalksTheListOnce`
(through the controller). `NO_UNIQUE_KEY` is empty.
(c) `GET /reports/breakdown` orders by the metric and then the breakdown's
id. Verdict: PROVED-ARGUMENT, and it holds. Premises, each read from the
source and the installed schema by
`BreakdownOrderIsTotalIntegrationTest`: for each of the 33 dimensions the id
column is the whole of a unique key of its table, or the GROUP BY is that
column alone (`publisher_link`); every other GROUP BY expression is a column
of that row or of `202_ips_v6` joined on its own key. So one id is one group,
and ties on the metric are broken by distinct ids. A planted dimension whose
id is not a key fails the test. `BreakdownTruncationIntegrationTest` walks
pages across eleven tied rows on a real server.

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
One shape does not hold and is listed in the test's `KNOWN`:
`tracker_id_public` 0 is answered as a chosen public id, as its field error
documents. Two that were listed are fixed: `aff_campaign_currency` lost
trailing spaces (a CHAR(3) column; `"a "` was answered `"a"`) and now takes
only three capital letters (`'format' => 'currency'`, a 422 otherwise);
`identity_signals` (API-16) is an `'i'` field of 0 and 1, so `"1"` and `1`
are both stored and answered as 1. The decimal edges now include values finer
than the column (API-13) and the texts of API-06, each refused by name.

### API-13 A money field keeps the number it accepted
Verdict: COUNTEREXAMPLE, fixed. Input: `POST /campaigns` with
`aff_campaign_payout` 0.004, 0.005, 1.005, 2.675, 19.999. Observed: 201 with
0, 0.01, 1.01, 2.68, 20. The column is DECIMAL(8,2) and the field's `range`
bounded the magnitude only; `aff_campaign_foreign_payout`,
`expected_impact_pct` (two decimals), a tracker's `click_cpc`/`click_cpa`
and a SKAN `revenue_override` (five) rounded the same way. Impact: money.
Fix: every `'d'` field declares `scale`, its column's decimal places (held
to the installed column by `ControllerFieldsMatchSchemaTest`, which fails on
a planted wrong scale), and a value with more places is a 422 naming the
field and its places, whether sent as a JSON number or as text. A JSON number
is read as the shortest decimal naming its float (DecimalText), so `2.675`
has three places although its float is 2.67499999…; this agrees with the
money catalogue's reading of a JSON number to five places, and is refused
past a column's places whatever its JSON type. The LTV readers hold their
columns' places too (an amount or price five, a quantity and an engagement
value three).
Now: for every k from -20000 to 20000, k/1000 sent as a JSON number and as
text to a field of scale 2 is accepted exactly when k is a multiple of ten,
and stored as k/1000. Verdict: PROVED-EXHAUSTIVE for that domain.
Evidence: `StrictReadersAcceptOnlyWhatTheyStateTest::testADecimalFieldRefusesMoreDecimalPlacesThanItsScale`
(fails on the code before the fix); through every CRUD resource and the
database, `CreateThenGetAnswersWhatWasSentIntegrationTest`.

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
Verdict: COUNTEREXAMPLE, fixed. 41 differences over the nine resources.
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
Fix: the schemas were corrected to the answers, none of which was plainly
wrong: `version` and `etag` on each record; `identity_signals` an integer
0 or 1 (the field is now an `'i'` field of 0 and 1, which accepts `"1"` as
before); the nulls marked nullable; a forecast event's record a component
(`ForecastEvent`) with `event_id` and `user_id`; the fields no answer
carries removed.
Now: for each of the nine resources, a record created with its nullable
fields empty and again with them filled, read by id and as a list row (36
answers): each field answered is in the schema with its type, a null only
where allowed, and each field of the schema is answered. Verdict: TESTED.
Evidence: `GetAnswersMatchTheirSchemaIntegrationTest` (fails on the
schema before the fix with the 41 differences);
`OpenApiBlocks::responseListItemProperties()` reads a list's items.

### API-17 Of two updates sent with one If-Match, at most one is accepted
Verdict: COUNTEREXAMPLE, fixed. `Controller::update()` read the record,
compared If-Match, and then wrote with no lock held and no version in the
UPDATE's WHERE. Input: two `PUT /ppc-networks/{id}` with the same
`If-Match`, the second run whole between the first's check and its write.
Observed: both answered 200; the second's accepted write was gone. Impact: a
lost update, which is what If-Match is sent to prevent. Fix: the version is
a hash of the whole answered row, which an UPDATE's WHERE cannot compare, so
the row is held: `update()` reads the record with `SELECT … FOR UPDATE`
(`currentForUpdate()`) in a transaction (the caller's when there is one, as
in bulk-upsert, `inPageTransaction()` and the app registration lock) and
compares If-Match and the body `version` under that lock, which is held to
the commit. A locking read answers the committed row, not the transaction's
snapshot (CLAUDE.md #36). The campaign update that writes only its links
took the same path without the base's update and is held the same way. The
loser answers 409 `version_conflict`, as a mismatched If-Match does (409,
not 412: that is today's answer to a mismatch).
Argument: the comparison and the write both happen while the row lock is
held; a second writer's locking read waits for the first one's commit and
then reads the first one's row, whose version differs from any version read
before it unless the write changed nothing.
Executed, for the nine CRUD resources by If-Match and by body `version`, and
for the campaign link-only update: the second update run between the first
one's check and its write waits (a lock wait timeout on a one-second
budget), and run again once the first has committed is a 409
`version_conflict`; the first one's value is stored. Verdict: TESTED (the
schedule is forced, not enumerated).
Evidence: `OneIfMatchAcceptsOneUpdateIntegrationTest` (both tests fail on the
code before the fix: the second update was accepted).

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
the forced schedule is in that test.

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
RFC 4180 readers do), under `--raw-csv`; by default, the value as the rule
below marks it.
Verdict: TESTED (441 pairs of a 21-value corpus, in both modes;
`FuzzCSVCellsReadBackAsWritten`).
A text cell a spreadsheet would treat as a formula is marked as text.
Verdict: COUNTEREXAMPLE, fixed. The CSV renderer wrote every text cell as
answered, and keywords, referrers and sub-ids are written by whoever clicks a
link; a cell beginning with a formula character was a formula to a
spreadsheet that opened the export. Fix (`csvCell()`): a JSON-string cell,
and a column name, that begins with `=`, `+`, `-`, `@`, a tab or a CR gets a
leading `'`, unless it is only a signed decimal (`-5.00`); numbers are never
changed; `--raw-csv` turns the mark off (documented in
`documentation/cli/10-go-cli.md`). Evidence:
`TestCSVCellsASpreadsheetWouldRunAreMarkedAsText` against a rule written in
the test (`guardedCell`), and the round trip above in both modes; both fail
with the mark removed. The CLI has no TSV or Markdown renderer; the table
view goes through `terminalCell()` (API-24).

### API-26 A whole number is printed as the digits the API sent
Verdict: COUNTEREXAMPLE, fixed. Input: `{"data":{"n":9007199254740993}}`.
Observed: the table and the CSV printed 9007199254740992, and
18446744073709551615 as 18446744073709552000; the JSON and NDJSON views
re-encoded the same float. The renderers decoded into float64. Reachable for
a BIGINT field (`integrity_cloud_project_number`, a click id past 2^53).
Fix: every renderer decodes with `json.Number` (`output.decode()`); a whole
number prints as its digits, any other number as the float it names, as
before. Now: TESTED for integers up to 2^53
(`TestIntegersUpTo2To53ArePrintedAsSent`) and for six past it up to 30 digits
in the table, object, CSV, JSON, NDJSON and quiet views
(`TestIntegersPast2To53ArePrintedAsSent`, fails without `UseNumber`).

### API-27 The CLI's own JSON readers agree with a plain decode
ALREADY-HELD for the three hand-written readers:
`FuzzJSONValuesOverBoundsEveryDecoder`, `FuzzCanonicalCompactMatchesDecodeEncode`,
`FuzzTimeseriesTailMatchesDecode`.
`parseDataObjectNumbers` (`cmd/multi_report.go`): reads one JSON value and
nothing after it, numbers as `json.Number`. Verdict: TESTED
(`TestParseDataObjectNumbersKeepsTheDigitsSent`: seven numbers kept as sent,
five malformed answers refused).

### API-28 The conversion import reads every row strictly and once
For every row of an import file, the row is either ready with each value
its columns hold, read strictly, or invalid naming why. The subid is a click
id as `ClickId::parse` reads one; the payout is read as
`Amount::toUnits()` reads it (the money catalogue's rule: five places,
rounded half away from zero, which the server applies too; held by
`TestParseImportAmountMatchesTheServer`); a JSON cell's number is its text,
never a float.
Verdict: COUNTEREXAMPLE, fixed. The CSV reader takes ragged rows, and a row
that ended before the payout or time column read the missing cell as empty:
the row was ready and sent with the campaign's payout, or with no time.
Input: header `subid,payout,txid,date`, row `12346`. Fix: such a row is
invalid, naming the column and the field it lacks. A row with more fields
than the header keeps every field the import reads. Rows are read once each
by the CSV reader in file order; duplicates within the file are marked
(`TestConversionImportMarksDuplicatesWithinTheFile`).
Evidence: `TestConversionImportMarksInvalidRowsWithReasons` rows 14 and 15
(both ready without the fix). Verdict for the rest: TESTED.

### API-29 The LTV, goal and attribution repositories page by a total order
Every `LIMIT ? OFFSET ?` read in `202-config/Ltv`, `Goals` and `Attribution`
(eight) ends its ORDER BY in the table's primary key or in the key its GROUP
BY makes one row of, and joins only on unique keys, so no two rows of an
answer tie and a walk by offset answers each once.
Verdict: PROVED-ARGUMENT. Premises, held by
`PagedReadsOrderByAUniqueKeyIntegrationTest::testTheRepositoriesPagedReadsOrderByAUniqueKey`:
each read's order as written in the source, each named key a unique key of
the installed schema (goals, outcomes, subscriptions, companies, customers,
products; a custom-field filter joins on `(customer_id, field_id)`; an LTV
breakdown's ids are campaign, account and landing-page primary keys), and
the list of paged reads is complete. The company engagement list groups by
the company name and orders by it last: one row per name as its collation
compares names. A planted order without its key fails the test. The
attribution store pages nothing by offset.
