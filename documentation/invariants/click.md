# Invariants: the click path and identity

Rules the click path relies on that no one place states, each decided.
The verdict words are exact:

- `PROVED-EXHAUSTIVE`: the real code was run on every member of the stated finite domain.
- `PROVED-MODEL`: proved by a solver or a state explorer for the stated model and bound.
- `PROVED-ARGUMENT`: a written proof whose premises are each executed or held by a named test.
- `TESTED`: generated cases with no counterexample. Not a proof.
- `COUNTEREXAMPLE`: an input run against the real code that breaks the rule.
- `ALREADY-HELD`: an existing test or constraint enforces it.
- `UNDECIDED`: not decided, with what blocks.

Twenty-eight rules: 10 PROVED-EXHAUSTIVE, 2 PROVED-MODEL, 1 PROVED-ARGUMENT,
5 TESTED, 4 COUNTEREXAMPLE (CLICK-11 and CLICK-20 fixed, CLICK-04 and
CLICK-22 not), 5 ALREADY-HELD, 1 UNDECIDED.

Run one test file at a time:
`php phpunit-9.phar --bootstrap vendor/autoload.php <file>`; the
`*IntegrationTest.php` files need `--group integration` and a scratch
database (`P202_TEST_DB_*`). The scripts under `tests/proofs/click/` are not
run by CI; each says in its header how to run it.

## Ids

| Id | Invariant | Relied on at | Verdict | Evidence |
|---|---|---|---|---|
| CLICK-01 | For every text `s`, `ClickId::parse(s)` is an integer `n` exactly when `s` is `n` written in decimal with no sign, space or leading zero and `1 <= n <= 2^63-1`; then `(string) n === s`. Otherwise it is null. So no two texts name one click. | `202-config/Click/ClickId.php:38`; every cookie, subid and `pci` reader | PROVED-EXHAUSTIVE for all 11,111 texts of up to 4 characters over `0 1 9 . e space - + newline x`; TESTED (500 ids of 1 to 19 digits) beyond that; the boundary `2^63-1` / `2^63` is executed. | `tests/Click/ClickIdIsExactlyOneClickTest.php` (`testEveryShortTextIsItsOwnClickOrNone`, `testTheLargestIdIsReadAndTheNextIsNoClick`, `testEveryIdReadsBackFromItsDecimal`) |
| CLICK-02 | `PurLinkSubid::parse("a-b-mac")` and `legacy("a-b")` answer `(a, b)` exactly when `a` and `b` are each one id by CLICK-01, and null otherwise. | `202-config/Click/PurLinkSubid.php:47`, `:77`; `ClickRef::parse()` | PROVED-EXHAUSTIVE for all 12,321 pairs of texts of up to 2 characters over the same alphabet. | `ClickIdIsExactlyOneClickTest::testASignedSubidNamesTheIdsItSpells` |
| CLICK-15 | A click's public id (`pci`) is a digit 1-9, the click id in decimal, a digit 1-9. Its middle digits are the click id, so two different clicks never share a public id, and it reads back as one id (CLICK-01) for every click id below 10^17. | `tracking202/redirect/pci.php:16`, `off.php:254`; written at `dl.php:393`, `rtr.php:516`, `record_simple.php:348`, `record_adv.php:356` | PROVED-ARGUMENT. Premise 1: every statement that makes a new public id has that form (held by `testEveryClickScriptBuildsThePublicIdAsDigitIdDigit`, which lists every assignment in the click scripts). Premise 2: removing the first and last character of `d1 . id . d2` gives `id` (executed for 3,009 ids times 81 digit pairs, 243,729 public ids, including the edge boundary 10,000,000,000). Two clicks with one public id would then have one id. | `tests/Click/PublicClickIdNamesOneClickTest.php` |
| CLICK-25 | The install's own counter never hands out an id at or above `ClickId::EDGE_FIRST`, and the boundary is tested in one function. | `MysqlClickRepository::allocateClickId()` | ALREADY-HELD | `EdgeClickIdTest`, `ClickIdBoundaryIsOneFunctionTest`, `ClickCounterWrittenOnlyByAllocatorTest` |

## Tokens and links

