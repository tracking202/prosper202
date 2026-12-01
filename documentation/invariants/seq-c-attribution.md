# Invariants: attribution models, attribution exports and ad connections under sequences and two actors

Scope: `ModelStatus` with its owner `ModelRepository` (and the API's
`AttributionController`, which holds the transactions), `ExportStatus` with
`ExportStore`, `AdConnectionStatus` with `AdConnectionStore`, and
`DefaultModelNotComputed`. The tests that hold each table and each writer
on its own are `StatusLifecyclesTest`, `ModelStatusIntegrationTest`,
`ExportStatusIntegrationTest`, `AdConnectionStatusIntegrationTest` and
`StatusColumnsAreWrittenOnlyByTheirOwnersTest`; this catalogue is about
sequences of operations and two actors at once. Verdict words:
PROVED-EXHAUSTIVE, PROVED-MODEL, PROVED-ARGUMENT, TESTED, COUNTEREXAMPLE,
ALREADY-HELD, UNDECIDED.

How to run what is cited (`@group integration`, a scratch database named by
`P202_TEST_DB_HOST`, `_PORT`, `_USER`, `_PASS`, `_NAME`; one file a run):

```
php phpunit-9.phar --no-logging --no-coverage --group integration --bootstrap vendor/autoload.php \
    tests/Attribution/ModelStatusSequencesIntegrationTest.php
```

`P202_SHOW_SCHEDULES=1` prints, per exploration, how many schedules ran.
`P202_PROPERTY_SEED` replays a failing sequence.

Every counterexample found is fixed; the tests that reproduced them now
hold the invariants in `StatusInterleavingsIntegrationTest` and the
one-actor tests named in each row.

## How the three kinds of evidence are made

- **Sequences** (`Property::forAllSequences`): generated lists of every
  operation, illegal and repeated ones and ones on missing rows included,
  run through the real controller and owner on a real connection
  (`SteppedMysqli`), with a statement refused (errno 1205) or the connection
  ended by the server (KILL) at a drawn statement. Asserted after each
  operation. TESTED, not proved.
- **Two actors** (`Tests\Support\StatementSchedules`): each actor is a real
  operation in a Fiber on its own connection, stopped before each statement
  that writes or locks a model, an export or a credit, before the engine's
  plain read of the models it computes, and before COMMIT. Every order of
  the two actors' steps is run, from the same rows each time. A statement
  that meets the other's lock is rolled back by the server and sent again
  when the other has let its locks go. PROVED-MODEL for the stated actors
  and rows; the model is the code. What it does not show: an order inside
  one statement (a statement that waited and went on from where it stood),
  three actors, the HTTP layer.
- **Exhaustion** (`Property::exhaust`): every operation from a row forced
  into every state it can be in.

Run on MariaDB 10.11 and on MySQL 8.0.46, with the same schedules on both.
MySQL waits a second for a lock where MariaDB answers at once, so there a
statement is not sent where the actors, standing at the same statements,
were already seen to wait. That shortcut could be wrong where a statement's
locks depend on the order the actors came by; on MariaDB the statement is
sent all the same and a wait foreseen wrongly fails the run. None was.

## Attribution models

### SEQC-M01 A stored status is a ModelStatus and changes only by a listed move
For every model and every operation (create, update with any of status,
is_default and a type change, delete, the engine's read, markInvalid with
and without the row as read, the worker), the status after is the status
before or one `ModelStatus::next()` lists from it. The column is an ENUM, so
the one stored value no case names is `''`: an update of such a row throws
UnknownState naming the model and writes nothing, markInvalid answers
false, the engine does not compute it, a report that leans on it as the
default is refused, and it can still be deleted.
Verdict: PROVED-EXHAUSTIVE for 360 pairs (5 states a model can be in, each
with a definition that reads and one that does not, times 36 operations);
TESTED for 150 sequences of up to 14 operations.
Evidence: `ModelStatusSequencesIntegrationTest::testEveryOperationFromEveryStateAModelCanBeIn`,
`::testAStatusNoCaseNamesIsMovedByNothingAndComputesNothing`,
`::testEveryRuleHoldsAfterEveryOperationOfASequence`.

