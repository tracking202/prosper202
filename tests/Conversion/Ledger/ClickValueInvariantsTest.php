<?php

declare(strict_types=1);

namespace Tests\Conversion\Ledger;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ClickValue;
use Prosper202\Conversion\Ledger\ClickValueCalculator;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Conversion\Ledger\LedgerRow;
use Prosper202\Conversion\Ledger\PayoutMode;
use Prosper202\Conversion\Ledger\SupersededReason;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * What every reader of a click's value relies on and ClickValueCalculator
 * states nowhere in one place (documentation/invariants/money.md, MONEY-05
 * to MONEY-09): the value is the sum of the rows that count, what was
 * written is a fixed point of the next recompute, the stored marks say which
 * rows count (the reports read them, not the calculator), and the order rows
 * arrive in changes nothing.
 *
 * Every click of up to three rows over the alphabet below is run, and
 * larger ones are generated. A row's amount is a power of two of its own,
 * and a reversal's is its target's negated.
 */
final class ClickValueInvariantsTest extends TestCase
{
    private const STATES = ['live', 'deleted', 'unpayable'];
    private const KINDS = ['plain', 'upload1', 'upload2', 'baseline'];
    private const REASONS = [null, SupersededReason::PRE_LEDGER, SupersededReason::REPLACE];

    /**
     * @param array{state: string, kind: string, reverses: ?int, reason: ?SupersededReason} $spec
     */
    private static function row(int $id, array $spec): LedgerRow
    {
        return new LedgerRow(
            convId: $id,
            // A reversal is its target's amount negated, so a sale reversed is a lead worth 0.
            amountUnits: $spec['reverses'] === null ? 1 << ($id - 1) : -(1 << ($spec['reverses'] - 1)),
            payable: $spec['state'] !== 'unpayable',
            deleted: $spec['state'] === 'deleted',
            reversesConvId: $spec['reverses'],
            source: match ($spec['kind']) {
                'upload1', 'upload2' => ConversionSource::REVENUE_UPLOAD,
                'baseline' => ConversionSource::LEGACY_BASELINE,
                default => ConversionSource::API,
            },
            batchId: match ($spec['kind']) {
                // The later batch on the earlier row too: batches order by their id.
                'upload1' => 7,
                'upload2' => 3,
                default => null,
            },
            supersededReason: $spec['reason'],
            supersededBy: $spec['reason'] === null ? null : 99,
        );
    }

    /**
     * Every click of exactly $n rows: each row any state, kind and stored
     * mark, reversing nothing or any earlier row.
     *
     * @return iterable<list<LedgerRow>>
     */
    private static function clicks(int $n, array $reasons = self::REASONS, array $states = self::STATES, array $kinds = self::KINDS): iterable
    {
        $build = static function (int $id, array $rows) use (&$build, $n, $reasons, $states, $kinds): iterable {
            if ($id > $n) {
                yield $rows;
                return;
            }
            foreach ($states as $state) {
                foreach ($kinds as $kind) {
                    foreach ($reasons as $reason) {
                        for ($reverses = 0; $reverses < $id; $reverses++) {
                            $next = $rows;
                            $next[] = self::row($id, [
                                'state' => $state, 'kind' => $kind, 'reason' => $reason,
                                'reverses' => $reverses === 0 ? null : $reverses,
                            ]);
                            yield from $build($id + 1, $next);
                        }
                    }
                }
            }
        };

        yield from $build(1, []);
    }

    private static function live(LedgerRow $r): bool
    {
        return !$r->deleted && $r->payable;
    }