| Id | Invariant | Relied on at | Verdict | Evidence |
|---|---|---|---|---|
| CLICK-03 | For every byte string `v`, `TrafficSourcePixels::encode(v)` holds only `A-Z a-z 0-9 - . _ ~ % @` (so no `[`, `]`, `&`, `=`, `#`) and `rawurldecode(encode(v)) === v`. | `202-config/Conversion/TrafficSourcePixels.php` (`encode()`) | PROVED-EXHAUSTIVE for all 65,792 strings of one or two bytes. `rawurlencode()` encodes each byte on its own, so longer strings follow by concatenation; that premise is PHP's, not executed beyond two bytes. | `tests/Conversion/TokenValuesAreNeverTemplateTest.php::testEveryByteIsEncodedToUrlSafeTextThatDecodesBack` |
| CLICK-04 | `replaceTokens(template, tokens)` is the template with each placeholder replaced once: what a token was replaced with is never read again as template, so a visitor's value never chooses which token is filled. | `TrafficSourcePixels::replaceTokens()` (one pass per token name, in a fixed order); `replaceTrackerPlaceholders()` in `202-config/connect2.php:860` (two calls of it) | COUNTEREXAMPLE, not fixed. Input: template `http://o/?s=[[sub[[c1]]]]`, tokens `subid=777`, `c1=id`, fill blanks. Observed: `http://o/?s=777` (the visitor's `c1` completed `[[subid]]`, which a later pass filled). Required: `http://o/?s=[[subid]]`. Also `[[[[c1]]subid]]` with no `c1`. Reachable only when the operator's own URL nests a placeholder inside other brackets; a URL a visitor writes (a PurLink's `p202_to`) is refused for exactly this shape by `PurLinkDestination::choose()`, and `PurLinkDeepLinkTokensTest` records the replacer's behaviour. Cost: a wrong value in an offer URL of such a template. What does hold, TESTED (3,000 generated templates against a regex-free one-index reference): in a template with no bracket outside its placeholders the result is the one-pass result, because a value holds no bracket (CLICK-03). See "Decisions". | reproduction below; `TokenValuesAreNeverTemplateTest::testATemplateWithNoStrayBracketIsFilledAsOnePassFillsIt`, `::testAValueThatSpellsAPlaceholderIsNotFilled` |
| CLICK-05 | With blanks filled, every spelling `replaceTokens()` knows is replaced: nothing it would find is left. | same | PROVED-EXHAUSTIVE over every token spelling (`tokenSpellings()`). | `TokenValuesAreNeverTemplateTest::testEveryPlaceholderIsFilledWhenBlanksAre` |
| CLICK-17 | `TrackingLinkVariables::problem(v)` is null exactly when `v` holds no `&`, `#`, `?`, whitespace or control character and is at most 255 bytes. For values it accepts, `query()` carries each built-in token at most once, `t202kw` exactly once, no parameter the inputs did not name, and PHP's own parser reads each given value back under its token. | `202-config/Click/TrackingLinkVariables.php:42`, `:72` | `problem()`: PROVED-EXHAUSTIVE over all 256 bytes in one position. `query()`: TESTED, 1,500 generated cases. | `tests/Click/LinkQueryPiecesTest.php` (first two tests) |
| CLICK-18 | `PassOnClickIds::withoutCarried(passOn, url)` keeps every piece of `passOn` byte for byte and in order, except the pieces naming an ad click id that `url`'s query carries with a value; cut again it is unchanged. `carriedBy()` reads names and values as PHP's query parser does. | `202-config/Click/PassOnClickIds.php:38`, `:67` | TESTED, 2,000 generated cases against a reference built on `parse_url()` and `urldecode()`. | `LinkQueryPiecesTest::testWhatIsPassedOnIsTheLinksPiecesLessTheIdsTheDestinationCarries`; see also `OfferUrlCarriesEachClickIdOnceTest` |
| CLICK-14 | For a bid written `i.fffff`: `DynamicBid::fromRequest()` answers the same number with five decimals when it is at most 99.99, and null above it; a leading `$` and trailing zeros change nothing; nothing but a plain decimal is a bid. | `202-config/Click/DynamicBid.php:35` | PROVED-EXHAUSTIVE over every thousandth from 0 to 101 and every hundred-thousandth from 99.98 to 100.001 (103,102 values, three spellings each), against an integer reference. | `tests/Click/DynamicBidIsTheNumberSentTest.php` |
| CLICK-16 | `PurLinkProof::verify(issue(purpose, click, page, user, now, lifetime))` answers exactly those fields for that purpose and key until `now + lifetime`, and null at it; a proof with any one field replaced by another valid value, or a number respelled, verifies as nothing for every purpose. A SubID issued from an exit proof checks only against its own click, page, account and offer. | `202-config/Click/PurLinkProof.php:37`, `:65`; `PurLinkSubid::issue()`, `check()` | TESTED, 400 generated proofs (each with a forged variant per field). | `tests/Click/PurLinkProofRoundTripTest.php`; fixed cases in `PurLinkProofTest`, `PurLinkSubidTest` |

