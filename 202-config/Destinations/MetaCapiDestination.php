<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Conversion\FacebookPixelId;
use Prosper202\Destinations\Capi\PayloadCheck;

/**
 * Meta's Conversions API: one event a request to
 * POST https://graph.facebook.com/<version>/<pixel id>/events with the
 * access token as a query parameter, as Meta documents it. The event goes
 * under the conversion's DestinationEventId and, by default, as Purchase:
 * the id and name the Meta Pixel's purchase image sends
 * (TrafficSourcePixels::facebookPurchase()), so Meta counts a sale the pixel
 * and the server both report once.
 *
 * A website event needs the visitor's browser (client_user_agent) and the
 * page; only a conversion whose own request came from the visitor's browser
 * has one (VisitorUserAgent), so one reported by postback fails with a
 * reason that names the action_source setting. Events may be 7 days old,
 * physical_store events 62.
 */
final class MetaCapiDestination extends ConversionsApiDestination
{
    public const TYPE = 'meta_capi';
    public const HOST = 'graph.facebook.com';
    public const API_VERSION = 'v26.0';
    public const EVENT_NAMES = ['Purchase', 'Lead', 'CompleteRegistration', 'StartTrial', 'Subscribe'];

    public function platform(): string
    {
        return 'Meta';
    }

    protected function checkKind(): string
    {
        return 'meta';
    }

    public function settingKeys(): array
    {
        return ['pixel_id', 'event_name', 'action_source', 'test_event_code'];
    }

    public function host(array $settings): string
    {
        return self::HOST;
    }

    public function backfillDays(): int
    {
        return 7;
    }

    public function configured(array $settings): bool
    {
        return is_string($settings['pixel_id'] ?? null) && $settings['pixel_id'] !== '';
    }

    public function hashPhone(?string $phone): ?string
    {
        return PiiHash::phoneDigits($phone);
    }

    public function label(array $settings): string
    {
        return 'Meta pixel ' . (is_string($settings['pixel_id'] ?? null) ? $settings['pixel_id'] : '');
    }

    public function formSettings(array $post, array $settings): array
    {
        foreach ($this->settingKeys() as $key) {
            $settings[$key] = DestinationForm::text($post, $key);
        }

        return $settings;
    }

    protected function ownSettings(array $settings): array
    {
        $pixel = FacebookPixelId::fromCode(self::text($settings, 'pixel_id'));
        if ($pixel === null) {
            throw new DestinationInputException('settings.pixel_id', 'pixel_id must be the Meta Pixel ID from Events Manager (5 to 20 digits).');
        }
        $out = [
            'pixel_id' => $pixel,
            'event_name' => self::oneOf($settings, 'event_name', self::EVENT_NAMES),
            'action_source' => self::oneOf($settings, 'action_source', ['website', ...array_values(array_diff(PayloadCheck::META_ACTION, ['website']))]),
        ];
        $code = self::testEventCode($settings);
        if ($code !== '') {
            $out['test_event_code'] = $code;
        }

        return $out;
    }

    protected function maxAgeSeconds(array $settings): ?int
    {
        return (($settings['action_source'] ?? 'website') === 'physical_store' ? 62 : 7) * 86400;
    }

    protected function testFireSends(array $settings): bool
    {
        return ($settings['test_event_code'] ?? '') !== '';
    }

    protected function url(array $settings, string $token): string
    {
        return 'https://' . self::HOST . '/' . self::API_VERSION . '/' . rawurlencode((string) $settings['pixel_id']) . '/events?access_token=' . rawurlencode($token);
    }

    protected function headers(string $token): array
    {
        return [];
    }

    public function body(array $settings, ConversionFacts $facts, bool $test, int $now): array
    {
        $source = (string) ($settings['action_source'] ?? 'website');
        $web = $source === 'website';
        $user = [];
        if ($facts->emailHashes !== []) {
            $user['em'] = $facts->emailHashes;
        }
        if ($facts->phoneHashes !== []) {
            $user['ph'] = $facts->phoneHashes;
        }
        $external = self::externalId($facts);
        if ($external !== null) {
            $user['external_id'] = [$external];
        }
        if ($facts->ipAddress !== null && $facts->ipAddress !== '') {
            $user['client_ip_address'] = $facts->ipAddress;
        }
        $agent = $test && $web ? self::TEST_USER_AGENT : $facts->userAgent;
        if ($agent !== null && $agent !== '') {
            $user['client_user_agent'] = $agent;
        }
        $fbclid = self::clickToken($facts, 'fbclid');
        if ($fbclid !== '') {
            // Meta's format for a click id kept by the server: when the click was made, in milliseconds.
            $user['fbc'] = 'fb.1.' . (($facts->clickTime ?? $facts->convTime) * 1000) . '.' . $fbclid;
        }
        if ($test && $user === []) {
            // A made-up customer, so the test event has the one field Meta asks for.
            $user['external_id'] = [hash('sha256', 'p202-test-customer')];
        }
        if ($web && !isset($user['client_user_agent'])) {
            throw new DestinationInputException('user_agent', 'not sent: Meta needs the visitor\'s browser for a website event, and only a conversion a pixel in their browser reported has it (this came by postback or API, or user data is off); turn on user data, or set action_source to system_generated');
        }
        $page = $facts->pageUrl;
        if ($web && ($page === null || $page === '')) {
            throw new DestinationInputException('page_url', 'not sent: no landing page or tracking link is stored for the click, and Meta needs the page of a website event');
        }
        $event = [
            'event_name' => (string) ($settings['event_name'] ?? 'Purchase'),
            'event_time' => $test ? $now : $facts->convTime,
            'action_source' => $source,
            'event_id' => $facts->transactionId,
        ];
        if ($web) {
            $event['event_source_url'] = $page;
        }
        $event['user_data'] = $user === [] ? new \stdClass() : $user;
        $event['custom_data'] = ['value' => self::amount($facts), 'currency' => $facts->currency];
        $body = ['data' => [$event]];
        $code = (string) ($settings['test_event_code'] ?? '');
        if ($code !== '') {
            $body['test_event_code'] = $code;
        }

        return $body;
    }

    public function summary(array $body): array
    {
        $event = $body['data'][0] ?? [];
        $summary = [
            'event' => $event['event_name'] ?? null,
            'id' => $event['event_id'] ?? null,
            'action_source' => $event['action_source'] ?? null,
            'amount' => $event['custom_data']['value'] ?? null,
            'currency' => $event['custom_data']['currency'] ?? null,
            'user' => array_keys((array) ($event['user_data'] ?? [])),
        ];
        if (isset($body['test_event_code'])) {
            $summary['test_event_code'] = true;
        }

        return $summary;
    }

    protected function refusedIn(array $decoded): ?string
    {
        // Meta answers a taken event with events_received; an answer without
        // it is not one Meta's API gives for a taken event, so it is not
        // counted as sent.
        $received = $decoded['events_received'] ?? null;
        if (!is_int($received) && !(is_string($received) && preg_match('/\A[0-9]+\z/D', $received) === 1)) {
            return 'the answer did not say the event was received (no events_received)';
        }
        if ((int) $received < 1) {
            return 'Meta received no event (events_received 0)';
        }

        return null;
    }

    protected function refusalRetries(array $decoded): bool
    {
        return !array_key_exists('events_received', $decoded);
    }
}
