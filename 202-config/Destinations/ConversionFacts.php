<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Consent\RecordedYes;

/**
 * What a destination may say about one conversion, read at send time. The
 * identifiers are digests (PiiHash), present only when the destination
 * sends user data and the visitor may be tracked in full.
 */
final class ConversionFacts
{
    /**
     * @param array<string, scalar|null> $click TrafficSourcePixels::clickTokens() tokens
     * @param list<string> $emailHashes
     * @param list<string> $phoneHashes
     * @param string $zone the account's time zone (AccountZone)
     * @param int|null $clickTime when the click was made, null when unknown
     * @param string $transactionId the conversion's DestinationEventId, the one name every channel sends it under
     * @param string|null $ipAddress the visitor's address: only when the destination sends user data, the campaign
     *        captures identity, a browser signal came with the click's latest visit, and it was stored unmasked and
     *        public, then cut or left out as the destination's ip_address setting says (VisitorIp). A visitor who
     *        refused consent is sent no facts at all (ConsentWithheld::refusalOf())
     * @param bool $ipIsNetworkOnly $ipAddress is the visitor's network (VisitorIp::TRUNCATED), not their address:
     *        sent where the setting says, never counted as an identifier a platform requires
     * @param string|null $userAgent the visitor's browser as the conversion's own pixel request named it
     *        (VisitorUserAgent), under the address's conditions: read only for a conversions API destination
     *        (ConversionsApiDestination), null otherwise or when the request was not the visitor's browser
     * @param string|null $pageUrl the click's landing page, else the tracking link it came through: scheme, host, port
     *        and path only (no query, fragment, user:password@ or ;path parameters), at most 2048 characters
     * @param int $ppcAccountId the click's traffic source account, 0 when none of the account's
     * @param bool $restates the conversion replaced one and is sent under that one's event id
     * @param string|null $obref the ChatGPT Ads pixel's browser reference the click's landing page posted
     *        (OpenAiBrowserRef): read only for a ChatGPT Ads destination that sends user data, under a campaign
     *        that captures identity; null otherwise or when the click has none
     * @param array<string, string>|null $recordedConsent the consent signals of the visitor's own recorded yes
     *        (RecordedYes::signals()), set for a visitor who may be in Europe; null when the destination's stand
     * @param OpenAiStrategy\Decision|null $strategy the ChatGPT Ads optimization strategy's decision, when the
     *        destination's strategy is in force for the conversion: whether it goes as the goal, and its amount
     */
    public function __construct(
        public readonly ?int $convId,
        public readonly int $clickId,
        public readonly int $campaignId,
        public readonly int $convTime,
        public readonly string $value,
        public readonly string $currency,
        public readonly string $transactionId,
        public readonly array $click,
        public readonly ?int $customerId = null,
        public readonly array $emailHashes = [],
        public readonly array $phoneHashes = [],
        public readonly string $zone = 'UTC',
        public readonly ?int $clickTime = null,
        public readonly ?string $ipAddress = null,
        public readonly ?string $userAgent = null,
        public readonly ?string $pageUrl = null,
        public readonly int $ppcAccountId = 0,
        public readonly bool $restates = false,
        public readonly ?string $obref = null,
        public readonly bool $ipIsNetworkOnly = false,
        public readonly ?\Closure $beforeTransport = null,
        public readonly ?array $recordedConsent = null,
        public readonly ?OpenAiStrategy\Decision $strategy = null,
    ) {
    }

    /**
     * Google's consent signals as they are sent, GRANTED or DENIED: those of
     * the visitor's recorded yes when they may be in Europe, else what the
     * destination states. A signal neither names is not in it.
     *
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    public function consentSignals(array $settings): array
    {
        return RecordedYes::sent($this->recordedConsent, $settings);
    }

    /** A made-up conversion for a test fire: no visitor's data. */
    public static function sample(int $now, string $currency, string $zone = 'UTC'): self
    {
        return new self(null, 0, 0, $now, '49.00', $currency, 'p202-test-' . $now, [
            'subid' => '0', 'c1' => '', 'c2' => '', 'c3' => '', 'c4' => '', 't202kw' => 'running shoes',
            'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'spring-sale', 'utm_term' => '', 'utm_content' => '',
            'gclid' => '', 'gbraid' => '', 'wbraid' => '', 'ttclid' => '', 'msclkid' => '', 'fbclid' => '',
            'oppref' => '',
        ], null, [], [], $zone, null, null, null, 'https://shop.example.com/checkout/done');
    }
}
