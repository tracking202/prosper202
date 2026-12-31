<?php

declare(strict_types=1);

namespace Prosper202\HostSurvey;

use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;

/**
 * An administrator's answer to the hosting survey, for the whole install
 * (202_host_survey, one row; no row is "not answered"). The installer asks
 * it once and Account › Settings changes it; nothing else asks. Only a yes
 * is ever sent, once, by the daily cron job (sendWhenDue()), and what is sent is
 * the values stored with the yes: the ones the administrator was shown.
 *
 * The message names nothing of the install, so one sent twice counts twice
 * and one sent cannot be taken back: sent_at outlives any later answer.
 */
final class HostSurvey
{
    public const YES = 'yes';
    public const NO = 'no';

    /** A yes that could not be sent is tried again on this many daily runs, then left. */
    public const TRIES = 14;

    /** Less than a day, so that a daily run a little early still counts. */
    private const BETWEEN_TRIES = 20 * 3600;

    private const ROW = 1;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * @return array{answer: ?string, answered_at: ?int, values: ?HostValues, sent_at: ?int, tries: int, tried_at: ?int}
     * @throws \Throwable when it could not be read
     */
    public function read(): array
    {
        return $this->answer('');
    }

    /** @return array{answer: ?string, answered_at: ?int, values: ?HostValues, sent_at: ?int, tries: int, tried_at: ?int} */
    private function answer(string $lock): array
    {
        // On the primary: a replica could still hold the yes a no has replaced.
        $stmt = $this->conn->prepareWrite(
            'SELECT answer, answered_at, panel, container, php, db_server, sent_at, tries, tried_at FROM '
            . TableRegistry::HOST_SURVEY . ' WHERE survey_id = ' . self::ROW . $lock
        );
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return [
                'answer' => null, 'answered_at' => null, 'values' => null,
                'sent_at' => null, 'tries' => 0, 'tried_at' => null,
            ];
        }
        $answer = (string) $row['answer'];

        return [
            // Anything but a stored yes is a no: a value nothing wrote sends nothing.
            'answer' => $answer === self::YES ? self::YES : self::NO,
            'answered_at' => (int) $row['answered_at'],
            'values' => $answer === self::YES ? HostValues::of([
                'panel' => $row['panel'],
                'container' => $row['container'],
                'php' => $row['php'],
                'database' => $row['db_server'],
            ]) : null,
            'sent_at' => $row['sent_at'] === null ? null : (int) $row['sent_at'],
            'tries' => (int) $row['tries'],
            'tried_at' => $row['tried_at'] === null ? null : (int) $row['tried_at'],
        ];
    }

    /** Store a yes to these values. Sent by the next daily run, unless the install has sent its answer already. */
    public function agree(HostValues $values, int $by, int $at): void
    {
        $this->store(self::YES, $values->toArray(), $by, $at);
    }

    /** Store a no. The values of an earlier yes are removed, so nothing is left to send. */
    public function decline(int $by, int $at): void
    {
        $this->store(self::NO, ['panel' => null, 'container' => null, 'php' => null, 'database' => null], $by, $at);
    }

    /**
     * Send a yes that has not been sent and is due a try.
     *
     * @param callable(string): bool $send Posts the message; true when the receiver counted it
     * @return bool|null null when there was nothing to send
     */
    public function sendWhenDue(callable $send, int $now): ?bool
    {
        // The try is counted before it is made, so two runs at once make one.
        $values = $this->conn->transaction(function () use ($now): ?HostValues {
            $read = $this->answer(' FOR UPDATE');
            $triedLately = $read['tried_at'] !== null && $read['tried_at'] > $now - self::BETWEEN_TRIES;
            if (
                $read['answer'] !== self::YES || $read['values'] === null || $read['sent_at'] !== null
                || $read['tries'] >= self::TRIES || $triedLately
            ) {
                return null;
            }
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO ' . TableRegistry::HOST_SURVEY . ' (survey_id, answer, answered_at, tries, tried_at)'
                . ' VALUES (' . self::ROW . ', ?, ?, ?, ?) ON DUPLICATE KEY UPDATE tries = ?, tried_at = ?'
            );
            $tries = $read['tries'] + 1;
            $this->conn->bind($stmt, 'siiiii', [self::NO, $now, $tries, $now, $tries, $now]);
            $this->conn->executeUpdate($stmt);

            return $read['values'];
        });
        if ($values === null) {
            return null;
        }
        if (!$send($values->message())) {
            return false;
        }
        // Whatever the answer is by now, this has gone. Were the row gone too, it is a no.
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::HOST_SURVEY . ' (survey_id, answer, answered_at, sent_at)'
            . ' VALUES (' . self::ROW . ', ?, ?, ?) ON DUPLICATE KEY UPDATE sent_at = ?'
        );
        $this->conn->bind($stmt, 'siii', [self::NO, $now, $now, $now]);
        $this->conn->executeUpdate($stmt);

        return true;
    }

    /**
     * A new answer starts its tries again; sent_at stays.
     *
     * @param array{panel: ?string, container: ?string, php: ?string, database: ?string} $values
     */
    private function store(string $answer, array $values, int $by, int $at): void
    {
        $columns = [$answer, $values['panel'], $values['container'], $values['php'], $values['database'], $at, $by];
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::HOST_SURVEY
            . ' (survey_id, answer, panel, container, php, db_server, answered_at, answered_by, tries, tried_at)'
            . ' VALUES (' . self::ROW . ', ?, ?, ?, ?, ?, ?, ?, 0, NULL) ON DUPLICATE KEY UPDATE answer = ?, panel = ?,'
            . ' container = ?, php = ?, db_server = ?, answered_at = ?, answered_by = ?, tries = 0, tried_at = NULL'
        );
        $this->conn->bind($stmt, 'sssssiisssssii', [...$columns, ...$columns]);
        $this->conn->executeUpdate($stmt);
    }
}
