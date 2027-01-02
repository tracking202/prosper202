<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Database\Connection;

/**
 * What a conversion is worth to multi-touch attribution: its recorded
 * amount net of the reversals naming it (plan §6.5), or nothing.
 *
 * One rule, read by both sides of MTA: the worker splits this amount into
 * credits, and every read that shows a conversion's amount beside those
 * credits (the journey drill-down, the recent conversions) shows this
 * amount. Two implementations would drift, and a $10 sale reversed by $4
 * would read $10 over columns that each sum to $6.
 */
final class CountedAmount
{
    /** The conversion columns the rule reads, which a caller's row must carry. */
    private const COLUMNS = ['conv_id', 'click_payout', 'payable', 'deleted', 'superseded_reason', 'reverses_conv_id'];

    private function __construct()
    {
    }

    /**
     * The amount in units, or null when the conversion does not count: not
     * payable, deleted, superseded, itself a reversal, or reversed down to
     * nothing. A partial reversal leaves the remainder.
     *
     * @param array<string, mixed> $row a 202_conversion_logs row with conv_id,
     *        click_payout, payable, deleted, superseded_reason and reverses_conv_id
     * @param bool $primary read the reversals from the primary (the worker,
     *        inside its transaction) rather than a read connection
     * @param int|null $asOf count only the reversals recorded at or before
     *        this time (a look back at what was known then); null for all
     */
    public static function of(Connection $conn, array $row, bool $primary = false, ?int $asOf = null): ?int
    {
        foreach (self::COLUMNS as $column) {
            if (!array_key_exists($column, $row)) {
                throw new \InvalidArgumentException(
                    'the conversion row has no ' . $column . ' column, which the counted amount reads'
                );
            }
        }
        $superseded = $row['superseded_reason'] !== null && $row['superseded_reason'] !== '';
        $reversal = $row['reverses_conv_id'] !== null;
        if ($reversal || $superseded || (int) $row['payable'] !== 1 || (int) $row['deleted'] !== 0) {
            return null;
        }
        $amount = Amount::toUnits((string) $row['click_payout']);

        // The rows ClickValueCalculator nets: a reversal counts only when it
        // is payable and not deleted, like every other ledger row.
        $sql = 'SELECT click_payout FROM 202_conversion_logs WHERE reverses_conv_id = ? AND deleted = 0 AND payable = 1'
            . ($asOf === null ? '' : ' AND conv_time <= ?');
        $stmt = $primary ? $conn->prepareWrite($sql) : $conn->prepareRead($sql);
        $conn->bind($stmt, $asOf === null ? 'i' : 'ii', $asOf === null ? [(int) $row['conv_id']] : [(int) $row['conv_id'], $asOf]);
        $reversals = $conn->fetchAll($stmt);
        foreach ($reversals as $r) {
            $amount += Amount::toUnits((string) $r['click_payout']);
        }
        if ($reversals !== [] && $amount <= 0) {
            return null;
        }

        return $amount;
    }

    /**
     * of() for many rows in one read of their reversals: conv_id => amount or
     * null, each counting only the reversals recorded at or before its own
     * time in $asOf (conv_id => time; absent for all).
     *
     * @param list<array<string, mixed>> $rows as for of()
     * @param array<int, int> $asOf
     * @return array<int, ?int>
     */
    public static function ofMany(Connection $conn, array $rows, bool $primary = false, array $asOf = []): array
    {
        $out = [];
        $live = [];
        foreach ($rows as $row) {
            foreach (self::COLUMNS as $column) {
                if (!array_key_exists($column, $row)) {
                    throw new \InvalidArgumentException(
                        'the conversion row has no ' . $column . ' column, which the counted amount reads'
                    );
                }
            }
            $id = (int) $row['conv_id'];
            $superseded = $row['superseded_reason'] !== null && $row['superseded_reason'] !== '';
            if ($row['reverses_conv_id'] !== null || $superseded || (int) $row['payable'] !== 1 || (int) $row['deleted'] !== 0) {
                $out[$id] = null;
                continue;
            }
            $live[$id] = Amount::toUnits((string) $row['click_payout']);
        }
        $reversals = [];
        foreach (array_chunk(array_keys($live), 500) as $ids) {
            $sql = 'SELECT reverses_conv_id, click_payout, conv_time FROM 202_conversion_logs WHERE reverses_conv_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ') AND deleted = 0 AND payable = 1';
            $stmt = $primary ? $conn->prepareWrite($sql) : $conn->prepareRead($sql);
            $conn->bind($stmt, str_repeat('i', count($ids)), $ids);
            foreach ($conn->fetchAll($stmt) as $r) {
                $reversals[(int) $r['reverses_conv_id']][] = $r;
            }
        }
        foreach ($live as $id => $amount) {
            $counted = [];
            foreach ($reversals[$id] ?? [] as $r) {
                if (!isset($asOf[$id]) || (int) $r['conv_time'] <= $asOf[$id]) {
                    $counted[] = $r;
                }
            }
            foreach ($counted as $r) {
                $amount += Amount::toUnits((string) $r['click_payout']);
            }
            $out[$id] = $counted !== [] && $amount <= 0 ? null : $amount;
        }

