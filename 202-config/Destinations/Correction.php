<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Consent\RecordedYes;

/**
 * A change to a conversion a destination already holds, built at send time
 * from the ledger (DestinationQueue): a refund recorded against it, or a
 * replacement sent under its event id.
 *
 * $value is what the conversion under $eventId is worth now, net of every
 * refund recorded so far; null when nothing of it counts any more. $refund
 * is the one refund this correction stands for (positive, in $currency),
 * null for a replacement.
 */
final class Correction
{
    /**
     * @param array<string, string> $click the click's tokens, as ConversionFacts::$click
     * @param (\Closure(): void)|null $beforeTransport as ConversionFacts::$beforeTransport
     * @param array<string, string>|null $recordedConsent as ConversionFacts::$recordedConsent
     * @param string $googleApi the Google API the conversion went by (GoogleDataManager::APIS)
     * @param list<string> $emailHashes as ConversionFacts::$emailHashes: only for the Data Manager API, which is sent the event again
     * @param list<string> $phoneHashes
     */
    public function __construct(
        public readonly int $convId,
        public readonly int $sentConvId,
        public readonly int $clickId,
        public readonly int $campaignId,
        public readonly string $eventId,
        public readonly array $click,
        public readonly string $currency,
        public readonly string $zone,
        public readonly int $saleTime,
        public readonly int $sentAt,
        public readonly ?string $value,
        public readonly ?string $refund,
        public readonly int $refundTime,
        public readonly ?int $customerId = null,
        public readonly ?\Closure $beforeTransport = null,
        public readonly ?string $googleRevision = null,
        public readonly ?array $recordedConsent = null,
        public readonly string $googleApi = GoogleDataManager::GOOGLE_ADS,
        public readonly array $emailHashes = [],
        public readonly array $phoneHashes = [],
    ) {
        foreach (['value' => $value, 'refund' => $refund] as $name => $amount) {
            if ($amount !== null && preg_match('/\A[0-9]+(\.[0-9]+)?\z/D', $amount) !== 1) {
                throw new \InvalidArgumentException('a correction\'s ' . $name . ' must be a non-negative decimal, got ' . $amount);
            }
        }
    }

    /**
     * As ConversionFacts::consentSignals().
     *
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    public function consentSignals(array $settings): array
    {
        return RecordedYes::sent($this->recordedConsent, $settings);
    }
}
