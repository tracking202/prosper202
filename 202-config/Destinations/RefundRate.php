<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Conversion\Ledger\IngestionTime;
use Prosper202\Learning\Backtest;
use Prosper202\Learning\Candidate;
use Prosper202\Learning\LearnedSetting;
use Prosper202\Learning\LearningContext;
use Prosper202\Learning\LearningOutOfTime;
use Prosper202\Learning\Subject;

/**
 * The share of a sale's value an account's sales lose to refunds, for the
 * destinations whose platform takes no correction (Meta, TikTok, LinkedIn,
 * ChatGPT Ads): a sale goes at its expected kept value, net of the refunds
 * already recorded times one minus this rate.
 *
 * Learned from the account's own sales once they are old enough for their
 * refunds to be in (MATURE_UNITS), as the mean share of each sale refunded,
 * so sales in different currencies weigh alike. The backtest refits at each
 * of the past BACKTEST_UNITS 30-day units with the currently standing sales
 * and refunds whose ingestion was recorded by its start, and scores the next
 * unit's actual share. Rows with unknown ingestion dates stay in the current
 * fit and in measured outcomes. The expert
 * default is no haircut: an account that has shown no refunds is not
 * assumed to have them. A destination's refund_rate setting replaces both.
 */
final class RefundRate implements LearnedSetting
{
    public const KEY = 'refund_rate';
    /** The destination setting that fixes the rate (0 to MAX); absent, the account's is used. */
    public const SETTING = 'refund_rate';
    public const MAX = 0.9;
    public const UNIT_SECONDS = 30 * 86400;
    /** A sale's refunds are taken as in once it is this many units old. */
    public const MATURE_UNITS = 2;
    /** The units of mature sales a rate is fitted on. */
    public const TRAIN_UNITS = 12;
    public const BACKTEST_UNITS = 12;
    /** Fewer sales than this fit nothing: the default stands. */
    public const MIN_TRAIN_SALES = 30;
    /** A backtest unit with fewer sales is not scored. */
    public const MIN_UNIT_SALES = 5;
    private const WINDOW_UNITS = self::MATURE_UNITS + self::BACKTEST_UNITS + self::TRAIN_UNITS + 1;

    private const UNKNOWN_INGESTION = -1;

    /** @var \WeakMap<LearningContext, array{sales: array<int, array<int, int>>, refunded: array<int, array<int, float>>}> */
    private \WeakMap $data;

    public function __construct()
    {
        $this->data = new \WeakMap();
    }

    /**
     * A stated rate: a number from 0 to MAX. Anything else is refused,
     * never read as no rate.
     *
     * @throws DestinationInputException
     */
    public static function parse(mixed $rate): float
    {
        if ((!is_int($rate) && !is_float($rate)) || !is_finite((float) $rate) || $rate < 0 || $rate > self::MAX) {
            throw new DestinationInputException('settings.' . self::SETTING, self::SETTING . ' must be a number from 0 to ' . self::MAX . ' (the share of a sale\'s value expected to be refunded), or left out to use the account\'s own.');
        }

        return (float) $rate;
    }

