<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Destinations\Capi\PayloadCheck;

/**
 * TikTok's Events API 2.0: one event a request to
 * POST https://business-api.tiktok.com/open_api/v1.3/event/track/ with the
 * access token in the Access-Token header. A web event names the pixel code
 * as its event_source_id; an offline or CRM one names the event set made for
 * it. TikTok answers 200 for a refused event too, with a code other than 0,
 * which is read as a refusal. The click's ttclid goes with every event.
 *
 * The request's shape is taken from TikTok's Events API 2.0 as the
 * conversion payload tool reads it; TikTok publishes no age limit for events
 * there, so no send is refused for its age. TikTok drops an event a pixel
 * sent under the same event id only within 48 hours, so a backfill reaches
 * back one day: an older sale its pixel reported would be counted twice.
 */
final class TikTokEventsDestination extends ConversionsApiDestination
{
    public const TYPE = 'tiktok_events';
    public const HOST = 'business-api.tiktok.com';
    public const EVENT_SOURCES = ['web', 'offline', 'crm'];

    public function platform(): string
    {
        return 'TikTok';
    }

    protected function checkKind(): string
    {
        return 'tiktok';
    }

    public function settingKeys(): array
    {
        return ['event_source_id', 'event_name', 'event_source', 'test_event_code'];
    }

    public function host(array $settings): string
    {
        return self::HOST;
    }

    /** One day: TikTok drops a repeat of an event a pixel sent only within 48 hours of it. */
    public function backfillDays(): int
    {
        return 1;
    }

    public function configured(array $settings): bool
    {
        return is_string($settings['event_source_id'] ?? null) && $settings['event_source_id'] !== '';
    }

    public function hashPhone(?string $phone): ?string
    {
        return PiiHash::phone($phone);
    }

    public function label(array $settings): string
    {
        return 'TikTok ' . (($settings['event_source'] ?? 'web') === 'web' ? 'pixel ' : 'event set ') . (is_string($settings['event_source_id'] ?? null) ? $settings['event_source_id'] : '');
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
        $id = self::text($settings, 'event_source_id');
        if (preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/D', $id) !== 1) {
            throw new DestinationInputException('settings.event_source_id', 'event_source_id must be the TikTok pixel code (web) or event set id (offline, crm) from Events Manager: letters, digits, - and _.');
        }
        $out = [
            'event_source_id' => $id,
            'event_name' => self::oneOf($settings, 'event_name', ['Purchase', ...array_values(array_diff(PayloadCheck::TIKTOK_STANDARD, ['Purchase']))]),
            'event_source' => self::oneOf($settings, 'event_source', self::EVENT_SOURCES),
        ];
        $code = self::testEventCode($settings);
        if ($code !== '') {
            $out['test_event_code'] = $code;
        }

        return $out;
    }

    protected function maxAgeSeconds(array $settings): ?int
    {
        return null;
    }

    protected function testFireSends(array $settings): bool
    {
        return ($settings['test_event_code'] ?? '') !== '';
    }

    protected function url(array $settings, string $token): string
    {
        return 'https://' . self::HOST . '/open_api/v1.3/event/track/';
    }

    protected function headers(string $token): array
    {
        return ['Access-Token: ' . $token];
    }

    public function body(array $settings, ConversionFacts $facts, bool $test, int $now): array
    {
        $source = (string) ($settings['event_source'] ?? 'web');
        $user = [];
        if ($facts->emailHashes !== []) {
            $user['email'] = $facts->emailHashes[0];
        }
        if ($facts->phoneHashes !== []) {
            $user['phone'] = $facts->phoneHashes[0];
        }
        $external = self::externalId($facts);
        if ($external !== null) {
            $user['external_id'] = $external;
        }
        $ttclid = self::clickToken($facts, 'ttclid');
        if ($ttclid !== '') {
            $user['ttclid'] = $ttclid;
        }
        if ($facts->ipAddress !== null && $facts->ipAddress !== '') {
            $user['ip'] = $facts->ipAddress;
        }
        $agent = $test ? self::TEST_USER_AGENT : $facts->userAgent;
        if ($agent !== null && $agent !== '') {
            $user['user_agent'] = $agent;
        }
        if (!$test && self::onlyTheNetwork($facts, $user, 'ip', 'user_agent')) {
            throw new DestinationInputException('user', 'not sent: TikTok needs an email, phone, ttclid, or the visitor\'s IP address and browser, and this conversion has only the visitor\'s network (the destination sends the IP address network only), which names no visitor; set ip_address to full, or record the customer\'s email with the conversion');
        }
        $event = [
            'event' => (string) ($settings['event_name'] ?? 'Purchase'),
            'event_time' => $test ? $now : $facts->convTime,
            'event_id' => $facts->transactionId,
            'user' => $user === [] ? new \stdClass() : $user,
            'properties' => ['value' => self::amount($facts), 'currency' => $facts->currency],
        ];
        if ($source === 'web' && $facts->pageUrl !== null && $facts->pageUrl !== '') {
            $event['page'] = ['url' => $facts->pageUrl];
        }
        $body = ['event_source' => $source, 'event_source_id' => (string) ($settings['event_source_id'] ?? ''), 'data' => [$event]];
        // A test fire's alone: a live sale sent under a test code would be a test event, not counted.
        $code = (string) ($settings['test_event_code'] ?? '');
        if ($test && $code !== '') {
            $body['test_event_code'] = $code;
        }

        return $body;
    }

    public function summary(array $body): array
    {
        $event = $body['data'][0] ?? [];
        $summary = [
            'event' => $event['event'] ?? null,
            'id' => $event['event_id'] ?? null,
            'event_source' => $body['event_source'] ?? null,
            'amount' => $event['properties']['value'] ?? null,
            'currency' => $event['properties']['currency'] ?? null,
            'user' => array_keys((array) ($event['user'] ?? [])),
        ];
        if (isset($body['test_event_code'])) {
            $summary['test_event_code'] = true;
        }

        return $summary;
    }

    protected function refusedIn(array $decoded): ?string
    {
        if (!array_key_exists('code', $decoded)) {
            return 'the answer did not say the event was taken (no code)';
        }
        $code = $decoded['code'];
        if ($code === 0 || $code === '0') {
            return null;
        }
        $message = is_string($decoded['message'] ?? null) ? trim($decoded['message']) : '';

        return 'code ' . (is_scalar($code) ? (string) $code : '?') . ($message !== '' ? ': ' . mb_substr($message, 0, 200) : '');
    }

    /** An unreadable answer, TikTok's rate limit (40100) and its internal errors (5xxxx) are tried again. */
    protected function refusalRetries(array $decoded): bool
    {
        if (!array_key_exists('code', $decoded)) {
            return true;
        }
        $code = $decoded['code'];
        $code = is_int($code) ? (string) $code : $code;

        return is_string($code) && ($code === '40100' || preg_match('/\A5[0-9]{4}\z/D', $code) === 1);
    }
}