### SEQC-M02 An account has at most one default model
Verdict: ALREADY-HELD by `UNIQUE KEY one_default (user_id, is_default)`
with `is_default` 1 or NULL (`AttributionTables.php:88`).

### SEQC-M03 An account that has a default keeps exactly one, and it is active or invalid
After every operation, exactly one of the account's models is the default,
and its status is active or invalid, never inactive: it stops being the
default only when another model becomes it, is not deleted while it is the
default, and is not switched off. Relied on by every report with no model
named (`AttributionController::breakdown`, `createExport`).
Verdict: PROVED-EXHAUSTIVE (the 360 pairs of SEQC-M01); TESTED (sequences);
PROVED-MODEL for two models asked to be the default at once (92
schedules: one default, a model whose request was answered), a model made
the default while it is deleted (60: one or the other, and the
account keeps a default) and the old default deleted while another becomes
it (21: deleted only after the other is the default), with the
rule asserted on the committed rows after every step.
Evidence: the tests of SEQC-M01;
`StatusInterleavingsIntegrationTest::testTwoModelsAskedToBeTheDefaultLeaveExactlyOne`,
`::testAModelMadeTheDefaultWhileItIsDeletedIsOneOrTheOther`,
`::testTheOldDefaultIsDeletedOnlyOnceAnotherModelIsIt`.