    /**
     * Rules 1 to 5 of ClickValueCalculator's docblock, written from the
     * rules and not from its code: sets, no running state.
     *
     * @param list<LedgerRow> $rows
     * @return array{counted: list<int>, lead: bool, value: ?int}
     */
    private static function byTheRules(array $rows, PayoutMode $mode): array
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r->convId] = $r;
        }
        $candidates = array_filter($byId, static fn (LedgerRow $r): bool => self::live($r) && $r->reversesConvId === null
            && ($r->supersededReason === null || $r->supersededReason->isDerived()));

        $uploads = array_filter($candidates, static fn (LedgerRow $r): bool => $r->source === ConversionSource::REVENUE_UPLOAD);
        $batch = [];
        $remaining = $candidates;
        if ($uploads !== []) {
            $newest = max(array_map(static fn (LedgerRow $r): int => (int) $r->batchId, $uploads));
            $batch = array_filter($uploads, static fn (LedgerRow $r): bool => $r->batchId === $newest);
            $first = min(array_keys($batch));
            $remaining = array_filter($candidates, static fn (LedgerRow $r): bool => isset($batch[$r->convId])
                || ($r->source !== ConversionSource::REVENUE_UPLOAD && $r->convId > $first));
        }

        $winners = $remaining;
        if ($mode === PayoutMode::REPLACE && $remaining !== []) {
            $latest = max(array_keys($remaining));
            $winners = isset($batch[$latest]) ? $batch : [$latest => $remaining[$latest]];
        }

        $baselineCounts = array_filter($winners, static fn (LedgerRow $r): bool => $r->source === ConversionSource::LEGACY_BASELINE) !== [];
        $counted = array_keys($winners);
        foreach ($byId as $r) {
            if (!self::live($r) || $r->reversesConvId === null) {
                continue;
            }
            $target = $byId[$r->reversesConvId] ?? null;
            if (isset($winners[$r->reversesConvId])
                || ($baselineCounts && $target !== null && !$target->deleted && $target->supersededReason === SupersededReason::PRE_LEDGER)) {
                $counted[] = $r->convId;
            }
        }
        sort($counted);
        $value = array_sum(array_map(static fn (int $id): int => $byId[$id]->amountUnits, $counted));

        return ['counted' => $counted, 'lead' => $winners !== [], 'value' => $winners !== [] ? $value : null];
    }

    /**
     * The rows as MysqlConversionLedger::recompute() leaves them: every row
     * without a fixed mark takes the derived mark the value names, or none.
     *
     * @param list<LedgerRow> $rows
     * @return list<LedgerRow>
     */
    private static function asWritten(array $rows, ClickValue $value): array
    {
        return array_map(static function (LedgerRow $r) use ($value): LedgerRow {
            if ($r->hasFixedSupersession()) {
                return $r;
            }
            $want = $value->derivedSupersessions[$r->convId] ?? null;

            return new LedgerRow(
                $r->convId, $r->amountUnits, $r->payable, $r->deleted, $r->reversesConvId, $r->source, $r->batchId,
                $want['reason'] ?? null, $want['by'] ?? null
            );
        }, $rows);
    }

    /**
     * LedgerReportSql::countedPredicate() read as PHP, over one click's rows.
     * A transcription: LedgerMoneyInvariantsIntegrationTest runs the SQL.
     *
     * @param list<LedgerRow> $rows
     * @return list<int>
     */
    private static function countedByTheStoredMarks(array $rows): array
    {
        $unsuperseded = static fn (LedgerRow $r): bool => $r->supersededReason === null;
        $baseline = array_filter($rows, static fn (LedgerRow $b): bool => $b->source === ConversionSource::LEGACY_BASELINE
            && $b->reversesConvId === null && self::live($b) && $unsuperseded($b)) !== [];
        $counted = [];
        foreach ($rows as $r) {
            if (!self::live($r)) {
                continue;
            }
            if ($r->reversesConvId === null) {
                if ($unsuperseded($r)) {
                    $counted[] = $r->convId;
                }
                continue;
            }
            foreach ($rows as $t) {
                if ($t->convId === $r->reversesConvId && $t->reversesConvId === null && self::live($t)
                    && ($unsuperseded($t) || ($t->supersededReason === SupersededReason::PRE_LEDGER && $baseline))) {
                    $counted[] = $r->convId;
                    break;
                }
            }
        }
        sort($counted);

        return $counted;
    }

    /**
     * A pre-ledger row is what the upgrade marked: payable, and no reversal
     * (both columns came with the ledger, at their defaults). Outside that,
     * the calculator nets a reversal of an unpayable or reversing pre-ledger
     * row and the SQL does not; no writer makes such a row.
     *
     * @param list<LedgerRow> $rows
     */
    private static function preLedgerRowsAreAsTheUpgradeLeftThem(array $rows): bool
    {
        foreach ($rows as $r) {
            if ($r->supersededReason === SupersededReason::PRE_LEDGER && (!$r->payable || $r->reversesConvId !== null)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<LedgerRow> $rows */
    private static function holds(array $rows): void
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r->convId] = $r;
        }
        $counted = [];
        foreach (PayoutMode::cases() as $mode) {
            $value = ClickValueCalculator::calculate($rows, $mode);
            $rules = self::byTheRules($rows, $mode);
            $ids = array_keys($value->counted);
            $counted[$mode->value] = $ids;

            // MONEY-05: the rules, and the value is the sum of what counts.
            self::assertSame($rules['counted'], $ids, $mode->value . ': the rows that count');
            self::assertSame($rules['lead'], $value->lead, $mode->value . ': lead');
            self::assertSame($rules['value'], $value->valueUnits, $mode->value . ': value');
            $sum = 0;
            $sales = [];
            foreach ($ids as $id) {
                $sum += $byId[$id]->amountUnits;
                if ($byId[$id]->reversesConvId === null) {
                    $sales[] = $byId[$id];
                }
            }
            self::assertSame($value->lead ? $sum : null, $value->valueUnits, $mode->value . ': value is the sum of the counted rows');
            self::assertSame($sales !== [], $value->lead, $mode->value . ': a lead is a counted row that is no reversal');
            self::assertSame([], array_intersect(array_keys($value->derivedSupersessions), $ids), $mode->value . ': a superseded row counts');

            // MONEY-06: replace pays one entity, a row or one upload batch.
            if ($mode === PayoutMode::REPLACE && count($sales) > 1) {
                $batches = array_unique(array_map(static fn (LedgerRow $r): ?int => $r->batchId, $sales));
                self::assertTrue(count($batches) === 1 && $batches[0] !== null, 'replace counts more than one entity');
            }

            // MONEY-07: what was written is where the next recompute stands.
            $written = self::asWritten($rows, $value);
            $again = ClickValueCalculator::calculate($written, $mode);
            self::assertEquals($value, $again, $mode->value . ': a second recompute changes the answer');
            self::assertSame($ids, array_keys(ClickValueCalculator::countedAsStored($written)), $mode->value . ': countedAsStored() after the write');

            // MONEY-08: the reports' reading of the stored marks is the calculator's.
            if (self::preLedgerRowsAreAsTheUpgradeLeftThem($rows)) {
                self::assertSame($ids, self::countedByTheStoredMarks($written), $mode->value . ': the stored marks, read as the reports read them');
            }

            // MONEY-09: the order rows are handed over in changes nothing.
            self::assertEquals($value, ClickValueCalculator::calculate(array_reverse($rows), $mode), $mode->value . ': order of the rows');
        }
        // MONEY-06: replace never counts a row accumulate leaves out.
        self::assertSame([], array_diff($counted['replace'], $counted['accumulate']), 'replace counts a row accumulate does not');
    }

    public function testEveryClickOfUpToThreeRows(): void
    {
        $checked = 0;
        foreach ([1, 2, 3] as $n) {
            $checked += Property::exhaust(
                "a click of $n rows: value, fixed point, stored marks, order",
                self::clicks($n),
                self::holds(...)
            );
        }
        // 36 states of row one, 72 of row two, 108 of row three.
        self::assertSame(36 + 36 * 72 + 36 * 72 * 108, $checked);
    }

    /** The goal engine's marks are fixed as PRE_LEDGER is, and net nothing. */
    public function testEveryClickOfTwoRowsWithEveryStoredReason(): void
    {
        $reasons = [null, ...SupersededReason::cases()];
        $checked = Property::exhaust('a click of 2 rows, every stored reason', self::clicks(2, $reasons), self::holds(...));
        self::assertSame((3 * 4 * 6) * (3 * 4 * 6 * 2), $checked);
    }

    /**
     * Three rows are what the netting against a baseline takes (the
     * baseline, a marked sale, its reversal): every stored reason on each,
     * over plain and baseline rows, live or deleted.
     */
    public function testEveryClickOfThreePlainOrBaselineRowsWithEveryStoredReason(): void
    {
        $reasons = [null, ...SupersededReason::cases()];
        $checked = Property::exhaust(
            'a click of 3 plain or baseline rows, every stored reason',
            self::clicks(3, $reasons, ['live', 'deleted'], ['plain', 'baseline']),
            self::holds(...)
        );
        self::assertSame((2 * 2 * 6) * (2 * 2 * 6 * 2) * (2 * 2 * 6 * 3), $checked);
    }

    public function testGeneratedClicksOfUpToTenRows(): void
    {
        Property::forAll(
            'a generated click: value, fixed point, stored marks, order',
            static function (Randomizer $r): array {
                $reasons = [null, null, null, ...SupersededReason::cases()];
                $rows = [];
                for ($n = $r->getInt(4, 10), $id = 1; $id <= $n; $id++) {
                    $rows[] = self::row($id, [
                        'state' => self::STATES[$r->getInt(0, 9) < 7 ? 0 : $r->getInt(1, 2)],
                        'kind' => self::KINDS[max(0, $r->getInt(-3, 3))],
                        'reason' => $reasons[$r->getInt(0, count($reasons) - 1)],
                        'reverses' => $id > 1 && $r->getInt(0, 2) === 0 ? $r->getInt(1, $id - 1) : null,
                    ]);
                }

                return $rows;
            },
            self::holds(...),
            400
        );
    }
}
