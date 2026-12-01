# LTV subscriptions, webhooks and webhook deliveries: what must hold over sequences and schedules

Three lifecycles: `Prosper202\Ltv\SubscriptionStatus` (`202_subscriptions`,
written by `MysqlSubscriptionRepository` and the sweep of `LtvMaintenance`),
`WebhookStatus` (`202_ltv_webhooks`) and `Ltv\DeliveryStatus`
(`202_ltv_webhook_deliveries`), both written by `MysqlWebhookRepository`
for `WebhookDispatcher`. The tests are in `tests/Ltv/Sequences/` and are
`@group integration`: CI runs them where it runs the other integration
suites (`tests/integration-suites.php`), against MySQL 8.0; here they ran
against MariaDB 10.11.

```
P202_TEST_DB_HOST=127.0.0.1 P202_TEST_DB_USER=… P202_TEST_DB_PASS=… P202_TEST_DB_NAME=<scratch> \
  php phpunit-9.phar --group integration --bootstrap vendor/autoload.php tests/Ltv/Sequences/<File>.php
```

The repositories, the dispatcher and the sweep read the clock themselves
(`time()`), so in these tests time passes by moving the stored times back.

| Evidence | What it is |
|---|---|
| `WebhookFacts`, `SubscriptionFacts` | The rules of one moment and of a change, asked of the tables themselves. |
| WSEQ | `WebhookSequencesIntegrationTest::testSequencesOfEventsRunsRevivalsAndDeletesKeepTheQueueLawful`: 100 generated sequences of up to 40 steps: events queued, the dispatcher's run (with and without its lock) against receivers that take a delivery, fail it or throw, runs an hour apart that all fail (how a webhook dies), time passing (backoffs, the seven days after which an unsent delivery expires), a revival with and without what was missed, a webhook deleted, created, or given the stored status `disabled`, which no case names; another account's webhook and delivery beside them. |
| WEXH | `…::testEveryOperationFromEveryStoredState`: 1,008 members: one delivery forced into 4 statuses (one the empty value no case names) × 3 attempt counts × young or older than seven days × due or not × its webhook active, dead or `disabled` × 7 operations (a run that delivers, one that fails, one under the lock, a revival with and without requeue, a delete, an enqueue). |
| SSEQ | `SubscriptionSequencesIntegrationTest::testSequencesOfUpsertsEventsAndSweepsKeepASubscriptionLawful`: 120 generated sequences of up to 40 steps over three subscriptions and two customers: upserts stating any status (and one that is none) and moving a subscription between customers, renewals, cancels and refunds, replayed under a spent key with the same body and with another, an event type that is none, the sweep in batches of 1 to 3, and time passing. |
| SEXH | `…::testEveryOperationFromEveryStoredState`: 162 members: a subscription forced into the 5 statuses and the empty value × its period current, lapsed, or lapsed past the cancel window × renewal, cancel, refund, the sweep, and an upsert to each status. |
| SCHED | `LtvInterleavingsIntegrationTest`: every schedule of two actors on one delivery or one subscription, on two real connections, each actor cut at its writes to the lifecycle's table, at its commit and at the POST (`tests/Support/RowSchedules.php`). A run is at most 4 segments, a webhook's delete 3, an enqueue 2, a subscription's upsert, event or sweep at most 4. A schedule in which one actor would wait for the other's row lock is counted as blocked and not checked: it is the schedule in which the holder went first, which is explored. |

PROVED-MODEL here means the explorer ran the real code for every schedule
inside the stated bound; nothing is claimed beyond two actors, one row and
those cuts.

## Webhooks and their deliveries