        return $out;
    }

    /**
     * of() in SQL, for a read that sums many conversions at once: the
     * counted amount of the 202_conversion_logs row aliased `$row`, 0 where
     * of() answers null — including a row that is not there (a LEFT JOIN
     * that found nothing). The same rule, so a report summing this and one
     * reading of() agree; ConversionLedgerIntegrationTest runs both over the
     * same rows. The read must also join reversalsJoin($row).
     */
    public static function sql(string $row): string
    {
        return 'COALESCE(' . self::sqlOrNull($row) . ', 0)';
    }

    /**
     * of() in SQL as it answers: the counted amount, or NULL where of()
     * answers null, so a read can tell a conversion that does not count from
     * one that counts for 0 (the offline conversion files send the second and
     * not the first). sql() is this with 0 for NULL. The read must also join
     * reversalsJoin($row).
     */
    public static function sqlOrNull(string $row): string
    {
        $r = self::reversalsAlias($row);
        $sum = "$row.click_payout + COALESCE($r.amount, 0)";

        return "(CASE WHEN $row.conv_id IS NULL OR $row.reverses_conv_id IS NOT NULL"
            . " OR ($row.superseded_reason IS NOT NULL AND $row.superseded_reason <> '')"
            . " OR $row.payable <> 1 OR $row.deleted <> 0 THEN NULL"
            . " WHEN COALESCE($r.n, 0) > 0 AND $sum <= 0 THEN NULL"
            . " ELSE $sum END)";
    }

    /**
     * The join sql() and sqlOrNull() read the row's live reversals from, to
     * follow the join or FROM that names `$row`: every live reversal summed
     * once per sale it reverses, then matched by key. A per-conversion
     * subquery here read the whole ledger for each conversion on MariaDB 11,
     * which ignores MySQL's index hints (M4R1); this is one read either way.
     */
    public static function reversalsJoin(string $row): string
    {
        $r = self::reversalsAlias($row);

        return "LEFT JOIN (SELECT user_id, reverses_conv_id, COUNT(*) AS n, SUM(click_payout) AS amount"
            . ' FROM 202_conversion_logs WHERE reverses_conv_id IS NOT NULL AND deleted = 0 AND payable = 1'
            . " GROUP BY user_id, reverses_conv_id) $r ON $r.reverses_conv_id = $row.conv_id AND $r.user_id = $row.user_id";
    }

    private static function reversalsAlias(string $row): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $row) !== 1) {
            throw new \InvalidArgumentException('not a table alias: ' . $row);
        }

        return $row . '_r';
    }

    /**
     * The fields a read shows for a conversion's amount: `amount`, what it
     * counts for (what its credits sum to; 0 when it does not count),
     * `recorded_amount`, the row's own amount, and `counted`.
     *
     * @param array<string, mixed> $row as for of()
     * @return array{amount: string, recorded_amount: string, counted: bool}
     */
    public static function fields(Connection $conn, array $row): array
    {
        $units = self::of($conn, $row);

        return [
            'amount' => Amount::fromUnits($units ?? 0),
            'recorded_amount' => Amount::fromUnits(Amount::toUnits((string) $row['click_payout'])),
            'counted' => $units !== null,
        ];
    }
}
