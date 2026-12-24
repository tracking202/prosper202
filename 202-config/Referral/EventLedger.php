<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * The signed event ledger (the referral spec, v1,
 * section 10). run() is the cron job's: it reads the clicks and conversions
 * the tracker has already recorded, so nothing here can fail or slow one.
 *
 * Appends hold the state row's lock from before their first read, so two
 * runs at once add one after the other.
 */
final class EventLedger
{
    private const STATE = 1;
    private const BATCH = 500;
    /** A click is read once its request has surely ended. */
    private const SETTLE = 300;
    /** Read again behind the last run for rows that landed late, and further once a day. */
    private const OVERLAP = 3600;
    private const SWEEP = 3 * 86400;
    /** Seconds between signed heads. */
    private const SIGN_EVERY = 240;

    public function __construct(private readonly Connection $conn, private readonly ReferralKeys $keys)
    {
    }

    /**
     * Record what is new, chain it and sign the head, until $deadline.
     *
     * @param (callable(): int)|null $clock
     * @return array{enabled: bool, clicks: int, conversions: int, sealed: int, checkpoint: int|null, complete: bool}
     */
    public function run(int $deadline, ?callable $clock = null): array
    {
        $clock ??= time(...);
        $now = $clock();
        $this->keys->ensure('cli', $now);
        $this->takeLate();
        $state = $this->state($now);
        $report = ['enabled' => $state['enabled'], 'clicks' => 0, 'conversions' => 0, 'sealed' => 0, 'checkpoint' => null, 'complete' => false];
        if (!$state['enabled']) {
            return ['complete' => true] + $report;
        }
        $clicksDone = $this->recordClicks($state, $now, $deadline, $clock, $report['clicks']);
        $conversionsDone = $this->recordConversions($state, $now, $deadline, $clock, $report['conversions']);
        do {
            $sealed = $this->seal($clock());
            $report['sealed'] += $sealed;
        } while ($sealed === self::BATCH && $clock() < $deadline);
        $report['checkpoint'] = $this->checkpoint($clock());
        $report['complete'] = $clicksDone && $conversionsDone && $sealed < self::BATCH;

        return $report;
    }

    public function setEnabled(bool $enabled, int $now): void
    {
        $this->state($now);
        $this->saveState(
            'INSERT INTO 202_ledger_state (state_id, head, started_at, clicks_through, swept_at) VALUES (?, ?, 0, 0, 0)'
            . ' ON DUPLICATE KEY UPDATE enabled = ?',
            'i',
            [$enabled ? 1 : 0]
        );
    }

    /**
     * @return array{enabled: bool, started_at: int|null, entries: int, head: string|null,
     *     signed: array{entry: int, at: int}|null, witnessed: array{entry: int, at: int}|null}
     */
    public function status(): array
    {
        $stmt = $this->conn->prepareWrite('SELECT enabled, started_at, seq, head FROM 202_ledger_state WHERE state_id = ?');
        $this->conn->bind($stmt, 'i', [self::STATE]);
        $state = $this->conn->fetchOne($stmt);
        $signed = $this->conn->fetchOne($this->conn->prepareWrite('SELECT seq, signed_at AS at FROM 202_ledger_checkpoints ORDER BY seq DESC LIMIT 1'));
        $witnessed = $this->conn->fetchOne($this->conn->prepareWrite(
            'SELECT seq, witnessed_at AS at FROM 202_ledger_checkpoints WHERE witnessed_at IS NOT NULL ORDER BY witnessed_at DESC, seq DESC LIMIT 1'
        ));
        $place = static fn (?array $row): ?array => $row === null ? null : ['entry' => (int) $row['seq'], 'at' => (int) $row['at']];

        return [
            // No row yet is the default, on, before its first run.
            'enabled' => $state === null || (int) $state['enabled'] === 1,
            'started_at' => $state === null ? null : (int) $state['started_at'],
            'entries' => (int) ($state['seq'] ?? 0),
            'head' => $state === null ? null : bin2hex((string) $state['head']),
            'signed' => $place($signed),
            'witnessed' => $place($witnessed),
        ];
    }

