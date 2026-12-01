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
 * states nowhere in one place (documentation/invariants/money.md, MONEY-07
 * to MONEY-11): the value is the sum of the rows that count, what was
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

    /**
     * Rules 1 to 5 of ClickValueCalculator's docblock, written from the
     * rules and not from its code: sets, no running state.
     *
     * @param list<LedgerRow> $rows
     * @return array<string, array{counted: list<int>, lead: bool, value: ?int}> by PayoutMode value
     */
    private static function byTheRules(array $rows): array
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r->convId] = $r;
        }
        $candidates = [];
        $newest = null;
        foreach ($byId as $id => $r) {
            if ((!$r->deleted && $r->payable) && $r->reversesConvId === null && ($r->supersededReason === null || $r->supersededReason->isDerived())) {
                $candidates[$id] = $r;
                if ($r->source === ConversionSource::REVENUE_UPLOAD && ($newest === null || $r->batchId > $newest)) {
                    $newest = $r->batchId;
                }
            }
        }

        $batch = [];
        $remaining = $candidates;
        if ($newest !== null) {
            foreach ($candidates as $id => $r) {
                if ($r->source === ConversionSource::REVENUE_UPLOAD && $r->batchId === $newest) {
                    $batch[$id] = $r;
                }
            }
            $first = min(array_keys($batch));
            $remaining = [];
            foreach ($candidates as $id => $r) {
                if (isset($batch[$id]) || ($r->source !== ConversionSource::REVENUE_UPLOAD && $id > $first)) {
                    $remaining[$id] = $r;
                }
            }
        }

        $answers = [];
        foreach (PayoutMode::cases() as $mode) {
            $winners = $remaining;
            if ($mode === PayoutMode::REPLACE && $remaining !== []) {
                $latest = max(array_keys($remaining));
                $winners = isset($batch[$latest]) ? $batch : [$latest => $remaining[$latest]];
            }

            $baselineCounts = false;
            foreach ($winners as $r) {
                $baselineCounts = $baselineCounts || $r->source === ConversionSource::LEGACY_BASELINE;
            }
            $counted = array_keys($winners);
            foreach ($byId as $r) {
                if (!(!$r->deleted && $r->payable) || $r->reversesConvId === null) {
                    continue;
                }
                $target = $byId[$r->reversesConvId] ?? null;
                if (isset($winners[$r->reversesConvId])
                    || ($baselineCounts && $target !== null && !$target->deleted && $target->supersededReason === SupersededReason::PRE_LEDGER)) {
                    $counted[] = $r->convId;
                }
            }
            sort($counted);
            $value = 0;
            foreach ($counted as $id) {
                $value += $byId[$id]->amountUnits;
            }
            $answers[$mode->value] = ['counted' => $counted, 'lead' => $winners !== [], 'value' => $winners !== [] ? $value : null];
        }

        return $answers;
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
        $written = [];
        foreach ($rows as $r) {
            $want = $r->hasFixedSupersession() ? null : ($value->derivedSupersessions[$r->convId] ?? null);
            $written[] = $r->hasFixedSupersession()
                || (($want['reason'] ?? null) === $r->supersededReason && ($want['by'] ?? null) === $r->supersededBy)
                ? $r
                : new LedgerRow(
                    $r->convId, $r->amountUnits, $r->payable, $r->deleted, $r->reversesConvId, $r->source, $r->batchId,
                    $want['reason'] ?? null, $want['by'] ?? null
                );
        }

        return $written;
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
        $baseline = false;
        foreach ($rows as $b) {
            if ($b->source === ConversionSource::LEGACY_BASELINE && $b->reversesConvId === null && (!$b->deleted && $b->payable)
                && $b->supersededReason === null) {
                $baseline = true;
            }
        }
        $counted = [];
        foreach ($rows as $r) {
            if (!(!$r->deleted && $r->payable)) {
                continue;
            }
            if ($r->reversesConvId === null) {
                if ($r->supersededReason === null) {
                    $counted[] = $r->convId;
                }
                continue;
            }
            foreach ($rows as $t) {
                if ($t->convId === $r->reversesConvId && $t->reversesConvId === null && (!$t->deleted && $t->payable)
                    && ($t->supersededReason === null || ($t->supersededReason === SupersededReason::PRE_LEDGER && $baseline))) {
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

    /*
     * The checks below ask assertSame() and assertEquals() only when the two
     * sides differ: the domains run to hundreds of thousands of clicks, and
     * building an assertion for every one was most of the run.
     */

    private static function identical(ClickValue $a, ClickValue $b): bool
    {
        return $a->lead === $b->lead && $a->valueUnits === $b->valueUnits
            && $a->counted === $b->counted && $a->derivedSupersessions === $b->derivedSupersessions;
    }

    /** assertEquals() on two values, asked only when they are not identical. */
    private static function equal(ClickValue $expected, ClickValue $actual, string $mode, string $what): void
    {
        if (!self::identical($expected, $actual)) {
            self::assertEquals($expected, $actual, "$mode: $what");
        }
    }

    /** @param list<LedgerRow> $rows */
    private static function holds(array $rows): void
    {
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r->convId] = $r;
        }
        $asTheUpgradeLeftThem = self::preLedgerRowsAreAsTheUpgradeLeftThem($rows);
        $counted = [];
        $byTheRules = self::byTheRules($rows);
        foreach (PayoutMode::cases() as $mode) {
            $m = $mode->value;
            $value = ClickValueCalculator::calculate($rows, $mode);
            $rules = $byTheRules[$m];
            $ids = array_keys($value->counted);
            $counted[$m] = $ids;

            // MONEY-07: the rules, and the value is the sum of what counts.
            if ($rules['counted'] !== $ids) {
                self::assertSame($rules['counted'], $ids, $m . ': the rows that count');
            }
            if ($rules['lead'] !== $value->lead) {
                self::assertSame($rules['lead'], $value->lead, $m . ': lead');
            }
            if ($rules['value'] !== $value->valueUnits) {
                self::assertSame($rules['value'], $value->valueUnits, $m . ': value');
            }
            $sum = 0;
            $sales = [];
            foreach ($ids as $id) {
                $sum += $byId[$id]->amountUnits;
                if ($byId[$id]->reversesConvId === null) {
                    $sales[] = $byId[$id];
                }
            }
            if (($value->lead ? $sum : null) !== $value->valueUnits) {
                self::assertSame($value->lead ? $sum : null, $value->valueUnits, $m . ': value is the sum of the counted rows');
            }
            if (($sales !== []) !== $value->lead) {
                self::assertSame($sales !== [], $value->lead, $m . ': a lead is a counted row that is no reversal');
            }
            if ([] !== array_intersect(array_keys($value->derivedSupersessions), $ids)) {
                self::assertSame([], array_intersect(array_keys($value->derivedSupersessions), $ids), $m . ': a superseded row counts');
            }

            // MONEY-08: replace pays one entity, a row or one upload batch.
            if ($mode === PayoutMode::REPLACE && count($sales) > 1) {
                $batches = array_unique(array_map(static fn (LedgerRow $r): ?int => $r->batchId, $sales));
                self::assertTrue(count($batches) === 1 && $batches[0] !== null, 'replace counts more than one entity');
            }

            // MONEY-09 and MONEY-11 in one recompute: the rows as written,
            // handed over in reverse, give the answer again. (Rows the write
            // leaves as they were are the same objects, so a click the write
            // does not change is its own rows reversed.) Only a failure asks
            // the two apart, to name which one broke.
            $written = self::asWritten($rows, $value);
            $again = ClickValueCalculator::calculate(array_reverse($written), $mode);
            if (!self::identical($value, $again)) {
                self::equal($value, ClickValueCalculator::calculate($rows === $written ? array_reverse($rows) : $written, $mode), $m,
                    $rows === $written ? 'order of the rows' : 'a second recompute changes the answer');
                self::equal($value, ClickValueCalculator::calculate(array_reverse($rows), $mode), $m, 'order of the rows');
                self::equal($value, $again, $m, 'the rows as written, in reverse order');
            }
            if ($ids !== array_keys(ClickValueCalculator::countedAsStored($written))) {
                self::assertSame($ids, array_keys(ClickValueCalculator::countedAsStored($written)), $m . ': countedAsStored() after the write');
            }

            // MONEY-10: the reports' reading of the stored marks is the calculator's.
            if ($asTheUpgradeLeftThem) {
                if ($ids !== self::countedByTheStoredMarks($written)) {
                    self::assertSame($ids, self::countedByTheStoredMarks($written), $m . ': the stored marks, read as the reports read them');
                }
            }
        }
        // MONEY-08: replace never counts a row accumulate leaves out.
        if ([] !== array_diff($counted['replace'], $counted['accumulate'])) {
            self::assertSame([], array_diff($counted['replace'], $counted['accumulate']), 'replace counts a row accumulate does not');
        }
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
            100
        );
    }
}
