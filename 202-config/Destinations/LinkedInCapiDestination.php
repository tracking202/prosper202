<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/**
 * LinkedIn's Conversions API: one event a request to
 * POST https://api.linkedin.com/rest/conversionEvents with the access token
 * as a bearer token, LinkedIn-Version 202611 (the first that takes a hashed
 * phone number) and Rest.li protocol 2.0.0. The event names the conversion
 * rule and goes under the conversion's DestinationEventId, which the
 * Insight Tag can send too so LinkedIn keeps one. Conversions older than 90
 * days are failed unsent; LinkedIn answers 201 for one it took.
 *
 * LinkedIn has no test mode, so a test fire builds and checks the event and
 * does not send it.
 */
final class LinkedInCapiDestination extends ConversionsApiDestination
{
    public const TYPE = 'linkedin_capi';
    public const HOST = 'api.linkedin.com';
    public const API_VERSION = '202611';

    public function platform(): string
    {
        return 'LinkedIn';
    }

    protected function checkKind(): string
    {
        return 'linkedin';
    }

    public function settingKeys(): array
    {
        return ['conversion_rule_id'];
    }

    public function host(array $settings): string
    {
        return self::HOST;
    }

    public function backfillDays(): int
    {
        return 90;
    }

    public function configured(array $settings): bool
    {
        return is_string($settings['conversion_rule_id'] ?? null) && $settings['conversion_rule_id'] !== '';
    }

    public function hashPhone(?string $phone): ?string
    {
        return PiiHash::phoneDigits($phone);
    }

    public function label(array $settings): string
    {
        return 'LinkedIn conversion ' . (is_string($settings['conversion_rule_id'] ?? null) ? $settings['conversion_rule_id'] : '');
    }

    public function formSettings(array $post, array $settings): array
    {
        $settings['conversion_rule_id'] = DestinationForm::text($post, 'conversion_rule_id');

        return $settings;
    }

    protected function ownSettings(array $settings): array
    {
        $rule = self::text($settings, 'conversion_rule_id');
        if (preg_match('/\A(?:urn:lla:llaPartnerConversion:)?([1-9][0-9]{0,19})\z/D', $rule, $m) !== 1) {
            throw new DestinationInputException('settings.conversion_rule_id', 'conversion_rule_id must be the id of the conversion in Campaign Manager › Conversions (digits).');
        }

        return ['conversion_rule_id' => $m[1]];
    }

    protected function maxAgeSeconds(array $settings): ?int
    {
        return 90 * 86400;
    }

    protected function testFireSends(array $settings): bool
    {
        return false;
    }

    protected function url(array $settings, string $token): string
    {
        return 'https://' . self::HOST . '/rest/conversionEvents';
    }

    protected function headers(string $token): array
    {
        return ['Authorization: Bearer ' . $token, 'LinkedIn-Version: ' . self::API_VERSION, 'X-Restli-Protocol-Version: 2.0.0'];
    }

    public function body(array $settings, ConversionFacts $facts, bool $test, int $now): array
    {
        $ids = [];
        foreach ($facts->emailHashes as $hash) {
            $ids[] = ['idType' => 'SHA256_EMAIL', 'idValue' => $hash];
        }
        foreach ($facts->phoneHashes as $hash) {
            $ids[] = ['idType' => 'SHA256_PHONE', 'idValue' => $hash];
        }
        if ($facts->ipAddress !== null && $facts->ipAddress !== '') {
            $ids[] = ['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => $facts->ipAddress];
        }
        if ($test && $ids === []) {
            // A made-up customer for the check; a test fire is never sent.
            $ids[] = ['idType' => 'SHA256_EMAIL', 'idValue' => hash('sha256', 'test@example.com')];
        }
        // LinkedIn refuses an event with none of the identifiers it matches
        // on (its INVALID_USER_IDENTIFICATION_FIELD_VALUE); a hashed phone
        // is taken beside one of them but is not one itself. Nor is a
        // truncated address: it is the visitor's network, which LinkedIn
        // would match as though it were the visitor (CLAUDE.md #30), so it
        // goes only beside a hashed email.
        $truncated = VisitorIp::setting($settings) === VisitorIp::TRUNCATED;
        $matchable = array_filter($ids, static fn (array $id): bool => $id['idType'] === 'SHA256_EMAIL'
            || ($id['idType'] === 'PLAINTEXT_IP_ADDRESS' && !$truncated));
        if ($matchable === []) {
            throw new DestinationInputException('user', 'not sent: LinkedIn needs a hashed email or the visitor\'s full IP address, and this conversion has '
                . ($ids === [] ? 'neither' : 'only ' . ($truncated ? 'a truncated IP address or a phone number, which LinkedIn does not match on by themselves'
                    : 'a phone number, which LinkedIn does not match on by itself'))
                . '; send user data, set the IP address to full, or record the customer\'s email with the conversion');
        }

        return [
            'conversion' => 'urn:lla:llaPartnerConversion:' . (string) ($settings['conversion_rule_id'] ?? ''),
            'conversionHappenedAt' => ($test ? $now : $facts->convTime) * 1000,
            'conversionValue' => ['currencyCode' => $facts->currency, 'amount' => self::amountText($facts)],
            'user' => ['userIds' => $ids],
            'eventId' => $facts->transactionId,
        ];
    }

    public function summary(array $body): array
    {
        return [
            'conversion' => $body['conversion'] ?? null,
            'id' => $body['eventId'] ?? null,
            'amount' => $body['conversionValue']['amount'] ?? null,
            'currency' => $body['conversionValue']['currencyCode'] ?? null,
            'user' => array_values(array_map(static fn (array $id): string => (string) $id['idType'], $body['user']['userIds'] ?? [])),
        ];
    }
}
