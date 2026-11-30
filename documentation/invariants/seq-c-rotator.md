# Invariants: a redirector rule's status under sequences and two writers

Scope: `Prosper202\Rotator\RuleStatus` (202_rotator_rules.status: 1, 0 or
NULL; the column takes any int), its writers in
`Api\V3\Controllers\RotatorsController` (`createRule`, `updateRule`,
`setRules`, `deleteRule`), `Api\V3\Support\SyncEngine`'s rule sync, and the
redirects' read, `RuleOrder::activeRules()` (`rtr.php:71`,
`offrtr.php:94`). Every move between the three states is legal except into
NULL, so what there is to hold is what a write that names no status leaves,
and that the redirects follow what is stored. The tests that hold the enum
and its one owner on their own are `RuleStatusTest`,
`RuleStatusHasOneOwnerTest`, `RedirectorRuleStatusIntegrationTest` (the
page and the served redirect) and `SyncRotatorRulesIntegrationTest`.
Verdict words: PROVED-EXHAUSTIVE, PROVED-MODEL, PROVED-ARGUMENT, TESTED,
COUNTEREXAMPLE, ALREADY-HELD, UNDECIDED.

No counterexample was found in this scope.

How to run what is cited (`@group integration`, a scratch database named by
`P202_TEST_DB_HOST`, `_PORT`, `_USER`, `_PASS`, `_NAME`):

```
php phpunit-9.phar --no-logging --no-coverage --group integration --bootstrap vendor/autoload.php \
    tests/Rotator/RuleStatusSequencesIntegrationTest.php
```

`P202_SHOW_SCHEDULES=1` prints, per exploration, how many schedules ran.
`P202_PROPERTY_SEED` replays a failing sequence.

## How the evidence is made

- **Sequences** (`Property::forAllSequences`): two installs as two accounts
  on one database, each with a redirector of the same public id, the
  source's with a rule stored 1, one stored 0 and one stored NULL. Generated
  operations on either side: create a rule, update one, replace the set
  (rules kept by id, some dropped, one added), delete one, each with
  `status` absent or one of the values a request can carry; a rule's stored
  status set by hand to NULL, 2 or -1; a sync either way through the real
  `SyncEngine` and controllers (only the HTTP exchange is replaced,
  `RotatorControllerRemoteApiClient`). One write in five has a statement
  refused or its connection ended at a drawn statement. TESTED.
- **Two writers** (`Tests\Support\StatementSchedules`): each a real request
  in a Fiber on its own connection, stopped before each statement that
  writes or locks a redirector or a rule and before COMMIT; every order of
  the two requests' steps is run. A statement that meets the other's lock
  is rolled back by the server and sent again when the other has let its
  locks go. PROVED-MODEL for the stated requests; the model is the code.
  Not shown: an order inside one statement, three writers, the HTTP layer.
- **Exhaustion** (`Property::exhaust`).

