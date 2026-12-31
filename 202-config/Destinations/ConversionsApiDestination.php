<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Destinations\Capi\PayloadCheck;

/**
 * An ad platform's conversions API that takes one event a request with an
 * access token: Meta's Conversions API, TikTok's Events API and LinkedIn's
 * Conversions API. The framework's consent gate decides which conversions
 * reach send() (DestinationQueue::deliver()): none of these platforms takes
 * a consent signal, so a visitor who refused consent, or who may be in the
 * EEA, the UK or Switzerland, is never sent to them.
 *
 * Every body is read by PayloadCheck before it goes, the checker Setup ›
 * Destinations offers for payloads people send themselves: a finding that
 * would get it rejected fails the send unsent, with the checker's words, and
 * a test fire shows the rest. A test fire sends only where the platform
 * keeps test events apart (a test event code); otherwise it is built and
 * checked, and not sent.
 *
 * The visitor's address and browser go as DestinationQueue hands them over:
 * only when the destination sends user data, and the address only when its
 * ip_address setting says so (VisitorIp). A test event code goes only with a
 * test fire: a real sale sent under one would be filed as a test event and
 * counted in no report.
 */
abstract class ConversionsApiDestination implements DestinationType
{
    /** What a test fire tells the platform the browser was, where a website event needs one. */
    public const TEST_USER_AGENT = 'Prosper202-Destinations/1 (test event)';

    public function __construct(private ?WebhookSender $sender = null)
    {
    }

    /** The platform as people name it ("Meta"). */
    abstract public function platform(): string;

    /** PayloadCheck's name for the body this type builds. */
    abstract protected function checkKind(): string;

    /** The type's own settings, normalised; the access token is the base's. @return array<string, mixed> */
    abstract protected function ownSettings(array $settings): array;

    /**
     * The request body for one conversion. $test is a test fire, whose time
     * is $now.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     * @throws DestinationInputException when the event cannot be built
     */
    abstract public function body(array $settings, ConversionFacts $facts, bool $test, int $now): array;

    /** The URL a body is posted to. */
    abstract protected function url(array $settings, string $token): string;

    /** @return list<string> the request's headers beside Content-Type and User-Agent */
    abstract protected function headers(string $token): array;

    /** The most seconds old a conversion may be when it is sent, null when the platform publishes no limit. */
    abstract protected function maxAgeSeconds(array $settings): ?int;

    /** Whether a test fire is sent: only where the platform keeps it out of reports. */
    abstract protected function testFireSends(array $settings): bool;

    /** @return array<string, mixed> what the log keeps of a body: no identifier's value, no page */
    abstract public function summary(array $body): array;

    /** The platform's words when an answer it gave with a 2xx status says the event was refused, else null. */
    protected function refusedIn(array $decoded): ?string
    {
        return null;
    }

    /**
     * Whether a 2xx answer refusedIn() refused is worth sending again: an
     * answer that could not be read, or a refusal the platform means as
     * "later". Every event carries its DestinationEventId, so a second send
     * of one the platform did take is dropped there as a duplicate.
     */
    protected function refusalRetries(array $decoded): bool
    {
        return false;
    }

    public function credentialKeys(): array
    {
        return ['access_token'];
    }

    public function takesConsent(): bool
    {
        return false;
    }

    public function hashEmail(?string $email): ?string
    {
        return PiiHash::emailPlain($email);
    }

    public function validate(array $settings, ?array $credentials): array
    {
        $own = $this->ownSettings($settings);
        if ($credentials === null) {
            return [$own, null];
        }
        $token = $credentials['access_token'] ?? '';
        if (!is_string($token) || preg_match('/\A[\x21-\x7E]{16,2048}\z/D', trim($token)) !== 1) {
            throw new DestinationInputException('credentials.access_token', 'credentials.access_token must be the ' . $this->platform() . ' access token (16 or more characters, no spaces).');
        }

        return [$own, ['access_token' => trim($token)]];
    }

