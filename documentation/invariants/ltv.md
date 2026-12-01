# Invariants: customers, lifetime value and payment notifications

The conditions the LTV ledger, the payment notification receivers and the
outbound LTV webhooks rely on, each stated, then proved or broken. The
verdicts are the words of the brief that asked for this: `PROVED-EXHAUSTIVE`
(the real code on every member of a stated finite domain), `PROVED-ARGUMENT`
(a written proof, each premise executed or held by a named test), `TESTED`
(generated cases, no counterexample: not a proof), `COUNTEREXAMPLE`,
`ALREADY-HELD`.

How to run what is named here:
`php phpunit-9.phar --configuration phpunit.ci.xml --no-coverage <file>`, and
for a file in the group `integration` add `--group integration` and point
`P202_TEST_DB_*` at a scratch database. CI runs the tests.

## Summary

| Id | The rule | Verdict |
| --- | --- | --- |
| LTV-01 | A JVZoo, PayKickstart or Zaxaa notification verifies under its secret, and with one character of a signed value, of the signature or of the secret replaced it does not | TESTED |
| LTV-02 | A Shopify webhook verifies for its body, and for no body or signature one byte away | TESTED |
| LTV-03 | A JVZIPN's cverify names one notification | COUNTEREXAMPLE, fixed; now PROVED-ARGUMENT |
| LTV-04 | A PayKickstart hash names one notification | Partly fixed (a value holding the separator is refused); the rest ACCEPTED |
| LTV-05 | A ClickBank notification with any bit changed is refused | ACCEPTED; an http INS URL is warned about |
| LTV-06 | An absent or empty signature is refused as unverified, never compared | PROVED-EXHAUSTIVE |
| LTV-07 | A signature a receiver computes is compared only in constant time | PROVED-EXHAUSTIVE |
| LTV-08 | An amount is read exactly or refused | PROVED-EXHAUSTIVE |
| LTV-09 | Every documented event reads as one kind, and the kind has what the processor needs | PROVED-EXHAUSTIVE |
| LTV-10 | The same notification delivered twice changes nothing the second time | ALREADY-HELD |
| LTV-11 | A Zaxaa payment re-aimed at another click, or with digits moved between its receipt and amount, is refused | ALREADY-HELD |
| LTV-12 | Two different held notifications, or two different bodies, never share a dedupe key | PROVED-EXHAUSTIVE |
| LTV-13 | A subscription event's ledger key names one (field, value) | COUNTEREXAMPLE, ACCEPTED: the 422 documented and pinned |
| LTV-14 | A customer's cached rollups are the ledger's sums, and the reconcile agrees with the ingest path | COUNTEREXAMPLE (two), fixed |
| LTV-15 | A merged customer holds nothing, nothing names it, its pointer ends at a customer that is not merged, and the account's revenue is unchanged by the merge | TESTED |
| LTV-16 | The account's MRR is one number however it is asked | TESTED |
| LTV-17 | A cohort's months sum to its total, and the cohorts to the summary | PROVED-ARGUMENT |
| LTV-18 | A subscription's period ends after it starts | COUNTEREXAMPLE, fixed |
| LTV-19 | A second sweep at the same time moves nothing | TESTED |
| LTV-20 | A customer or subscription row that changed has its updated_at written, and a moved subscription is announced | COUNTEREXAMPLE (two), fixed |
| LTV-21 | One billing period has one MRR however it is written | COUNTEREXAMPLE, fixed |
| LTV-22 | The next period boundary is after the one it advances | PROVED-EXHAUSTIVE |
| LTV-23 | The ledger and the identity graph read a customer id alike, and two ids never share a canonical form | PROVED-EXHAUSTIVE |
| LTV-24 | An outbound webhook verifies for its id, time and body, and for nothing else | TESTED |
| LTV-25 | What an outbound webhook signs names one message | PROVED-ARGUMENT |
| LTV-26 | A conversion is one ledger event, and an idempotency key one event | ALREADY-HELD |
| LTV-27 | An alias names one customer of an account, whatever the collation folds | ALREADY-HELD |

Seven proved exhaustively, two by argument, six tested, four already held,
six counterexamples (five fixed, LTV-03 now proved by argument; LTV-13
accepted), LTV-04 partly fixed and otherwise accepted, LTV-05 accepted.

