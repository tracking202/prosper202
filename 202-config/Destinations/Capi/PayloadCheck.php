<?php

declare(strict_types=1);

namespace Prosper202\Destinations\Capi;

/**
 * Reads a conversions API request body someone already sends (Meta's
 * Conversions API, TikTok's Events API, Google's Data Manager API, the
 * Google Ads API click upload or LinkedIn's Conversions API) and lists what
 * would get it rejected or left unmatched: hashes that are missing, wrong or
 * on fields that stay plain, time units, missing dedupe ids, old events.
 *
 * A port of the checker the browser tool runs, finding for finding
 * (PayloadCheckParityTest runs both on the same inputs). It sends nothing,
 * stores nothing and keeps no copy of the payload. Where the browser's
 * checker would stop with a script error (a userIdentifiers that is not a
 * list), this one reports the field instead. A field in a list is named
 * by its position the way the API names body fields (data.0.event_id where
 * the browser's checker writes data[0].event_id).
 */
final class PayloadCheck
{
    public const MAX_BYTES = 1048576;
    public const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    public const META_ACTION = ['email', 'website', 'app', 'phone_call', 'chat', 'physical_store', 'system_generated', 'business_messaging', 'other'];
    public const TIKTOK_STANDARD = ['AddPaymentInfo', 'AddToCart', 'AddToWishlist', 'ApplicationApproval', 'CompleteRegistration', 'Contact', 'CustomizeProduct', 'Download', 'FindLocation', 'InitiateCheckout', 'Purchase', 'Schedule', 'Search', 'StartTrial', 'SubmitApplication', 'SubmitForm', 'Subscribe', 'ViewContent'];
    public const KIND_NAME = [
        'meta' => 'Meta Conversions API',
        'tiktok' => 'TikTok Events API',
        'google' => 'Google Data Manager API',
        'ads' => 'Google Ads API click upload',
        'linkedin' => 'LinkedIn Conversions API',
    ];

    /** @var list<array{severity: string, where: string, message: string}> */
    private array $findings = [];

    private function __construct(private readonly float $nowMs)
    {
    }

    /**
     * @param float $nowMs the time events are judged against, in milliseconds
     * @return array{error: string}|array{kind: string, platform: string, findings: list<array{severity: string, where: string, message: string}>, bad: int, warn: int}
     */
    public static function check(string $text, float $nowMs): array
    {
        $parsed = self::parse($text);
        if (isset($parsed['error'])) {
            return ['error' => match ($parsed['error']) {
                'empty' => 'Paste a payload to check it.',
                'nojson' => 'There’s no JSON here. Paste the request body: the part that starts with {.',
                default => 'This isn’t valid JSON, so no platform would accept it. ' . ($parsed['message'] !== '' ? 'The parser says: ' . $parsed['message'] . '. ' : '') . 'Look for a missing comma, a missing quote or an extra bracket.',
            }];
        }
        $value = $parsed['value'];
        $kind = self::detect($value);
        if ($kind === null) {
            return ['error' => 'This doesn’t look like a Meta, Google, TikTok or LinkedIn conversion payload. Paste the whole request body, including the outer braces.'];
        }
        $check = new self($nowMs);
        if ($parsed['loose']) {
            $check->add('warn', 'JSON', 'There are trailing commas. Strict JSON parsers reject them; remove them.');
        }
        match ($kind) {
            'meta' => $check->meta($value),
            'tiktok' => $check->tiktok($value),
            'google' => $check->google($value),
            'ads' => $check->ads($value),
            'linkedin' => $check->linkedin($value),
        };
        $bad = array_values(array_filter($check->findings, static fn (array $f): bool => $f['severity'] === 'bad'));
        $warn = array_values(array_filter($check->findings, static fn (array $f): bool => $f['severity'] === 'warn'));

        return ['kind' => $kind, 'platform' => self::KIND_NAME[$kind], 'findings' => [...$bad, ...$warn], 'bad' => count($bad), 'warn' => count($warn)];
    }