## Keys and hashes

| Id | Invariant | Relied on at | Verdict | Evidence |
|---|---|---|---|---|
| CLICK-06 | Two lookups that name different rows are never cached under one key, within a lookup table or across tables, whatever their values hold. | `202-config/Repository/Cached/*.php`, `Cache/CachedIds.php:31` | PROVED-EXHAUSTIVE for 2,980 lookups: every cached lookup, over every value of up to 3 characters from `\| 1 a -` and the ids 0, 1, 11, 2. PROVED-ARGUMENT in general: the table prefixes are prefix-free (no prefix begins another), and each key has at most one free-text field, which is either last, or followed by `\|` and a field that cannot hold `\|` (an integer or an enum), or preceded only by fields that cannot hold `\|` (`customVarName()`, `utmType()`, an integer). The premises are the key expressions, which the exhaustive run reads through the real classes. | `tests/Repository/CacheKeySubjectsAreInjectiveTest.php`; fixed cases in `CachedKeyCollisionTest` |
| CLICK-23 | Every click-path cache key carries the install's hash and the code version. | `LookupRepositoryFactory::cacheNamespace()` | ALREADY-HELD | `tests/Config/CacheKeyNamespaceTest.php` |
| CLICK-07 | `PostbackReceiver::dedupeHash()` differs for every two postbacks that differ in protocol, network id, postback id, sequence, win flag or body. | `api/v3/Apps/Apple/PostbackReceiver.php:256` | PROVED-EXHAUSTIVE for 277,830 postbacks: every field over texts of up to 2 characters from `: \| 1 -`, sequence in null, 0, 1, -1, 11, win in null, true, false, two bodies. In general the serialization reads back uniquely: three length-prefixed fields from the left, then a 40-character hash, a one-character flag and a sequence holding no `\|` from the right; beyond the bound that is an argument, and SHA-1 collisions are outside it. | `tests/Apps/Apple/DedupeHashIsInjectiveTest.php` |
| CLICK-13 | For every text `v` and width `m`: `StoredText::chars(v, m)` and `bytes(v, m)` are prefixes of `v`, are their own cut, `bytes` is at most `m` bytes, and for UTF-8 `v` they are `mb_substr(v, 0, m)` and `mb_strcut(v, 0, m)`: never a split character. | `202-config/Repository/StoredText.php:36`, `:59`; every `stored*()` of the lookup repositories | PROVED-EXHAUSTIVE for all 265,720 cases: texts of up to 5 pieces from a one-, two-, three- and four-byte character, three broken halves, a lone continuation byte and `0xFF`, at widths 1 to 4. | `tests/Repository/StoredTextCutsTest.php::testEveryCutIsAPrefixThatFitsAndIsItsOwnCut`; column widths in `StoredCutsMatchTheirColumnsTest` |
| CLICK-20 | For every URL `u`, `findOrCreateClickSiteUrl(u)` called twice answers one id, whose row holds `storedSiteUrl(u)`, which is UTF-8 and is its own stored form. | `202-config/Repository/Mysql/MysqlLocationRepository.php` (`storedSiteUrl()`, `storedDomainHost()`); callers `dl.php:480-507`, `rtr.php:527-605`, `record_simple.php:276-419`, `record_adv.php:284-381`, `off.php`, `offrtr.php` | COUNTEREXAMPLE, fixed. Input: `http://ref.test/p?q=\xFF` (or `caf\xE9`, what `url=caf%E9` in a referer decodes to) on a utf8mb4 connection (the default on MariaDB 10.11 and MySQL 8). Observed before the fix: under the default `sql_mode` the two calls answered ids 18 and 19, a new `202_site_urls` row on every click (and a new `202_site_domains` row when the byte is in the host); under `P202_SQL_STRICT` a `QueryException` "Incorrect string value", which fails the click's write. Reachable by any visitor through the `Referer` header, a referer's `url=` and `t202ref`. Cost: one lost click per request under strict mode; unbounded rows and a referer split over many ids otherwise. Fixed by storing such a byte as `?`, as `ClickRequest::text()` does for values. After the fix: PROVED-EXHAUSTIVE for the stored form (2,460 URLs) and TESTED on the server (8 fixed and 60 generated URLs under each `sql_mode`). | `tests/Repository/SiteUrlLookupFindsItsRowIntegrationTest.php`, `StoredTextCutsTest::testAStoredUrlIsUtf8AndStoredAgainIsItself` |
| CLICK-24 | A `202_ips` row of an IPv4 address is never read as an IPv6 address's row: an IPv4 text always holds a dot, and an IPv6 row's `ip_address` is a decimal id. | `MysqlLocationRepository::findOrCreateIp()` | ALREADY-HELD | `MysqlLookupRepositoriesIntegrationTest::testAnIpv4RowIsNeverAnIpv6Address`, `tests/Report/Ipv6RowJoinIsGuardedTest.php` |

