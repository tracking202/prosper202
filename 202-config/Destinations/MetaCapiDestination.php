<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Conversion\FacebookPixelId;
use Prosper202\Database\Connection;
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
 * reason that names the action_source setting. A destination made without
 * an action_source takes the one its account's sales can send
 * (actionSourceFor()). Events may be 7 days old, physical_store events 62.
 *
 * Meta drops a second event under one event id and name only within 48
 * hours, so a backfill reaches back one day (backfillDays()): an older sale
 * a Meta Pixel already reported would be counted twice.
 */
final class MetaCapiDestination extends ConversionsApiDestination
{
    public const TYPE = 'meta_capi';
    public const HOST = 'graph.facebook.com';
    public const API_VERSION = 'v26.0';
    public const EVENT_NAMES = ['Purchase', 'Lead', 'CompleteRegistration', 'StartTrial', 'Subscribe'];
    /** The share of recent sales a pixel in the visitor's browser must have reported for website to be chosen. */
    public const WEBSITE_SHARE = 0.95;
    /** Meta's user_data field for the visitor's IP address. */
    private const IP_FIELD = 'client_ip_address';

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

    /** One day: Meta drops a repeat of an event a pixel sent only within 48 hours of it, and a backfill is sent over the next minutes. */
    public function backfillDays(): int
    {
        return 1;
    }

    /**
     * The action source a destination's sales can be sent under: `website`
     * only when it sends user data and at least WEBSITE_SHARE of the
     * account's newest sales (up to DestinationQueue::FORECAST_SAMPLE of the
     * last FORECAST_DAYS, of $campaigns when it names any) were reported by
     * a pixel in the visitor's browser,
     * which is the only sale that carries the browser a website event needs;
     * otherwise `system_generated`, which Meta takes without one. With
     * `browser` and `sales`, the counts it was chosen from.
     *
     * @param list<int> $campaigns the destination's campaign_ids; empty for every campaign
     * @return array{action_source: string, browser: int, sales: int}
     */
    public static function actionSourceFor(Connection $conn, int $userId, bool $sendUserData, int $now, array $campaigns = []): array
    {
        $campaigns = array_values(array_filter($campaigns, 'is_int'));
        $stmt = $conn->prepareRead('SELECT source, pixel_type, user_agent FROM 202_conversion_logs
            WHERE user_id = ? AND conv_time >= ? AND deleted = 0 AND superseded_by IS NULL AND reverses_conv_id IS NULL AND payable = 1 AND click_payout >= 0'
            . ($campaigns === [] ? '' : ' AND campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')')
            . ' ORDER BY conv_id DESC LIMIT ' . DestinationQueue::FORECAST_SAMPLE);
        $conn->bind($stmt, 'ii' . str_repeat('i', count($campaigns)), [$userId, $now - DestinationQueue::FORECAST_DAYS * 86400, ...$campaigns]);
        $sales = 0;
        $browser = 0;
        foreach ($conn->fetchAll($stmt) as $row) {
            $sales++;
            if (VisitorUserAgent::of($row['source'] ?? null, $row['pixel_type'] ?? null, $row['user_agent'] ?? null) !== null) {
                $browser++;
            }
        }
        $web = $sendUserData && $sales > 0 && $browser >= self::WEBSITE_SHARE * $sales;

        return ['action_source' => $web ? 'website' : 'system_generated', 'browser' => $browser, 'sales' => $sales];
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
            $user[self::IP_FIELD] = $facts->ipAddress;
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
        if (!$test && self::onlyTheNetwork($facts, $user, self::IP_FIELD, 'client_user_agent')) {
            throw new DestinationInputException('user', 'not sent: Meta needs at least one customer field, and this conversion has only the visitor\'s network (the destination sends the IP address network only), which names no visitor; set ip_address to full, or record the customer\'s email with the conversion');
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
