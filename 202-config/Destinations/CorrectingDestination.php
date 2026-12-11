<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/**
 * A destination whose platform takes a correction to a conversion it holds
 * (DestinationQueue queues one for each refund recorded against a sent sale).
 *
 * RESTATE: the platform holds the conversion's value, and a correction says
 * what it is now (Google Ads' restatement, or retraction when nothing is
 * left); the latest correction carries every refund before it, so a sale is
 * sent net of what is known when it goes.
 * REFUND: the platform adds up events, and a correction is one refund event
 * of its own amount; a sale is sent at its full value and every refund
 * recorded against it is sent as its own event, however early it came.
 */
interface CorrectingDestination extends DestinationType
{
    public const RESTATE = 'restate';
    public const REFUND = 'refund';

    /** RESTATE or REFUND. */
    public function correctionStyle(): string;

    /** The platform's name in a sentence ("Google Ads"). */
    public function platform(): string;

    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $credentials
     */
    public function sendCorrection(array $settings, array $credentials, Correction $correction, int $now): SendResult;
}
