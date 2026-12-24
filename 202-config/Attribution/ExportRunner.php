<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Delivery\Outbox;

/**
 * Runs due export jobs (plan §6.3 "Exports"): builds the breakdown the job
 * names, writes it as CSV to the export directory, and, when the job has a
 * webhook, queues the file's delivery in the transaction that completes the
 * job. A run then sends what is due (ExportDeliveries), a third of its time
 * at least.
 *
 * One job's problem stays that job's: a row naming a model that is gone or
 * inactive, a dimension the report does not have, or a range that makes no
 * sense fails that job with the reason and the run carries on. A database
 * error (QueryException) stops the run instead and charges nothing more,
 * like the attribution worker: the job it was on is left running and the
 * stale-run reclaim puts it back.
 *
 * An export is run once. A job that already names a file (its run stopped
 * after writing it, or before 1.9.82 its webhook had not taken it yet) is
 * completed with that file: a receiver may have it already, and is sent the
 * same one again under the same id, never another.
 *
 * Ownership. Every write that ends a run is conditional on the job still
 * being `running`. When it matches nothing — the job was reclaimed as
 * stale by another run, or deleted with its account or model while this
 * run held it — the job is reported `lost`, not completed or failed, and
 * a file this run wrote that no row names is removed rather than left on
 * disk with nothing to clean it up.
 */
final class ExportRunner
{
    /** Runs a job is given when they stop without ending it. */
    public const MAX_ATTEMPTS = 3;
    /** A job running longer than this was abandoned by a runner that died. */
    public const STALE_AFTER = 900;
    /** A breakdown with more groups than this fails rather than being cut. */
    public const MAX_ROWS = 50000;

    private ExportStore $store;
    private ExportFiles $files;
    private ExportDeliveries $deliveries;
    /** @var callable(): int */
    private $clock;

    /** @param (callable(): int)|null $clock */
    public function __construct(private Connection $conn, ?ExportFiles $files = null, ?WebhookSender $sender = null, ?callable $clock = null)
    {
        $this->store = new ExportStore($conn);
        $this->files = $files ?? new ExportFiles();
        $this->clock = $clock ?? static fn (): int => time();
        $this->deliveries = new ExportDeliveries($conn, $this->files, $sender ?? new WebhookSender(), $clock);
    }

    /**
     * Run the jobs that are due, then send the files that are, within a time
     * budget, which only a job begun in time may overrun. completed, failed
     * and lost count jobs; delivered, undelivered and retrying their files'
     * deliveries.
     *
     * @return array{completed: int, failed: int, lost: int, reclaimed: int, delivered: int, undelivered: int, retrying: int}
     */
    public function run(int $timeBudgetSeconds = 50, int $batch = 20): array
    {
        $report = ['completed' => 0, 'failed' => 0, 'lost' => 0, 'reclaimed' => 0];
        $end = ($this->clock)() + max(1, $timeBudgetSeconds);
        $forSending = intdiv($timeBudgetSeconds, 3);
        $deadline = $end - $forSending;
        // Between a deploy and its upgrade a file has no queue to be delivered from: its job waits.
        $canDeliver = (new Outbox($this->conn))->isReady();
        $report['reclaimed'] = $this->store->reclaimStale(($this->clock)(), self::STALE_AFTER, self::MAX_ATTEMPTS);

        while (($this->clock)() < $deadline) {
            $due = $this->store->due(($this->clock)(), $batch, $canDeliver);
            if ($due === []) {
                break;
            }
            $took = 0;
            foreach ($due as $exportId) {
                if (($this->clock)() >= $deadline) {
                    break 2;
                }
                if (!$this->store->claim($exportId, ($this->clock)())) {
                    continue;
                }
                $took++;
                $report[$this->runClaimed($exportId)]++;
            }
            if ($took === 0) {
                break;
            }
        }

        return $report + $this->deliveries->sendDue(max($forSending, $end - ($this->clock)()));
    }

    /** @param array<string, int> $report run()'s */
    public static function summary(array $report): string
    {
        return $report['completed'] . ' completed, ' . $report['failed'] . ' failed, '
            . $report['lost'] . ' taken by another run or deleted while running, '
            . $report['reclaimed'] . ' reclaimed from a stopped run; files: ' . $report['delivered'] . ' delivered, '
            . $report['retrying'] . ' to retry, ' . $report['undelivered'] . ' given up on';
    }

