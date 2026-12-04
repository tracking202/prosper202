<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * A tool's published benchmark for the account's group, or the reason there
 * is none. $benchmark is the service's object as it sent it (tool, version,
 * group_level, group, installs_band, built_at, noise, stats).
 */
final class ReadResult
{
    /** The account has never switched a tool on, so it has no contributor id. */
    public const NOT_OPTED_IN = 'not_opted_in';
    /** No business type and region picked. */
    public const NO_GROUP = 'no_group';
    /** The service reads only to contributors (and new installs): 403. */
    public const CONTRIBUTE_TO_READ = 'contribute_to_read';
    /** No group level has enough contributors yet: 404. */
    public const NOT_ENOUGH_DATA = 'not_enough_data';
    /** The service refused the read for another reason. */
    public const REFUSED = 'refused';
    /** The service could not be reached, or its answer did not read. Never kept. */
    public const UNREACHABLE = 'unreachable';

    /** @param array<string, mixed>|null $benchmark */
    public function __construct(
        public readonly ?array $benchmark,
        public readonly ?string $reason,
        public readonly string $words,
        public readonly bool $fromKept = false
    ) {
    }

    public static function none(string $reason, string $words): self
    {
        return new self(null, $reason, $words);
    }
}