    /**
     * Check the whole chain, every signed head and every record still held.
     *
     * @return array{intact: bool, entries: int, head: string, checkpoints: int, records: int, problems: list<string>}
     */
    public function verify(): array
    {
        $problems = [];
        // The state row first: entries added while this reads are past it and are not missed.
        $stmt = $this->conn->prepareWrite('SELECT seq, head FROM 202_ledger_state WHERE state_id = ?');
        $this->conn->bind($stmt, 'i', [self::STATE]);
        $state = $this->conn->fetchOne($stmt) ?? ['seq' => 0, 'head' => LedgerChain::GENESIS];
        $end = (int) $state['seq'];

        $signed = $this->checkpoints($end, $problems);
        $checkpoints = count($signed);
        $seq = 0;
        $head = LedgerChain::GENESIS;
        do {
            $entries = $this->entries($seq, $end);
            $read = LedgerChain::verify($entries, $seq, $head);
            foreach (array_slice($entries, 0, $read['checked']) as $entry) {
                if (isset($signed[$entry['seq']]) && !hash_equals($signed[$entry['seq']], $entry['entry_hash'])) {
                    $problems[] = 'entry ' . $entry['seq'] . ' is not the one the signed checkpoint names';
                }
                unset($signed[$entry['seq']]);
            }
            $seq = $read['seq'];
            $head = $read['head'];
            if ($read['problem'] !== null) {
                $problems[] = $read['problem'];
            }
        } while ($read['intact'] && $entries !== []);
        if ($read['intact'] && ($seq !== $end || !hash_equals((string) $state['head'], $head))) {
            $problems[] = 'the chain ends at entry ' . $seq . ', not at entry ' . $end . ' as recorded';
        }
        if ($read['intact'] && $signed !== []) {
            $problems[] = 'the entry a signed checkpoint names is gone: ' . array_key_first($signed);
        }
        $records = $this->verifyRecords($problems);

        return [
            'intact' => $problems === [], 'entries' => $seq, 'head' => bin2hex($head),
            'checkpoints' => $checkpoints, 'records' => $records, 'problems' => $problems,
        ];
    }

    /** @return array{enabled: bool, clicks_through: int, swept_at: int, started_at: int, conversions_through: int} */
    private function state(int $now): array
    {
        $row = $this->stateRow();
        if ($row === null) {
            // Starts here: what was tracked before the ledger existed is not in it.
            $stmt = $this->conn->prepareWrite('SELECT MAX(conv_id) AS n FROM 202_conversion_logs');
            $place = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_ledger_state (state_id, head, started_at, clicks_through, swept_at, conversions_through)'
                . ' VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE state_id = state_id'
            );
            $this->conn->bind($stmt, 'isiiii', [self::STATE, LedgerChain::GENESIS, $now, $now, $now, $place]);
            $this->conn->executeUpdate($stmt);
            $row = $this->stateRow() ?? throw new \RuntimeException('The ledger\'s state row was not stored');
        }