The redirect in these tests is `RuleOrder::activeRules()`, the statement
the two redirect scripts run; the HTTP redirect itself is
`RedirectorRuleStatusIntegrationTest`'s. The Setup page's save (which posts
every rule's switch, so writes 0 where NULL was) and the Go CLI's `diff`
are not driven here; `RedirectorRuleStatusIntegrationTest` and
`go-cli/cmd/diff_rule_status_test.go` hold them.

Run on MariaDB 10.11 and on MySQL 8.0.46, with the same schedules on both.
MySQL waits a second for a lock where MariaDB answers at once, so there a
statement is not sent where the actors, standing at the same statements,
were already seen to wait. That shortcut could be wrong where a statement's
locks depend on the order the actors came by; on MariaDB the statement is
sent all the same and a wait foreseen wrongly fails the run. None was.

## The rules

### SEQC-R01 A write leaves a rule the status it names, or the one stored, or is refused whole
For every stored status in {NULL, 0, 1, 2, -1}, every one of 16 values of
`status` in the body (absent, null, `''`, 0, 1, `'0'`, `'1'`, 2, -1,
`'active'`, true, false, 1.0, `' 1'`, `'01'`, a list) and each of
`updateRule` with and without a name and `setRules` keeping the rule:
- 0, 1, `'0'`, `'1'` store that status;
- absent, null and `''` leave the stored status when it is NULL, 0 or 1
  (NULL stays NULL), and are refused when it is any other int;
- every other value is refused;
- a refused write changes no rule, and no other rule of the redirector
  changes in any case (the NULL one among them keeps NULL).
For a new rule (`createRule`, and a rule added by `setRules`): absent, null
and `''` store 1, a named status stores it, the rest are refused.
Verdict: PROVED-EXHAUSTIVE (272 cases: 5 x 16 x 3 kept, 16 x 2 new).
Evidence: `RuleStatusSequencesIntegrationTest::testEveryStoredStatusAgainstEveryStatusARequestCanSend`.

### SEQC-R02 No write makes a status NULL, and a change is a listed move
After every API write and every sync, a rule whose status changed holds 0
or 1, and where it had a state before, the change is one
`RuleStatus::next()` lists. A value that is no status (2, -1) appears only
where the test put it.
Verdict: TESTED (100 sequences of up to 12 operations); PROVED-EXHAUSTIVE
per single write by SEQC-R01.
Evidence: `::testEveryRuleHoldsAfterEveryOperationOfASequence`.

### SEQC-R03 The redirects try exactly the rules stored 1, in their order
After every operation, on both installs, `RuleOrder::activeRules()` answers
the ids of the rules whose stored status is 1, in position order: NULL, 0,
2 and -1 are passed by.
Verdict: TESTED (the sequences, asserted after each operation);
PROVED-EXHAUSTIVE for each stored value after each single write (the 272
cases).

### SEQC-R04 The API answers the stored status
`GET /rotators/{id}/rules` (and the answer of every write) carries each
rule's `status` as stored: null, or the int.
Verdict: TESTED (the sequences) and PROVED-EXHAUSTIVE (the 272 cases).

### SEQC-R05 A write that was refused or failed wrote nothing
For an update, a create, a set and a delete, with a statement refused or
the connection ended before each of their first 28 statements (a set sends
26): the write returned and stored everything, or threw and the rules are
as they were.
Verdict: PROVED-EXHAUSTIVE (224 cases).
Evidence: `::testAWriteThatFailsAtAnyOfItsStatementsIsAllOrNothing`.

### SEQC-R06 A sync leaves its source as it was and its target trying what the source tries
After a sync from either install to the other: nothing failed; the source's
rules are unchanged, NULL statuses included; the target has the source's
rules in their order and its redirects try the rules the source's try; a
rule the sync wrote holds 0 or 1 and one it had no reason to write keeps
what it had; a second sync writes nothing. So a rule with no status is
never switched on by a sync in either direction, and a round trip (there,
then back) leaves the first install's stored statuses as they were unless
something else differed, in which case NULL may come back as 0: the same
answer to the redirects.
Verdict: TESTED (the sequences; three operations in fourteen are syncs).
Evidence: `::testEveryRuleHoldsAfterEveryOperationOfASequence`
(`syncAndAssert`).

### SEQC-R07 Two writers of one rule leave what one after the other would
Five pairs of requests on one rule, under every order of their steps:
switched on and renamed with no status (from NULL: ends 1; 36 schedules);
switched on and switched off (from NULL: ends 0 or 1; 36); switched off and
kept by a set that names no status (from 1: ends 0; 43); renamed and kept
by a set that names no status (from NULL: ends NULL; 43); switched on by a
set and renamed (from 0: ends 1; 43). Both requests are answered in every
schedule, what is committed never goes from a status to NULL, and the
redirects' read agrees with the rows at every step. `updateRule` and
`setRules` lock the redirector, and `updateRule` the rule, before their
first read (`RotatorsController::lockRotator`, `lockRule`).
Verdict: PROVED-MODEL (201 schedules in all).
Evidence: `::testTwoWritersOfOneRuleLeaveWhatOneOrderOfThemWould`.

### SEQC-X01 StatementSchedules runs every order and finds a race it is given
Verdict: ALREADY-HELD by `Tests\Support\StatementSchedulesTest` (added with
these tests).

## Checked by planting

Each was planted in the code (file backed up, restored and compared after)
and the named test failed: a kept rule sent no status made active; `''`
read as active; the redirects trying every rule not stored 0; a sync making
a rule with no status active; a sync comparing statuses as stored (the
second sync then writes); a stored value that is no status written back as
inactive; `updateRule` reading its rule without locking; `Unset` stored as
0; a new rule sent no status made inactive; a set committing its rule rows
before its entries.