### SEQC-M04 Only an active model has credits and report rollup rows
`ModelRepository` says so: deactivation, deletion and markInvalid remove
the model's credits in their transaction, "so a report can never read
credits from a model that is no longer computed".
Verdict, one actor: PROVED-EXHAUSTIVE (the 360 pairs) and TESTED
(sequences, the worker among the operations).
Verdict, two actors: COUNTEREXAMPLE, FIXED.
- Input: the attribution worker crediting a conversion (it had read the
  account's active models with a plain read) while `PUT
  /attribution/models/{id}` with `status: inactive`, or `DELETE
  /attribution/models/{id}`, committed; the worker then inserted credits
  for every model it had read.
- Observed: an inactive (or deleted) model with that conversion's credits.
  Cost: rows nothing read but the delete preview's credit count.
- Fix: before writing credits the worker share-locks, by primary key, each
  model it computed and keeps only those still active
  (`ModelRepository::lockStillActive()`, called in
  `AttributionWorker::processConversion()`, refused outside a
  transaction). An edit that switches one off or deletes it either went
  first and is seen, or waits for the worker's commit and then deletes the
  credits. The locks are taken with the account's default last: an update
  that makes a model the default locks that model and then clears the old
  default, so locking in id order made the two wait for each other.
After the fix: PROVED-MODEL, 3 explorations with both actors answered in
every schedule: switched off while the worker credits (752 schedules),
deleted while it credits (3453), and another model made the default while
it credits (774; the lock order).
Evidence: `StatusInterleavingsIntegrationTest::testAModelSwitchedOffWhileTheWorkerCreditsAConversionKeepsNoCredits`,
`::testAModelDeletedWhileTheWorkerCreditsAConversionLeavesNoCredits`,
`::testAModelMadeTheDefaultWhileTheWorkerCreditsAConversionWaitsInNoCircle`.
Seen to fail before the fix (the first two), and with the lock taken in id
order (the third, a deadlock).

### SEQC-M05 A model has a reason exactly while it is invalid
`status_reason IS NOT NULL` if and only if `status = 'invalid'`.
Verdict: PROVED-EXHAUSTIVE (the 360 pairs); TESTED (sequences).

### SEQC-M06 An active model the API wrote has a definition the engine can read
After a create or an update that was answered, `ModelRepository::fromRow()`
reads the row. An update of a model whose stored definition does not read
is refused unless it sends a new one.
Verdict: PROVED-EXHAUSTIVE (the 180 pairs with a definition that does not
read); TESTED (sequences).

### SEQC-M07 A write that is answered as failed wrote nothing
For create, update, delete, the engine's read and markInvalid, with a
statement refused or the connection ended before each of their first 12
statements: when the operation throws anything but WriteCommittedException,
the models and exports are as they were; when it returns or throws
WriteCommittedException, they are as asked (CLAUDE.md #13).
Verdict: COUNTEREXAMPLE, fixed.
- Input: `PUT /attribution/models/{id}` (and `POST
  /attribution/exports/{id}/retry`) with the read after the commit failing.
- Observed: a plain server error for a model that was saved (a retry queued
  again). Required: an answer that says the write stands.
- Fix: both now throw WriteCommittedException, as `createModel` did and as
  `Controller::update` does (`AttributionController.php`, `updateModel`,
  `retryExport`).
After the fix: PROVED-EXHAUSTIVE over 192 cases (8 writes, 12 positions,
refused and ended), at least 10 of which fail after the commit.
Evidence: `ModelStatusSequencesIntegrationTest::testAWriteThatFailsAtAnyOfItsStatementsIsAllOrNothing`;
for the retry, `ExportStatusSequencesIntegrationTest::testARetryThatFailsAtAnyStatementSaysWhetherTheJobWasQueuedAgain`
(12 cases).

### SEQC-M08 A report with no model named is refused exactly while the default is not computed
`defaultThatComputes()` hands a report the default's row when it is active
and throws DefaultModelNotComputed otherwise; `GET
/attribution/reports/breakdown` with no `model_id` answers 409 naming the
status in the second case and answers in the first.
Verdict: PROVED-EXHAUSTIVE (the 360 pairs, asserted after each); TESTED
(sequences, `report` among the operations).

### SEQC-M09 A definition repaired while the engine marks it invalid ends active
The engine's read of a model whose definition does not read, and an edit
that stores one that does: under every schedule the edit is answered and
the model ends active with the new definition and no reason.
Verdict: PROVED-MODEL (53 schedules).
Evidence: `StatusInterleavingsIntegrationTest::testADefinitionRepairedWhileTheEngineMarksItInvalidEndsActive`.

### SEQC-M10 Two status changes of one model are one after the other
A model switched off and edited (type change, no status) at once: both are
answered, and it ends inactive and retyped under every schedule; the rule
of SEQC-M04 holds on the committed rows after every step.
Verdict: PROVED-MODEL (37 schedules).
Evidence: `::testTwoStatusChangesOfOneModelAreOneAfterTheOther`.

### SEQC-M11 A name that is taken is answered as a conflict
`createModel` and `updateModel` read `slugTaken()` and then write.
Verdict: COUNTEREXAMPLE, FIXED.
- Input: two `POST /attribution/models` with one name at once (or two
  renames to one name).
- Observed: the second ended in a duplicate entry on `model_slug_user`, a
  500. Nothing was stored twice (the UNIQUE key holds).
- Fix: a write of a model's name that meets errno 1062 asks the table,
  with a locking read that sees the committed row, which model holds the
  slug, and answers 409 `name_taken` naming it, as the check before it
  does; any other duplicate is passed on (`nameTakenAsConflict()`). The
  key is never read from the server's message.
After the fix: PROVED-MODEL for two creates (14 schedules) and for two
renames (50).
Evidence: `StatusInterleavingsIntegrationTest::testTwoModelsCreatedWithOneNameAreOneModelAndOneConflict`,
`::testTwoModelsRenamedToOneNameAreOneRenameAndOneConflict`. Seen to fail
before the fix and with a plain read in place of the locking one.

### SEQC-M12 Making a model the default happens in the caller's transaction
`ModelRepository::insert()` and `update()` with `isDefault` clear the old
default in a statement of their own first. Outside a transaction that
clear commits alone, and a write refused after it leaves the account with
no default. Every caller (`AttributionController::createModel`,
`updateModel`) holds one; a call without one is refused with a
LogicException naming the rule, before anything is written.
Verdict: PROVED-ARGUMENT (premises: the two callers, found by a sweep of
every call of `insert(`/`update(` on a ModelRepository, run in
`$this->conn->transaction()`; the guard, executed).
Evidence: `ModelStatusIntegrationTest::testMakingAModelTheDefaultOutsideATransactionIsRefusedAndWritesNothing`
(seen to fail with the insert's guard removed: the old default was
cleared).

### SEQC-M13 A campaign names a model that exists
A campaign's `attribution_model_id` was checked with a plain read
(`CampaignsController::attributionModelLink()`, the Setup › Campaigns
page) and then written.
Verdict: COUNTEREXAMPLE, FIXED.
- Input: `PUT /campaigns/{id}` with `attribution_model_id` (alone, or with
  other fields), or the page's save, while `DELETE
  /attribution/models/{id}` of that model runs.
- Observed: the campaign named the deleted model after both committed (the
  delete had cleared the pointers of the campaigns that named it before).
  Cost: reports fell back to the default for it; the stored id named
  nothing.
- Fix: the write re-reads the model with a shared lock in its transaction
  (the caller's under bulk-upsert): `CampaignsController::writeRow()` and
  the links-only UPDATE go through `underLinkedModel()`, and the page's
  INSERT or UPDATE runs in a `Connection::transaction()` with
  `ModelRepository::rowShared()`. A delete that went first is seen (422
  `attribution_model_id`; the page shows the refusal and saves nothing); one
  that comes after waits and clears the pointer. The page captures the new
  campaign's id inside the transaction: COMMIT resets `insert_id` (seen
  failing when read after it).
After the fix: PROVED-MODEL for the API, the link alone and with a rename
(2003 schedules each); for the page, the race was executed with the delete
held open on another connection for 2 s while the page saved (not every
order: the page runs in its own process).
Evidence: `StatusInterleavingsIntegrationTest::testACampaignLinkedToAModelWhileItIsDeletedDoesNotNameIt`,
`SubidAndCurrencyPagesIntegrationTest::testACampaignSavedWhileItsModelIsDeletedDoesNotNameIt`.
Both seen to fail before the fix, and the API's with the base path's
writeRow() left plain.

### SEQC-M14 Only an active model has report rollup rows, under a re-sum
The rule of SEQC-M04 for the rollup: `AttributionRollup::buildHours()` read
the account's models with a plain read and summed their credits from its
snapshot.
Verdict: COUNTEREXAMPLE, FIXED.
- Input: the rollup re-summing dirty hours while `PUT
  /attribution/models/{id}` with `status: inactive`, or `DELETE`, commits.
- Observed: the edit deleted the model's credits and rollup rows; the
  rollup, whose snapshot predated the edit, then wrote 23 rows for the
  inactive model. Cost: rows nothing reads (reports refuse a model that is
  not active).
- Fix: `buildHours()` share-locks the account's active models
  (`ModelRepository::lockActiveIds()`, the default last) before it touches
  any rollup row, and sums only those.
After the fix: PROVED-MODEL (switched off 43 schedules, deleted 60, and
another model made the default 67: both answered, the lock order).
Evidence: `StatusInterleavingsIntegrationTest::testTheRollupResummedWhileAModelIsSwitchedOffOrDeletedLeavesItNoRows`.
Seen to fail before the fix, with the locks in id order (a deadlock), and
with the lock taken after the rollup's DELETE (a deadlock).

### SEQC-U01 A name or key two requests ask for at once is one record and one "taken"
The sweep of SEQC-M11: every text column in a UNIQUE key that a request
chooses and a check answers "taken" is listed in
`ClientNamedUniqueKeysAnswerTheirConflictTest` with the writer that answers
errno 1062 as that answer.
Verdict: COUNTEREXAMPLE (two), FIXED.
- `POST /users` twice, or two `PUT /users/{id}` renames, with one
  `user_name`: the second was a 500 (duplicate entry). Now 409
  `name_taken`, the holder found with a locking read
  (`UsersController::nameTakenAsConflict()`). PROVED-MODEL (148 and 50
  schedules); `UserNameTakenUnderTwoRequestsIntegrationTest`.
- `POST /ltv/fields` twice with one `field_key`: the second was a 500. Now
  the refusal one after the other gives (field_key already exists)
  (`MysqlCustomerFieldRepository::create()`). PROVED-MODEL (20 schedules);
  `CustomerFieldKeyTakenUnderTwoRequestsIntegrationTest`.
Already handled: companies (name, domain), goals (live name), app
registrations (`duplicateKeyConflictMessage()`), attribution models
(SEQC-M11). The listing test is a floor: it asks that the writer's file
answers errno 1062, and fails on an unlisted key column.
Each test seen to fail before its fix.

### SEQC-U02 No write gives an account an email another account holds
`202_users.user_email` has no UNIQUE key, and installs may already hold one
email on several accounts, whose owner is not ours to pick (CLAUDE.md
#27). The writers checked and then wrote.
Verdict: COUNTEREXAMPLE, FIXED (no new duplicate; existing ones reported).
- Input: two `POST /users` with one email (in two cases the column folds
  together), or two `PUT /users/{id}` giving two accounts one email.
- Observed: both answered; two accounts held the email.
- Fix: every email write runs under `Prosper202\User\EmailClaim::run()`:
  one GET_LOCK named by the database and the email's weight under the
  column's own collation (so `A@x.com`, `a@x.com` and `a@x.com ` are one
  lock), the check asked again under it outside any transaction (so it
  reads every commit), and the lock let go after the write's commit. The
  writers: `UsersController` create and update, Settings › Users
  (`p202_account_save_user()`), Personal settings (both branches), and
  `MysqlUserRepository`. Each answers its existing refusal (422
  `user_email` on the API). The installer's first account is not claimed
  (no other account exists; a concurrent install of the same account
  finishes it). A locking read was considered and not used: under the lock
  it adds nothing, and with no index on `user_email` it would share-lock
  every row of `202_users` it scans (seen: it blocked an unrelated create).
- The 1.9.81 rung logs how many emails are held by more than one account,
  and how many accounts hold them (`SharedEmails`), and changes nothing.
- Readers: no reader picks an account by email alone. Lost password reads
  by user name and email, and the user name is UNIQUE.
After the fix: PROVED-MODEL for two creates and two updates (the explorer
now waits a GET_LOCK held by the other actor as it waits a row lock,
`SteppedStatement`); `SharedEmailsIntegrationTest` for the count, the case
folding and the lock's release; `EmailWritesAreClaimedTest` lists every
file that writes `202_users` and names the email (a floor: the claim is
asked of the file's text).
Evidence: `UserNameTakenUnderTwoRequestsIntegrationTest::testTwoCreatesWithOneEmailAreOneAccountWithItAndOneRefusal`,
`::testTwoUpdatesToOneEmailAreOneAccountWithItAndOneRefusal` (both seen to
fail before the fix).

### SEQC-U03 A MySQL failure is decided by its errno, never its words
`MysqlGoalRepository` decided which unique key a duplicate met from the
server's sentence (`for key 'live_name'`), and `Connection::isMysqlError()`
fell back to English words for an exception with no errno.
Verdict: COUNTEREXAMPLE, FIXED.
- Input: two creates of one goal name on a server whose `lc_messages` is
  German (`Doppelter Eintrag … für Schlüssel …`).
- Observed: a raw QueryException (a 500) where the answer is CONFLICT.
- Fix: the goal's holder is found with a locking read on errno 1062;
  companies (name, domain) likewise; every "which table or column is
  missing" reader asks the schema (`Prosper202\Database\SchemaFacts`) on
  errno 1146 or 1054 (the ad click id columns, the click indexes, latest
  visits, the OpenAI browser ref and pixel, consent refusals, the
  settlement tables, same-IP fallback, the ledger's currency and match
  method, exchange rates, click id parameters, the session generation,
  publisher grants). `isMysqlError()` no longer reads words, and every
  failure a handle reports is thrown as `QueryException::of()`, carrying
  the errno as its code and its tag.
After the fix: `GoalNameUniquenessIntegrationTest::testTheConflictDoesNotDependOnTheLanguageTheServerAnswersIn`
(seen to fail before); `QueryExceptionOfIntegrationTest` (both
languages); `AdClickIdColumnsMissingIntegrationTest` on a schema missing
the columns; `MysqlErrorsAreReadByErrnoTest` refuses a string match on a
failure's text in every served file (a floor: a text reaching a match
through a parameter or a property is not seen).

## Attribution exports

### SEQC-E01 The table is the lifecycle's after every operation
A model of the lifecycle (`ExportStatus::next()`, attempts, the three
times, the file) is kept beside the table and compared after each of:
insert, claim, recordFile, complete, deferRetry, fail, retry and delete (as
the account and as another), reclaimStale (stale limit 0 and 600, 1 to 3
attempts) and the delete of the model a job reads. So: a status is an
ExportStatus and changes by a listed move; each method answers true exactly
when its write landed and wrote nothing otherwise; `attempts` rises by one
with each claim and falls only to 0 when a person queues a failed job
again; a completed job is never written again; a running job has a start
and at least one attempt; a job that ended says when.
Verdict: PROVED-EXHAUSTIVE for 56 pairs (4 statuses, 14 operations) and for
the 14 operations on a job stored `''` (nothing moves or claims it, `due()`
does not list it, a person can delete it); TESTED for 150 sequences of up
to 16 operations, one in six with a statement refused or the connection
ended.
Evidence: `ExportStatusSequencesIntegrationTest::testEveryOperationFromEveryStatusAJobCanHold`,
`::testTheTableIsTheLifecyclesAfterEveryOperationOfASequence`.

### SEQC-E02 Exactly one runner takes a due job
Two runners that claim, record their file and complete: exactly one claim
answers true, its completion lands, and the job has one attempt and that
runner's file.
Verdict: PROVED-MODEL (24 schedules; the claim is one statement).
Evidence: `StatusInterleavingsIntegrationTest::testExactlyOneRunnerTakesADueJobAndEndsIt`.

### SEQC-E03 A model is not deleted under a job a runner took
A claim and the delete of the job's model: under every schedule the job is
taken or the model deleted, never both; the delete locks the model's export
rows first (`ExportStore::lockForModelDelete`).
Verdict: PROVED-MODEL (45 schedules); TESTED in sequences.
Evidence: `::testAModelIsNotDeletedUnderAJobARunnerTook`.

### SEQC-E04 An export names a model that exists
Verdict: COUNTEREXAMPLE, FIXED.
- Input: `POST /attribution/exports` naming a model while `DELETE
  /attribution/models/{id}` of that model ran. `createExport` asked
  `reportableModel()` and then inserted, outside any transaction.
- Observed: an export naming a deleted model, which failed when it ran.
- Fix: the export is inserted in a transaction that reads its model (and
  the comparison model) again with a shared lock, the default last. A
  delete or switch-off that went first is seen (422 `model_id`, or 409 for
  a model not active); one that comes after waits and deletes the export
  with the model.
After the fix: PROVED-MODEL (the delete, 54 schedules; an export comparing
with the model being made the default, 36: both answered, the lock order).
Evidence: `StatusInterleavingsIntegrationTest::testAnExportQueuedWhileItsModelIsDeletedIsRefusedOrDeletedWithIt`,
`::testAnExportQueuedWhileItsComparisonIsMadeTheDefaultWaitsInNoCircle`.
Seen to fail before the fix and with the locks in id order.

### SEQC-E05 A run that lost its job cannot end it
Verdict: COUNTEREXAMPLE, FIXED.
- Input: run A held a job; `reclaimStale()` found it stale; run B claimed
  it again; A, still alive, called `fail()` (or `complete()`,
  `recordFile()`).
- Observed: A's write landed on B's run (the job was `running` again,
  which was all the statement asked) and B's `complete()` answered false.
- Fix: `claim()` answers an `ExportClaim`: the attempt its UPDATE counted
  (read from the same statement, `LAST_INSERT_ID(attempts + 1)`) and the
  start it stamped. `recordFile()`, `complete()`, `deferRetry()` and
  `fail()` take the claim and name both in their WHERE. The start is named
  too because a person's retry sets the count back to 0, so a later run
  can hold the same attempt number as a lost one; its start is later than
  the stale limit past the lost run's.
After the fix: PROVED-MODEL (25 schedules: the job is ended exactly once,
by B whenever B claimed it); PROVED-EXHAUSTIVE for every
write from every status with the job's claim, an earlier attempt and
another start; TESTED in sequences (one write in five names a claim the
job is not under).
Evidence: `StatusInterleavingsIntegrationTest::testAJobReclaimedFromARunThatLivesIsEndedOnceByTheRunThatHoldsIt`,
`ExportStatusIntegrationTest::testARunThatLostItsJobWritesNothingEvenWhenItsAttemptNumberCameRoundAgain`,
`ExportStatusSequencesIntegrationTest`. Seen to fail with the WHERE
naming neither, and with it naming the attempt only.

## Ad connections

### SEQC-A01 The table is the lifecycle's after every operation
A model (`AdConnectionStatus::next()`, the error shown, the time of the
last check, the name) is compared with the table after each of: create,
recordCheck (connected or key_refused; no account, the connection's own, or
another ad account's), recordUnansweredCheck, keyAnswered and delete, as
the account and as another. So: a stored status is one the enum names and
changes by a listed move; another account's call and a call on a deleted
connection write nothing; a check the platform did not answer leaves the
status; keyAnswered answers true exactly when it undid a refusal; a status
no case names (`paused`) is moved by nothing.
Verdict: PROVED-EXHAUSTIVE for 108 cases (connected, key_refused and
`paused`; deleted or not; as the account or another; 9 operations); TESTED
for 150 sequences of up to 14 operations.
Evidence: `AdConnectionStatusSequencesIntegrationTest::testEveryOperationFromEveryStoredStatus`,
`::testTheTableIsTheLifecyclesAfterEveryOperationOfASequence`.

### SEQC-A02 Two writers at once leave what one after the other would
recordCheck and keyAnswered, two recordChecks, delete and recordCheck,
recordUnansweredCheck and keyAnswered, from connected and from key_refused:
the table and both answers are those of one of the two serial orders.
Verdict: PROVED-MODEL (8 explorations of 10 or 20 schedules; each write is
one statement).
Evidence: `::testTwoWritersAtOnceLeaveWhatOneOrderOfThemWould`.

### SEQC-A03 recordCheck's answer is whether the check was recorded
Verdict: COUNTEREXAMPLE, FIXED; no caller read the answer.
Before, `recordCheck()` answered whether the connection was there when it
read it back: true for a status no case names and for another ad
account's description (nothing recorded), false for a check recorded just
before a delete. Now it answers true when its UPDATE changed the row, and
otherwise reads the row on the write connection and answers whether it
holds every value written (the same check again within the second changes
no row and is recorded). `recordUnansweredCheck()` answers the same way.
After the fix: PROVED-EXHAUSTIVE (the 108 cases of SEQC-A01, the answer
now "recorded"); PROVED-MODEL (SEQC-A02's explorations, with no exception
left for a delete); TESTED (sequences).
Evidence: `AdConnectionStatusIntegrationTest::testACheckAnswersWhetherItWasRecorded`,
`AdConnectionStatusSequencesIntegrationTest`. Seen to fail with the old
answer, and with "no row changed" read as "not recorded".

## The explorer

### SEQC-X01 StatementSchedules runs every order and finds a race it is given
Verdict: ALREADY-HELD by `Tests\Support\StatementSchedulesTest` (added with
these tests): a read-then-write counter loses an update under some schedule
and under none when the read locks; a broken rule is reported with its
schedule; more schedules than the bound is a failure.

## Checked by planting

Each was planted in the owner (file backed up, restored and compared after)
and the named test failed: deactivation not deleting credits; markInvalid
not deleting credits; a default taken without clearing the old one; the
default deleted; the read after an update's commit unwrapped; `Invalid ->
Active` removed from the table; a model deleted under a running export; a
default switched off; an unnamed default handed to a report; an update
reading its row without a lock; markInvalid ignoring the definition as
read; a claim of a job that is not pending; the delete of a model not
locking its exports; a delete of a running job; reclaimStale's attempt
bound off by one; retry keeping attempts; complete from any status;
keyAnswered and recordCheck on a deleted connection; recordCheck over an
unnamed status; an unanswered check changing the status.