    public function send(array $settings, array $credentials, ConversionFacts $facts, bool $test, int $now): SendResult
    {
        $token = (string) ($credentials['access_token'] ?? '');
        $built = $this->built($settings, $facts, $test, $now);
        if ($built instanceof SendResult) {
            return $built;
        }
        [$json, $summary, $warnings] = $built;
        if ($test && !$this->testFireSends($settings)) {
            // Valid as far as can be known without the platform: the log says it was not sent.
            return new SendResult(true, false, null, 'checked, not sent: ' . $this->platform() . ' would count a test event as a real conversion'
                . ($this->checkKind() === 'linkedin' ? ' (it has no test mode)' : '; set a test event code to send test events'), $summary + ['sent' => false], $warnings);
        }
        $this->sender ??= new WebhookSender();
        $sent = $this->sender->post($this->url($settings, $token), $json, ['Content-Type: application/json', 'User-Agent: Prosper202-Destinations/1', ...$this->headers($token)], [443], beforeTransport: $facts->beforeTransport);
        $redact = static fn (string $text): string => $token === '' ? $text : str_replace([$token, rawurlencode($token)], '…', $text);

        if ($sent['refused'] !== null) {
            return new SendResult(false, $sent['retryable'], null, $redact('not sent: ' . $sent['refused']), $summary);
        }
        if ($sent['strayed'] !== null) {
            return new SendResult(false, false, null, 'not sent: the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned'], $summary);
        }