| Id | The rule | Where the code relies on it | Verdict | Evidence |
|---|---|---|---|---|
| SEQB-LTV-01 | A delivery's status changes only as `DeliveryStatus::next()` lists: pending to delivered or failed, and failed to pending only by a revival that asks for what was missed. | `MysqlWebhookRepository::recordAttempt()`, `holdDelivery()`, `expireUnsent()`, `reviveLocked()` | PROVED-EXHAUSTIVE for one operation from every stored state (WEXH); TESTED (WSEQ); PROVED-MODEL (SCHED) | `WebhookFacts::between()` |
| SEQB-LTV-02 | A delivered delivery is never written again and never POSTed again. | "what the receiver took is never sent again" | PROVED-EXHAUSTIVE (WEXH); TESTED (WSEQ keeps every delivered id and fails on a later POST of one); PROVED-MODEL, a run whose claim lapsed included | `WebhookFacts::between()`; SCHED `testARunWhoseClaimLapsedNeverTakesBackWhatALaterRunRecorded` |
| SEQB-LTV-03 | A delivery whose stored status no case names is written by no operation. | every `WHERE status = '…'` | PROVED-EXHAUSTIVE (the 252 members of WEXH with the empty status) | WEXH |
| SEQB-LTV-04 | `attempts` rises only by 1, by a recorded attempt of a run, on a pending delivery; returns to 0 only by a revival that asks for what was missed; is never above `MAX_ATTEMPTS` (6), and below it while the delivery waits. | `recordAttempt()` fails the delivery and marks its webhook dead at `MAX_ATTEMPTS` | PROVED-EXHAUSTIVE (WEXH); TESTED; PROVED-MODEL | `WebhookFacts::between()`, `now()` |
| SEQB-LTV-05 | A failed delivery says why: held for a dead webhook, held on a revival for new events only, expired, or every attempt spent. | `DeliveryStatus::HELD…`; the settings page and `missedCounts()` read the reason | TESTED (WSEQ); PROVED-MODEL | `WebhookFacts::now()` |
| SEQB-LTV-06 | A delivery's webhook, account, event and body never change (every attempt sends the same body under the same message id), and a delivery is deleted only by its webhook's delete, which leaves none of them. | `MysqlWebhookRepository::messageId()`; `delete()` | PROVED-EXHAUSTIVE (WEXH); TESTED; PROVED-MODEL (a delete under a run) | `WebhookFacts::between()`; SCHED `testAWebhookDeletedUnderARun` |
| SEQB-LTV-07 | A webhook becomes dead only in a run in which one of its deliveries spent its last attempt, and active again only by a revival. A webhook whose stored status no case names (`disabled`) is never written: a revival refuses it, an enqueue queues nothing for it, and a run spends its due delivery's attempt without a POST. | `WebhookStatus::next()`; `recordAttempt()`; `reviveLocked()` | PROVED-EXHAUSTIVE (WEXH); TESTED; PROVED-MODEL | `WebhookFacts::between()`; WSEQ `apply()` |
| SEQB-LTV-08 | In one run: a delivery is POSTed at most once, only if it was waiting, due and younger than seven days and its webhook was active when the run began; one older is expired unsent, one of a dead webhook held unsent; the report's `delivered`, `failed`, `held`, `expired` are what the run did (CLAUDE.md #13). | `WebhookDispatcher::run()` | PROVED-EXHAUSTIVE for one run from every stored state (WEXH); TESTED (WSEQ) | WSEQ `apply()` |
| SEQB-LTV-09 | After a failed attempt that leaves a delivery waiting, it is not due before 2^attempts minutes. | `recordAttempt()` | TESTED (WSEQ; WEXH) | WSEQ "due again before its backoff" |
| SEQB-LTV-10 | A revival answers what it did (`revived`, `requeued`, `attempts_reset`, `held` are the rows it changed) and writes only that webhook's deliveries: with requeue, a failed one queued within seven days is pending, untried and due at its queueing, and a pending one's attempts start again; without, every pending one is failed, held. An active webhook, another account's, or none: nothing is written. | `reviveLocked()` | PROVED-EXHAUSTIVE (WEXH); TESTED (WSEQ) | WSEQ `apply()` revive |
| SEQB-LTV-11 | An event is queued once for each of the account's webhooks that is active or dead and takes the event, for no other, and the count answered is the rows added. | `enqueueFor()`, `subscribers()` | PROVED-EXHAUSTIVE (WEXH); TESTED (WSEQ) | WSEQ `apply()` enqueue |
| SEQB-LTV-12 | A delivery is not POSTed to a webhook that is dead when the POST begins. | The comment of `enqueue()`: "A dead webhook's delivery is held by the dispatcher rather than sent" | COUNTEREXAMPLE, fixed. TESTED after the fix (WSEQ asks the webhook's status as each POST begins) | See "Counterexamples". WSEQ "was POSTed to a webhook that was dead when the POST began" |
| SEQB-LTV-13 | Every delivery's webhook exists. | `duePending()` joins the webhook: a delivery without one is read by no run | COUNTEREXAMPLE, fixed. PROVED-MODEL after the fix (an enqueue against a webhook's delete, every schedule); the purge of rows already stored is TESTED | See "Counterexamples". SCHED `testAnEventQueuedAcrossAWebhooksDelete` (asserts no schedule leaves one); `LtvMaintenanceIntegrationTest::testThePurgeRemovesDeliveriesWhoseWebhookIsGone` |
| SEQB-LTV-14 | Of two runs at once without the dispatcher's lock, exactly one POSTs a delivery (the claim decides), the delivery ends as that POST did, and the other run answers for nothing. | `claimDelivery()` | PROVED-MODEL (4 answer pairs × a first and a last attempt) | SCHED `testExactlyOneOfTwoRunsPostsADelivery` |
| SEQB-LTV-15 | Of two runs under the dispatcher's lock, one runs at a time: the one that finds it held does nothing and answers null. | `WebhookDispatcher::runExclusive()` | PROVED-MODEL | SCHED `testOfTwoRunsUnderTheLockOneRunsAtATime` |
| SEQB-LTV-16 | A revival changes deliveries only between runs: under a run it is refused (`LtvConflictException`) with nothing changed, or it ran wholly before or after. | `WebhookDispatcher::betweenRuns()` | PROVED-MODEL (2 answers × requeue or not) | SCHED `testAWebhookRevivedUnderARun` |
| SEQB-LTV-28 | A run records an attempt only under its own claim: once a later run has claimed the delivery (the first claim lapsed), the first run's record, hold and failure write nothing. | `recordAttempt()`, `holdDelivery()` | COUNTEREXAMPLE, fixed (a schema change). PROVED-MODEL after the fix: two runs five minutes apart, 4 answer pairs, every schedule; the attempts counted are exactly those of runs that held their claim when they recorded, and the delivery is delivered exactly when such a run was answered so | SCHED `testARunWhoseClaimLapsedNeverTakesBackWhatALaterRunRecorded` |

