<?php

declare(strict_types=1);

namespace Prosper202\Attribution;

/** What one webhook delivery did. */
final class WebhookResult
{
    private function __construct(
        public readonly bool $delivered,
        public readonly ?int $status,
        public readonly ?string $error,
        public readonly bool $retryable,
        public readonly ?int $retryAfter = null,
    ) {
    }

    public static function delivered(int $status): self
    {
        return new self(true, $status, null, false);
    }

    /** @param int|null $retryAfter seconds the receiver asked to be left alone */
    public static function failed(?int $status, string $error, bool $retryable, ?int $retryAfter = null): self
    {
        return new self(false, $status, $error, $retryable, $retryAfter);
    }
}