        return $this->answer((int) $sent['status'], (string) $sent['body'], $sent['error'] ?? null, $test, $summary, $redact, $warnings)
            ->askedToWait($sent['retry_after'], $now);
    }

    /**
     * What send() would do with a real conversion, without sending it: the
     * body built and read by PayloadCheck as for a send, delivered when
     * nothing would refuse it before it went (the platform's own verdict is
     * not known). Used to tell, before any is sent, how many recent sales a
     * destination's settings would fail (DestinationQueue::forecast()).
     *
     * @param array<string, mixed> $settings
     */
    public function check(array $settings, ConversionFacts $facts, int $now): SendResult
    {
        $built = $this->built($settings, $facts, false, $now);
        if ($built instanceof SendResult) {
            return $built;
        }

        return new SendResult(true, false, null, '', $built[1] + ['sent' => false], $built[2]);
    }

    /**
     * The request body as JSON, its summary and the checker's warnings, or
     * why it is not sent: a body that cannot be built, an event older than
     * the platform takes, or one the checker would see refused.
     *
     * @param array<string, mixed> $settings
     * @return SendResult|array{0: string, 1: array<string, mixed>, 2: list<string>}
     */
    private function built(array $settings, ConversionFacts $facts, bool $test, int $now): SendResult|array
    {
        try {
            $body = $this->body($settings, $facts, $test, $now);
        } catch (DestinationInputException $e) {
            return new SendResult(false, false, null, $e->getMessage());
        }
        $summary = $this->summary($body);
        if (!$test && isset($body['test_event_code'])) {
            // The platform would file a sale under a test code as a test event, counted nowhere.
            return new SendResult(false, false, null, 'not sent: a real conversion was built with a test event code; report this', $summary);
        }
        $limit = $this->maxAgeSeconds($settings);
        if (!$test && $limit !== null && $now - $facts->convTime > $limit) {
            return new SendResult(false, false, null, 'not sent: the conversion is more than ' . intdiv($limit, 86400) . ' days old, older than ' . $this->platform() . ' takes', $summary);
        }
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $check = PayloadCheck::check($json, (float) $now * 1000);
        if (isset($check['error']) || ($check['kind'] ?? null) !== $this->checkKind()) {
            return new SendResult(false, false, null, 'not sent: the request built for ' . $this->platform() . ' could not be read back as one; report this', $summary);
        }
        $bad = array_values(array_filter($check['findings'], static fn (array $f): bool => $f['severity'] === 'bad'));
        $warnings = array_map(static fn (array $f): string => $f['where'] . ': ' . $f['message'], array_values(array_filter($check['findings'], static fn (array $f): bool => $f['severity'] === 'warn')));
        if ($bad !== []) {
            return new SendResult(false, false, null, 'not sent: ' . $bad[0]['where'] . ': ' . $bad[0]['message'], $summary, $test ? $warnings : []);
        }

        return [$json, $summary, $warnings];
    }

    /**
     * What an answer means: 2xx sent, unless the platform's words say the
     * event was refused or the answer cannot be read as taking it; 401 and 403 the token; 408, 429, 5xx and no answer
     * tried again by the outbox's rules; anything else failed with the
     * platform's words.
     *
     * @param array<string, mixed> $summary
     * @param \Closure(string): string $redact
     * @param list<string> $warnings the checker's, shown on a test fire
     */
    public function answer(int $status, string $body, ?string $error, bool $test, array $summary, \Closure $redact, array $warnings = []): SendResult
    {
        if ($status === 0) {
            return new SendResult(false, true, null, $redact('no answer: ' . ($error ?? 'the request failed')), $summary);
        }
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        $decoded = is_array($decoded) ? $decoded : [];
        $words = self::words($decoded, $body);
        if ($status >= 200 && $status < 300) {
            $refused = $this->refusedIn($decoded);
            if ($refused === null) {
                return new SendResult(true, false, $status, '', $summary, $test ? $warnings : []);
            }

            return new SendResult(false, $this->refusalRetries($decoded), $status, $redact($this->platform() . ' refused the event: ' . $refused), $summary, $test ? [$redact($refused)] : []);
        }
        if ($status === 401 || $status === 403) {
            return new SendResult(false, false, $status, $redact('the ' . $this->platform() . ' access token was refused (' . $status . ($words !== '' ? ': ' . $words : '') . '); set the token again'), $summary, $test && $words !== '' ? [$redact($words)] : []);
        }
        $retry = $status >= 500 || $status === 408 || $status === 429;

        return new SendResult(
            false,
            $retry,
            $status,
            $redact(($status === 400 ? $this->platform() . ' refused the event' : $this->platform() . ' answered ' . $status) . ($words !== '' ? ': ' . $words : '')),
            $summary,
            $test && $words !== '' ? [$redact($words)] : []
        );
    }

    /** The hashed external id every one of these sends for a customer: a pseudonym, as the customer's own ref can be an email address. */
    protected static function externalId(ConversionFacts $facts): ?string
    {
        return $facts->customerId !== null && $facts->customerId > 0 ? hash('sha256', 'p202c.' . $facts->customerId) : null;
    }

    /**
     * The user fields hold nothing but an address sent network only and the
     * browser: the platform takes them as a customer, but a network names no
     * visitor, so it never stands in for the field the platform requires.
     *
     * @param array<string, mixed> $user
     */
    protected static function onlyTheNetwork(ConversionFacts $facts, array $user, string $ipKey, string $agentKey): bool
    {
        return $facts->ipIsNetworkOnly && isset($user[$ipKey]) && array_diff(array_keys($user), [$ipKey, $agentKey]) === [];
    }

    /** The click id the click carries under $token, unmodified; '' when none. */
    protected static function clickToken(ConversionFacts $facts, string $token): string
    {
        $value = $facts->click[$token] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The amount in the currency's units, rounded half up at its minor unit
     * (MinorUnits::of()), as decimal text: "49.50", "1200".
     *
     * @throws DestinationInputException for an unknown currency or an amount below zero
     */
    protected static function amountText(ConversionFacts $facts): string
    {
        $exponent = MinorUnits::exponent($facts->currency);
        $units = (string) MinorUnits::of($facts->value, $facts->currency);
        if ($exponent === 0) {
            return $units;
        }
        $units = str_pad($units, $exponent + 1, '0', STR_PAD_LEFT);

        return substr($units, 0, -$exponent) . '.' . substr($units, -$exponent);
    }

    /** amountText() as a JSON number. */
    protected static function amount(ConversionFacts $facts): float|int
    {
        $text = self::amountText($facts);

        return str_contains($text, '.') ? (float) $text : (int) $text;
    }

    /** A text setting, refused when it is not text: a cast would make ["x"] read "Array". */
    protected static function text(array $from, string $key, string $default = ''): string
    {
        $value = $from[$key] ?? $default;
        if (!is_string($value)) {
            throw new DestinationInputException('settings.' . $key, $key . ' must be text.');
        }

        return trim($value);
    }

    /** A setting that must be one of $allowed, its first the default when it is absent or blank. */
    protected static function oneOf(array $from, string $key, array $allowed): string
    {
        $value = self::text($from, $key);
        $value = $value === '' ? $allowed[0] : $value;
        if (!in_array($value, $allowed, true)) {
            throw new DestinationInputException('settings.' . $key, $key . ' must be one of: ' . implode(', ', $allowed) . '.');
        }

        return $value;
    }

    /** A test event code: optional, letters and digits. */
    protected static function testEventCode(array $from): string
    {
        $code = self::text($from, 'test_event_code');
        if ($code !== '' && preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/D', $code) !== 1) {
            throw new DestinationInputException('settings.test_event_code', 'test_event_code must be the code from the platform\'s test events tool (letters, digits, - and _), or empty.');
        }

        return $code;
    }

    /** The platform's error words from an answer, '' when it gave none. */
    private static function words(array $decoded, string $body): string
    {
        $text = $decoded['error']['message'] ?? $decoded['message'] ?? $decoded['error_user_msg'] ?? null;
        if (!is_string($text)) {
            $text = $decoded === [] ? $body : '';
        }

        return trim(mb_substr((string) preg_replace('/\s+/', ' ', $text), 0, 200));
    }
}
