<?php

declare(strict_types=1);

namespace Prosper202\Referral;

/**
 * The event ledger's hash chain (the referral spec, v1,
 * section 10). An entry holds a commitment and never the record it was made
 * to, so deleting a record leaves the chain whole.
 */
final class LedgerChain
{
    public const CLICK = 'click';
    public const CONVERSION = 'conversion';
    public const KINDS = [self::CLICK, self::CONVERSION];

    /** What the first entry follows: 32 zero bytes. */
    public const GENESIS = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    public static function entryHash(int $seq, string $kind, int $sealedAt, string $commitment, string $previousHash): string
    {
        if ($seq < 1 || $sealedAt < 0) {
            throw new \InvalidArgumentException('A ledger entry has a sequence from 1 and a time');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('"' . $kind . '" is not a kind of ledger entry');
        }
        if (strlen($commitment) !== 32 || strlen($previousHash) !== 32) {
            throw new \InvalidArgumentException('A commitment and an entry hash are 32 bytes each');
        }

        return ReferralHash::of(ReferralHash::LEDGER, (string) $seq, $kind, (string) $sealedAt, $commitment, $previousHash);
    }

    /**
     * Walk entries in order from the one after ($afterSeq, $afterHash). Stops
     * at the first that does not follow, which is the earliest one altered,
     * removed or inserted.
     *
     * @param iterable<array{seq: int, kind: string, sealed_at: int, commitment: string, entry_hash: string}> $entries
     * @return array{intact: bool, checked: int, seq: int, head: string, problem: string|null}
     *         seq and head are the last entry that verified
     */
    public static function verify(iterable $entries, int $afterSeq = 0, string $afterHash = self::GENESIS): array
    {
        $seq = $afterSeq;
        $head = $afterHash;
        $checked = 0;
        foreach ($entries as $entry) {
            $problem = null;
            if ($entry['seq'] !== $seq + 1) {
                $problem = 'entry ' . ($seq + 1) . ' is missing: entry ' . $entry['seq'] . ' comes after entry ' . $seq;
            } elseif (!in_array($entry['kind'], self::KINDS, true) || strlen($entry['commitment']) !== 32) {
                $problem = 'entry ' . $entry['seq'] . ' is not a ledger entry';
            } elseif (
                !hash_equals(
                    self::entryHash($entry['seq'], $entry['kind'], $entry['sealed_at'], $entry['commitment'], $head),
                    $entry['entry_hash']
                )
            ) {
                $problem = 'entry ' . $entry['seq'] . ' was changed after it was sealed, or the entry before it was';
            }
            if ($problem !== null) {
                return ['intact' => false, 'checked' => $checked, 'seq' => $seq, 'head' => $head, 'problem' => $problem];
            }
            $seq = $entry['seq'];
            $head = $entry['entry_hash'];
            $checked++;
        }

        return ['intact' => true, 'checked' => $checked, 'seq' => $seq, 'head' => $head, 'problem' => null];
    }
}