    /**
     * check() with its verdict, as the API and Setup › Destinations show it:
     * rejected, warnings, ok, or unreadable (not a payload this reads).
     *
     * @return array{verdict: string, message: string, kind: string|null, platform: string|null, bad: int, warn: int, findings: list<array{severity: string, where: string, message: string}>}
     */
    public static function report(string $text, float $nowMs): array
    {
        $check = self::check($text, $nowMs);
        if (isset($check['error'])) {
            return ['verdict' => 'unreadable', 'message' => $check['error'], 'kind' => null, 'platform' => null, 'bad' => 0, 'warn' => 0, 'findings' => []];
        }

        return [
            'verdict' => $check['bad'] > 0 ? 'rejected' : ($check['warn'] > 0 ? 'warnings' : 'ok'),
            'message' => $check['bad'] > 0 ? $check['platform'] . ' would reject this payload.' : ($check['warn'] > 0 ? $check['platform'] . ' would accept this payload; the warnings may cost matches.' : 'Nothing found that ' . $check['platform'] . ' would reject.'),
            'kind' => $check['kind'],
            'platform' => $check['platform'],
            'bad' => $check['bad'],
            'warn' => $check['warn'],
            'findings' => $check['findings'],
        ];
    }

    /**
     * The JSON in $text: a curl command or a "POST url" line before it is
     * skipped, and trailing commas are taken out on a second try (loose).
     *
     * @return array{error: string, message: string}|array{value: mixed, loose: bool}
     */
    public static function parse(string $text): array
    {
        $s = Js::trim($text);
        if ($s === '') {
            return ['error' => 'empty', 'message' => ''];
        }
        $at = strcspn($s, '{[');
        if ($at === strlen($s)) {
            return ['error' => 'nojson', 'message' => ''];
        }
        $s = (string) preg_replace('/\'\s*\z/', '', substr($s, $at));
        try {
            return ['value' => json_decode($s, false, 512, JSON_THROW_ON_ERROR), 'loose' => false];
        } catch (\JsonException $e) {
            try {
                return ['value' => json_decode((string) preg_replace('/,\s*([}\]])/', '$1', $s), false, 512, JSON_THROW_ON_ERROR), 'loose' => true];
            } catch (\JsonException) {
                return ['error' => 'parse', 'message' => mb_substr($e->getMessage(), 0, 140)];
            }
        }
    }

    /** Which platform's request $value is, or null. */
    public static function detect(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = (object) ['data' => $value];
        }
        if (!$value instanceof \stdClass) {
            return null;
        }
        $data = Js::get($value, 'data');
        if (is_array($data) && self::some($data, static fn ($e): bool => Js::truthy($e) && Js::truthy(Js::get($e, 'user_data')))) {
            return 'meta';
        }
        if (Js::truthy(Js::get($value, 'user_data'))) {
            return 'meta';
        }
        if (Js::truthy(Js::get($value, 'event_source')) || Js::truthy(Js::get($value, 'event_source_id')) || Js::truthy(Js::get($value, 'pixel_code'))
            || (is_array($data) && self::some($data, static fn ($e): bool => Js::truthy($e) && (Js::truthy(Js::get($e, 'user')) || Js::truthy(Js::get($e, 'event')))))) {
            return 'tiktok';
        }
        if (is_array(Js::get($value, 'events')) || Js::truthy(Js::get($value, 'destinations'))) {
            return 'google';
        }
        if (is_array(Js::get($value, 'conversions'))) {
            return 'ads';
        }
        if (Js::truthy(Js::get($value, 'conversion')) || Js::truthy(Js::get($value, 'conversionHappenedAt')) || is_array(Js::get($value, 'elements'))) {
            return 'linkedin';
        }