## Payment notifications

### LTV-01 A signed form verifies, and one changed character does not: TESTED

For every form a provider signs with secret k, `verify()` names the account
storing k; with one character of one signed value, or of the signature,
replaced by another letter or digit, or under a secret one character away, it
names none. Relied on at `JVZooAdapter.php:215`, `PayKickstartAdapter.php:137`,
`ZaxaaAdapter.php:115`.

`tests/PaymentNotification/SignaturesRefuseAnyChangeTest.php`,
`testASignedFormVerifiesAndAnyChangedCharacterDoesNot`: 300 generated forms
for each provider. Not a proof.

### LTV-02 A Shopify webhook verifies for its body only: TESTED

`ShopifyAdapter.php:202`. Same file,
`testAShopifyBodyVerifiesAndAnyChangedByteDoesNot`: 300 random bodies, one
byte of the body or one character of the signature changed. The header is
trimmed before it is compared, so white space around a signature is not a
change.

### LTV-03 A JVZIPN's cverify names one notification: COUNTEREXAMPLE, fixed; PROVED-ARGUMENT

Required: two requests that verify under one cverify and are both taken are
the same notification. Relied on by `JVZooAdapter::parse()`.

Fixed in 1.9.81: `parse()` refuses, before it reads a value, a notification
missing any of the 17 fields the cverify covers (every field of
`JVZooAdapter::FIELDS` but `cverify`) and one whose value in any of them
holds a "|"; both are `400 malformed` naming the field, kept in the inbound
log with the reason. The field list is the one the repository transcribes
from JVZoo's table of post parameters
(`JVZooAdapterTest::testEveryFieldTheArticleListsIsKnownAndNoOther`); no
vendor document is in the tree and JVZoo's site was not fetched, so that
JVZoo always posts all 17 is that table's claim, not observed here.

The argument. The cverify is over `v1|v2|…|v17|` in field-name order
(`JVZooSignature::message()`, `JVZooSignatureTest`). Premises: (1) the field
set is exactly the 17 names: no other is taken
(`testAFieldTheNotificationNeedsIsReadExactlyOrRefusedByName`) and none is
missing (`testEveryFieldTheCverifyCoversIsPresentAndHoldsNoSeparator`, each
removed, for four types and both roles); (2) no value holds "|" (same test).
Then the string has exactly 17 "|" and the i-th value is the text between
the (i-1)-th and the i-th, so the string determines every value.
`JVZooIpnIntegrationTest::testASignedSaleWithItsValuesMovedAlongIsRefusedAndLogged`
holds it through the receiver and the database; it and the adapter test
failed on the code before the fix.

### LTV-04 A PayKickstart hash names one notification: partly fixed, the rest ACCEPTED

Fixed in 1.9.81: `PayKickstartAdapter::parse()` refuses, before it reads a
value, an IPN with a value holding "|" in any field the hash covers (every
text field but `hash` and `verification_code`), `400 malformed` naming the
field, kept in the inbound log with the reason. No fixture in the tree shows
a real PayKickstart field carrying "|" (the signature test's
`Course | Bonus` is a made-up vector). Held by
`PayKickstartAdapterTest::testAValueHoldingTheSeparatorIsRefusedByItsField`
and `PayKickstartIpnIntegrationTest::testASignedIpnWithAValueHoldingTheSeparatorIsRefusedAndLogged`,
both failing on the code before.

The rest is PayKickstart's signing scheme and not closable by a receiver:
ACCEPTED. What an operator needs (an `https://` IPN URL) is in the
PayKickstart section of
`documentation/tutorials-and-guides/09-3rd-party-integrations.md`.

### LTV-05 A changed ClickBank notification is refused: ACCEPTED

Not closable by a receiver: ClickBank's INS is encrypted and not signed. An
INS URL that is not https carries `ClickBankCipher::PLAIN_URL_WARNING` on
Account › API integrations and as `url_warning` on `GET /system/integrations`
(`AccountAdministrationIntegrationTest::testTheClickBankUrlCarriesAWarningWhenItIsNotHttps`,
`ApiIntegrationsAccountScopeIntegrationTest::testTheClickBankCardWarnsAboutAnInsUrlThatIsNotHttps`,
`tests/live/https-links.sh`); the ClickBank section of the user
documentation says to use https.