    /** What a sale worth $units is expected to keep at $rate, in units, to the nearest basis point of the rate. */
    public static function kept(int $units, float $rate): int
    {
        $points = (int) round($rate * 10000);

        return intdiv($units * (10000 - $points) + 5000, 10000);
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function version(): int
    {
        return 2;
    }

    public function label(): string
    {
        return 'Share of a sale refunded';
    }

    public function subjects(LearningContext $ctx): array
    {
        return [Subject::account()];
    }

    public function expertDefault(Subject $subject): array
    {
        return ['rate' => 0.0];
    }

    public function learn(LearningContext $ctx, Subject $subject): ?Candidate
    {
        $data = $this->data($ctx);
        $fit = self::fit($data, 0);
        if ($fit === null) {
            return null;
        }
        [$rate, $sales] = $fit;

        return new Candidate(['rate' => round($rate, 4)], $sales, [
            'summary' => number_format($rate * 100, 1) . '% of each sale refunded on average, over ' . number_format($sales)
                . ' sales ' . (self::MATURE_UNITS * 30) . ' to ' . ((self::MATURE_UNITS + self::TRAIN_UNITS) * 30) . ' days old',
        ]);
    }

    public function backtest(LearningContext $ctx, Subject $subject, Candidate $candidate): Backtest
    {
        $data = $this->data($ctx);
        $default = (float) $this->expertDefault($subject)['rate'];
        $lossDefault = [];
        $lossLearned = [];
        for ($origin = self::MATURE_UNITS + 1; $origin <= self::MATURE_UNITS + self::BACKTEST_UNITS; $origin++) {
            $unit = $origin - 1;
            $sales = array_sum($data['sales'][$unit] ?? []);
            $fit = self::fit($data, $origin);
            if ($sales < self::MIN_UNIT_SALES || $fit === null) {
                continue;
            }
            $actual = min(1.0, array_sum($data['refunded'][$unit] ?? []) / $sales);
            $lossDefault[] = abs($default - $actual);
            $lossLearned[] = abs($fit[0] - $actual);
        }

        return new Backtest($lossDefault, $lossLearned, '30 days', 'absolute error in the share refunded');
    }

    public function describe(array $value): string
    {
        $rate = $value['rate'] ?? null;

        return is_int($rate) || is_float($rate)
            ? number_format((float) $rate * 100, 1) . '% of a sale\'s value expected to be refunded'
            : 'An unreadable refund rate';
    }

    /**
     * The rate fitted at the start of unit $origin (0: now): the mean share
     * refunded of the sales then MATURE_UNITS to MATURE_UNITS + TRAIN_UNITS
     * units old, counting only refunds recorded by then. Null when too few.
     *
     * @param array{sales: array<int, array<int, int>>, refunded: array<int, array<int, float>>} $data
     * @return array{0: float, 1: int}|null
     */
    private static function fit(array $data, int $origin): ?array
    {
        $sales = 0;
        $refunded = 0.0;
        for ($b = $origin + self::MATURE_UNITS; $b < $origin + self::MATURE_UNITS + self::TRAIN_UNITS; $b++) {
            foreach ($data['sales'][$b] ?? [] as $recorded => $count) {
                if ($origin === 0 || $recorded >= $origin) {
                    $sales += $count;
                }
            }
            foreach ($data['refunded'][$b] ?? [] as $recorded => $share) {
                // Recorded by the origin: in a unit at least as old as it.
                if ($origin === 0 || $recorded >= $origin) {
                    $refunded += $share;
                }
            }
        }
        if ($sales < self::MIN_TRAIN_SALES) {
            return null;
        }

        return [min(self::MAX, $refunded / $sales), $sales];
    }

    /**
     * The account's paid sales by the 30-day unit they were made in, counted
     * back from now. The second bucket records when the sale was ingested,
     * or when both the sale and its refund were ingested for a refund share.
     *
     * @return array{sales: array<int, array<int, int>>, refunded: array<int, array<int, float>>}
     */
    private function data(LearningContext $ctx): array
    {
        if (isset($this->data[$ctx])) {
            return $this->data[$ctx];
        }
        if ($ctx->secondsLeft() <= 0) {
            throw new LearningOutOfTime('no time left to read the account\'s sales');
        }
        $now = $ctx->now->getTimestamp();
        $hasIngestionTime = IngestionTime::columnPresent($ctx->db, false);
        $saleIngested = $hasIngestionTime ? 's.ingested_at' : 'NULL';
        $refundIngested = $hasIngestionTime ? 'r.ingested_at' : 'NULL';
        $unit = self::UNIT_SECONDS;
        $sale = 's.user_id = ? AND s.reverses_conv_id IS NULL AND s.deleted = 0 AND s.superseded_by IS NULL AND s.payable = 1
            AND s.click_payout > 0 AND s.conv_time <= ? AND s.conv_time > ?'
            . " AND ($saleIngested IS NULL OR $saleIngested <= ?)";
        $binds = [$ctx->userId, $now, $now - self::WINDOW_UNITS * $unit, $now];
        $out = ['sales' => [], 'refunded' => []];
        $stmt = $ctx->db->prepareRead("SELECT FLOOR((? - s.conv_time) / $unit) AS b, FLOOR((? - $saleIngested) / $unit) AS recorded,
            COUNT(*) AS n FROM 202_conversion_logs s WHERE $sale GROUP BY b, recorded");
        $ctx->db->bind($stmt, 'iiiiii', [$now, $now, ...$binds]);
        foreach ($ctx->db->fetchAll($stmt) as $row) {
            $recorded = $row['recorded'] === null ? self::UNKNOWN_INGESTION : (int) $row['recorded'];
            $out['sales'][(int) $row['b']][$recorded] = (int) $row['n'];
        }
        // A reversal counts as the ledger counts it (CountedAmount): payable and not deleted.
        $stmt = $ctx->db->prepareRead("SELECT FLOOR((? - s.conv_time) / $unit) AS b,
                FLOOR((? - GREATEST($saleIngested, $refundIngested)) / $unit) AS recorded,
                SUM(LEAST(1, -r.click_payout / s.click_payout)) AS share
            FROM 202_conversion_logs r JOIN 202_conversion_logs s ON s.conv_id = r.reverses_conv_id AND s.user_id = r.user_id
            WHERE r.user_id = ? AND r.deleted = 0 AND r.payable = 1 AND r.click_payout < 0
                AND ($refundIngested IS NULL OR $refundIngested <= ?) AND $sale GROUP BY b, recorded");
        $ctx->db->bind($stmt, 'iiiiiiii', [$now, $now, $ctx->userId, $now, ...$binds]);
        foreach ($ctx->db->fetchAll($stmt) as $row) {
            $recorded = $row['recorded'] === null ? self::UNKNOWN_INGESTION : (int) $row['recorded'];
            $out['refunded'][(int) $row['b']][$recorded] = (float) $row['share'];
        }
        $this->data[$ctx] = $out;

        return $out;
    }
}