## Subscriptions

| Id | The rule | Where the code relies on it | Verdict | Evidence |
|---|---|---|---|---|
| SEQB-LTV-17 | A subscription's status is one `SubscriptionStatus` names after every write; one whose stored status no case names is written by nothing (an upsert and an event refuse it, the sweep does not read it). | `SubscriptionStatus::ofStored()` | PROVED-EXHAUSTIVE (SEXH, the 27 members with the empty status among them); TESTED (SSEQ) | `SubscriptionFacts::now()`; SEXH |
| SEQB-LTV-18 | `canceled_at IS NOT NULL` exactly while the status is canceled. | The enum's own comment; `mrr()`'s trailing-churn window filters on `canceled_at` | PROVED-EXHAUSTIVE for one operation from every stored state (SEXH); TESTED (SSEQ); PROVED-MODEL (SCHED after every segment) | `SubscriptionFacts::now()` |
| SEQB-LTV-19 | A cancel is stamped once: an upsert that states canceled for a canceled subscription keeps its `canceled_at`; a cancel event stamps the billing system's time; the sweep stamps the end of the cancel window. | Churn is dated by it | TESTED (SSEQ); PROVED-EXHAUSTIVE (SEXH) | SSEQ `apply()` |
| SEQB-LTV-20 | A trial carries no MRR, and an active subscription's MRR is its amount's monthly figure (`normalizeMrr()`), whichever writer made it active. | `MysqlSubscriptionRepository::upsert()`, the renewal | TESTED (SSEQ); PROVED-EXHAUSTIVE (SEXH) | `SubscriptionFacts::now()` |
| SEQB-LTV-21 | Every customer's cached `mrr` and `active_subscription_count` are the sum and the count over their active subscriptions, after every write: an upsert that moves a subscription to another customer, an event, and the sweep included. | `refreshCustomerSubscriptionRollups()`, `LtvMaintenance::refreshSubscriptionRollups()` (CLAUDE.md #31) | TESTED (SSEQ); PROVED-EXHAUSTIVE (SEXH); PROVED-MODEL (SCHED after every segment) | `SubscriptionFacts::now()` |
| SEQB-LTV-22 | The sweep moves exactly what lapsed, by the moves `lapsesTo()` names: active, trialing or paused past its period and grace becomes past due, or canceled when the cancel window (30 days) is over too; past due past the window becomes canceled; nothing else is written, and of a moved row only the status and `canceled_at`. Its report's `past_due` and `canceled` are the rows it moved, each move is announced or counted as too old to announce, and one `subscription.changed` is queued for each it says it announced. | `LtvMaintenance::sweep()`, `sweepBatch()`, `MysqlSubscriptionRepository::lapse()` | PROVED-EXHAUSTIVE for one sweep from every stored state (SEXH); TESTED (SSEQ, in batches of 1 to 3) | SSEQ `apply()` sweep |
| SEQB-LTV-23 | A new renewal makes the subscription active whatever it was (canceled included, as declared), clears `canceled_at`, starts the period at the event's time and ends it after the old end and after now. A cancel changes a subscription exactly when it was not canceled, and moves no money. A refund never moves the subscription. A money event writes one ledger row when it is new and nothing at all when it replays a spent key with the same body; a spent key with another body is refused and writes nothing. | `MysqlSubscriptionRepository::recordEvent()` | PROVED-EXHAUSTIVE (SEXH); TESTED (SSEQ) | SSEQ `apply()` |
| SEQB-LTV-24 | An operation writes only the subscription it names. | every statement names `subscription_id` and `user_id` | TESTED (SSEQ) | SSEQ "another subscription was written" |
| SEQB-LTV-25 | A renewal while the sweep is lapsing the subscription always wins: the subscription ends active, with no `canceled_at`, paid through a period that ends after now, and its customer's cached MRR is its MRR. | `sweepBatch()` asks again under the row lock | PROVED-MODEL (active lapsed; past due, a trial, past the cancel window; paused lapsed) | SCHED `testARenewalUnderTheSweep` |
| SEQB-LTV-26 | Two writers of one subscription leave it as one of them wrote it, with SEQB-LTV-18 and -21 holding after every segment; two cancels change it once. | the `FOR UPDATE` read of `upsert()` and `recordEvent()` | PROVED-MODEL (5 pairs of writers) | SCHED `testTwoWritersOfOneSubscription` |
| SEQB-LTV-27 | Two first upserts of one subscription at once make one row, and both answer it. | `UNIQUE KEY uniq_user_external_sub`; the retry in `upsert()` | PROVED-MODEL; the uniqueness is ALREADY-HELD by the key | SCHED `testTwoFirstUpsertsOfOneSubscriptionMakeOneRow` |

