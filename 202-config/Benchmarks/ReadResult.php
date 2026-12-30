<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * A tool's published benchmark for the account's cell, or the reason there
 * is none. $benchmark is the service's object as it sent it (tool, version,
 * period, group_level, group, owners_band, built_at, privacy, stats), read
 * against the contract by BenchmarkReader.
 */
final class ReadResult
{
    /** The account has never switched a tool on, so it has no contributor id. */
    public const NOT_OPTED_IN = 'not_opted_in';
    /** No business type and region picked, or no cell to read yet. */
    public const NO_GROUP = 'no_group';
    /** The service answers reads only to contributors of this period or the last (and new installs): 403. */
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

    public static function none(string $reason, string $words, bool $fromKept = false): self
    {
        return new self(null, $reason, $words, $fromKept);
    }
}
