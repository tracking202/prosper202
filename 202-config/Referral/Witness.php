<?php

declare(strict_types=1);

namespace Prosper202\Referral;

use Prosper202\Database\Connection;

/**
 * Has a third party date the ledger's head: the newest signed checkpoint is
 * POSTed to the witness the install names, which answers with its own signed
 * statement of it. No witness is set by default.
 */
final class Witness
{
    private readonly ReferralSettings $settings;

    public function __construct(private readonly Connection $conn, private readonly RemoteJson $remote = new RemoteJson())
    {
        $this->settings = new ReferralSettings($conn);
    }

    /** The entry dated, or null when there was nothing to send or it was not dated; why is logged. */
    public function submit(int $now): ?int
    {
        $install = $this->settings->install();
        if ($install['witness_url'] === null || $install['witness_public_key'] === null) {
            return null;
        }
        // The newest head covers every entry before it, so only that one is sent.
        $stmt = $this->conn->prepareWrite(
            'SELECT seq, head, envelope, signed_at, witnessed_at FROM 202_ledger_checkpoints ORDER BY seq DESC LIMIT 1'
        );
        $row = $this->conn->fetchOne($stmt);
        $age = $row === null ? 0 : $now - (int) $row['signed_at'];
        // Every minute at first, then every tenth, for a witness that is down.
        if ($row === null || $row['witnessed_at'] !== null || ($age >= 300 && intdiv($age, 60) % 10 !== 0)) {
            return null;
        }
        try {
            $answer = $this->remote->ask($install['witness_url'], (string) $row['envelope']);
            $at = self::dated($answer['body'], $install['witness_public_key'], (string) $row['envelope']);
        } catch (KeysUnavailable $e) {
            error_log('Event ledger: the witness did not date entry ' . $row['seq'] . ': ' . $e->getMessage());

            return null;
        }
        if ($at === null) {
            error_log('Event ledger: the witness did not date entry ' . $row['seq'] . ': HTTP ' . $answer['status']
                . ' without a statement its key signed about that entry');

            return null;
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO 202_ledger_checkpoints (seq, head, envelope, signed_at) VALUES (?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE witnessed_at = ?, witness_receipt = ?'
        );
        $this->conn->bind($stmt, 'issiis', [
            (int) $row['seq'], (string) $row['head'], (string) $row['envelope'], (int) $row['signed_at'],
            $at, json_encode($answer['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ]);
        $this->conn->executeUpdate($stmt);

        return (int) $row['seq'];
    }

    /** When the witness says it saw this checkpoint; null when its key did not sign that. */
    public static function dated(mixed $statement, string $witnessKey, string $checkpoint): ?int
    {
        $payload = Envelope::open($statement, Envelope::WITNESS, (string) base64_decode($witnessKey, true));
        $said = $payload === null ? null : json_decode($payload, true);

        return is_array($said) && ($said['v'] ?? null) === 1 && is_int($said['at'] ?? null) && $said['at'] > 0
            && ($said['checkpoint'] ?? null) === hash('sha256', $checkpoint) ? $said['at'] : null;
    }
}
