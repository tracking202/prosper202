<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;

/**
 * How long a click's request headers (202_click_request_flags) are kept: the
 * days user 1's user_request_headers_days names, shorter than the click
 * itself unless click retention is shorter still, in which case they go with
 * the click (ClickRetention). The hourly cron tier deletes every row whose
 * recorded_at, the click's time, is before ClickRetention::cutoff() of that
 * many days, in batches, by the recorded_at index.
 *
 * DEFAULT_DAYS is the column's DEFAULT, a new install's and an upgraded
 * one's: the Bot Clicks report scores 30 days unless asked for more, and the
 * longest window a platform's review request there names is Google's last 60
 * days (Prosper202\Report\Bots\BotClickRequest), so 60 whole days and today
 * keep the headers for every click such a request can still cover. There is
 * no "keep": MAX_DAYS is the longest.
 */
final class RequestFlagsRetention
{
    public const DEFAULT_DAYS = 60;

    public const MIN_DAYS = 1;

    public const MAX_DAYS = ClickRetention::MAX_DAYS;

    /** Rows deleted by one statement. */
    public const BATCH = 1000;

    /** How long one cron run may spend. */
    public const RUN_SECONDS = 20;

    /** @var callable(): int */
    private $clock;

    /** @param (callable(): int)|null $clock */
    public function __construct(
        private readonly Connection $conn,
        private readonly int $batch = self::BATCH,
        ?callable $clock = null,
    ) {
        if ($batch < 1) {
            throw new \InvalidArgumentException('a retention batch holds at least one row');
        }
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Delete the headers older than user 1's setting allows, a batch at a
     * time, until none is left or $deadline.
     *
     * @return array{days: int, cutoff: int, rows: int, batches: int, complete: bool}
     */
    public function run(int $deadline): array
    {
        $days = $this->ownerDays();
        $cutoff = ClickRetention::cutoff($days, ($this->clock)());
        $report = ['days' => $days, 'cutoff' => $cutoff, 'rows' => 0, 'batches' => 0, 'complete' => false];
        while (($this->clock)() < $deadline) {
            $stmt = $this->conn->prepareWrite(
                'DELETE FROM 202_click_request_flags WHERE recorded_at < ? ORDER BY recorded_at LIMIT ' . $this->batch
            );
            $this->conn->bind($stmt, 'i', [$cutoff]);
            $deleted = $this->conn->executeUpdate($stmt);
            $report['rows'] += $deleted;
            $report['batches']++;
            if ($deleted < $this->batch) {
                $report['complete'] = true;
                break;
            }
        }

        return $report;
    }

    /**
     * The days user 1's row keeps the headers; DEFAULT_DAYS when it has no
     * preferences row, as the row would hold if it had one.
     */
    public function ownerDays(): int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT user_request_headers_days FROM 202_users_pref WHERE user_id = 1 LIMIT 1'
        );
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return self::DEFAULT_DAYS;
        }
        if (!array_key_exists('user_request_headers_days', $row)) {
            throw new \UnexpectedValueException(
                'user 1\'s preferences answered no user_request_headers_days; nothing was deleted'
            );
        }

        return self::days($row['user_request_headers_days']);
    }

    /**
     * A stored number of days. A value that is not one deletes nothing and
     * says so: never read as some other number, and never as "keep".
     */
    public static function days(mixed $raw): int
    {
        $s = is_int($raw) ? (string) $raw : (is_string($raw) ? $raw : '');
        if (preg_match('/^[1-9][0-9]{0,4}$/D', $s) !== 1 || (int) $s > self::MAX_DAYS) {
            throw new \UnexpectedValueException('user 1\'s user_request_headers_days is ' . var_export($raw, true)
                . ', not a number of days from ' . self::MIN_DAYS . ' to ' . self::MAX_DAYS . '; nothing was deleted');
        }

        return (int) $s;
    }
}
