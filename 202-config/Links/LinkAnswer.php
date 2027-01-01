<?php

declare(strict_types=1);

namespace Prosper202\Links;

/** What one check of a link found (LinkProbe). */
final class LinkAnswer
{
    public const OK = 'ok';
    public const DOWN = 'down';
    /** Neither: it answered this check in a way it need not answer a visitor, or could not be asked. */
    public const UNKNOWN = 'unknown';

    /**
     * @param string $detail a clause with no full stop: "example.com answered HTTP 404"
     * @param bool $reached whether any server answered, so a failure is not this server's own network
     * @param bool $certain a DOWN the next hour's check would only repeat (a 404, an expired certificate)
     * @param list<string> $hosts the hosts it went through, when it was opened
     * @param ?bool $kept whether the last address still carried the click's values; null when none were sent
     */
    public function __construct(
        public readonly string $status,
        public readonly string $detail,
        public readonly bool $reached,
        public readonly bool $certain = false,
        public readonly ?int $httpStatus = null,
        public readonly array $hosts = [],
        public readonly ?bool $kept = null,
    ) {
    }
}
