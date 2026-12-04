<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * What an account's next send of one tool is: the month, and either the
 * exact payload or why there is none. The page's preview, the API's preview
 * and the sender all ask here, and only here is PayloadBuilder::contribution()
 * called for a month's send, so the preview is the payload
 * (PreviewIsThePayloadTest).
 */
final class NextContribution
{
    /** The payload is built and has not been sent. */
    public const READY = 'ready';
    /** It was sent and the service could not be reached; it is sent again, unchanged, by the next run. */
    public const QUEUED = 'queued';
    /** The service has the month; the next send is after the current month ends. */
    public const SENT = 'sent';
    /** The service refused the month (the log says why); it is not sent again. */
    public const REFUSED = 'refused';
    /** Nothing to send for the month ($reason says why). */
    public const NOTHING = 'nothing';
    /** The figures cannot be bucketed ($reason names the field); nothing is sent. */
    public const CANNOT_BUILD = 'cannot_build';
    /** No group is picked yet. */
    public const NEEDS_GROUP = 'needs_group';

    /** The contributor id shown before the account has one (it is made at random when a tool is first switched on). */
    public const PLACEHOLDER_ID = '00000000000000000000000000000000';

    private function __construct(
        public readonly string $state,
        public readonly string $tool,
        public readonly string $month,
        public readonly ?string $json,
        public readonly string $reason,
        public readonly ?ContributionPayload $payload = null,
        public readonly ?int $sendId = null
    ) {
    }

    /**
     * @param string $zone the account's zone (AccountZone::read())
     */
    public static function of(BenchmarkStore $store, Registry $registry, int $userId, string $tool, string $zone, int $now): self
    {
        $definition = $registry->definition($tool);
        $month = Month::lastCompleted($zone, $now);
        $row = $store->contribution($userId, $tool, $definition->version(), $month);
        if ($row !== null) {
            $status = (string) $row['status'];
            if (in_array($status, BenchmarkStore::ACKNOWLEDGED, true)) {
                return new self(self::SENT, $tool, $month, (string) $row['payload'],
                    Month::words($month) . ' was sent; the next send is for ' . Month::words(Month::next($month)) . ', after it ends.',
                    null, (int) $row['send_id']);
            }
            if ($status === BenchmarkStore::QUEUED) {
                return new self(self::QUEUED, $tool, $month, (string) $row['payload'],
                    Month::words($month) . ' is waiting to be sent: ' . ((string) ($row['error'] ?? '') !== '' ? (string) $row['error'] : 'not sent yet') . '.',
                    null, (int) $row['send_id']);
            }

            return new self(self::REFUSED, $tool, $month, (string) $row['payload'],
                'The service refused ' . Month::words($month) . ': ' . (string) ($row['error'] ?? 'no reason given') . '.',
                null, (int) $row['send_id']);
        }
        $group = $store->group($userId);
        if ($group === null) {
            return new self(self::NEEDS_GROUP, $tool, $month, null, 'Pick your business type and region first.');
        }
        $figures = $registry->source($tool)->monthStats($userId, $month);
        if ($figures === null || !$definition->meetsMinimum($figures)) {
            return new self(self::NOTHING, $tool, $month, null,
                'Nothing to send for ' . Month::words($month) . ': it ' . $definition->minimumSentence() . '.');
        }
        $contributorId = $store->settings($userId)['contributor_id'] ?? self::PLACEHOLDER_ID;
        try {
            $payload = PayloadBuilder::contribution($definition, $figures, $month, $group, $contributorId);
        } catch (ValueRefused $refused) {
            error_log('Shared benchmarks: ' . $tool . ' for account ' . $userId . ', ' . $month . ': ' . $refused->getMessage());

            return new self(self::CANNOT_BUILD, $tool, $month, null,
                'Nothing is sent for ' . Month::words($month) . ': a figure does not fit what may be sent (' . $refused->getMessage() . ').');
        }

        return new self(self::READY, $tool, $month, $payload->json, 'This is what will be sent for ' . Month::words($month) . '.', $payload);
    }
}