## Counterexamples

### SEQB-LTV-12, fixed: a run went on POSTing to a webhook it had just marked dead

`WebhookDispatcher::run()` reads a batch of due deliveries with each one's
webhook status, and holds a delivery unsent only when that read said dead.
When a delivery's last failed attempt marked the webhook dead, the rest of
the batch still carried `active`, so every other due delivery of that webhook
was POSTed in the same run. Executed against the real code before the fix
(three due deliveries of one webhook, the first with 5 attempts spent, a
receiver that is down):

```
POST 1 (attempt 6) while the webhook is active
POST 2 (attempt 1) while the webhook is dead
POST 3 (attempt 1) while the webhook is dead
report {"delivered":0,"failed":3,"held":0,"expired":0,"deferred":0,"taken":0,"more":false}
   delivery {"status":"failed","attempts":"6","last_response_body":"down"}
   delivery {"status":"pending","attempts":"1","last_response_body":"down"}
   delivery {"status":"pending","attempts":"1","last_response_body":"down"}
```

and after it:

```
POST 1 (attempt 6) while the webhook is active
report {"delivered":0,"failed":1,"held":2,"expired":0,"deferred":0,"taken":0,"more":false}
   delivery {"status":"failed","attempts":"6","last_response_body":"down"}
   delivery {"status":"failed","attempts":"0","last_response_body":"held: its webhook is dead, so it was not sent; reviving the webhook within 7 days of when this was queued sends it"}
   delivery {"status":"failed","attempts":"0","last_response_body":"held: its webhook is dead, so it was not sent; reviving the webhook within 7 days of when this was queued sends it"}
```

