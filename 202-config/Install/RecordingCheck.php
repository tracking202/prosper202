<?php

declare(strict_types=1);

namespace Prosper202\Install;

use Prosper202\Click\ClickRecord;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\PostbackQueue\PostbackWorker;
use Prosper202\Database\Connection;

/**
 * Whether this install records a click and its sale: one of each is written
 * by the code that writes real ones, read back, and undone in the same
 * transaction, so no report ever has it.
 */
final readonly class RecordingCheck
{
    private const string STEP = 'recording';
    private const string PAYOUT = '1.25';

    public function __construct(private \mysqli $db, private InstallReport $report)
    {
    }

    public function run(int $now): void
    {
        $this->requireUndo();
        $conn = new Connection($this->db);
        $clicks = new MysqlClickRepository($conn);
        $clickId = $clicks->allocateClickId();
        PostbackWorker::settleClick($conn, $clickId);
        $undo = new RecordingUndone();
        $found = null;
        try {
            $clicks->recordClick(
                new ClickRecord($clickId, 1, $now, clickPayout: self::PAYOUT),
                function () use ($conn, $clickId, $now, $undo, &$found): never {
                    $result = (new MysqlConversionRepository($conn))->recordInTransaction(1, [
                        'click_id' => $clickId,
                        'payout' => self::PAYOUT,
                        'conv_time' => $now,
                        'transaction_id' => 'p202-verify-' . $clickId,
                        'skip_ltv' => true,
                        'confirmed_by' => ConfirmedBy::OPERATOR,
                    ], MatchMethod::CLICK_ID);
                    $found = $this->found($clickId, (int) $result['convId']);
                    throw $undo;
                }
            );
        } catch (RecordingUndone $e) {
            if ($e !== $undo) {
                throw $e;
            }
        }
        if ($found === null) {
            throw new InstallProblem(self::STEP, 'A click and a sale were written, and could not be read back.');
        }
        if ($this->found($clickId, $found) !== null) {
            throw new InstallProblem(self::STEP, "The test click {$clickId} was not undone; delete it and its sale.");
        }
        $this->report->set('synthetic_click_id', (string) $clickId);
        $this->report->set('synthetic_conversion_id', (string) $found);
        $this->report->add(self::STEP, InstallReport::DONE, 'A click and its sale were written, read back and undone');
    }

    /** The sale's id when both rows are there. */
    private function found(int $clickId, int $convId): ?int
    {
        $result = DatabaseLogin::run(
            $this->db,
            self::STEP,
            'SELECT v.conv_id FROM ' . LatestVisit::of((string) $clickId) . ' AS c'
                . ' JOIN 202_conversion_logs v ON v.click_id = c.click_id AND v.user_id = c.user_id'
                . " WHERE c.user_id = 1 AND c.click_lead = 1 AND v.conv_id = {$convId} AND v.deleted = 0",
            'Reading the test click and sale'
        );
        $row = $result instanceof \mysqli_result ? $result->fetch_assoc() : null;

        return is_array($row) ? (int) $row['conv_id'] : null;
    }

    /** On an engine without transactions the test rows would stay. (202_rotations, in memory, is a rotator's.) */
    private function requireUndo(): void
    {
        $result = DatabaseLogin::run(
            $this->db,
            self::STEP,
            "SELECT t.TABLE_NAME AS name FROM information_schema.TABLES t"
                . " LEFT JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE"
                . " WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME LIKE '202\\_%' AND t.TABLE_TYPE = 'BASE TABLE'"
                . " AND t.ENGINE <> 'MEMORY' AND (e.TRANSACTIONS IS NULL OR e.TRANSACTIONS <> 'YES')"
                . " ORDER BY t.TABLE_NAME",
            'Reading the tables\' engines'
        );
        $names = $result instanceof \mysqli_result ? array_column($result->fetch_all(MYSQLI_ASSOC), 'name') : [];
        if ($names !== []) {
            throw new InstallProblem(
                self::STEP,
                'Nothing was written: a test row could not be undone in '
                    . implode(', ', array_slice($names, 0, 5)) . '.',
                'Have these tables use InnoDB.'
            );
        }
    }
}
