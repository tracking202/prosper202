<?php

declare(strict_types=1);

namespace Prosper202\Benchmarks;

/**
 * A contribution as it is sent: $json is the body /contribute receives,
 * byte for byte, without its identity block (PayloadBuilder::body() puts
 * that in front of these same bytes). The sent log stores $json and the page
 * shows it.
 */
final class ContributionPayload
{
    /**
     * @param array<string, mixed> $group the whole group sent: business type, region and the definition's own fields
     * @param array<string, mixed> $values
     */
    public function __construct(
        public readonly string $tool,
        public readonly int $version,
        public readonly string $period,
        public readonly array $group,
        public readonly array $values,
        public readonly string $json
    ) {
    }
}