    /**
     * Run one job this runner has claimed.
     *
     * @return 'completed'|'failed'|'lost'
     */
    public function runClaimed(int $exportId): string
    {
        $row = $this->store->rowById($exportId);
        if ($row === null || $row['status'] !== 'running') {
            return 'failed';
        }
        $now = ($this->clock)();
        $written = (string) ($row['file_path'] ?? '');
        if ($written !== '' && ((string) ($row['webhook_url'] ?? '') !== '' || $this->files->isThere($written))) {
            return $this->finish($row);
        }

        try {
            $body = $this->build($row);
        } catch (QueryException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->ended($exportId, $this->store->fail($exportId, $e->getMessage(), $now), 'failed');
        }

        try {
            $name = $this->files->write((int) $row['user_id'], $exportId, $body);
        } catch (QueryException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return $this->ended($exportId, $this->store->fail($exportId, $e->getMessage(), ($this->clock)()), 'failed');
        }
        try {
            $this->store->recordFile($exportId, $name, max(0, substr_count($body, "\n") - 1));
        } catch (QueryException $e) {
            // Whether the UPDATE landed is unknown (a connection lost after
            // the commit looks the same), so the file stays: if the row
            // names it, the run that reclaims the job completes with it.
            throw $e;
        } catch (\Throwable $e) {
            // The UPDATE matched no running job: no row names the file this
            // run just wrote. Remove it, or it stays on disk with nothing
            // that would ever clean it up.
            if (!$this->files->remove($name)) {
                error_log('p202 attribution export ' . $exportId . ': file ' . $name . ' names no job and could not be removed');
            }

            return $this->ended($exportId, false, 'failed');
        }

        return $this->finish($row);
    }

    /**
     * Complete a job whose file is written, and queue the file for its webhook.
     *
     * @param array<string, mixed> $row
     * @return 'completed'|'lost'
     */
    private function finish(array $row): string
    {
        $exportId = (int) $row['export_id'];
        $landed = $this->conn->transaction(function () use ($row, $exportId): bool {
            $now = ($this->clock)();
            if (!$this->store->complete($exportId, $now)) {
                return false;
            }
            if ((string) ($row['webhook_url'] ?? '') !== '') {
                ExportDeliveries::queue($this->conn, $row, $now);
            }

            return true;
        });

        return $this->ended($exportId, $landed, 'completed');
    }

    /**
     * The outcome of a run's final write: what it recorded, or `lost` when
     * the write matched no running job (another run reclaimed it, or it was
     * deleted while this run held it).
     *
     * @param 'completed'|'failed' $outcome
     * @return 'completed'|'failed'|'lost'
     */
    private function ended(int $exportId, bool $landed, string $outcome): string
    {
        if ($landed) {
            return $outcome;
        }
        error_log('p202 attribution export ' . $exportId . ': no longer running when this run ended it (' . $outcome . '); another run or a delete took it');

        return 'lost';
    }

    /**
     * The job's CSV, or an exception saying why this job cannot be built.
     *
     * @param array<string, mixed> $row
     */
    private function build(array $row): string
    {
        return $this->conn->atOneMoment(fn (): string => $this->buildNow($row));
    }

    /** @param array<string, mixed> $row */
    private function buildNow(array $row): string
    {
        $userId = (int) $row['user_id'];
        $groupBy = (string) $row['group_by'];
        if (!in_array($groupBy, AttributionReports::dimensions(), true)) {
            throw new \UnexpectedValueException('The export groups by "' . $groupBy . '", which is not a report dimension ('
                . implode(', ', AttributionReports::dimensions()) . ').');
        }
        $from = (int) $row['range_start'];
        $to = (int) $row['range_end'];
        if ($from > $to) {
            throw new \UnexpectedValueException('The export range starts after it ends.');
        }
        $models = new ModelRepository($this->conn);
        $modelId = (int) $row['model_id'];
        self::requireActive($models->row($userId, $modelId), $modelId);
        $compareId = $row['compare_model_id'] !== null ? (int) $row['compare_model_id'] : null;
        if ($compareId !== null) {
            self::requireActive($models->row($userId, $compareId), $compareId);
        }
        $default = $models->defaultRow($userId);

        $result = (new AttributionReports($this->conn))->breakdownAll(
            $userId,
            $modelId,
            $compareId,
            $default !== null ? (int) $default['model_id'] : $modelId,
            $groupBy,
            $from,
            $to
        );
        if (count($result['rows']) > self::MAX_ROWS) {
            throw new \UnexpectedValueException('The breakdown has ' . count($result['rows']) . ' groups, more than the '
                . self::MAX_ROWS . ' an export holds; narrow the range or group by a coarser dimension.');
        }

        return ExportCsv::build($result['rows'], $compareId !== null);
    }

    /** @param array<string, mixed>|null $model */
    private static function requireActive(?array $model, int $modelId): void
    {
        if ($model === null) {
            throw new \UnexpectedValueException('Model ' . $modelId . ' no longer exists in this account.');
        }
        if ((string) $model['status'] !== Model::STATUS_ACTIVE) {
            throw new \UnexpectedValueException('Model ' . $modelId . ' is ' . $model['status'] . ', so it has no credits to export.');
        }
    }
}
