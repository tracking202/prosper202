<?php

declare(strict_types=1);

namespace Prosper202\Edge;

use Prosper202\Click\ClickId;
use Prosper202\Click\PublicClickId;
use Prosper202\Click\PublicId;

/**
 * One visit the edge redirected, as it reports it: the request it answered,
 * and what it decided (the id, the destination, the campaign, cost and
 * payout). Everything else a click's rows hold is worked out by the install
 * from the request, with the click path's own functions (EdgeVisitReader).
 * It names no account: the click is the tracking link's.
 *
 * Documented in documentation/api/34-edge.md.
 */
final readonly class EdgeClick
{
    public const DIRECT = 'direct';
    public const REDIRECTOR = 'redirector';

    /** Seconds the edge's clock may run ahead of the install's. */
    public const CLOCK_SKEW = 300;

    /** The request headers the click path reads; any other (a cookie, say) is refused. */
    public const HEADERS = [
        'user-agent', 'referer', 'accept-language', 'x-requested-with', 'sec-gpc', 'sec-fetch-dest',
        'sec-fetch-mode', 'sec-fetch-site', 'sec-fetch-user', 'sec-ch-ua', 'sec-ch-ua-mobile', 'sec-ch-ua-platform',
        'signature-agent',
    ];

    private const REQUIRED = ['id', 'at', 'entry', 'tracker', 'url', 'ip', 'campaign_id', 'cpc', 'payout', 'destination'];
    private const OPTIONAL = [
        'headers', 'protocol', 'landing_page_id', 'public_id', 'visitor_id', 'rule_id', 'redirect_id', 'reclick',
    ];

    /** A URL column holds 65,535 bytes. */
    private const URL_BYTES = 65535;
    private const HEADER_BYTES = 16384;
    /** 202_clicks.click_cpc holds amounts below this (DECIMAL(7,5)), and a server that is not strict cuts a larger one. */
    private const CPC_BELOW = 100;
    private const DECIMAL = '/\A\d{1,6}(?:\.\d{1,5})?\z/';

    /** @param array<string, string> $headers */
    private function __construct(
        public int $id,
        public int $at,
        public string $entry,
        public int $tracker,
        public string $url,
        public string $ip,
        public array $headers,
        public string $protocol,
        public int $campaignId,
        public int $landingPageId,
        public string $cpc,
        public string $payout,
        public string $destination,
        public string $publicId,
        #[\SensitiveParameter] public ?string $visitorId,
        public int $ruleId,
        public int $redirectId,
        public bool $reclick,
    ) {
    }

    /** @throws EdgeClickRefused naming the field */
    public static function read(mixed $sent, int $now): self
    {
        if (!is_array($sent) || ($sent !== [] && array_is_list($sent))) {
            throw self::invalid('A click is an object');
        }
        $unknown = array_diff(array_map(strval(...), array_keys($sent)), self::REQUIRED, self::OPTIONAL);
        if ($unknown !== []) {
            throw self::invalid('The install reads no click field named ' . self::shown(reset($unknown)));
        }
        foreach (self::REQUIRED as $field) {
            if (!array_key_exists($field, $sent)) {
                throw self::invalid("$field is required");
            }
        }

        $id = self::whole($sent, 'id', 1);
        if (!ClickId::isEdge($id) || $id > PublicClickId::MAX_CLICK_ID) {
            throw new EdgeClickRefused(
                EdgeClickRefused::ID_RANGE,
                'id is ' . ClickId::EDGE_FIRST . ' to ' . PublicClickId::MAX_CLICK_ID
                    . '; the install gives out the ids below that itself'
            );
        }
        $at = self::whole($sent, 'at', 1);
        if ($at > $now + self::CLOCK_SKEW) {
            throw self::invalid("at is in the future: $at, and the install's clock reads $now");
        }
        $entry = $sent['entry'];
        if ($entry !== self::DIRECT && $entry !== self::REDIRECTOR) {
            throw self::invalid('entry is "direct" or "redirector"');
        }
        $tracker = is_int($sent['tracker']) || is_string($sent['tracker']) ? PublicId::parse($sent['tracker']) : null;
        if ($tracker === null) {
            throw self::invalid('tracker is the link\'s t202id, a whole number from 1');
        }
        $url = self::url($sent, 'url');
        $ip = $sent['ip'];
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw self::invalid('ip is an IPv4 or IPv6 address');
        }
        $reclick = $sent['reclick'] ?? false;
        if (!is_bool($reclick)) {
            throw self::invalid('reclick is true or false');
        }
        $cpc = self::decimal($sent, 'cpc');
        if ((int) $cpc >= self::CPC_BELOW) {
            throw self::invalid('cpc is at most 99.99999, the most the install stores');
        }
        $landingPageId = self::whole($sent, 'landing_page_id', 0);
        $ruleId = self::whole($sent, 'rule_id', 0);
        $redirectId = self::whole($sent, 'redirect_id', 0);
        if ($entry === self::DIRECT && ($reclick || $landingPageId + $ruleId + $redirectId !== 0)) {
            throw self::invalid('Only a redirector click has a reclick, landing_page_id, rule_id or redirect_id');
        }

        return new self(
            id: $id,
            at: $at,
            entry: $entry,
            tracker: $tracker,
            url: $url,
            ip: (string) inet_ntop((string) inet_pton($ip)),
            headers: self::headers($sent['headers'] ?? []),
            protocol: self::text($sent, 'protocol', 16),
            campaignId: self::whole($sent, 'campaign_id', 0),
            landingPageId: $landingPageId,
            cpc: $cpc,
            payout: self::decimal($sent, 'payout'),
            destination: self::url($sent, 'destination'),
            publicId: self::publicId($sent['public_id'] ?? null, $id),
            visitorId: self::visitorId($sent['visitor_id'] ?? null),
            ruleId: $ruleId,
            redirectId: $redirectId,
            reclick: $reclick,
        );
    }

    /** What tells a repeat from other contents under the same id: every field, in one order. */
    public function fingerprint(): string
    {
        $fields = get_object_vars($this);
        ksort($fields);

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The request as the click path's readers take one: $_SERVER's shape.
     *
     * @return array<string, string>
     */
    public function server(): array
    {
        $server = ['REMOTE_ADDR' => $this->ip, 'SERVER_PROTOCOL' => $this->protocol];
        foreach ($this->headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }

    public function isHttps(): bool
    {
        return stripos($this->url, 'https://') === 0;
    }

    /** @return array<array-key, mixed> the link's query string, as connect2.php leaves $_GET: names in lower case */
    public function sentParams(): array
    {
        $query = parse_url($this->url, PHP_URL_QUERY);
        $get = [];
        if (is_string($query)) {
            parse_str($query, $get);
        }

        return array_change_key_case($get, CASE_LOWER);
    }

    /** @param array<array-key, mixed> $sent */
    private static function whole(array $sent, string $field, int $least): int
    {
        $value = $sent[$field] ?? 0;
        if (!is_int($value) || $value < $least) {
            throw self::invalid("$field is a whole number from $least");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $sent */
    private static function decimal(array $sent, string $field): string
    {
        $value = $sent[$field];
        if (!is_string($value) || preg_match(self::DECIMAL, $value) !== 1) {
            throw self::invalid("$field is an amount as a string, such as \"0.25\": at most 5 decimals");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $sent */
    private static function text(array $sent, string $field, int $most): string
    {
        $value = $sent[$field] ?? '';
        if (!is_string($value) || strlen($value) > $most) {
            throw self::invalid("$field is a string of at most $most bytes");
        }

        return $value;
    }

    /** @param array<array-key, mixed> $sent */
    private static function url(array $sent, string $field): string
    {
        $value = $sent[$field];
        if (
            !is_string($value) || strlen($value) > self::URL_BYTES
            || preg_match('#\A[a-z][a-z0-9+.-]*:[^\r\n]+\z#i', $value) !== 1
            || ($field === 'url' && (preg_match('#\Ahttps?://[^/?\#]#i', $value) !== 1 || parse_url($value) === false))
        ) {
            throw self::invalid("$field is a whole URL of at most " . self::URL_BYTES . ' bytes');
        }

        return $value;
    }

    /** @return array<string, string> */
    private static function headers(mixed $sent): array
    {
        if (!is_array($sent) || ($sent !== [] && array_is_list($sent))) {
            throw self::invalid('headers is an object of header names in lower case');
        }
        foreach ($sent as $name => $value) {
            if (!in_array($name, self::HEADERS, true)) {
                throw self::invalid('The install reads no request header named ' . self::shown((string) $name));
            }
            if (!is_string($value) || strlen($value) > self::HEADER_BYTES) {
                throw self::invalid("headers.$name is a string of at most " . self::HEADER_BYTES . ' bytes');
            }
        }
        ksort($sent);

        return $sent;
    }

    /** '' for a click that is not cloaked. */
    private static function publicId(mixed $sent, int $clickId): string
    {
        if ($sent === null) {
            return '';
        }
        $named = '1' . str_pad((string) $clickId, 12, '0', STR_PAD_LEFT);
        if (!is_string($sent) || preg_match('/\A' . $named . '\d{' . PublicClickId::SUFFIX_DIGITS . '}\z/', $sent) !== 1) {
            throw self::invalid("public_id is \"$named\" and " . PublicClickId::SUFFIX_DIGITS . ' digits, or null');
        }

        return $sent;
    }

    private static function visitorId(mixed $sent): ?string
    {
        if ($sent === null) {
            return null;
        }
        if (!is_string($sent) || preg_match('/\A[0-9a-f]{32}\z/', $sent) !== 1) {
            throw self::invalid('visitor_id is the p202vid cookie, 32 lower-case hex characters, or null');
        }

        return $sent;
    }

    private static function shown(string $name): string
    {
        return '"' . preg_replace('/[^\x20-\x7e]/', '?', substr($name, 0, 40)) . '"';
    }

    private static function invalid(string $message): EdgeClickRefused
    {
        return new EdgeClickRefused(EdgeClickRefused::INVALID, $message);
    }
}