## The click filter

| Id | Invariant | Relied on at | Verdict | Evidence |
|---|---|---|---|---|
| CLICK-08 | For every family, prefix `p` and start, a block's last address is its start with every bit after the first `p` set. | `202-config/Click/Filter/AddressRange.php` (`masked()`), stored as `range_end` | PROVED-EXHAUSTIVE over all 562,176 (family, prefix, byte position, byte value) with the other bytes zero. Premise: `masked()` computes each output byte from the same-position input byte, the prefix and the position only (its loop body reads nothing else), so this is its whole behaviour. | `tests/Click/Filter/AddressRangeBoundsTest.php::testEveryByteOfABlocksLastAddressIsTheStartWithItsHostBitsSet` |
| CLICK-09 | `AddressRange::parse(block)` starts at the block and ends at its last address, prints back to itself, is read back from storage as itself, and `contains(x)` holds exactly when `x` is of the same family and shares the block's first `p` bits. A block not written at its start is refused naming the block. `packedForMatch()` reads an IPv4-mapped address as its IPv4. | `AddressRange.php:33`, `:86`, `:100`, `:118` | TESTED, 2,000 generated blocks and probes (half the probes one bit from the block's own address) and 300 mapped addresses. | `AddressRangeBoundsTest::testABlockHoldsExactlyTheAddressesThatShareItsPrefix`, `::testAMappedAddressIsMatchedAsItsIpv4` |
| CLICK-10 | For every IPv4 address, `CrawlerRanges::contains()` is "the address is in one of thirteen intervals", the intervals are disjoint, and the range written as negative numbers holds no address (it is the second range as a signed 32-bit number). | `202-config/Click/Filter/CrawlerRanges.php` | PROVED-MODEL: z3 proves the hand-transcribed comparisons equal to the interval list for every integer in `[0, 2^32)`, the 78 pairs disjoint, and the negative range empty. Tied to the code: the real function is asked at every interval's first, last, neighbours and middle (97 addresses, each as IPv4 and as IPv4-mapped). Not run by CI. | `tests/proofs/click/crawler_ranges.py` (`python3 tests/proofs/click/crawler_ranges.py`); `tests/Click/Filter/CrawlerRangesInvariantTest.php` |
| CLICK-11 | The crawler check answers the same for an address however it is written: the click path (`FILTER::verdict()`) and the address test (`ClickFilterTester`) cannot differ on it. | `202-config/connect2.php:574`, `Click/Filter/ClickFilterTester.php:51` | COUNTEREXAMPLE, fixed. Input: `REMOTE_ADDR = ::ffff:66.249.64.1` (an IPv4 visitor on a dual-stack listener). Observed before the fix: `CrawlerRanges::contains('::ffff:66.249.64.1')` false (the click counted) and `contains('66.249.64.1')`, what the address test asks, true. Reachable on a server that reports IPv4 peers as IPv4-mapped. Cost: crawler clicks counted as visitors. Fixed in `CrawlerRanges::contains()`. | `CrawlerRangesInvariantTest::testEveryBoundaryIsFilteredExactlyWhenAnIntervalHoldsIt`; through `FILTER::verdict()` and the address test on a server: `ClickFilterIntegrationTest::testACrawlerArrivingAsAnIpv4MappedAddressIsFilteredAsTheAddressTestSays` |
| CLICK-22 | The address test answers what the click path would for the same visitor, for the sign-in and repeat-visit checks too. | `ClickFilterTester::test()` against `FILTER::verdict()` | COUNTEREXAMPLE, not fixed. Input: a user whose last sign-in was stored from `::ffff:198.51.100.9`, and a click from the same address. Observed: `SignedInFromAddress::any($conn, '::ffff:198.51.100.9')` true (the click is filtered); `ClickFilterTester::test()` of the same address reports `ip = 198.51.100.9`, `sign_in_address.matches = false`, `filtered = false`. The click path compares the row stored for the address as it arrived; the test compares the IPv4 form, which has another `202_ips` row or none. Cost: a wrong answer from the test page and `/click-filter/test` on such a server; no click is recorded wrongly. See "Decisions". | reproduction below |
| CLICK-12 | `ClickFilterDecision::decide()` is the first rule that applies of: an always-count entry, an always-filter entry, a sign-in address, a crawler range, a repeat visit; a check is asked only when switched on and nothing before it decided; the repeat check is given the account's window. | `202-config/Click/Filter/ClickFilterDecision.php:32` | PROVED-EXHAUSTIVE over all 768 combinations of the three switches, four windows, three kinds of entry and the three checks' answers, including which checks were asked. | `tests/Click/Filter/ClickFilterDecisionTruthTableTest.php` |
| CLICK-19 | `MysqlClickFilterStore::match()` picks, of the account's entries whose block holds the address (by CLICK-09), an always-count one first, then the narrowest, then the oldest; never another account's entry or the other family's. A stored block is read back as the block it was. | `202-config/Click/Filter/MysqlClickFilterStore.php` (`match()`, `entryOf()`) | TESTED on MariaDB 10.11: 40 generated lists from 20 nested, touching and overlapping blocks, 35 probe addresses each (1,400 picks), against `AddressRange::contains()` and a PHP sort. | `tests/Click/Filter/ClickFilterMatchIntegrationTest.php` |
| CLICK-28 | Under privacy a masked address answers "this visitor's last click" only when one click in the window matches it. | `202-config/Click/LastClickFromAddress.php` | ALREADY-HELD | `LastClickFromAddressIntegrationTest::testAMaskedAddressAnswersOnlyWhenOneClickMatches` |

