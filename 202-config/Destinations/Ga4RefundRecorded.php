<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/** Stop this transport and recover the receipt from outside the restored database. */
final class Ga4RefundRecorded extends \RuntimeException
{
    /** @param array{units: int, currency: string, receipt: string} $proof */
    public function __construct(public readonly bool $sent, public readonly array $proof)
    {
        parent::__construct('GA4 refund previously handed off');
    }
}
