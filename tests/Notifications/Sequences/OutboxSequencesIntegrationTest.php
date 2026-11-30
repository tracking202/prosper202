<?php

declare(strict_types=1);

namespace Tests\Notifications\Sequences;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\NotificationStatus;
use Prosper202\Notifications\PostbackResult;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Sequences of what the goal engine, the operator and the worker do to the
 * outbox, in the calls and transactions they make them in: an outcome
 * announced, replaced, retired, retired again, revived and written anew
 * (each as one transaction of the sink's calls), a visitor's consent
 * refused, and the worker's run against networks that deliver, fail, give no
 * answer, refuse, or take the worker down in the send.
 *
 * After every step: the rules of OutboxFacts; a run's counts are the rows
 * it moved; every fetch was one claimed row's URL; and no network is told
 * `reached` twice for one outcome. When the outbox has been run dry, each
 * network holds the ledger's value for each outcome, wherever the outbox
 * could tell it (heldIsTheLedgers()).
 *
 * @group integration
 */
final class OutboxSequencesIntegrationTest extends TestCase
{
    use OutboxWorld;

    private const KINDS = ['create', 'create', 'replace', 'replace', 'retire', 'retire', 'revive', 'revive', 'rewrite', 'refuse',
        'send', 'send', 'send', 'send', 'send', 'send', 'sendFor', 'tick', 'tick', 'tick', 'settle', 'settle'];
    /** How a fetch ends: Delivered, Failed (503), No answer, Refused by the sender, the worker's death (C). */
    private const ANSWERS = ['D', 'D', 'D', 'D', 'F', 'F', 'N', 'R', 'C'];

    private static function fresh(): \ArrayObject
    {
        self::fixture('DELETE FROM 202_notification_pending');
        self::fixture('DELETE FROM 202_conversion_logs WHERE conv_id >= 1000');

        return new \ArrayObject([
            'now' => 1_800_000_000, 'nextConv' => 1000,
            // Each outcome: every ledger row written for it, the one that counts now, the one retired with nothing in its place, and each row's value.
            'outcomes' => [],
            // What each network was told, in order: [outcome][place] => list of told().
            'net' => [],
            'refused' => [],
            // How many workers died sending each row.
            'died' => [],
            // Tripwires for the catalogued counterexamples: how often each was met.
            'known' => ['SEQB-NO-14' => 0],
        ]);
    }

    private static function outcomeOf(\ArrayObject $world, int $conv): int
    {
        foreach ($world['outcomes'] as $i => $outcome) {
            if (in_array($conv, $outcome['convs'], true)) {
                return $i;
            }
        }
        throw new \LogicException("conversion $conv belongs to no outcome");
    }

    /** @param array{0: string, 1: list<int>} $op */
    private static function apply(\ArrayObject $world, array $op, int $i): void
    {
        [$kind, $p] = $op;
        $what = 'step ' . ($i + 1) . " ($kind)";
        $now = $world['now'];
        $outcomes = $world['outcomes'];
        $o = $p[0] % 2;
        $value = ['4.00000', '7.50000', '12.00000'][$p[1] % 3];
        $conn = new Connection(self::$db);
        $outbox = self::writer(self::$db, $now);
        $before = OutboxFacts::read(self::$db);
        $run = null;

        switch ($kind) {
            case 'tick':
                $world['now'] += [1, 61, 61, 3600, 90000][$p[0] % 5];

                return;
            case 'create':
                if (isset($outcomes[$o])) {
                    return;
                }
                $conv = $world['nextConv']++;
                self::ledgerRow($conv, $value);
                $refused = $p[2] % 9 === 0;
                $queued = $conn->transaction(static fn (): int => $outbox->queueReached(1, $conv, 100, 'Goal', $value, 'goal:1:' . $conv, (string) $conv, null, $refused));
                self::assertSame(3, $queued, "$what: one row for each place");
                $outcomes[$o] = ['convs' => [$conv], 'live' => $conv, 'retired' => null, 'values' => [$conv => $value]];
                if ($refused) {
                    $world['refused'] = [$conv => true] + $world['refused'];
                    self::fixture("UPDATE 202_conversion_logs SET consent_withheld = 1 WHERE conv_id = $conv");
                }
                break;
            case 'replace':
            case 'rewrite':
                // A replacement takes the place of the row that counts; a row written anew follows one retired with nothing in its place.
                if (!isset($outcomes[$o]) || ($kind === 'replace') !== ($outcomes[$o]['live'] !== null)) {
                    return;
                }
                $conv = $world['nextConv']++;
                self::ledgerRow($conv, $value);
                $old = $outcomes[$o]['live'];
                $priors = $outcomes[$o]['convs'];
                $conn->transaction(static function () use ($outbox, $conv, $value, $old, $priors): void {
                    $outbox->queueReached(1, $conv, 100, 'Goal', $value, 'goal:1:' . $conv, (string) $conv);
                    if ($old !== null) {
                        $outbox->onReplaced(1, $old, $conv);
                    }
                    $outbox->onAnnouncedBefore(1, $conv, $priors);
                });
                $outcomes[$o]['convs'][] = $conv;
                $outcomes[$o]['values'][$conv] = $value;
                $outcomes[$o]['live'] = $conv;
                $outcomes[$o]['retired'] = null;
                break;
            case 'retire':
                // The engine's retirement, or the operator's delete; and either one again for a row already retired.
                $conv = $outcomes[$o]['live'] ?? $outcomes[$o]['retired'] ?? null;
                if ($conv === null) {
                    return;
                }
                $conn->transaction(static fn () => $outbox->onReplaced(1, $conv, null));
                $outcomes[$o]['live'] = null;
                $outcomes[$o]['retired'] = $conv;
                break;
            case 'revive':
                $conv = $outcomes[$o]['retired'] ?? null;
                if ($conv === null) {
                    return;
                }
                $conn->transaction(static fn () => $outbox->onRevived(1, $conv));
                $outcomes[$o]['live'] = $conv;
                $outcomes[$o]['retired'] = null;
                break;
            case 'refuse':
                $conv = $outcomes[$o]['live'] ?? null;
                if ($conv === null) {
                    return;
                }
                self::fixture("UPDATE 202_conversion_logs SET consent_withheld = 1 WHERE conv_id = $conv");
                $world['refused'] = [$conv => true] + $world['refused'];

                return;
            case 'send':
            case 'sendFor':
                $limit = 1 + $p[1] % 5;
                $only = $kind === 'sendFor' ? ($outcomes[$o]['convs'] ?? []) : null;
                $n = 0;
                $run = self::send($world, $limit, $only, static function (string $url) use ($p, &$n): string {
                    return self::ANSWERS[($p[2] + $p[3] * $n++) % count(self::ANSWERS)];
                });
                break;
            case 'settle':
                // Run dry: every network answers, and time passes until nothing waits.
                for ($round = 0; $round < 40; $round++) {
                    $world['now'] += 30000;
                    $out = self::send($world, 50, null, static fn (string $url): string => 'D');
                    self::rules($world, $before, "$what, round " . ($round + 1), $out);
                    $before = OutboxFacts::read(self::$db);
                    if (!in_array('pending', array_column($before, 'status'), true)) {
                        break;
                    }
                }
                self::heldIsTheLedgers($world, $before, $what);

                return;
        }
        $world['outcomes'] = $outcomes;
        self::rules($world, $before, $what, $run);
    }

    /**
     * The worker's run at the world's moment.
     *
     * @param list<int>|null $only
     * @param \Closure(string): string $answerOf one of ANSWERS for a fetch
     * @return array{out: ?array<string, int>, fetched: list<array{url: string, answer: string}>, limit: int, only: ?list<int>}
     */
    private static function send(\ArrayObject $world, int $limit, ?array $only, \Closure $answerOf): array
    {
        $now = $world['now'];
        $fetched = [];
        $outbox = self::outbox(self::$db, static fn (): int => $now, static function (string $url) use (&$fetched, $answerOf): PostbackResult {
            $answer = $answerOf($url);
            $fetched[] = ['url' => $url, 'answer' => $answer];

            return match ($answer) {
                'D' => PostbackResult::delivered(200),
                'F' => PostbackResult::failed('the network answered 503', 503),
                'N' => PostbackResult::failed('no answer'),
                'R' => PostbackResult::refused('an address the sender does not call'),
                'C' => throw new \RuntimeException('the worker died in the send'),
            };
        });
        $out = null;
        try {
            $out = $outbox->sendDue($limit, $only);
        } catch (\RuntimeException $e) {
            self::assertSame('the worker died in the send', $e->getMessage());
            self::assertSame('C', end($fetched)['answer']);
        }
        $net = $world['net'];
        foreach ($fetched as $fetch) {
            if ($fetch['answer'] === 'D') {
                $told = self::told($fetch['url']);
                $net[self::outcomeOf($world, $told['conv'])][$told['place']][] = $told;
            }
        }
        $world['net'] = $net;

        return ['out' => $out, 'fetched' => $fetched, 'limit' => $limit, 'only' => $only];
    }

    /**
     * What holds after every step.
     *
     * @param array<int, array<string, mixed>> $before
     * @param array{out: ?array<string, int>, fetched: list<array{url: string, answer: string}>, limit: int, only: ?list<int>}|null $run the worker's run, when the step was one
     */
    private static function rules(\ArrayObject $world, array $before, string $what, ?array $run): void
    {
        $now = $world['now'];
        $after = OutboxFacts::read(self::$db);
        OutboxFacts::now($after, ['sending'], !isset($world['forced']));
        $change = OutboxFacts::between($before, $after, $what);
        $became = static fn (string $to): int => count(array_filter($change['moves'], static fn (array $m): bool => $m[2] === $to));

        // One transaction records at most one amendment of a conversion at a place: the calls it makes each see what the one before recorded.
        $amended = [];
        foreach ($change['added'] as $id) {
            if ($after[$id]['kind'] !== NotificationOutbox::KIND_REACHED) {
                $key = $after[$id]['conv'] . ' at ' . self::placeOf($after[$id]);
                self::assertArrayNotHasKey($key, $amended, "$what: two amendments of conversion $key were recorded at once");
                $amended[$key] = true;
            }
        }
        if ($run === null) {
            self::assertSame([], $change['claimed'], "$what: a write on the request path counted a try");
            self::assertSame(0, $became('sent') + $became('failed'), "$what: a write on the request path ended a send");
        } else {
            self::assertSame([], $change['added'], "$what: the worker's run recorded a notification");
            // Every fetch is one claimed row's URL, and every claim is one fetch.
            $urls = array_map(static fn (int $id): string => $after[$id]['url'], $change['claimed']);
            $fetchedUrls = array_column($run['fetched'], 'url');
            sort($urls);
            sort($fetchedUrls);
            self::assertSame($urls, $fetchedUrls, "$what: the URLs fetched are the claimed rows'");
            self::assertLessThanOrEqual($run['limit'], count($run['fetched']), "$what: more fetches than the run's limit");
            $silent = [];
            foreach ($run['fetched'] as $fetch) {
                $told = self::told($fetch['url']);
                self::assertArrayNotHasKey($told['place'], $silent, "$what: a network that gave no answer was asked again in the same run");
                if ($fetch['answer'] === 'N') {
                    $silent[$told['place']] = true;
                }
                self::assertFalse($told['kind'] !== NotificationOutbox::KIND_RETRACTION && isset($world['refused'][$told['conv']]),
                    "$what: a {$told['kind']} went out for conversion {$told['conv']}, whose visitor refused consent");
                self::assertTrue($run['only'] === null || in_array($told['conv'], $run['only'], true), "$what: a row of a conversion the run was not given was sent");
            }
            foreach ($change['claimed'] as $id) {
                self::assertSame(['pending', true], [$before[$id]['status'], $before[$id]['next'] <= $now], "$what: notification $id was claimed, and it was not waiting and due");
                self::assertGreaterThanOrEqual($now + 60, $after[$id]['status'] === 'pending' ? $after[$id]['next'] : PHP_INT_MAX, "$what: notification $id is due again inside the first backoff");
            }
            // The fetch's answer is the row's end (CLAUDE.md #13). A URL two claimed rows share is skipped: which row a fetch was for is not known.
            foreach ($run['fetched'] as $fetch) {
                $rows = array_values(array_filter($change['claimed'], static fn (int $id): bool => $after[$id]['url'] === $fetch['url']));
                if (count($rows) !== 1) {
                    continue;
                }
                $row = $after[$rows[0]];
                if ($fetch['answer'] === 'C') {
                    $world['died'] = [$rows[0] => ($world['died'][$rows[0]] ?? 0) + 1] + $world['died'];
                }
                $spent = $row['attempts'] >= NotificationOutbox::MAX_ATTEMPTS;
                self::assertSame(match ($fetch['answer']) {
                    'D' => 'sent',
                    'R' => 'failed',
                    'F', 'N' => $spent ? 'failed' : 'pending',
                    'C' => 'pending',
                }, $row['status'], "$what: notification {$rows[0]} after its fetch was answered {$fetch['answer']} on try {$row['attempts']}");
                if ($fetch['answer'] === 'D') {
                    self::assertSame($now, $row['sent_at']);
                }
            }
            if ($run['out'] !== null) {
                $retrying = count(array_filter($change['claimed'], static fn (int $id): bool => $after[$id]['status'] === 'pending'));
                self::assertSame(
                    ['sent' => $became('sent'), 'failed' => $became('failed'), 'retrying' => $retrying, 'withheld' => $became('withheld')],
                    $run['out'],
                    "$what: the run says what it moved (CLAUDE.md #13)"
                );
            }
            self::assertSame(0, $became('cancelled') + $became('pending'), "$what: the worker's run cancelled or queued a row");
        }

        foreach ($after as $id => $row) {
            // A row still waiting has tries left, but for the ones a dead worker counted and never answered for.
            self::assertFalse($row['status'] === 'pending' && $row['attempts'] >= NotificationOutbox::MAX_ATTEMPTS + ($world['died'][$id] ?? 0),
                "$what: notification $id waits with {$row['attempts']} tries counted");
        }
        // A network is told `reached` once for one outcome.
        foreach ($world['net'] as $outcome => $places) {
            foreach ($places as $place => $told) {
                $reached = array_filter($told, static fn (array $t): bool => $t['kind'] === NotificationOutbox::KIND_REACHED);
                self::assertLessThanOrEqual(1, count($reached), "$what: network $place was told `reached` twice for outcome $outcome: " . json_encode(array_values($reached)));
            }
        }
    }

    /**
     * With nothing left waiting: each network holds, for each outcome, the
     * value of the ledger row that counts (nothing or 0 when none does).
     * Asked only where the outbox could tell the network: not at a place
     * with a suppressed amendment (no correction URL), nor where a row
     * ended failed or withheld.
     *
     * @param array<int, array<string, mixed>> $table
     */
    private static function heldIsTheLedgers(\ArrayObject $world, array $table, string $what): void
    {
        self::assertNotContains('pending', array_column($table, 'status'), "$what: the outbox did not run dry");
        foreach ($world['outcomes'] as $o => $outcome) {
            foreach (array_keys(self::PLACES) as $place) {
                $rows = array_filter($table, static fn (array $row): bool => in_array($row['conv'], $outcome['convs'], true) && self::placeOf($row) === $place);
                if (array_intersect(['failed', 'withheld', 'suppressed'], array_column($rows, 'status')) !== []) {
                    continue;
                }
                // SEQB-NO-14, catalogued and not fixed: nothing orders the rows of one outcome at one place, so a row
                // recorded earlier that is retried lands after a later one. Where that happened the network holds the
                // older word, and the rule below is not asked.
                $sent = array_filter($rows, static fn (array $row): bool => $row['status'] === 'sent');
                $latest = 0;
                $overtaken = false;
                foreach ($sent as $row) {
                    $overtaken = $overtaken || $row['sent_at'] < $latest;
                    $latest = max($latest, $row['sent_at']);
                }
                if ($overtaken) {
                    $world['known'] = ['SEQB-NO-14' => $world['known']['SEQB-NO-14'] + 1];
                    continue;
                }
                $told = $world['net'][$o][$place] ?? [];
                $held = $told === [] ? null : end($told)['value'];
                $truth = $outcome['live'] === null ? null : NotificationOutbox::money($outcome['values'][$outcome['live']]);
                $history = json_encode(array_map(static fn (array $t): string => $t['kind'] . ' ' . $t['conv'] . '=' . $t['value'], $told))
                    . ' rows ' . json_encode(array_map(static fn (array $r): string => $r['kind'] . ' ' . $r['conv'] . ' ' . $r['status'] . '/' . $r['attempts'], array_values($rows)));
                if ($truth === null) {
                    self::assertContains($held, [null, '0.00'], "$what: outcome $o counts nothing and network $place holds $held: $history");
                } else {
                    self::assertSame($truth, $held, "$what: outcome $o is worth $truth and network $place holds " . var_export($held, true) . ": $history");
                }
            }
        }
    }

    public function testSequencesOfAnnouncementsAmendmentsAndRunsKeepTheOutboxLawful(): void
    {
        Property::forAllSequences(
            'a notification moves only as NotificationStatus lists, a run answers for the rows it moved, a network is told `reached` once, and a dry outbox leaves each network holding the ledger\'s value',
            self::fresh(...),
            static fn (Randomizer $r, int $i): array => [$i === 0 ? 'create' : self::KINDS[$r->getInt(0, count(self::KINDS) - 1)], [$r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999)]],
            self::apply(...),
            150,
            30
        );
        $this->addToAssertionCount(1);
    }

    /** The generator reaches every state, and meets the catalogued counterexample: the sequences above are not vacuous. */
    public function testTheSequencesReachEveryStateAndTheKnownCounterexample(): void
    {
        $r = new Randomizer(new \Random\Engine\Mt19937(20261130));
        $seen = [];
        $known = 0;
        $world = self::fresh();
        for ($i = 0; $i < 2500; $i++) {
            if ($i % 50 === 0) {
                $known += $world['known']['SEQB-NO-14'];
                $world = self::fresh();
            }
            self::apply($world, [$i % 50 === 0 ? 'create' : self::KINDS[$r->getInt(0, count(self::KINDS) - 1)], [$r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999), $r->getInt(0, 999)]], $i);
            foreach (OutboxFacts::read(self::$db) as $row) {
                $seen[$row['kind'] . ' ' . $row['status']] = true;
            }
        }
        ksort($seen);
        self::assertSame([
            // Never `correction cancelled`: nothing stops a correction once recorded (SEQB-NO-14).
            'correction failed', 'correction pending', 'correction sent', 'correction suppressed', 'correction withheld',
            'reached cancelled', 'reached failed', 'reached pending', 'reached sent', 'reached withheld',
            'retraction cancelled', 'retraction failed', 'retraction pending', 'retraction sent', 'retraction suppressed',
        ], array_keys($seen));
        self::assertGreaterThan(0, $known, 'SEQB-NO-14 as catalogued: when this is 0 a row is no longer overtaken by a later one, and heldIsTheLedgers() can ask its rule everywhere');
    }

    /** Conversion 1000 announced at the three places, its rows of $kind then forced to a stored state. */
    private static function forced(string $kind, string $status, int $attempts, ?\Closure $between = null): \ArrayObject
    {
        $world = self::fresh();
        self::apply($world, ['create', [0, 0, 1, 0]], 0);
        if ($between !== null) {
            $between($world);
        }
        self::fixture("UPDATE 202_notification_pending SET status = '$status', attempts = $attempts, sent_at = " . ($status === 'sent' ? $world['now'] - 50 : 'NULL')
            . " WHERE kind = '$kind' AND url <> ''");
        $world['forced'] = true;

        return $world;
    }

    /** @return \Generator<array{status: string, attempts: int}> every stored state: the six cases and a value no case names, untried, tried, spent */
    private static function storedStates(): \Generator
    {
        foreach ([...NotificationStatus::values(), 'sending'] as $status) {
            foreach ([0, 1, NotificationOutbox::MAX_ATTEMPTS] as $attempts) {
                yield ['status' => $status, 'attempts' => $attempts];
            }
        }
    }

    /** @return array<string, array<string, list<array<string, mixed>>>> the rows by place and kind */
    private static function byPlace(): array
    {
        $out = [];
        foreach (OutboxFacts::read(self::$db) as $row) {
            $out[self::placeOf($row)][$row['kind'] . ' ' . $row['conv']][] = $row;
        }

        return $out;
    }

    /**
     * Retiring or replacing an outcome whose `reached` is in each stored
     * state: what onReplaced() does at each place is what
     * NotificationStatus::reachedOnRetirement() says, and what
     * retirementCountsSql() counted beforehand.
     */
    public function testRetiringAnOutcomeFromEveryStoredStateOfItsReached(): void
    {
        $domain = (static function (): \Generator {
            foreach (self::storedStates() as $state) {
                foreach (['retire', 'replace'] as $op) {
                    yield $state + ['op' => $op];
                }
            }
        })();
        $checked = Property::exhaust('a retirement settles each reached row as the shared predicate says', $domain, static function (array $case): void {
            $world = self::forced('reached', $case['status'], $case['attempts']);
            $fate = NotificationStatus::tryFrom($case['status'])?->reachedOnRetirement($case['attempts']) ?? NotificationStatus::RETIRED_RETRACT;
            $counted = self::$db->query('SELECT ' . NotificationStatus::retirementCountsSql() . " FROM 202_notification_pending WHERE conv_id = 1000 AND kind = 'reached'")->fetch_assoc();
            self::assertSame(
                ['cancel' => $fate === NotificationStatus::RETIRED_CANCEL ? '3' : '0', 'retract' => $fate === NotificationStatus::RETIRED_RETRACT ? '3' : '0'],
                $counted,
                'the SQL count is the PHP decision'
            );
            $before = OutboxFacts::read(self::$db);
            $conn = new Connection(self::$db);
            $outbox = self::writer(self::$db, $world['now']);
            if ($case['op'] === 'replace') {
                self::ledgerRow(1001, '7.50000');
            }
            $conn->transaction(static function () use ($outbox, $case): void {
                if ($case['op'] === 'replace') {
                    $outbox->queueReached(1, 1001, 100, 'Goal', '7.50000', 'goal:1:1001', '1001');
                }
                $outbox->onReplaced(1, 1000, $case['op'] === 'replace' ? 1001 : null);
            });
            OutboxFacts::between($before, OutboxFacts::read(self::$db), 'the retirement');
            $amendment = $case['op'] === 'replace' ? 'correction 1001' : 'retraction 1000';
            foreach (self::byPlace() as $place => $rows) {
                $reached = $rows['reached 1000'][0];
                $recorded = $rows[$amendment] ?? [];
                $corrects = self::PLACES[$place][3];
                self::assertSame(
                    $fate === NotificationStatus::RETIRED_CANCEL ? ['cancelled', 0] : [$case['status'], $case['attempts']],
                    [$reached['status'], $reached['attempts']],
                    "$place: the reached row"
                );
                self::assertCount($fate === NotificationStatus::RETIRED_RETRACT ? 1 : 0, $recorded, "$place: an amendment is recorded exactly when the row may have gone out");
                foreach ($recorded as $row) {
                    self::assertSame([$corrects ? 'pending' : 'suppressed', 0, 0], [$row['status'], $row['attempts'], $row['generation']], "$place: the amendment");
                }
                if ($case['op'] === 'replace') {
                    self::assertSame($fate === NotificationStatus::RETIRED_RETRACT ? 'cancelled' : 'pending', $rows['reached 1001'][0]['status'],
                        "$place: the replacement announces itself exactly where the old row never went out");
                }
            }
        });

        self::assertSame(7 * 3 * 2, $checked);
    }

    /**
     * Reviving an outcome whose retraction is in each stored state: stopped
     * where it never went out, answered by a correction where it may have,
     * and the correction is not due before a retrying retraction's send has ended.
     */
    public function testRevivingAnOutcomeFromEveryStoredStateOfItsRetraction(): void
    {
        $checked = Property::exhaust('a revival settles the open retraction by whether it may have gone out', self::storedStates(), static function (array $case): void {
            // Announced and sent everywhere, then retired: a retraction at A and B, a suppressed one at C.
            $world = self::forced('retraction', $case['status'], $case['attempts'], static function (\ArrayObject $world): void {
                self::fixture("UPDATE 202_notification_pending SET status = 'sent', attempts = 1, sent_at = " . ($world['now'] - 60) . " WHERE kind = 'reached'");
                self::apply($world, ['retire', [0, 0, 0, 0]], 1);
            });
            // As a claim five seconds ago left a retrying retraction: due again a backoff after it.
            $next = $world['now'] + 5 + NotificationOutbox::backoff(max(1, $case['attempts']));
            self::fixture("UPDATE 202_notification_pending SET next_attempt_at = $next WHERE kind = 'retraction' AND url <> ''");
            $world['now'] += 10;
            $before = OutboxFacts::read(self::$db);
            $outbox = self::writer(self::$db, $world['now']);
            (new Connection(self::$db))->transaction(static fn () => $outbox->onRevived(1, 1000));
            OutboxFacts::between($before, OutboxFacts::read(self::$db), 'the revival');
            $state = NotificationStatus::tryFrom($case['status']);
            foreach (self::byPlace() as $place => $rows) {
                $retraction = $rows['retraction 1000'][0];
                $corrections = $rows['correction 1000'] ?? [];
                self::assertSame(['sent', 1], [$rows['reached 1000'][0]['status'], $rows['reached 1000'][0]['attempts']], "$place: the reached that went out is left");
                if ($place === 'C') {
                    self::assertSame(['cancelled', []], [$retraction['status'], $corrections], 'C: a suppressed retraction never went out and is stopped');
                    continue;
                }
                $neverWentOut = $state === NotificationStatus::Suppressed || ($state === NotificationStatus::Pending && $case['attempts'] === 0);
                $stands = $state === NotificationStatus::Cancelled;
                self::assertSame(
                    match (true) {
                        $neverWentOut, $state === NotificationStatus::Pending => 'cancelled',
                        default => $case['status'],
                    },
                    $retraction['status'],
                    "$place: the retraction"
                );
                self::assertCount($neverWentOut || $stands ? 0 : 1, $corrections, "$place: a correction exactly when the retraction may have gone out");
                foreach ($corrections as $correction) {
                    $due = $state === NotificationStatus::Pending
                        ? max($world['now'], $next - NotificationOutbox::backoff($case['attempts']) + NotificationOutbox::backoff(1))
                        : $world['now'];
                    self::assertSame(['pending', $due, "https://" . self::PLACES[$place][2] . '/fix?conv=1000&v=4.00&k=correction&prev=0.00'], [$correction['status'], $correction['next'], $correction['url']],
                        "$place: the correction restores the value, after the retraction's send has ended");
                }
            }
        });

        self::assertSame(7 * 3, $checked);
    }

    /** Reviving an outcome whose `reached` is in each stored state and has no amendment: queued again only when it was stopped before any try. */
    public function testRevivingAnOutcomeFromEveryStoredStateOfItsReached(): void
    {
        $checked = Property::exhaust('a revival queues again only a reached stopped unsent', self::storedStates(), static function (array $case): void {
            $world = self::forced('reached', $case['status'], $case['attempts']);
            $world['now'] += 10;
            $before = OutboxFacts::read(self::$db);
            $outbox = self::writer(self::$db, $world['now']);
            (new Connection(self::$db))->transaction(static fn () => $outbox->onRevived(1, 1000));
            $after = OutboxFacts::read(self::$db);
            OutboxFacts::between($before, $after, 'the revival');
            self::assertCount(3, $after, 'no amendment is recorded');
            foreach ($after as $id => $row) {
                $again = $case['status'] === 'cancelled' && $case['attempts'] === 0;
                self::assertSame($again ? array_replace($before[$id], ['status' => 'pending', 'next' => $world['now'], 'error' => null]) : $before[$id], $row);
            }
        });

        self::assertSame(7 * 3, $checked);
    }

    /** The worker's run over a `reached` in each stored state, against each answer: only a waiting row is fetched, and it ends as its fetch did. */
    public function testTheWorkersRunFromEveryStoredState(): void
    {
        $domain = (static function (): \Generator {
            foreach (self::storedStates() as $state) {
                foreach (['D', 'F', 'N', 'R', 'C'] as $answer) {
                    yield $state + ['answer' => $answer];
                }
            }
        })();
        $checked = Property::exhaust('a run fetches only what waits, and the row ends as its fetch did', $domain, static function (array $case): void {
            $world = self::forced('reached', $case['status'], $case['attempts']);
            $world['now'] += 10;
            $before = OutboxFacts::read(self::$db);
            // Waiting with every try counted is where a worker's death in the eighth send leaves a row.
            $world['died'] = array_fill_keys(array_keys($before), 1);
            $run = self::send($world, 10, null, static fn (string $url): string => $case['answer']);
            self::rules($world, $before, "a run over {$case['status']}/{$case['attempts']} answered {$case['answer']}", $run);
            $waiting = $case['status'] === 'pending';
            // No answer from a host ends the run for that host; the worker's death ends the run.
            self::assertCount($waiting ? ($case['answer'] === 'C' ? 1 : 3) : 0, $run['fetched']);
            if (!$waiting) {
                self::assertSame($before, OutboxFacts::read(self::$db), 'a row that does not wait is not written');
            }
        });

        self::assertSame(7 * 3 * 5, $checked);
    }
}
