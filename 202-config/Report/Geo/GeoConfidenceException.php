<?php

declare(strict_types=1);

namespace Prosper202\Report\Geo;

/**
 * The locations cannot be judged. `field` names the parameter the caller can
 * change to get an answer (metric), or is null when only other data can (no
 * sales or no cost in the window).
 */
final class GeoConfidenceException extends \RuntimeException
{
    public function __construct(
        public readonly ?string $field,
        public readonly string $reason,
        ?\Throwable $previous = null
    ) {
        parent::__construct($reason, 0, $previous);
    }
}
