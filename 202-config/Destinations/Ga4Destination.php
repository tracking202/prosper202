<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\Ledger\Amount;

/**
 * Google Analytics 4 through the Measurement Protocol: one event per
 * conversion, posted through WebhookSender::post() (the guarded, pinned
 * request every outbound webhook uses). /mp/collect answers 2xx even for an
 * event it drops, so a test fire goes to /debug/mp/collect, which says what
 * is wrong and records nothing.
 *
 * Google Analytics takes no unhashed personal data, and a link can carry
 * some in any click field: a mapped value that looks like an email address
 * or a phone number (PersonalValue) is left out, and the log names the
 * parameter and why, never the value.
 *
 * A refund recorded against a sale already sent goes as a refund event
 * under the sale's transaction id (sendCorrection()); the sale itself is
 * sent at its full value.
 */
final class Ga4Destination implements CorrectingDestination
{
    public const TYPE = 'ga4';
    public const HOST = 'www.google-analytics.com';
    public const REFUND_UNCONFIRMED = 'GA4 refund delivery is unconfirmed.';
    public const REFUND_HANDOFF = self::REFUND_UNCONFIRMED . ' Check the original GA4 stream before making any manual correction.';
    /** GA4 takes events up to 72 hours old. */
    public const MAX_AGE_SECONDS = 72 * 3600;
    public const CLIENT_ID_SOURCES = ['click', 'c1', 'c2', 'c3', 'c4'];
    public const USER_ID_SOURCES = ['none', 'customer'];
    /** Click fields an event parameter may carry; c1-c4, keyword and utm_* hold what your links put there. */
    public const PARAM_FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'keyword', 'c1', 'c2', 'c3', 'c4', 'campaign_id', 'click_id'];
    private const RESERVED_EVENTS = [
        'ad_activeview', 'ad_click', 'ad_exposure', 'ad_query', 'ad_reward', 'adunit_exposure', 'app_background', 'app_clear_data',
        'app_exception', 'app_remove', 'app_store_refund', 'app_store_subscription_cancel', 'app_store_subscription_convert',
        'app_store_subscription_renew', 'app_update', 'app_upgrade', 'dynamic_link_app_open', 'dynamic_link_app_update',
        'dynamic_link_first_open', 'error', 'first_open', 'first_visit', 'in_app_purchase', 'notification_dismiss',
        'notification_foreground', 'notification_open', 'notification_receive', 'os_update', 'session_start',
        'session_start_with_rollout', 'user_engagement',
    ];
    private const NAME = '/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/D';

    public function __construct(private ?WebhookSender $sender = null)
    {
    }

    public function settingKeys(): array
    {
        return ['measurement_id', 'event_name', 'client_id_source', 'user_id_source', 'params'];
    }

    public function credentialKeys(): array
    {
        return ['api_secret'];
    }

    public function host(array $settings): string
    {
        return self::HOST;
    }

    public function backfillDays(): int
    {
        return intdiv(self::MAX_AGE_SECONDS, 86400);
    }

    public function takesConsent(): bool
    {
        return true;
    }

    public function configured(array $settings): bool
    {
        return true;
    }

    public function hashEmail(?string $email): ?string
    {
        return PiiHash::email($email);
    }

    public function hashPhone(?string $phone): ?string
    {
        return PiiHash::phone($phone);
    }

    public function formSettings(array $post, array $settings): array
    {
        foreach (['measurement_id', 'event_name', 'client_id_source', 'user_id_source'] as $key) {
            $settings[$key] = DestinationForm::text($post, $key);
        }
        $settings['params'] = [];
        foreach (DestinationForm::pairs($post, 'param_name', 'param_field', 'settings.params', 'An event parameter needs a name.') as [$name, $field]) {
            if (isset($settings['params'][$name])) {
                throw new DestinationInputException('settings.params', 'Parameter "' . $name . '" is listed twice; keep one.');
            }
            $settings['params'][$name] = $field;
        }

        return $settings;
    }

    public function label(array $settings): string
    {
        return 'GA4 ' . (is_string($settings['measurement_id'] ?? null) ? $settings['measurement_id'] : '');
    }

    public function validate(array $settings, ?array $credentials): array
    {
        $id = strtoupper(trim(self::text($settings, 'measurement_id', '', 'settings.')));
        if (preg_match('/\AG-[A-Z0-9]{4,20}\z/D', $id) !== 1) {
            throw new DestinationInputException('settings.measurement_id', 'measurement_id must be the stream\'s Measurement ID, G- followed by letters and digits (Admin › Data streams).');
        }
        $event = trim(self::text($settings, 'event_name', 'purchase', 'settings.'));
        if (
            preg_match(self::NAME, $event) !== 1 || in_array(strtolower($event), self::RESERVED_EVENTS, true)
            || preg_match('/\A(firebase_|ga_|google_|gtag)/i', $event) === 1
        ) {
            throw new DestinationInputException('settings.event_name', 'event_name must be 1-40 letters, digits or underscores, start with a letter, and not be a name GA4 reserves.');
        }
        $out = [
            'measurement_id' => $id,
            'event_name' => $event,
            'client_id_source' => self::oneOf($settings, 'client_id_source', self::CLIENT_ID_SOURCES),
            'user_id_source' => self::oneOf($settings, 'user_id_source', self::USER_ID_SOURCES),
            'params' => [],
        ];
        $params = $settings['params'] ?? [];
        if (!is_array($params) || count($params) > 20) {
            throw new DestinationInputException('settings.params', 'params must be an object of at most 20 event parameter names, each naming a click field.');
        }
        foreach ($params as $name => $field) {
            if (!is_string($name) || preg_match(self::NAME, $name) !== 1 || in_array($name, ['value', 'currency', 'transaction_id'], true)) {
                throw new DestinationInputException('settings.params', 'Parameter "' . $name . '" is not a name GA4 takes (1-40 letters, digits or underscores), or is one Prosper202 sets itself (value, currency, transaction_id).');
            }
            if (!is_string($field) || !in_array($field, self::PARAM_FIELDS, true)) {
                throw new DestinationInputException('settings.params', 'Parameter "' . $name . '" must name one of: ' . implode(', ', self::PARAM_FIELDS) . '.');
            }
            $out['params'][$name] = $field;
        }
        if ($credentials === null) {
            return [$out, null];
        }
        $secret = trim(self::text($credentials, 'api_secret', '', 'credentials.'));
        if (preg_match('/\A[A-Za-z0-9_\-]{8,100}\z/D', $secret) !== 1) {
            throw new DestinationInputException('credentials.api_secret', 'credentials.api_secret must be the stream\'s Measurement Protocol API secret (Admin › Data streams › Measurement Protocol API secrets).');
        }

        return [$out, ['api_secret' => $secret]];
    }

    public function send(array $settings, array $credentials, ConversionFacts $facts, bool $test, int $now): SendResult
    {
        $secret = (string) ($credentials['api_secret'] ?? '');
        try {
            $body = self::body($settings, $facts, $test ? $now : null);
        } catch (DestinationInputException $e) {
            return new SendResult(false, false, null, $e->getMessage());
        }
        $leftOut = self::leftOut($settings, $facts);
        $summary = self::summary($body, $leftOut);
        if (!$test) {
            $purchase = $body['events'][0]['params'];
            $summary['ga4_purchase'] = [
                'event_name' => $body['events'][0]['name'],
                'transaction_id' => $purchase['transaction_id'],
                'value' => $purchase['value'],
                'currency' => $purchase['currency'],
                'client_source' => self::clientSource($settings),
                'client_fingerprint' => hash('sha256', $body['client_id']),
            ];
        }
        if (!$test && $now - $facts->convTime > self::MAX_AGE_SECONDS) {
            return new SendResult(false, false, null, 'not sent: the conversion is more than 72 hours old, which GA4 no longer takes', $summary);
        }

        return $this->post($settings, $secret, $body, $test, $facts->beforeTransport, $summary);
    }

    public function correctionStyle(): string
    {
        return CorrectingDestination::REFUND;
    }

    public function platform(): string
    {
        return 'GA4';
    }

    /**
     * A refund event under the sale's transaction id, for the one refund
     * the correction stands for: GA4 takes the purchase's revenue down by
     * its value.
     */
    public function sendCorrection(array $settings, array $credentials, Correction $correction, int $now): SendResult
    {
        if ($correction->refund === null) {
            throw new \LogicException('GA4 is sent a refund, never a restatement');
        }
        try {
            $body = self::refundBody($settings, $correction, $now);
        } catch (DestinationInputException $e) {
            return new SendResult(false, false, null, $e->getMessage());
        }

        $summary = self::summary($body);
        $refund = $body['events'][0]['params'];
        $summary['ga4_refund'] = ['units' => self::eventValueUnits($correction->refund, $correction->currency), 'currency' => $refund['currency']];

        return $this->post($settings, (string) ($credentials['api_secret'] ?? ''), $body, false, $correction->beforeTransport, $summary, refund: true);
    }

    /**
     * The refund event's body: the purchase's client id, user id and
     * consent, no user data, and the refund's time when GA4 still takes it
     * (else GA4 dates it when it arrives).
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     * @throws DestinationInputException when the click carries no client id where the settings say it does
     */
    public static function refundBody(array $settings, Correction $correction, int $now): array
    {
        $body = ['client_id' => self::clientId($settings, $correction->clickId, $correction->click, true)];
        if (($settings['user_id_source'] ?? 'none') === 'customer' && $correction->customerId !== null && $correction->customerId > 0) {
            $body['user_id'] = 'p202c.' . $correction->customerId;
        }
        if ($correction->refundTime <= $now && $now - $correction->refundTime < self::MAX_AGE_SECONDS - 3600) {
            $body['timestamp_micros'] = $correction->refundTime * 1_000_000;
        }
        $consent = self::consent($settings);
        if ($consent !== []) {
            $body['consent'] = $consent;
        }
        $body['events'] = [['name' => 'refund', 'params' => [
            'currency' => $correction->currency,
            'value' => self::eventValue($correction->refund, $correction->currency),
            'transaction_id' => $correction->eventId,
        ]]];

        return $body;
    }

    /**
     * Post a body to the Measurement Protocol, or its validation endpoint on a test.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $summary
     */
    private function post(array $settings, string $secret, array $body, bool $test, ?\Closure $beforeTransport, array $summary, bool $refund = false): SendResult
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $url = 'https://' . self::HOST . ($test ? '/debug/mp/collect' : '/mp/collect')
            . '?measurement_id=' . rawurlencode((string) $settings['measurement_id']) . '&api_secret=' . rawurlencode($secret);
        $this->sender ??= new WebhookSender();
        $handedOff = false;
        $beforeRefundTransport = static function () use ($beforeTransport, &$handedOff): void {
            $beforeTransport?->__invoke();
            $handedOff = true;
        };
        try {
            $sent = $this->sender->post($url, $json, ['Content-Type: application/json', 'User-Agent: Prosper202-Destinations/1'], [443], beforeTransport: $refund ? $beforeRefundTransport : $beforeTransport);
        } catch (\Throwable $e) {
            if ($handedOff) {
                return self::unconfirmedRefund(null, $summary);
            }
            throw $e;
        }
        $redact = static fn (string $text): string => $secret === '' ? $text : str_replace([$secret, rawurlencode($secret)], '…', $text);

        if ($sent['refused'] !== null) {
            // A name that does not resolve now, or an allowlist the operator will fix, is tried again.
            return new SendResult(false, $sent['retryable'], null, $redact('not sent: ' . $sent['refused']), $summary);
        }
        // A standard GA4 refund has no per-refund idempotency key. The
        // purchase's transaction ID is also used by legitimate partial refunds.
        $status = $sent['status'];
        if ($refund && ($sent['strayed'] !== null || $status === 0 || $status === 408 || $status >= 500)) {
            return self::unconfirmedRefund($status === 0 ? null : $status, $summary);
        }
        if ($sent['strayed'] !== null) {
            return new SendResult(false, false, null, 'not sent: the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned'], $summary);
        }
        if ($status === 0) {
            return new SendResult(false, true, null, $redact('no answer: ' . ($sent['error'] ?? 'the request failed')), $summary);
        }
        if ($status < 200 || $status >= 300) {
            $snippet = trim(mb_substr((string) preg_replace('/\s+/', ' ', $sent['body']), 0, 200));

            return new SendResult(
                false,
                !$refund && ($status >= 500 || $status === 408 || $status === 429),
                $status,
                $redact('GA4 answered ' . $status . ($snippet !== '' ? ': ' . $snippet : '')),
                $summary,
                handedOff: $handedOff,
            );
        }
        if (!$test) {
            return new SendResult(true, false, $status, self::leftOutText($summary['left_out'] ?? []), $summary, handedOff: $handedOff);
        }
        $messages = self::validationMessages($sent['body']);
        if ($messages === null) {
            return new SendResult(false, false, $status, 'GA4\'s validation endpoint gave an answer that is not its JSON', $summary);
        }

        return new SendResult($messages === [], false, $status, $messages === [] ? '' : implode(' ', $messages), $summary, $messages);
    }

    /** @param array<string, mixed> $summary */
    private static function unconfirmedRefund(?int $status, array $summary): SendResult
    {
        return new SendResult(false, false, $status, self::REFUND_HANDOFF, $summary, handedOff: true);
    }

    /**
     * The Measurement Protocol body. $testTime replaces the conversion's
     * time on a test fire, whose sample conversion happens now.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     * @throws DestinationInputException when the click carries no client id where the settings say it does
     */
    public static function body(array $settings, ConversionFacts $facts, ?int $testTime = null): array
    {
        $clientId = self::clientId($settings, $facts->clickId, $facts->click, $facts->convId !== null);
        $params = [
            'currency' => $facts->currency,
            'value' => self::eventValue($facts->value, $facts->currency),
            'transaction_id' => $facts->transactionId,
        ];
        $leftOut = self::leftOut($settings, $facts);
        foreach (self::mapped($settings, $facts) as $name => $value) {
            $value = trim($value);
            if ($value !== '' && !isset($leftOut[$name])) {
                // GA4 keeps 100 characters of a parameter value.
                $params[$name] = mb_substr($value, 0, 100);
            }
        }
        $body = ['client_id' => $clientId];
        // A pseudonymous id, stable per customer: the customer's own ref can be an email address.
        if (($settings['user_id_source'] ?? 'none') === 'customer' && $facts->customerId !== null && $facts->customerId > 0) {
            $body['user_id'] = 'p202c.' . $facts->customerId;
        }
        $body['timestamp_micros'] = ($testTime ?? $facts->convTime) * 1_000_000;
        $consent = self::consent($settings);
        if ($consent !== []) {
            $body['consent'] = $consent;
        }
        $userData = array_filter(['sha256_email_address' => $facts->emailHashes, 'sha256_phone_number' => $facts->phoneHashes]);
        if ($userData !== []) {
            $body['user_data'] = $userData;
        }
        $body['events'] = [['name' => (string) ($settings['event_name'] ?? 'purchase'), 'params' => $params]];

        return $body;
    }

    /**
     * Each mapped parameter's value as the click holds it, uncut and untrimmed.
     *
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function mapped(array $settings, ConversionFacts $facts): array
    {
        $fields = ['keyword' => $facts->click['t202kw'] ?? '', 'campaign_id' => (string) $facts->campaignId, 'click_id' => (string) $facts->clickId] + $facts->click;
        $out = [];
        foreach ((array) ($settings['params'] ?? []) as $name => $field) {
            $out[$name] = (string) ($fields[$field] ?? '');
        }

        return $out;
    }

    /**
     * The mapped parameters not sent because their value looks personal.
     *
     * @param array<string, mixed> $settings
     * @return array<string, string> parameter name => PersonalValue::EMAIL or PHONE
     */
    public static function leftOut(array $settings, ConversionFacts $facts): array
    {
        return array_filter(array_map(PersonalValue::kind(...), self::mapped($settings, $facts)), 'is_string');
    }

    /** @param array<string, string> $leftOut */
    private static function leftOutText(array $leftOut): string
    {
        $parts = [];
        foreach ($leftOut as $name => $kind) {
            $parts[] = $name . ' (it looks like ' . PersonalValue::LABELS[$kind] . ')';
        }

        return $parts === [] ? '' : 'sent without ' . implode(', ', $parts);
    }

    /**
     * What the log keeps of a body: everything but the identifiers' values,
     * and which mapped parameters were left out of it and why.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $leftOut leftOut()'s answer
     * @return array<string, mixed>
     */
    public static function summary(array $body, array $leftOut = []): array
    {
        $event = $body['events'][0] ?? [];
        // A mapped parameter carries whatever the link put in the field: its name is kept, not its value.
        $params = [];
        foreach ((array) ($event['params'] ?? []) as $name => $value) {
            $params[$name] = in_array($name, ['value', 'currency', 'transaction_id'], true) ? $value : true;
        }

        return [
            'event' => $event['name'] ?? null,
            'params' => $params,
            'client_id' => isset($body['client_id']),
            'user_id' => isset($body['user_id']),
            'user_data' => array_keys($body['user_data'] ?? []),
            'consent' => $body['consent'] ?? null,
        ] + ($leftOut === [] ? [] : ['left_out' => $leftOut]);
    }

    /** Convert once at the currency's precision and keep the journal in ledger units. */
    public static function eventValueUnits(string $value, string $currency): int
    {
        return MinorUnits::of($value, $currency) * (10 ** (Amount::SCALE - MinorUnits::exponent($currency)));
    }

    /** Only the Measurement Protocol JSON boundary needs a numeric value. */
    private static function eventValue(string $value, string $currency): float
    {
        return (float) Amount::fromUnits(self::eventValueUnits($value, $currency));
    }

    /** @param array<string, mixed> $settings */
    public static function clientSource(array $settings): string
    {
        return (string) ($settings['client_id_source'] ?? 'click');
    }

    /**
     * The GA client id: the click's own, or the one the settings say the
     * click carries (a test fire's made-up click carries none).
     *
     * @param array<string, mixed> $settings
     * @param array<string, string> $click
     */
    public static function clientId(array $settings, int $clickId, array $click, bool $real): string
    {
        $source = self::clientSource($settings);
        $clientId = $source === 'click' || !$real ? 'p202.' . $clickId : trim((string) ($click[$source] ?? ''));
        if ($clientId === '') {
            throw new DestinationInputException('settings.client_id_source', 'not sent: the click has no GA client id in ' . $source);
        }
        $personal = $source === 'click' || !$real ? null : PersonalValue::kind((string) $click[$source]);
        if ($personal !== null) {
            throw new DestinationInputException('settings.client_id_source', 'not sent: ' . $source . ', which should hold the GA client id, looks like '
                . PersonalValue::LABELS[$personal] . ', and Google Analytics takes none');
        }

        return $clientId;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function consent(array $settings): array
    {
        $consent = [];
        foreach (['ad_user_data', 'ad_personalization'] as $signal) {
            $stated = $settings['consent'][$signal] ?? null;
            if (is_string($stated)) {
                $consent[$signal] = strtoupper($stated);
            }
        }

        return $consent;
    }

    /** @return list<string>|null the debug endpoint's messages, null when its answer is not its JSON */
    private static function validationMessages(string $answer): ?array
    {
        try {
            $decoded = json_decode($answer, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || !is_array($decoded['validationMessages'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($decoded['validationMessages'] as $m) {
            $out[] = trim((is_array($m) ? (string) ($m['fieldPath'] ?? '') . ': ' . (string) ($m['description'] ?? '') : ''), ': ');
        }

        return $out;
    }

    /** A text field, refused when it is not text: a cast would make ["x"] read "Array". */
    private static function text(array $from, string $key, string $default, string $prefix): string
    {
        $value = $from[$key] ?? $default;
        if (!is_string($value)) {
            throw new DestinationInputException($prefix . $key, $key . ' must be text.');
        }

        return $value;
    }

    /** @param list<string> $allowed the first is the default */
    private static function oneOf(array $settings, string $key, array $allowed): string
    {
        $value = $settings[$key] ?? $allowed[0];
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new DestinationInputException('settings.' . $key, $key . ' must be one of: ' . implode(', ', $allowed) . '.');
        }

        return $value;
    }
}