## Visits

| Id | Invariant | Relied on at | Verdict | Evidence |
|---|---|---|---|---|
| CLICK-21 | Once a click has a `202_click_latest_visits` record, the record is the greatest `click_time` of its rows; the rows `LatestVisit::isLatest()` keeps are exactly the rows at that time, never none; and that is one row unless two rows written before 1.9.79 share the click's latest second. `LatestVisit::of()` reads that row and `FirstVisit::of()` the earliest. | `202-config/Click/LatestVisit.php` (`isLatest()`, `refresh()`, `of()`); `MysqlClickRepository::writeVisitRows()`, `recordLatestVisit()`, `repairVisits()` | PROVED-MODEL: an explicit-state explorer walks every sequence of up to 7 operations (first click, re-click with the same-second rewrite, a pre-1.9.79 re-click, repair, deletion) over three seconds in any order, 221 states. The 65 states with two latest rows each have a pre-1.9.79 row in the latest second, the limit the class documents. Tied to the code for click, re-click and repair: 60 generated sequences of up to 10 operations run against the real SQL of `refresh()`, `isLatest()` and `of()`; the writer in that test is a copy of `writeVisitRows()`'s rule, not `recordReClick()` itself. Not run by CI (the script); the test is `@group integration`. | `tests/proofs/click/latest_visit_model.py`; `tests/Click/LatestVisitIsOneRowIntegrationTest.php` |
| CLICK-26 | Automatic deletion removes a click whole or not at all: every table that holds its rows, and only clicks with no visit at or after the cutoff. | `202-config/Click/ClickRetention.php` (`EXPIRED`, `deleteClicks()`) | ALREADY-HELD | `ClickRetentionCoversEveryClickTableTest`, `ClickRetentionIntegrationTest::testAutomaticDeletionDeletesExactlyTheExpiredClicksFromEveryTable` |
| CLICK-27 | A re-click that lands between a retention batch's selection and its delete is not deleted with the click. | `ClickRetention::deleteOlderThan()`: `expiredClicks()` reads, then `deleteClicks()` deletes by click id in a later transaction, without the click's lock and without asking the cutoff again | UNDECIDED. By reading, the delete removes a visit written after the selection, since it names the click and not the time. It was not executed: the class gives no seam between the two statements, and widening the window needs a scratch-only change to production code. To decide it, run `deleteClicks()` for a click and insert a row at the current time for the same click between the two calls. | none |

