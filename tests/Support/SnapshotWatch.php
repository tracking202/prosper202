<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A connection to the scratch database that notes, for each statement
 * reading what reports add up (clicks, sales, spend), whether a consistent
 * snapshot was open, and how many were opened.
 */
final class SnapshotWatch extends \mysqli
{
    private const string FIGURES = '/\b(?:FROM|JOIN)\s+`?202_(?:dataengine|clicks|clicks_rotator|conversion_logs|spend_ledger|customers|revenue_events|subscriptions)`?\b/i';

    public int $snapshots = 0;
    public int $inside = 0;

    /** @var list<string> */
    public array $outside = [];

    /** The next transaction reads one snapshot throughout. */
    private bool $asked = false;
    private bool $open = false;

    public function __construct()
    {
        parent::__construct(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    public function begin_transaction(int $flags = 0, ?string $name = null): bool
    {
        $this->open = $this->asked;
        $this->snapshots += (int) $this->asked;
        $this->asked = false;

        return parent::begin_transaction($flags);
    }

    public function commit(int $flags = 0, ?string $name = null): bool
    {
        $this->open = false;

        return parent::commit($flags);
    }

    public function rollback(int $flags = 0, ?string $name = null): bool
    {
        $this->open = false;

        return parent::rollback($flags);
    }

    public function prepare(string $query): \mysqli_stmt|false
    {
        $this->note($query);

        return parent::prepare($query);
    }

    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): \mysqli_result|bool
    {
        $this->asked = $this->asked || str_starts_with($query, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->note($query);

        return parent::query($query, $result_mode);
    }

    private function note(string $sql): void
    {
        if (preg_match(self::FIGURES, $sql) !== 1) {
            return;
        }
        if ($this->open) {
            $this->inside++;
        } else {
            $this->outside[] = substr((string) preg_replace('/\s+/', ' ', $sql), 0, 160);
        }
    }
}
