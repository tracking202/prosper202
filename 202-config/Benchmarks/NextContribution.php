<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * What an account's next send of one tool is: the open period, and either
 * the exact payload or why there is none. The page's preview, the API's
 * preview and the sender all ask here, and only here is
 * PayloadBuilder::contribution() called for a contribution, so the preview
 * is the payload (PreviewIsThePayloadTest).
 *
 * One contribution per tool per period: the first is sent with replaces
 * false; after the service holds one, a new one is built only when the
 * account's group or the bucketed values differ from the newest row of the
 * period, and goes as the next revision with replaces true.
 */
final class NextContribution
{
    /** The payload is built and has not been sent. */
    public const READY = 'ready';
    /** It was sent and the service could not be reached; it is sent again, unchanged, by the next run. */
    public const QUEUED = 'queued';
    /** The service holds the period's contribution and nothing has changed since. */
    public const SENT = 'sent';
    /** The service refused it (the log says why); it is not sent again unless something changes. */
    public const REFUSED = 'refused';
    /** Nothing to send ($reason says why). */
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
        public readonly string $period,
        public readonly ?string $json,
        public readonly string $reason,
        public readonly ?ContributionPayload $payload = null,
        public readonly ?int $sendId = null,
        public readonly int $revision = 0,
        public readonly ?int $latestSendId = null
    ) {
    }

    public static function of(BenchmarkStore $store, Registry $registry, int $userId, string $tool, int $now): self
    {
        $definition = $registry->definition($tool);
        $period = Period::current($now);
        $words = Period::words($period);
        $latest = $store->latestInPeriod($userId, $tool, $definition->version(), $period);
        if ($latest !== null && (string) $latest['status'] === BenchmarkStore::QUEUED) {
            $error = (string) ($latest['error'] ?? '');

            return new self(self::QUEUED, $tool, $period, (string) $latest['payload'],
                'Waiting to be sent for ' . $words . ': ' . ($error !== '' ? $error : 'not sent yet') . '. The next daily send tries again with these same bytes.',
                null, (int) $latest['send_id']);
        }
        $group = $store->group($userId);
        if ($group === null) {
            return new self(self::NEEDS_GROUP, $tool, $period, null, 'Pick your business type and region first.');
        }
        $acknowledged = $store->acknowledgedInPeriod($userId, $tool, $definition->version(), $period);
        try {
            $figures = $registry->source($tool)->windowStats($userId, $now);
        } catch (ValueRefused $refused) {
            // The source cannot tell a figure the account's own picks decide (a traffic source's kind).
            if ($acknowledged !== null) {
                return new self(self::SENT, $tool, $period, (string) $acknowledged['payload'],
                    'Sent for ' . $words . '. Nothing newer can be sent now: ' . $refused->getMessage() . '.', null,
                    (int) $acknowledged['send_id']);
            }

            return new self(self::CANNOT_BUILD, $tool, $period, null, 'Nothing is sent for ' . $words . ': ' . $refused->getMessage() . '.');
        }
        if ($figures === null || !PayloadBuilder::enough($definition, $figures)) {
            $why = 'it ' . $definition->minimumSentence() . ' and at least ' . ContributionSource::MINIMUM_DAYS . ' days of data';
            if ($acknowledged !== null) {
                return new self(self::SENT, $tool, $period, (string) $acknowledged['payload'],
                    'Sent for ' . $words . '. Nothing newer can be sent now: ' . $why . '.', null, (int) $acknowledged['send_id']);
            }

            return new self(self::NOTHING, $tool, $period, null, 'Nothing to send for ' . $words . ': ' . $why . '.');
        }
        $contributorId = $store->settings($userId)['contributor_id'] ?? self::PLACEHOLDER_ID;
        try {
            $payload = PayloadBuilder::contribution($definition, $figures, $period, $group, $contributorId, $acknowledged !== null);
        } catch (ValueRefused $refused) {
            error_log('Shared benchmarks: ' . $tool . ' for account ' . $userId . ', ' . $period . ': ' . $refused->getMessage());

            return new self(self::CANNOT_BUILD, $tool, $period, null,
                'Nothing is sent for ' . $words . ': a figure does not fit what may be sent (' . $refused->getMessage() . ').');
        }
        if ($latest !== null && self::sameContent((string) $latest['payload'], $payload)) {
            $status = (string) $latest['status'];
            if (in_array($status, BenchmarkStore::ACKNOWLEDGED, true)) {
                return new self(self::SENT, $tool, $period, (string) $latest['payload'],
                    'Sent for ' . $words . '. It is sent again only if your group or these figures change; the next half-year starts '
                    . gmdate('j F Y', Period::startsAt(Period::next($period))) . '.', null, (int) $latest['send_id']);
            }

            return new self(self::REFUSED, $tool, $period, (string) $latest['payload'],
                'The service refused this for ' . $words . ': ' . (string) ($latest['error'] ?? 'no reason given')
                . '. It is not sent again unless your group or these figures change.', null, (int) $latest['send_id']);
        }
        $reason = $acknowledged === null
            ? 'This is what the next daily send sends for ' . $words . '.'
            : 'Your group or these figures changed since the last send for ' . $words . '; the next daily send replaces it with this.';

        return new self(self::READY, $tool, $period, $payload->json, $reason, $payload, null,
            $latest === null ? 0 : (int) $latest['revision'] + 1, $latest === null ? null : (int) $latest['send_id']);
    }

    /** Whether a stored payload sends the same group and values as $payload (replaces aside). */
    public static function sameContent(string $storedJson, ContributionPayload $payload): bool
    {
        $stored = json_decode($storedJson, true);
        if (!is_array($stored) || !is_array($stored['contribution'] ?? null)) {
            return false;
        }
        $flags = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

        return json_encode($stored['contribution']['group'] ?? null, $flags) === json_encode($payload->group, $flags)
            && json_encode($stored['contribution']['values'] ?? null, $flags) === json_encode($payload->values, $flags);
    }
}