        return null;
    }

    private function meta(mixed $v): void
    {
        if (is_array($v)) {
            $v = (object) ['data' => $v];
        }
        if (!is_array(Js::get($v, 'data'))) {
            $this->add('bad', 'data', 'Events go inside a "data" array.');
            $v = (object) ['data' => [$v]];
        }
        $data = $v->data;
        if (count($data) > 1000) {
            $this->add('bad', 'data', 'There are ' . count($data) . ' events. Meta takes up to 1,000 per request.');
        }
        if (Js::truthy(Js::get($v, 'test_event_code'))) {
            $this->add('warn', 'test_event_code', 'test_event_code is set. Remove it for live traffic.');
        }
        foreach ($data as $i => $e) {
            $e = self::orEmpty($e);
            $w = static fn (string $k): string => 'data.' . $i . '.' . $k;
            if (!Js::truthy(Js::get($e, 'event_name'))) {
                $this->add('bad', $w('event_name'), 'event_name is missing.');
            }
            $src = Js::get($e, 'action_source');
            if (!Js::truthy($src)) {
                $this->add('bad', $w('action_source'), 'action_source is required.');
            } elseif (!in_array($src, self::META_ACTION, true)) {
                $this->add('bad', $w('action_source'), '“' . Js::string($src) . '” isn’t an allowed action_source. Use one of: ' . implode(', ', self::META_ACTION) . '.');
            }
            $this->seconds(Js::get($e, 'event_time'), $w('event_time'), $src === 'website' || !Js::truthy($src) ? 7 : 62);
            if (!Js::truthy(Js::get($e, 'event_id'))) {
                $this->add('warn', $w('event_id'), 'No event_id. If the pixel sends this event too, Meta can only drop the duplicate when both carry the same ID and event name.');
            }
            $ud = Js::get($e, 'user_data');
            if (!Js::truthy($ud) || !(is_array($ud) || $ud instanceof \stdClass) || Js::keyCount($ud) === 0) {
                $this->add('bad', $w('user_data'), 'user_data is empty. Meta needs at least one customer field.');
            } else {
                foreach (['em', 'ph', 'fn', 'ln', 'db', 'ge', 'ct', 'st', 'zp', 'country'] as $k) {
                    if (Js::get($ud, $k) !== null) {
                        $this->hashed(Js::get($ud, $k), $w('user_data.' . $k), $k);
                    }
                }
                $external = Js::get($ud, 'external_id');
                if ($external !== null && self::some(is_array($external) ? $external : [$external], static fn ($x): bool => !self::isHex64i(Js::string($x)))) {
                    $this->add('warn', $w('user_data.external_id'), 'external_id isn’t hashed. That works, but Meta recommends hashing it; send it the same way from the pixel.');
                }
                foreach (['client_ip_address', 'client_user_agent', 'fbc', 'fbp'] as $k) {
                    if (Js::get($ud, $k) !== null) {
                        $this->plain(Js::get($ud, $k), $w('user_data.' . $k), $k);
                    }
                }
                $fbc = Js::get($ud, 'fbc');
                if (Js::truthy($fbc) && !self::isHex64i(Js::string($fbc))) {
                    if (preg_match('/\Afb\.(\d)\.(\d+)\.(.+)\z/', Js::string($fbc), $m) !== 1) {
                        $this->add('bad', $w('user_data.fbc'), 'fbc should look like fb.1.{creation time}.{fbclid}. Don’t send the bare fbclid here.');
                    } elseif (strlen($m[2]) <= 10) {
                        $this->add('warn', $w('user_data.fbc'), 'The time inside fbc looks like seconds. Meta’s format uses milliseconds (13 digits).');
                    }
                }
                $fbp = Js::get($ud, 'fbp');
                if (Js::truthy($fbp) && !self::isHex64i(Js::string($fbp)) && preg_match('/\Afb\.\d\.\d+\.\d+/', Js::string($fbp)) !== 1) {
                    $this->add('bad', $w('user_data.fbp'), 'fbp should look like fb.1.{creation time}.{random number}, copied from the _fbp cookie.');
                }
                $ip = Js::get($ud, 'client_ip_address');
                if (Js::truthy($ip) && !self::isHex64i(Js::string($ip)) && preg_match('/\A(\d{1,3}\.){3}\d{1,3}\z|\A[0-9a-f:]+\z/i', Js::string($ip)) !== 1) {
                    $this->add('bad', $w('user_data.client_ip_address'), 'client_ip_address isn’t a valid IPv4 or IPv6 address.');
                }
                if ($src === 'website' && !Js::truthy(Js::get($ud, 'client_user_agent'))) {
                    $this->add('bad', $w('user_data.client_user_agent'), 'Website events need client_user_agent.');
                }
                if ($src === 'website' && !Js::truthy($fbc) && !Js::truthy(Js::get($ud, 'em')) && !Js::truthy(Js::get($ud, 'ph'))) {
                    $this->add('warn', $w('user_data'), 'No fbc, email or phone. Matching will rely on IP and user agent alone, which is weak.');
                }
                if (Js::get($ud, 'country') === null && (Js::truthy(Js::get($ud, 'em')) || Js::truthy(Js::get($ud, 'ph')))) {
                    $this->add('warn', $w('user_data.country'), 'No country. Meta asks for the hashed country even when all customers are in one country.');
                }
            }
            if ($src === 'website' && !Js::truthy(Js::get($e, 'event_source_url'))) {
                $this->add('bad', $w('event_source_url'), 'Website events need event_source_url.');
            }
            $cd = Js::get($e, 'custom_data');
            $cd = Js::truthy($cd) ? $cd : new \stdClass();
            $this->value(Js::get($cd, 'value'), Js::get($cd, 'currency'), $w('custom_data.value'));
            $this->currency(Js::get($cd, 'currency'), $w('custom_data.currency'));
            if (Js::get($e, 'event_name') === 'Purchase' && Js::get($cd, 'value') === null) {
                $this->add('bad', $w('custom_data'), 'Purchase events need value and currency.');
            }
        }
    }

    private function tiktok(mixed $v): void
    {
        if (Js::truthy(Js::get($v, 'pixel_code')) && !Js::truthy(Js::get($v, 'event_source_id'))) {
            $this->add('bad', 'pixel_code', 'pixel_code is the older Events API 1.0 format. Events API 2.0 uses event_source and event_source_id.');
        }
        $source = Js::get($v, 'event_source');
        if (!Js::truthy($source)) {
            $this->add('bad', 'event_source', 'event_source is missing. Use web, offline or crm.');
        } elseif (!in_array(Js::string($source), ['web', 'app', 'offline', 'crm'], true)) {
            $this->add('bad', 'event_source', '“' . Js::string($source) . '” isn’t a TikTok event source. Use web, offline or crm.');
        }
        if (!Js::truthy(Js::get($v, 'event_source_id'))) {
            $this->add('bad', 'event_source_id', 'event_source_id is missing. For web events it’s your pixel code.');
        }
        if (Js::truthy(Js::get($v, 'test_event_code'))) {
            $this->add('warn', 'test_event_code', 'test_event_code is set. Remove it for live traffic.');
        }
        $data = Js::get($v, 'data');
        if (!is_array($data)) {
            $this->add('bad', 'data', 'Events go inside a "data" array.');
        }
        foreach (is_array($data) ? $data : [] as $i => $e) {
            $e = self::orEmpty($e);
            $w = static fn (string $k): string => 'data.' . $i . '.' . $k;
            $event = Js::get($e, 'event');
            if (!Js::truthy($event)) {
                $this->add('bad', $w('event'), 'event is missing.');
            } elseif (!in_array($event, self::TIKTOK_STANDARD, true)) {
                $this->add('warn', $w('event'), '“' . Js::string($event) . '” isn’t one of TikTok’s standard events, so it counts as a custom event.'
                    . ($event === 'CompletePayment' || $event === 'PlaceAnOrder' ? ' TikTok’s standard event for a sale is now Purchase.' : ''));
            }
            $this->seconds(Js::get($e, 'event_time'), $w('event_time'), 0);
            if (!Js::truthy(Js::get($e, 'event_id'))) {
                $this->add('warn', $w('event_id'), 'No event_id. Send the same event_id from the pixel so TikTok keeps one copy.');
            }
            $u = self::orEmpty(Js::get($e, 'user'));
            if (Js::keyCount($u) === 0) {
                $this->add('bad', $w('user'), 'user is empty. Add an email, phone, ttclid, or IP and user agent.');
            }
            foreach (['email', 'phone', 'external_id'] as $k) {
                if (Js::get($u, $k) !== null) {
                    $this->hashed(Js::get($u, $k), $w('user.' . $k), $k);
                }
            }
            foreach (['ttclid', 'ttp', 'ip', 'user_agent'] as $k) {
                if (Js::get($u, $k) !== null) {
                    $this->plain(Js::get($u, $k), $w('user.' . $k), $k);
                }
            }
            $p = self::orEmpty(Js::get($e, 'properties'));
            $this->value(Js::get($p, 'value'), Js::get($p, 'currency'), $w('properties.value'));
            $this->currency(Js::get($p, 'currency'), $w('properties.currency'));
        }
    }

    private function google(mixed $v): void
    {
        $destinations = Js::get($v, 'destinations');
        $destinations = is_array($destinations) ? $destinations : [];
        if ($destinations === []) {
            $this->add('bad', 'destinations', 'destinations is missing. It names the Google Ads account and the conversion action.');
        }
        foreach ($destinations as $i => $x) {
            $x = self::orEmpty($x);
            $a = self::orEmpty(Js::get($x, 'operatingAccount'));
            $accountId = Js::get($a, 'accountId');
            if (!Js::truthy($accountId)) {
                $this->add('bad', 'destinations.' . $i . '.operatingAccount.accountId', 'The Google Ads customer ID is missing.');
            } elseif (preg_match('/\A\d{10}\z/', Js::string($accountId)) !== 1) {
                $this->add('bad', 'destinations.' . $i . '.operatingAccount.accountId', '“' . Js::string($accountId) . '” should be the 10-digit customer ID with no dashes.');
            }
            $type = Js::get($a, 'accountType');
            if (Js::truthy($type) && $type !== 'GOOGLE_ADS') {
                $this->add('warn', 'destinations.' . $i . '.operatingAccount.accountType', 'accountType is ' . Js::string($type) . '. For Google Ads conversions it’s GOOGLE_ADS.');
            }
            if (!Js::truthy(Js::get($x, 'productDestinationId'))) {
                $this->add('bad', 'destinations.' . $i . '.productDestinationId', 'productDestinationId (the conversion action ID) is missing.');
            }
        }
        if (!Js::truthy(Js::get($v, 'encoding'))) {
            $this->add('warn', 'encoding', 'No encoding. Say HEX (or BASE64) so Google reads the hashes right.');
        }
        if (!Js::truthy(Js::get($v, 'consent'))) {
            $this->add('warn', 'consent', 'No consent. Without adUserData consent, the user data may not be used.');
        }
        if (Js::get($v, 'validateOnly') === true) {
            $this->add('warn', 'validateOnly', 'validateOnly is true, so nothing is recorded. Set it to false to send for real.');
        }
        $events = Js::get($v, 'events');
        $events = is_array($events) ? $events : [];
        if ($events === []) {
            $this->add('bad', 'events', 'events is empty.');
        }
        if (count($events) > 2000) {
            $this->add('bad', 'events', 'There are ' . count($events) . ' events. The Data Manager API takes up to 2,000 per request.');
        }
        foreach ($events as $i => $e) {
            $e = self::orEmpty($e);
            $w = static fn (string $k): string => 'events.' . $i . '.' . $k;
            $stamp = Js::get($e, 'eventTimestamp');
            if (!Js::truthy($stamp)) {
                $this->add('bad', $w('eventTimestamp'), 'eventTimestamp is missing.');
            } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})\z/', Js::string($stamp)) !== 1) {
                $this->add('bad', $w('eventTimestamp'), '“' . Js::string($stamp) . '” isn’t RFC 3339. Use 2026-12-14T15:07:00-05:00, or a UTC time ending in Z.');
            }
            if (!Js::truthy(Js::get($e, 'transactionId'))) {
                $this->add('warn', $w('transactionId'), 'No transactionId. Website conversions need it to match the Google tag’s transaction_id; imports use it to stop duplicates.');
            }
            $ids = self::orEmpty(Js::get($e, 'adIdentifiers'));
            $userData = Js::get($e, 'userData');
            $uids = Js::truthy($userData) && is_array(Js::get($userData, 'userIdentifiers')) ? Js::get($userData, 'userIdentifiers') : [];
            $device = Js::get($e, 'eventDeviceInfo');
            if (!Js::truthy(Js::get($ids, 'gclid')) && !Js::truthy(Js::get($ids, 'gbraid')) && !Js::truthy(Js::get($ids, 'wbraid')) && $uids === []
                && !(Js::truthy($device) && Js::truthy(Js::get($device, 'ipAddress'))) && !Js::truthy(Js::get($ids, 'sessionAttributes'))) {
                $this->add('bad', $w('adIdentifiers'), 'No click ID, user data or IP address, so there’s nothing to match.');
            }
            foreach (['gclid', 'gbraid', 'wbraid'] as $k) {
                if (Js::truthy(Js::get($ids, $k))) {
                    $this->plain(Js::get($ids, $k), $w('adIdentifiers.' . $k), $k);
                }
            }
            foreach ($uids as $j => $u) {
                $u = self::orEmpty($u);
                $q = static fn (string $k): string => $w('userData.userIdentifiers.' . $j . '.' . $k);
                if (Js::get($u, 'emailAddress') !== null) {
                    $this->hashed(Js::get($u, 'emailAddress'), $q('emailAddress'), 'emailAddress');
                }
                if (Js::get($u, 'phoneNumber') !== null) {
                    $this->hashed(Js::get($u, 'phoneNumber'), $q('phoneNumber'), 'phoneNumber');
                }
                $address = Js::get($u, 'address');
                if (Js::truthy($address)) {
                    if (Js::get($address, 'givenName') !== null) {
                        $this->hashed(Js::get($address, 'givenName'), $q('address.givenName'), 'givenName');
                    }
                    if (Js::get($address, 'familyName') !== null) {
                        $this->hashed(Js::get($address, 'familyName'), $q('address.familyName'), 'familyName');
                    }
                    $region = Js::get($address, 'regionCode');
                    if ($region !== null) {
                        if (self::isHex64i(Js::string($region))) {
                            $this->add('bad', $q('address.regionCode'), 'regionCode is hashed. Google wants the plain two-letter code, like US.');
                        } elseif (preg_match('/\A[A-Z]{2}\z/', Js::string($region)) !== 1) {
                            $this->add('bad', $q('address.regionCode'), 'regionCode should be a two-letter code in capitals, like US.');
                        }
                    }
                    $postal = Js::get($address, 'postalCode');
                    if ($postal !== null && self::isHex64i(Js::string($postal))) {
                        $this->add('bad', $q('address.postalCode'), 'postalCode is hashed. Google wants it plain.');
                    }
                    if (!Js::truthy(Js::get($address, 'givenName')) || !Js::truthy(Js::get($address, 'familyName')) || !Js::truthy($region) || !Js::truthy($postal)) {
                        $this->add('bad', $q('address'), 'An address needs givenName, familyName, regionCode and postalCode together.');
                    }
                }
                if (Js::keyCount($u) > 1) {
                    $this->add('bad', $w('userData.userIdentifiers.' . $j), 'Each identifier entry holds one kind of value. Put email, phone and address in separate entries.');
                }
            }
            $this->value(Js::get($e, 'conversionValue'), Js::get($e, 'currency'), $w('conversionValue'));
            $this->currency(Js::get($e, 'currency'), $w('currency'));
        }
    }

    private function ads(mixed $v): void
    {
        if (Js::get($v, 'partialFailure') !== true && Js::get($v, 'partial_failure') !== true) {
            $this->add('bad', 'partialFailure', 'partialFailure must be true for click conversion uploads.');
        }
        $this->add('warn', 'endpoint', 'This is the Google Ads API upload. Since June 15, 2026, new setups must use the Data Manager API instead.');
        foreach ((array) Js::get($v, 'conversions') as $i => $c) {
            $c = self::orEmpty($c);
            $w = static fn (string $k): string => 'conversions.' . $i . '.' . $k;
            $action = self::firstTruthy(Js::get($c, 'conversionAction'), Js::get($c, 'conversion_action'));
            if (!Js::truthy($action)) {
                $this->add('bad', $w('conversionAction'), 'conversionAction is missing.');
            } elseif (preg_match('/\Acustomers\/\d+\/conversionActions\/\d+\z/', Js::string($action)) !== 1) {
                $this->add('bad', $w('conversionAction'), 'conversionAction should be customers/{customer ID}/conversionActions/{action ID}, digits only.');
            }
            $at = self::firstTruthy(Js::get($c, 'conversionDateTime'), Js::get($c, 'conversion_date_time'));
            if (!Js::truthy($at)) {
                $this->add('bad', $w('conversionDateTime'), 'conversionDateTime is missing.');
            } elseif (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}\z/', Js::string($at)) !== 1) {
                $this->add('bad', $w('conversionDateTime'), '“' . Js::string($at) . '” should be yyyy-mm-dd hh:mm:ss+hh:mm, with a space and a time zone offset, like 2026-12-14 15:07:00-05:00.');
            }
            $ui = self::firstTruthy(Js::get($c, 'userIdentifiers'), Js::get($c, 'user_identifiers'));
            if (Js::truthy($ui) && !is_array($ui)) {
                $this->add('bad', $w('userIdentifiers'), 'userIdentifiers must be a list.');
                $ui = [];
            }
            $ui = is_array($ui) ? $ui : [];
            if (!Js::truthy(Js::get($c, 'gclid')) && !Js::truthy(Js::get($c, 'gbraid')) && !Js::truthy(Js::get($c, 'wbraid')) && $ui === []) {
                $this->add('bad', $w('gclid'), 'No gclid, gbraid, wbraid or user identifiers.');
            }
            if (Js::truthy(self::firstTruthy(Js::get($c, 'customVariables'), Js::get($c, 'custom_variables'))) && $ui !== []) {
                $this->add('bad', $w('customVariables'), 'Conversions with both custom variables and user identifiers are rejected.');
            }
            if (count($ui) > 5) {
                $this->add('bad', $w('userIdentifiers'), 'Up to five user identifiers per conversion.');
            }
            foreach ($ui as $j => $u) {
                $u = self::orEmpty($u);
                if (Js::get($u, 'hashedEmail') !== null) {
                    $this->hashed(Js::get($u, 'hashedEmail'), $w('userIdentifiers.' . $j . '.hashedEmail'), 'hashedEmail');
                }
                if (Js::get($u, 'hashedPhoneNumber') !== null) {
                    $this->hashed(Js::get($u, 'hashedPhoneNumber'), $w('userIdentifiers.' . $j . '.hashedPhoneNumber'), 'hashedPhoneNumber');
                }
                if (Js::truthy(Js::get($u, 'addressInfo'))) {
                    $this->add('bad', $w('userIdentifiers.' . $j . '.addressInfo'), 'addressInfo isn’t supported for click conversion uploads.');
                }
            }
            if (!Js::truthy(Js::get($c, 'orderId')) && !Js::truthy(Js::get($c, 'order_id'))) {
                $this->add('warn', $w('orderId'), 'No orderId. It stops duplicates, and you need it for later adjustments.');
            }
            $this->value(Js::get($c, 'conversionValue'), Js::get($c, 'currencyCode'), $w('conversionValue'));
            $this->currency(Js::get($c, 'currencyCode'), $w('currencyCode'));
            if (!Js::truthy(Js::get($c, 'consent'))) {
                $this->add('warn', $w('consent'), 'No consent.adUserData. Google strongly recommends setting it.');
            }
        }
    }

    private function linkedin(mixed $v): void
    {
        $elements = Js::get($v, 'elements');
        $list = is_array($elements) ? $elements : [$v];
        foreach ($list as $i => $e) {
            $e = self::orEmpty($e);
            $w = static fn (string $k): string => (count($list) > 1 || is_array($elements) ? 'elements.' . $i . '.' : '') . $k;
            $conversion = Js::get($e, 'conversion');
            if (!Js::truthy($conversion)) {
                $this->add('bad', $w('conversion'), 'conversion (the conversion rule URN) is missing.');
            } elseif (preg_match('/\Aurn:lla:llaPartnerConversion:\d+\z/', Js::string($conversion)) !== 1) {
                $this->add('bad', $w('conversion'), 'conversion should be urn:lla:llaPartnerConversion:{rule ID}.');
            }
            $at = Js::get($e, 'conversionHappenedAt');
            if ($at === null) {
                $this->add('bad', $w('conversionHappenedAt'), 'conversionHappenedAt is missing.');
            } elseif (Js::toNumber($at) < 1e12) {
                $this->add('bad', $w('conversionHappenedAt'), Js::string($at) . ' is in seconds. LinkedIn wants milliseconds: add three zeros.');
            } elseif (($this->nowMs - Js::toNumber($at)) / 864e5 > 90) {
                $this->add('bad', $w('conversionHappenedAt'), 'The conversion is more than 90 days old. LinkedIn only takes the past 90 days.');
            } elseif (Js::toNumber($at) > $this->nowMs + 300000) {
                $this->add('bad', $w('conversionHappenedAt'), 'The conversion time is in the future.');
            }
            $cv = Js::get($e, 'conversionValue');
            if (Js::truthy($cv)) {
                if (!is_string(Js::get($cv, 'amount'))) {
                    $this->add('bad', $w('conversionValue.amount'), 'amount must be a string, like "50.00".');
                }
                $this->currency(Js::get($cv, 'currencyCode'), $w('conversionValue.currencyCode'));
            }
            $user = Js::get($e, 'user');
            $ids = Js::truthy($user) && is_array(Js::get($user, 'userIds')) ? Js::get($user, 'userIds') : [];
            $info = Js::truthy($user) ? Js::get($user, 'userInfo') : $user;
            $named = Js::truthy($info) && Js::truthy(Js::get($info, 'firstName')) && Js::truthy(Js::get($info, 'lastName'));
            if ($ids === [] && !$named && !(Js::truthy($user) && Js::truthy(Js::get($user, 'lead')))) {
                $this->add('bad', $w('user.userIds'), 'No identifier. Send a hashed email, li_fat_id, IP, or first and last name.');
            }
            foreach ($ids as $j => $u) {
                $u = self::orEmpty($u);
                $type = Js::string(self::firstTruthy(Js::get($u, 'idType'), ''));
                if (str_starts_with($type, 'SHA256_')) {
                    $this->hashed(Js::get($u, 'idValue'), $w('user.userIds.' . $j), Js::string(Js::get($u, 'idType')));
                } elseif (Js::get($u, 'idType') === 'LINKEDIN_FIRST_PARTY_ADS_TRACKING_UUID' || Js::get($u, 'idType') === 'PLAINTEXT_IP_ADDRESS') {
                    $this->plain(Js::get($u, 'idValue'), $w('user.userIds.' . $j), (string) Js::get($u, 'idType'));
                } elseif (str_contains($type, 'EMAIL')) {
                    $this->add('bad', $w('user.userIds.' . $j), 'Use idType SHA256_EMAIL with a hashed email.');
                }
            }
            if (!Js::truthy(Js::get($e, 'eventId'))) {
                $this->add('warn', $w('eventId'), 'No eventId. If the Insight Tag sends this too, LinkedIn can only drop the duplicate when both have the same ID.');
            }
        }
    }

    private function hashed(mixed $value, string $where, string $label): void
    {
        foreach (is_array($value) ? $value : [$value] as $x) {
            $s = $x === null ? '' : Js::string($x);
            if ($s === '') {
                $this->add('bad', $where, $label . ' is empty. Leave the field out instead of sending an empty value.');
                continue;
            }
            if (preg_match('/\A[0-9a-f]{64}\z/', $s) === 1) {
                if ($s === self::EMPTY_SHA256) {
                    $this->add('bad', $where, $label . ' is the SHA-256 of an empty string. The value was blank before it was hashed.');
                }
                continue;
            }
            if (self::isHex64i($s)) {
                $this->add('warn', $where, $label . ' is a hash in capitals. Send the lowercase hex digest.');
                continue;
            }
            if (str_contains($s, '@')) {
                $this->add('bad', $where, $label . ' is a plain email address. Normalise it, then hash it with SHA-256.');
            } elseif (preg_match('/\A\+?[\d\s().-]{7,}\z/', $s) === 1) {
                $this->add('bad', $where, $label . ' is a plain phone number. Normalise it, then hash it with SHA-256.');
            } elseif (preg_match('/\A[0-9a-f]{32}\z/i', $s) === 1) {
                $this->add('bad', $where, $label . ' looks like an MD5 hash (32 characters). It has to be SHA-256 (64 characters).');
            } elseif (preg_match('/\A[A-Za-z0-9+\/]{43}=\z/', $s) === 1) {
                $this->add('warn', $where, $label . ' looks like a Base64 hash. This platform expects hex unless you say otherwise.');
            } else {
                $this->add('bad', $where, $label . ' isn’t a SHA-256 hash (64 hex characters). Normalise the value, then hash it.');
            }
        }
    }

    private function plain(mixed $value, string $where, string $label): void
    {
        if (self::isHex64i($value === null ? '' : Js::string($value))) {
            $this->add('bad', $where, $label . ' is hashed. Send it as is, or the platform can’t use it.');
        }
    }

    private function seconds(mixed $x, string $where, int $maxDays): void
    {
        if ($x === null || $x === '') {
            $this->add('bad', $where, 'The event time is missing.');

            return;
        }
        if (is_string($x) && preg_match('/\A\d+\z/', $x) !== 1) {
            $this->add('bad', $where, 'The event time must be a Unix timestamp in seconds, not a date string.');

            return;
        }
        $n = Js::toNumber($x);
        if ($n > 1e11) {
            $this->add('bad', $where, Js::number($n) . ' is in milliseconds. This field is in seconds: drop the last three digits.');

            return;
        }
        $age = ($this->nowMs / 1000 - $n) / 86400;
        if ($age < -0.01) {
            $this->add('bad', $where, 'The event time is in the future.');
        } elseif ($maxDays > 0 && $age > $maxDays) {
            $this->add('bad', $where, 'The event is ' . Js::number(floor($age)) . ' days old; the limit here is ' . $maxDays . ' days.');
        }
        if (is_string($x)) {
            $this->add('warn', $where, 'The event time is a string. Send it as a number.');
        }
    }

    private function currency(mixed $c, string $where): void
    {
        if ($c === null) {
            return;
        }
        $s = Js::string($c);
        if (preg_match('/\A[A-Z]{3}\z/', $s) !== 1) {
            $this->add(preg_match('/\A[a-z]{3}\z/', $s) === 1 ? 'warn' : 'bad', $where, '“' . $s . '” isn’t a three-letter currency code in capitals, like USD.');
        }
    }

    private function value(mixed $x, mixed $c, string $where): void
    {
        if ($x === null) {
            return;
        }
        if (is_string($x)) {
            if (preg_match('/\A-?\d+(\.\d+)?\z/', $x) === 1) {
                $this->add('warn', $where, 'The value is a string. Send it as a number, like 129.9.');
            } else {
                $this->add('bad', $where, 'The value “' . $x . '” isn’t a number. Remove currency signs and commas.');
            }
        }
        if ($c === null) {
            $this->add('bad', $where, 'There’s a value but no currency.');
        }
    }

    private function add(string $severity, string $where, string $message): void
    {
        $this->findings[] = ['severity' => $severity, 'where' => $where, 'message' => $message];
    }

    private static function isHex64i(string $s): bool
    {
        return preg_match('/\A[0-9a-fA-F]{64}\z/', $s) === 1;
    }

    /** `v || {}`. */
    private static function orEmpty(mixed $value): mixed
    {
        return Js::truthy($value) ? $value : new \stdClass();
    }

    /** `a || b`. */
    private static function firstTruthy(mixed $a, mixed $b): mixed
    {
        return Js::truthy($a) ? $a : $b;
    }

    /** @param array<mixed> $list */
    private static function some(array $list, \Closure $test): bool
    {
        foreach ($list as $item) {
            if ($test($item)) {
                return true;
            }
        }

        return false;
    }
}