### LTV-06 An absent or empty signature is refused by name: PROVED-EXHAUSTIVE

For JVZoo, PayKickstart and Zaxaa with the signature field absent or empty,
and Shopify with the header absent, empty or white space, each against a
stored secret and against the empty secret (18 cases): `verify()` throws
`Refusal` of kind `UNVERIFIED`, and never answers a `Verification`
(`hash_equals('', '')` is true, so the comparison must not be reached).
`SignaturesRefuseAnyChangeTest::testAnAbsentOrEmptySignatureIsRefusedByName`.

### LTV-07 A computed signature is compared only in constant time: PROVED-EXHAUSTIVE

Every call of `::sign(` or `::removalToken(` in
`202-config/PaymentNotification/**` is the first argument of `hash_equals()`:
the five there are, read from the token stream.
`SignaturesRefuseAnyChangeTest::testAComputedSignatureIsComparedOnlyInConstantTime`.
A signature computed under another method name is not seen.

### LTV-08 An amount is read exactly or refused: PROVED-EXHAUSTIVE

For every string of 0 to 5 characters over `0 1 9 . , - + e`, space and
newline (111,111 strings), for the sale of each of the five providers and the
refund of four (999,999 parses): the amount is read if and only if the text
(trimmed where the provider's fields are trimmed: PayKickstart, Zaxaa,
Shopify) is `\d{1,6}(\.\d{1,5})?`, with the point required for JVZoo, and is
then that text; a refund's may carry a minus sign for PayKickstart and
ClickBank, and a zero or absent amount is the whole sale. Everything else is
refused as malformed. A ClickBank amount sent as a JSON number (4,018
numbers, every multiple of 0.000005 up to 0.02 among them) is read only when
five decimals hold all of it. Relied on by `Notification::__construct()` and
the `decimal(11,5)` column.
`tests/PaymentNotification/NotificationsReadStrictlyAndTotallyTest.php`. A
Shopify refund's amount is its transactions', read with the database, and is
not in this domain.

### LTV-09 The reading of an event is total: PROVED-EXHAUSTIVE