## Counterexample not fixed: reproduction for CLICK-04

```php
<?php
require 'vendor/autoload.php';
use Prosper202\Conversion\TrafficSourcePixels;
var_dump(TrafficSourcePixels::replaceTokens('http://o/?s=[[sub[[c1]]]]', ['subid' => '777', 'c1' => 'id'], 1));
var_dump(TrafficSourcePixels::replaceTokens('http://o/?s=[[[[c1]]subid]]', ['subid' => '777'], 1));
```

Output:

```
string(15) "http://o/?s=777"
string(15) "http://o/?s=777"
```

## Counterexample not fixed: reproduction for CLICK-22

Run from the repository root against a scratch database with the schema installed:

```php
<?php
require 'vendor/autoload.php';
use Prosper202\Click\Filter\{AddressRange, ClickFilterTester};
use Prosper202\Click\SignedInFromAddress;
use Prosper202\Database\Connection;
use Prosper202\Repository\Mysql\MysqlLocationRepository;
function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }
mysqli_report(MYSQLI_REPORT_STRICT);
$db = new mysqli('127.0.0.1', 'p202t', 'p202t', 'p202_inv_click_probe_test', 3306);
$conn = new Connection($db);
$arrived = '::ffff:198.51.100.9';                      // REMOTE_ADDR on a dual-stack listener
$ipId = (new MysqlLocationRepository($conn))->findOrCreateIp($arrived);   // what the sign-in stores
$db->query("INSERT INTO 202_users SET user_id = 990731, user_name = 'inv731', user_email = 'i731@example.com',"
    . " user_dash_email = '', user_pass = 'x', user_timezone = 'UTC', user_time_register = 0, install_hash = '',"
    . " user_hash = '', user_last_login_ip_id = $ipId");
var_dump(SignedInFromAddress::any($conn, $arrived));   // the click path's question
$test = (new ClickFilterTester($conn))->test(990731, AddressRange::packedForMatch($arrived));
var_dump($test['ip'], $test['checks']['sign_in_address']['matches'], $test['filtered']);
$db->query('DELETE FROM 202_users WHERE user_id = 990731');
```

Output:

```
bool(true)
string(12) "198.51.100.9"
bool(false)
bool(false)
```

## Decisions for the owner

0. CLICK-04: whether the token replacer should fill a URL in one pass. It is
   a change to what a nested template is filled with, `PurLinkDeepLinkTokensTest`
   states the present behaviour row by row, and `replaceTrackerPlaceholders()`
   calls the replacer twice (the tokens that need no click row, then the
   rest), so both would change together.
1. CLICK-22: an IPv4 visitor reported as `::ffff:a.b.c.d` is stored and
   compared as an IPv6 address everywhere but the filter list and, since
   CLICK-11's fix, the crawler ranges. Reading such an address as IPv4 once,
   in `Prosper202\Http\VisitorIp`, would make every check and the address
   test agree, and would change which `202_ips` row those visitors are
   stored under from then on. The other choice is to make the address test
   ask the form the click path stores.
2. CLICK-11's fix filters clicks that were counted before (crawlers reaching
   a dual-stack listener). `CrawlerRangesTest` pinned the old answer as
   "IPv6, as before"; it now asks that of a real IPv6 address.
3. CLICK-20's fix stores a byte that is not UTF-8 in a referer or destination
   as `?`. On an install whose connection character set is latin1 such bytes
   were stored as they came and found again, so there the fix replaces a
   Latin-1 character in a stored referer with `?`. Nothing in the code sets
   the connection's character set.
4. CLICK-27: whether the retention delete should take the click's lock, or
   ask the cutoff again in the delete.

## Not covered

- The public ids of trackers, campaigns, landing pages and rotators (the
  same digit-id-digit form in INT columns, written by the setup pages).
- The device names a user agent parses to: the parser is not installed in
  this environment, so whether such a name can hold a byte that is not UTF-8
  (CLICK-20's shape for `202_browsers`, `202_platforms`, `202_device_models`)
  was not run.
- `ClickId::parse()`'s pattern and its print-back comparison refuse the same
  texts (a text the pattern passes and the comparison refuses is a number
  past `2^63-1`); a planted removal of the pattern's leading-zero rule alone
  is caught by no test because the comparison still refuses it.