Reachable: any run in which a webhook dies with more of its deliveries due
(a receiver down for the hour of backoffs, with events still arriving). The
cost was up to 99 more POSTs to an endpoint just declared dead, each one
spending an attempt of a delivery that a revival would otherwise have sent
with all its attempts.

Fix: the run remembers the webhooks whose last attempt it has just recorded
as failed and asks `holdDelivery()` for their later deliveries too;
`holdDelivery()` asks the webhook's stored status in the same statement, so
a wrong guess sends as before. Found by WSEQ; planting the old condition
fails both of its sequence tests.

### SEQB-LTV-13, fixed: an event queued while its webhook was deleted left a delivery with no webhook

`enqueue()` read the account's subscribed webhooks and then inserted a
delivery for each; `delete()` deleted the webhook's deliveries and then the
webhook. In 6 of the 10 schedules of the two a pending delivery was left for
a webhook that no longer existed; no run reads it and no page lists it.

Fix (owner, 2026-12-01): each insert selects its row from the webhook
(`INSERT … SELECT … FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ?
AND status IN ('active', 'dead')`, `enqueueFor()` and `enqueueEach()`), which
share-locks the webhook row, and `delete()` deletes the webhook first: an
insert after the webhook's delete queues nothing, and one before it is
removed by the delete's second statement. `removeOrphanDeliveries()` in the
maintenance PURGE removes rows already stored (and any a process stopped
between the delete's two statements leaves). The answer of an enqueue is the
rows it inserted. `testAnEventQueuedAcrossAWebhooksDelete` failed on the old
code (6 orphans) and asserts none now; `LtvStatusWritesTest` reads an
`INSERT … SELECT` select list as a tuple, with two planted shapes.

### SEQB-LTV-28, fixed: a run whose claim lapsed recorded over a later run's attempt

`claimDelivery()` held a delivery for 300 seconds by its due time, and
`recordAttempt()` wrote by `delivery_id` and `status = 'pending'` only. A run
whose request outlived the claim recorded its answer after a later run had
claimed and tried the delivery: the failure was counted twice, and at the
fifth attempt a webhook was marked dead one attempt early. Executed with the
explorer before the fix (`[a:write a:post a:write b:write b:post a:end
b:write b:end]`, both runs failing: 6 attempts counted for 5 held claims).

Fix: `claimDelivery()` writes a random token (`claim_token`) and returns it;
`recordAttempt()` and `holdDelivery()` name it in their WHERE and clear it,
so a run that lost its claim writes nothing (a late success is logged, and
the receiver deduplicates by the message id). The design is the destination
deliveries' (SEQB-DD-17). Schema: `202_ltv_webhook_deliveries.claim_token
BIGINT UNSIGNED NULL` after `attempts`, in `LtvTables::ltvWebhookDeliveries()`
and reconciled by the 1.9.81 rung; stored rows get NULL.
`LtvDeliveryClaimTokenUpgradeIntegrationTest` upgrades a 1.9.80 table with
rows (edge values included), compares `information_schema.COLUMNS` and
`STATISTICS` with a fresh install, and runs the rung twice.

## Decisions for the owner

1. A run's report counts `delivered` or `failed` for a POST whose outcome
   could not be recorded because the row had been moved meanwhile (it logs
   the delivery). Under the dispatcher's lock only a webhook's delete or an
   expiry can do that; the count is then of POSTs made, not of rows written.
   SCHED `testAWebhookDeletedUnderARun` runs it. Should the report keep
   counting POSTs?

## What was planted

Each defect was planted in the owner code (backed up, `cmp`'d, restored) and
the named test failed.

| Planted | Failed |
|---|---|
| a claim that does not ask the delivery is due | SCHED `testExactlyOneOfTwoRunsPostsADelivery` |
| `delivered` recorded over any status | SCHED `testARunWhoseClaimLapsedNeverTakesBackWhatALaterRunRecorded` |
| a failure recorded over any status | SCHED the same |
| failed one attempt early | WSEQ; WEXH |
| a webhook of any status marked dead | WSEQ; WEXH |
| a revival requeuing deliveries older than seven days | WSEQ; WEXH |
| a revival that keeps the attempts of what it requeues | WSEQ; WEXH |
| a revival holding every webhook's deliveries | `WebhookSequencesIntegrationTest::testTheSequencesReachEveryState` (the same generator on a fixed seed, 3,000 steps) |
| an event queued for a webhook of any status | WSEQ; WEXH |
| an expiry of a delivery that is not due (claimed) | WEXH |
| a delete that leaves the deliveries | WSEQ; WEXH; SCHED |
| the run not holding a dead webhook's delivery | WSEQ; WEXH |
| the run POSTing to a webhook it has just marked dead (the old code) | WSEQ |
| `runExclusive()` not asking for the lock | SCHED `testOfTwoRunsUnderTheLockOneRunsAtATime` |
| a revival that does not wait for the lock | SCHED `testARevivalNeverLandsBetweenAClaimAndItsRecord` |
| a cancel that does not stamp `canceled_at` | SSEQ; SEXH; SCHED |
| a renewal that keeps `canceled_at` | SSEQ; SEXH; SCHED |
| an upsert away from canceled that keeps `canceled_at` | SSEQ; SEXH; SCHED |
| the old owner's sums not refreshed when a subscription moves | SSEQ |
| a renewal that keeps a trial's zero MRR | SSEQ; SEXH |
| an event that does not refresh the customer's sums | SSEQ; SEXH; SCHED |
| a sweep that does not refresh the customers' sums | SSEQ; SEXH |
| a sweep that does not ask again, under the lock, whether the row still lapsed | SCHED `testARenewalUnderTheSweep` |
| a sweep's cancel not dated | SSEQ; SEXH |
| a cancel that changes a canceled subscription | SSEQ |
| a sweep that cancels before the cancel window is over | SSEQ; SEXH |
| the old enqueue and delete (the webhook's deliveries deleted first, inserts not asking for the webhook) | SCHED `testAnEventQueuedAcrossAWebhooksDelete` (6 orphans) |
| `recordAttempt()` not held to the claim's token (the old code) | SCHED `testARunWhoseClaimLapsedNeverTakesBackWhatALaterRunRecorded` (3 answer pairs) |
| the 1.9.81 rung without `ltvWebhookDeliveries()` | `LtvDeliveryClaimTokenUpgradeIntegrationTest` |
