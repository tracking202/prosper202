<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

/** Bounded delivery history for an announcement's worker claims and results. */
final class NotificationAttemptEvidence
{
    public const OPEN = 'open';
    public const ACKNOWLEDGED = 'acknowledged';
    public const REJECTED = 'rejected';
    public const UNCERTAIN = 'uncertain';
    private const COVERED = 'covered_by_receipt';

    public static function path(int $attempt): string
    {
        return sprintf('%s."%d"', '$', $attempt);
    }

    /** @param array<string, mixed> $row */
    public static function legacyClaimTime(array $row): ?int
    {
        $attempt = (int) $row['attempts'];
        $claimedAt = (int) $row['next_attempt_at'] - NotificationOutbox::backoff($attempt);

        return $attempt > 0 && $claimedAt > 0 && $claimedAt >= (int) $row['created_at'] ? $claimedAt : null;
    }

    /**
     * Called under the receipt's row lock. Only results already present at
     * this acknowledgement can be covered by it. A later timeout, including
     * a late return of an earlier claim, is still independent evidence.
     */
    public static function coverUncertainties(string $raw): ?string
    {
        $evidence = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        $changed = false;
        for ($i = 1; $i <= NotificationOutbox::MAX_ATTEMPTS; $i++) {
            if (($evidence[$i][0] ?? null) === self::UNCERTAIN) {
                $evidence[$i][0] = self::COVERED;
                $changed = true;
            }
        }

        return $changed ? json_encode((object) $evidence, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * Outstanding claims remain possible even after their lease expires.
     * Completed uncertain sends use the result time for conservative ordering.
     * A rejected attempt adds no possible delivery and leaves older evidence intact.
     *
     * @param array<string, mixed> $row
     * @return array{possible: bool, at: ?int, ordered: bool, sequence: ?int, after_sequence?: int}
     */
    public static function announcement(array $row): array
    {
        $sentAt = (int) $row['sent_at'] ?: null;
        $sequence = isset($row['acknowledgement_sequence']) ? (int) $row['acknowledgement_sequence'] : null;
        $attempts = (int) $row['attempts'];
        $raw = $row['attempt_evidence'] ?? null;
        $evidence = $raw === null ? null : json_decode($raw, true);
        if (!is_array($evidence) || $attempts > NotificationOutbox::MAX_ATTEMPTS) {
            return [
                'possible' => $sentAt !== null || $attempts > 0 || in_array($row['status'], ['sent', 'failed'], true),
                'at' => $sentAt ?? self::legacyClaimTime($row),
                'ordered' => empty($row['transport_lease_until']) && !in_array($row['status'], ['pending', 'failed'], true),
                'sequence' => $sentAt === null ? null : $sequence,
            ];
        }

        $legacyThrough = (int) ($evidence['legacy_through'] ?? 0);
        // A completed retry establishes a new receipt after the bounded
        // pre-upgrade history. Never discard an explicit outstanding claim.
        $unknown = $legacyThrough > 0 && ($sentAt === null || $sequence === null || $attempts <= $legacyThrough);
        $possible = $sentAt !== null || $unknown;
        $at = $sentAt;
        $after = null;
        $unconfirmedAt = $unknown && isset($evidence['legacy_at']) ? (int) $evidence['legacy_at'] : null;
        for ($attempt = max(1, $legacyThrough + 1); $attempt <= $attempts; $attempt++) {
            [$state, $time] = $evidence[$attempt] ?? [null, null];
            if ($state === self::REJECTED || ($sentAt !== null && in_array($state, [self::ACKNOWLEDGED, self::COVERED], true))) {
                continue;
            }
            $possible = true;
            if ($state !== self::UNCERTAIN) {
                $unknown = true;
            } elseif (isset($evidence[$attempt][2])) {
                $after = max($after ?? 0, (int) $evidence[$attempt][2]);
            }
            $unconfirmedAt = max($unconfirmedAt, $time ?? ($attempt === $attempts ? self::legacyClaimTime($row) : null));
        }
        if ($unconfirmedAt !== null && ($at === null || $unconfirmedAt >= $at)) {
            $at = $unconfirmedAt;
            $sequence = null;
        }

        $delivery = ['possible' => $possible, 'at' => $at, 'ordered' => !$unknown, 'sequence' => $sequence];
        if ($after !== null) {
            $delivery['after_sequence'] = $after;
        }

        return $delivery;
    }
}