Every event word JVZoo (8), Zaxaa (5), ClickBank (19), PayKickstart (2) and
Shopify (2) documents reads as the kind the test's table states; eleven words
no provider documents (a case fold, a padded word, a neighbour's word) are
refused by JVZoo, Zaxaa and ClickBank and acknowledged as ignored by
PayKickstart and Shopify, whose contract that is; PayKickstart and Zaxaa trim
the word. Whatever is read as a sale has its transaction id and amount, and
as a reversal names its sale, so `Processor.php:137` and `:263` cannot be
reached from an adapter. The ClickBank table is held equal to the adapter's
own `TYPES`. Same file, `testEveryDocumentedEventIsReadAndGivesTheProcessorWhatItsKindNeeds`.

### LTV-10 Delivered twice, nothing changes: ALREADY-HELD

`testAReplayIsADuplicate…` in `JVZooIpnIntegrationTest`,
`PayKickstartIpnIntegrationTest`, `ClickBankInsIntegrationTest` and
`ZaxaaZpnIntegrationTest`; `ShopifyWebhookIntegrationTest::testOrderCreationAndPaymentCountTheOrderOnce`;
refunds by `testARefundReverses…Once` in each.

### LTV-11 A re-aimed Zaxaa payment is refused: ALREADY-HELD

`ZaxaaZpnIntegrationTest::testDigitsMovedBetweenTheReceiptAndTheAmountAreRefused`.
It holds only while the first sale is on file, which the code says.

### LTV-12 Dedupe keys name one notification: PROVED-EXHAUSTIVE

`HeldNotifications::dedupe()` on every list of three parts from twelve values
chosen from the characters the key is written with (`null`, `''`, `-`, `-;`,
`;`, `:`, `1`, `1:`, `1:-;`, `0:;`, `2:-;`, `1:1;1:1`): 1,728 lists, 1,728
keys. `Processor::bodyFingerprint()` on every body of two of five field names
with six values each (360 bodies): the same in either order, and different
for different bodies; a nested list keeps its order and its entries' fields
do not. `tests/PaymentNotification/HeldNotificationKeysNameOneNotificationTest.php`.
The argument for any length: each part is written as its byte length, a
colon, the part and a semicolon, and null as `-;`, so the string parses back
to one list.

## The ledger

### LTV-13 A subscription event's key names one (field, value): COUNTEREXAMPLE, ACCEPTED

`MysqlSubscriptionRepository::recordEvent()` keys a renewal or refund
`sub:<id>:<type>:key:<idempotency_key>` or `sub:<id>:<type>:<transaction_id>`
(`MysqlSubscriptionRepository.php`, "Scope the key"). The transaction id
`key:abc` and the idempotency key `abc` are one key; so are `keyh:<sha256>`
and `txnh:<sha256>` against a long key or id.

A renewal with `idempotency_key` `abc`, then one with `transaction_id`
`key:abc`: the second is refused (`This transaction_id already recorded event
1 on this subscription for a different request (transaction_id recorded none,
sent "key:abc")`), and the ledger holds one renewal for two payments.

Reach: `POST /ltv/subscriptions/{id}/events`, by the account's own billing
system. Cost: a renewal that is another payment is refused 422 and cannot be
recorded under its own transaction id. Nothing is dropped unseen, since
`RevenueReplay` compares the transaction id. It needs a transaction id that
starts `key:`, `keyh:` or `txnh:`.

Accepted: the 422 stays. Rewriting the transaction-id key (`…:txn:<id>`)
would make every renewal stored under the old key unfindable by its retry.
`LedgerRollupsHoldUnderEverySequenceIntegrationTest::testATransactionIdSpelledAsAScopedIdempotencyKeyIsRefusedNotRecorded`
pins it in both orders (the second is a 422 naming its own field, nothing is
recorded) and that another subscription, another event type or an id without
the prefix is its own key. `documentation/api/20-ltv.md` and the OpenAPI
description of `transaction_id` say it, with the way out (send such an id
under an idempotency key of one's own).

### LTV-14 The rollups are the ledger's sums: COUNTEREXAMPLE (two), fixed

Required: for every customer, `order_count`, `total_revenue` and
`refunded_amount` equal the sums over its `202_revenue_events`, after every
write and before any reconcile, and the reconcile then corrects nothing
(`MysqlCustomerRepository::applyEventToRollups()` and
`LtvMaintenance::reconcileCustomers()` /
`MysqlCustomerCrmRepository::reconcileCustomer()` are one rule).

First counterexample, executed: a customer with a purchase and a renewal,
then two adjustments through the ledger's writer with `external_ref`
`void:order-99` and `VOID:x` (what `POST /ltv/revenue` stores for
`{"event_type": "adjustment", "external_ref": "void:order-99"}`):
`order_count` 2 after the writes, 0 after the reconcile. The reconcile read any adjustment
whose `external_ref` starts `void:` (the collation folds case) as this
install's void of an order, and `external_ref` is the caller's. Cost: a wrong
order count, AOV and repeat rate, appearing a day after the write. Fixed: a
void is the event that also carries the reserved idempotency key
(`MysqlCustomerRepository::ORDER_COUNT_SQL`, the one place every reconcile
reads the count). Both directions are held:
`testACallersExternalRefIsNotAVoid` and
`testADeletedConversionsVoidStillTakesItsOrderOff`.

Second counterexample, found by the search: `one_time` 47.5, then `refund`
0.000015. The ledger stores -0.00002; the cache added -0.000015 as a double
and read 47.49999 against the ledger's 47.49998. Cost: 0.00001 until the
daily reconcile. Fixed: `adjustRollups()` adds each amount cast to the
ledger's `DECIMAL(16,5)`. `testAnAmountWithASixthDecimalIsAddedAsTheLedgerStoresIt`.

Now `TESTED`:
`tests/Ltv/LedgerRollupsHoldUnderEverySequenceIntegrationTest.php`,
`testTheNumbersHoldAfterEveryStepOfGeneratedSequences`, 40 sequences of up to
14 writes through `LtvController` (revenue of every type and sign,
subscriptions, renewals, refunds, cancels, merges, the sweep), the rules
asserted after every step; 400 sequences in one deeper run
(`P202_PROPERTY_RUNS=10`). The test asserts
that each kind of write was taken at least once.

### LTV-15 A merge keeps the account's numbers: TESTED

After every merge in those sequences: the merged row has zero rollups, no
event, subscription or alias names it, its pointer names a customer of the
account that is not itself merged, and the summary's revenue is still the
ledger's sum. `MysqlCustomerCrmRepository::merge()`. Same test.

### LTV-16 One MRR: TESTED

The sum of `mrr` over active subscriptions, the sum of the customers' cached
`mrr`, `GET /ltv/mrr` and `GET /ltv/summary` agree after every step, the
counts of active subscriptions too. Same test.

### LTV-17 Cohorts sum: PROVED-ARGUMENT

Claim: in `MysqlLtvRepository::cohorts()`, `m0 + … + m4 + m5_plus =
total_revenue` for every row, and over a window holding every customer the
rows' totals and customers sum to the summary's.

Premises. (1) Each joined row is one event of one customer, or one customer
with no event and a NULL amount, which no SUM counts. (2) An event's bucket is
`GREATEST(TIMESTAMPDIFF(MONTH, …), 0)`, a whole number that is not negative.
(3) The six conditions `= 0` … `= 4`, `>= 5` hold for exactly one such
number. (4) The rows are the customers that are not merged, grouped by one
month each, and every event is such a customer's (LTV-15). (5) The summary
sums the cached revenue of the same customers, which is the ledger's
(LTV-14). From 1 to 3 each amount is in one column; from 4 and 5 the rows
sum to the summary.

Each premise is executed by the sequence test, which dates events up to 400
days after the customer was first seen so that every column is reached, and
one before; planting `> 5` for `>= 5`, or dropping the merged filter, fails
it.

### LTV-18 A period ends after it starts: COUNTEREXAMPLE, fixed

`POST /ltv/subscriptions` refuses `current_period_end <=
current_period_start`; the renewal did not. Input: a renewal with
`occurred_at: now` and `current_period_end: now - 50000`. Stored: the period
starts now and ends 50,000 seconds earlier, and the next hourly sweep marks
the subscription that was just paid for `past_due`. Reach: `POST
/ltv/subscriptions/{id}/events`. Fixed: refused 422 naming
`current_period_end`; documented in `documentation/api/20-ltv.md` and the
OpenAPI description of `current_period_end`.
`testARenewalCannotEndItsPeriodBeforeItStarts` refuses an end before and one
equal to `occurred_at` (seen failing with `<` planted for `<=`), and the
sequence test asserts it of every row.

### LTV-19 A second sweep moves nothing: TESTED

In the sequences, every sweep is run twice and the second reports no
subscription moved. `LtvMaintenance::sweep()`.
`LtvMaintenanceIntegrationTest` and `SweepLapsesTrialsAndPausesIntegrationTest`
hold the states one sweep writes.

### LTV-20 A changed row is stamped: COUNTEREXAMPLE, fixed

Before each step the sequence test sets `updated_at` to 1 on every customer
and subscription row; after it, a row any other column of which changed must
not still read 1. Found: `merge()` moved the source's subscriptions to the
target (`customer_id`) and left their `updated_at`. Cost: `GET
/ltv/subscriptions` sorts by it, so a moved subscription did not sort as
changed. Fixed in `merge()`. For `202_customers` the static half is
`CustomerWritesStampUpdatedAtTest`.

The fix made that statement visible to `SubscriptionWritesAreAnnouncedTest`,
which could not see it while its table name was built at run time: a merge
moved subscriptions and queued only `customer.updated`, and the page's merge
(`tracking202/ajax/ltv_customer.php`) queued nothing. Fixed: `merge()` locks
the source's subscriptions, moves them, and queues `subscription.changed`
(action `upsert`, the surviving customer's id) for each in its own
transaction, as the sweep does, so both callers announce it.
`testAMergeAnnouncesEachSubscriptionItMoves` (seen failing before), and
`SubscriptionWritesAreAnnouncedTest` lists the merge as an announcing writer.

### LTV-21 One period, one MRR: COUNTEREXAMPLE, fixed

`normalizeMrr(10, 'day', 7)` was 43.48216 and `normalizeMrr(10, 'week', 1)`
43.48214; 1.00 a day was 30.43751 a month. The months per day and per week
were constants rounded to seven decimals. Cost: an MRR off in the fifth
significant digit. Fixed: whole days are counted, then divided by 30.4375.
`tests/Ltv/SubscriptionPeriodsAndMrrTest.php`: for 14 amounts and 6 counts,
n weeks equal 7n days and n years equal 12n months, a month's amount is its
own MRR, and MRR never falls as the amount rises (seen failing with the old
rounded constants planted). The rule is in `documentation/api/20-ltv.md`. A
stored subscription keeps its MRR until it is next written.

### LTV-22 The next boundary is later: PROVED-EXHAUSTIVE

`advancePeriod(from, interval, count) > from` for the four intervals, counts
1, 3 and 12, at every six hours from 2023-01-01 to 2027-01-01 (5,845
instants, with 2024-02-29 and every month end), with PHP's zone set to UTC,
America/New_York, Asia/Kolkata, Australia/Lord_Howe and Pacific/Apia; and no
later than the longest such span plus a day. So `upsert()`'s default period
cannot fail its own check. Same file. Outside that grid it is not proved.

### LTV-23 One canonical customer id: PROVED-EXHAUSTIVE

For 16 types and 21 values (336 pairs: case, padding, a trailing newline, a
NUL, a colon, a digest one character short or long, an unknown type),
`CustomerId::canonical()` is exactly the ledger's reading
(`normalizeAliasType()`, `trim()`, `canonicalizeAliasValue()`), null where the
ledger refuses. `tests/Ltv/CustomerIdsHaveOneCanonicalFormTest.php`. And for
4 types and 6 values with colons in them, the 24 canonical forms are distinct
and a signature verifies only for the form it was made for
(`SignaturesRefuseAnyChangeTest::testACustomerIdSignatureIsOfItsTypeAndValue`).

### LTV-24 An outbound webhook verifies for itself only: TESTED

`StandardWebhook::headers()` then `verify()`: true for the id, time and body
signed; false with a byte of the body, a character of the id or of the
signature, or the time changed, and with no signature; a secret's library
form yields the same key. 300 generated messages.
`SignaturesRefuseAnyChangeTest::testAnOutboundWebhookVerifiesAndAnyChangeDoesNot`.
The older `X-P202-Signature` is sent through 1.9.82.

### LTV-25 What is signed names one message: PROVED-ARGUMENT

The signed text is `id.timestamp.body`. Premises: `headers()` refuses an id
holding "." (executed, with an id holding a space, a newline, or nothing),
and the time is an integer's digits. So the first dot ends the id and the second the time, and the text
parses back to one triple. Executed besides on the 63 triples of three ids,
three times and seven bodies chosen to collide if a boundary could move.
`testWhatAnOutboundWebhookSignsNamesOneMessage`.

### LTV-26 One conversion, one event: ALREADY-HELD

`202_revenue_events` has `UNIQUE uniq_conv (conv_id)` and `UNIQUE
uniq_user_idempotency (user_id, idempotency_key)`, the key
`utf8mb4_bin`; `LtvDatabaseIntegrationTest::testReplayAndSubidReuseKeepLedgerConsistent`,
`testIdempotencyKeysThatDifferOnlyInCaseAreTwoEvents`, `UniqueKeyCollationTest`.

### LTV-27 One alias, one customer: ALREADY-HELD

`UNIQUE uniq_user_alias (user_id, alias_type, alias_hash)`, where the hash is
the SHA-256 of the canonical value's bytes, so the collation cannot fold two
values together; `LtvDatabaseIntegrationTest::testAliasTypesNormalizeOnEveryResolutionPath`.

## Decisions taken

1. LTV-03: fixed (every field required, "|" refused).
2. LTV-04: a value holding the separator is refused; the rest accepted.
   LTV-05: accepted. The operator documentation says to use https for both.
   LTV-13: accepted, the 422 documented and pinned.
3. LTV-20: a merge announces `subscription.changed` for each subscription it
   moves.
