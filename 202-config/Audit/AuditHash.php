<?php

declare(strict_types=1);

namespace Prosper202\Audit;

/**
 * The audit log's hashes, made as the referral ledger's are (the referral
 * spec, v1, section 2): SHA-256 over a label and fields, each with its
 * length in front, so no two field lists share an input.
 */
final class AuditHash
{
    public const RECORD = 'p202.audit.record.v1';
    public const ENTRY = 'p202.audit.entry.v1';

    /** What the first entry follows: 32 zero bytes. */
    public const GENESIS = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    public static function of(string $label, string ...$fields): string
    {
        $input = '';
        foreach ([$label, ...array_values($fields)] as $field) {
            $input .= pack('N', strlen($field)) . $field;
        }

        return hash('sha256', $input, true);
    }

    public static function entry(int $seq, int $auditId, int $userId, int $sealedAt, string $commitment, string $previousHash): string
    {
        if ($seq < 1 || strlen($commitment) !== 32 || strlen($previousHash) !== 32) {
            throw new \InvalidArgumentException('An audit entry has a sequence from 1, and hashes of 32 bytes');
        }

        return self::of(self::ENTRY, (string) $seq, (string) $auditId, (string) $userId, (string) $sealedAt, $commitment, $previousHash);
    }
}