        return [
            'enabled' => (int) $row['enabled'] === 1,
            'started_at' => (int) $row['started_at'],
            'clicks_through' => (int) $row['clicks_through'],
            'swept_at' => (int) $row['swept_at'],
            'conversions_through' => (int) $row['conversions_through'],
        ];
    }

    /**
     * Change the one state row, which state() has made.
     *
     * @param list<int|string> $values
     */
    private function saveState(string $sql, string $types, array $values): void
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'is' . $types, [self::STATE, LedgerChain::GENESIS, ...$values]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Clicks from $time on were stored just now (Prosper202\Edge\EdgeIngest):
     * the next run reads from there, unless it reads that far back anyway.
     */
    public static function lookAgainFrom(Connection $conn, int $time, int $now): void
    {
        if ($time >= $now - self::OVERLAP) {
            return;
        }
        $stmt = $conn->prepareWrite('UPDATE 202_ledger_state SET late_from = ? WHERE state_id = ? AND (late_from = 0 OR late_from > ?)');
        $conn->bind($stmt, 'iii', [$time, self::STATE, $time]);
        $conn->executeUpdate($stmt);
    }

    /** Taken before the read, so what a run in progress may have passed is marked again and is the next run's. */
    private function takeLate(): void
    {
        $stmt = $this->conn->prepareWrite(
            'UPDATE 202_ledger_state SET clicks_through = LEAST(clicks_through, late_from), late_from = 0 WHERE state_id = ? AND late_from > 0'
        );
        $this->conn->bind($stmt, 'i', [self::STATE]);
        $this->conn->executeUpdate($stmt);
    }

    /** @return array<string, mixed>|null */
    private function stateRow(): ?array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT enabled, started_at, clicks_through, swept_at, conversions_through FROM 202_ledger_state WHERE state_id = ?'
        );
        $this->conn->bind($stmt, 'i', [self::STATE]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * @param array{clicks_through: int, swept_at: int, started_at: int} $state
     * @param callable(): int $clock
     */
    private function recordClicks(array $state, int $now, int $deadline, callable $clock, int &$recorded): bool
    {
        $through = $now - self::SETTLE;
        $sweep = $now - $state['swept_at'] >= 86400;
        $from = max($state['started_at'], $state['clicks_through'] - ($sweep ? self::SWEEP : self::OVERLAP));
        $stmt = $this->conn->prepareWrite('SELECT user_id FROM 202_users WHERE user_deleted = 0 ORDER BY user_id');
        foreach ($this->conn->fetchAll($stmt) as $user) {
            do {
                if ($clock() >= $deadline) {
                    return false;
                }
                // A row read here gets a record, so the next batch does not find it again.
                $stmt = $this->conn->prepareWrite(
                    'SELECT c.click_id, c.user_id, c.click_time, c.aff_campaign_id, c.ppc_account_id, c.landing_page_id,'
                    . ' c.click_cpc, c.click_payout, c.click_bot, c.click_filtered FROM 202_clicks c'
                    . ' LEFT JOIN 202_ledger_records r ON r.click_id = c.click_id AND r.conv_id = 0 AND r.user_id = c.user_id'
                    . ' WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time < ? AND r.record_id IS NULL'
                    . ' ORDER BY c.click_time LIMIT ' . self::BATCH
                );
                $this->conn->bind($stmt, 'iii', [(int) $user['user_id'], $from, $through]);
                $rows = $this->conn->fetchAll($stmt);
                $this->store(array_map(static fn (array $c): array => [
                    (int) $c['user_id'], (int) $c['click_id'], 0,
                    ClickCommitment::click(
                        (int) $c['click_id'],
                        (int) $c['user_id'],
                        (int) $c['click_time'],
                        (int) $c['aff_campaign_id'],
                        (int) $c['ppc_account_id'],
                        (int) $c['landing_page_id'],
                        (string) $c['click_cpc'],
                        (string) $c['click_payout'],
                        (int) $c['click_bot'] === 1,
                        (int) $c['click_filtered'] === 1
                    ),
                ], $rows), $now);
                $recorded += count($rows);
            } while (count($rows) === self::BATCH);
        }
        $this->saveState(
            'INSERT INTO 202_ledger_state (state_id, head, started_at, clicks_through, swept_at) VALUES (?, ?, 0, 0, 0)'
            . ' ON DUPLICATE KEY UPDATE clicks_through = GREATEST(clicks_through, ?), swept_at = GREATEST(swept_at, ?)',
            'ii',
            [$through, $sweep ? $now : 0]
        );

        return true;
    }

    /**
     * Ids are not handed out in commit order, so the place moves only to the
     * newest conversion an hour old, read before the scan.
     *
     * @param array{conversions_through: int} $state
     * @param callable(): int $clock
     */
    private function recordConversions(array $state, int $now, int $deadline, callable $clock, int &$recorded): bool
    {
        $place = $state['conversions_through'];
        $stmt = $this->conn->prepareWrite('SELECT MAX(conv_id) AS n FROM 202_conversion_logs WHERE conv_id > ? AND ingested_at < ?');
        $this->conn->bind($stmt, 'ii', [$place, $now - self::OVERLAP]);
        $settled = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
        do {
            if ($clock() >= $deadline) {
                return false;
            }
            // The click still here: one deleted took its conversions' records, which are not made again.
            $stmt = $this->conn->prepareWrite(
                'SELECT l.conv_id, l.click_id, l.user_id, l.conv_time, l.campaign_id, l.click_payout, l.currency, l.payable,'
                . ' l.source, l.reverses_conv_id FROM 202_conversion_logs l'
                . ' INNER JOIN 202_users u ON u.user_id = l.user_id AND u.user_deleted = 0'
                . ' LEFT JOIN 202_ledger_records r ON r.click_id = l.click_id AND r.conv_id = l.conv_id'
                . ' AND r.user_id = l.user_id'
                . ' WHERE l.conv_id > ? AND r.record_id IS NULL'
                . ' AND EXISTS (SELECT 1 FROM 202_clicks c WHERE c.click_id = l.click_id AND c.user_id = l.user_id)'
                . ' ORDER BY l.conv_id LIMIT ' . self::BATCH
            );
            $this->conn->bind($stmt, 'i', [$place]);
            $rows = $this->conn->fetchAll($stmt);
            $this->store(array_map(static fn (array $l): array => [
                (int) $l['user_id'], (int) $l['click_id'], (int) $l['conv_id'],
                ClickCommitment::conversion(
                    (int) $l['conv_id'],
                    (int) $l['click_id'],
                    (int) $l['user_id'],
                    (int) $l['conv_time'],
                    (int) $l['campaign_id'],
                    (string) $l['click_payout'],
                    (string) $l['currency'],
                    (int) $l['payable'] === 1,
                    (string) $l['source'],
                    $l['reverses_conv_id'] === null ? null : (int) $l['reverses_conv_id']
                ),
            ], $rows), $now);
            $recorded += count($rows);
        } while (count($rows) === self::BATCH);
        $this->saveState(
            'INSERT INTO 202_ledger_state (state_id, head, started_at, clicks_through, swept_at) VALUES (?, ?, 0, 0, 0)'
            . ' ON DUPLICATE KEY UPDATE conversions_through = GREATEST(conversions_through, ?)',
            'i',
            [$settled]
        );

        return true;
    }

    /**
     * A record already there is the one a token was made from, and stays.
     *
     * @param list<array{int, int, int, ClickCommitment}> $records
     */
    private function store(array $records, int $now): void
    {
        if ($records === []) {
            return;
        }
        $values = [];
        foreach ($records as [$userId, $clickId, $convId, $made]) {
            array_push($values, $userId, $clickId, $convId, $made->nonce, $made->record, $made->commitment, $now);
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_ledger_records (user_id, click_id, conv_id, nonce, record, commitment, recorded_at) VALUES '
            . implode(', ', array_fill(0, count($records), '(?, ?, ?, ?, ?, ?, ?)'))
            . ' ON DUPLICATE KEY UPDATE record_id = record_id'
        );
        $this->conn->bind($stmt, str_repeat('iiisssi', count($records)), $values);
        $this->conn->executeUpdate($stmt);
    }

    /** Add up to a batch of unsealed records to the chain; how many. */
    private function seal(int $now): int
    {
        return $this->conn->transaction(function () use ($now): int {
            $stmt = $this->conn->prepareWrite('SELECT seq, head FROM 202_ledger_state WHERE state_id = ? FOR UPDATE');
            $this->conn->bind($stmt, 'i', [self::STATE]);
            $state = $this->conn->fetchOne($stmt) ?? throw new \RuntimeException('The ledger has no state row');
            $stmt = $this->conn->prepareWrite(
                'SELECT record_id, user_id, conv_id, commitment FROM 202_ledger_records WHERE sealed_seq IS NULL ORDER BY record_id LIMIT ' . self::BATCH
            );
            $rows = $this->conn->fetchAll($stmt);
            if ($rows === []) {
                return 0;
            }
            $seq = (int) $state['seq'];
            $head = (string) $state['head'];
            $entries = [];
            $places = [];
            foreach ($rows as $row) {
                $kind = (int) $row['conv_id'] === 0 ? LedgerChain::CLICK : LedgerChain::CONVERSION;
                $head = LedgerChain::entryHash(++$seq, $kind, $now, (string) $row['commitment'], $head);
                array_push($entries, $seq, $kind, $now, (string) $row['commitment'], $head);
                $places[(int) $row['user_id']][(int) $row['record_id']] = $seq;
            }
            $n = count($rows);
            $stmt = $this->conn->prepareWrite(
                'INSERT INTO 202_ledger_entries (seq, kind, sealed_at, commitment, entry_hash) VALUES '
                . implode(', ', array_fill(0, $n, '(?, ?, ?, ?, ?)'))
            );
            $this->conn->bind($stmt, str_repeat('isiss', $n), $entries);
            $this->conn->executeUpdate($stmt);
            foreach ($places as $userId => $sealed) {
                $cases = [];
                foreach ($sealed as $recordId => $at) {
                    array_push($cases, $recordId, $at);
                }
                $stmt = $this->conn->prepareWrite(
                    'UPDATE 202_ledger_records SET sealed_seq = CASE record_id' . str_repeat(' WHEN ? THEN ?', count($sealed)) . ' END'
                    . ' WHERE user_id = ? AND record_id IN (' . implode(',', array_fill(0, count($sealed), '?')) . ')'
                );
                $this->conn->bind($stmt, str_repeat('i', 3 * count($sealed) + 1), [...$cases, $userId, ...array_keys($sealed)]);
                $this->conn->executeUpdate($stmt);
            }
            $this->saveState(
                'INSERT INTO 202_ledger_state (state_id, head, started_at, clicks_through, swept_at) VALUES (?, ?, 0, 0, 0)'
                . ' ON DUPLICATE KEY UPDATE seq = ?, head = ?',
                'is',
                [$seq, $head]
            );

            return $n;
        });
    }

    /** Sign the head when it has moved since the last one; its entry, or null. */
    private function checkpoint(int $now): ?int
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT s.seq, s.head FROM 202_ledger_state s LEFT JOIN 202_ledger_checkpoints c ON c.seq = s.seq'
            . ' WHERE s.state_id = ? AND s.seq > 0 AND c.seq IS NULL'
            . ' AND NOT EXISTS (SELECT 1 FROM 202_ledger_checkpoints l WHERE l.signed_at > ?)'
        );
        $this->conn->bind($stmt, 'ii', [self::STATE, $now - self::SIGN_EVERY]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $referrerId = $this->keys->ensure('cli', $now);
        $envelope = $this->keys->sign(Envelope::CHECKPOINT, json_encode([
            'v' => 1, 'referrer' => $referrerId, 'seq' => (int) $row['seq'], 'head' => bin2hex((string) $row['head']), 'at' => $now,
        ], JSON_THROW_ON_ERROR), $now);
        // Another run may have signed the same head meanwhile; either says the same.
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_ledger_checkpoints (seq, head, envelope, signed_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE seq = seq'
        );
        $this->conn->bind($stmt, 'issi', [
            (int) $row['seq'], (string) $row['head'], json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $now,
        ]);
        $this->conn->executeUpdate($stmt);

        return (int) $row['seq'];
    }

    /** @return list<array{seq: int, kind: string, sealed_at: int, commitment: string, entry_hash: string}> */
    private function entries(int $after, int $through): array
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT seq, kind, sealed_at, commitment, entry_hash FROM 202_ledger_entries WHERE seq > ? AND seq <= ? ORDER BY seq LIMIT 5000'
        );
        $this->conn->bind($stmt, 'ii', [$after, $through]);

        return array_map(static fn (array $row): array => [
            'seq' => (int) $row['seq'], 'kind' => (string) $row['kind'], 'sealed_at' => (int) $row['sealed_at'],
            'commitment' => (string) $row['commitment'], 'entry_hash' => (string) $row['entry_hash'],
        ], $this->conn->fetchAll($stmt));
    }

    /**
     * The heads this install signed, read from the envelopes and not from
     * the columns beside them, which nothing signed.
     *
     * @param list<string> $problems
     * @return array<int, string> head by entry
     */
    private function checkpoints(int $end, array &$problems): array
    {
        $stmt = $this->conn->prepareWrite('SELECT seq, envelope FROM 202_ledger_checkpoints ORDER BY seq');
        $rows = $this->conn->fetchAll($stmt);
        if ($rows === []) {
            return [];
        }
        try {
            $keys = KeyDocument::parse($this->keys->document(null));
        } catch (InvalidDocument $e) {
            $problems[] = 'the signed checkpoints cannot be checked: the install\'s key document is not valid (' . $e->getMessage() . ')';

            return [];
        }
        $heads = [];
        foreach ($rows as $row) {
            $payload = $keys->open(json_decode((string) $row['envelope'], true), Envelope::CHECKPOINT);
            $said = $payload === null ? null : json_decode($payload, true);
            $head = is_array($said) && ($said['seq'] ?? null) === (int) $row['seq'] && is_string($said['head'] ?? null)
                && preg_match('/\A[0-9a-f]{64}\z/D', $said['head']) === 1 ? (string) hex2bin($said['head']) : null;
            if ($head === null) {
                $problems[] = 'the checkpoint at entry ' . $row['seq'] . ' is not one this install\'s keys vouch for';
            } elseif ((int) $row['seq'] <= $end) {
                $heads[(int) $row['seq']] = $head;
            } else {
                // Signed after this check read the state, or the chain was cut back.
                $now = $this->conn->prepareWrite('SELECT seq FROM 202_ledger_state WHERE state_id = ' . self::STATE);
                if ((int) ($this->conn->fetchOne($now)['seq'] ?? 0) < (int) $row['seq']) {
                    $problems[] = 'a checkpoint was signed at entry ' . $row['seq'] . ', past where the chain now ends';
                }
            }
        }

        return $heads;
    }

    /**
     * Each record still held opens the commitment its entry chains.
     *
     * @param list<string> $problems
     */
    private function verifyRecords(array &$problems): int
    {
        $checked = 0;
        $after = 0;
        do {
            $stmt = $this->conn->prepareWrite(
                'SELECT r.record_id, r.click_id, r.conv_id, r.nonce, r.record, r.sealed_seq, e.commitment FROM 202_ledger_records r'
                . ' LEFT JOIN 202_ledger_entries e ON e.seq = r.sealed_seq'
                . ' WHERE r.record_id > ? AND r.sealed_seq IS NOT NULL ORDER BY r.record_id LIMIT 5000'
            );
            $this->conn->bind($stmt, 'i', [$after]);
            $rows = $this->conn->fetchAll($stmt);
            foreach ($rows as $row) {
                $after = (int) $row['record_id'];
                $checked++;
                if (
                    $row['commitment'] === null
                    || !ClickCommitment::opens((string) $row['record'], (string) $row['nonce'], (string) $row['commitment'])
                ) {
                    $problems[] = ((int) $row['conv_id'] === 0 ? 'click ' . $row['click_id'] : 'conversion ' . $row['conv_id'])
                        . '\'s record is not the one entry ' . $row['sealed_seq'] . ' commits to';
                    if (count($problems) >= 100) {
                        return $checked;
                    }
                }
            }
        } while ($rows !== []);

        return $checked;
    }
}
