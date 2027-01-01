<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

/**
 * Google's Data Manager API (events:ingest) as a Google Ads destination
 * sends through it: the request, what its answer means, and what Google
 * says later of an event it took. No request is made here
 * (GoogleAdsDestination makes them).
 *
 * Google takes an event at once and decides on it afterwards: a 200 carries
 * a request id, and requestStatus:retrieve says within a day whether the
 * conversion was counted (DestinationVerdicts asks it).
 *
 * An event under a transaction id the conversion action already holds
 * changes that conversion's value. There is no retraction: a sale refunded
 * in full goes to 0 and still counts as one conversion.
 */
final class GoogleDataManager
{
    /** The google_api setting: which of Google's two APIs a destination sends through. */
    public const SETTING = 'google_api';
    public const DATA_MANAGER = 'data_manager';
    public const GOOGLE_ADS = 'google_ads';
    public const APIS = [self::DATA_MANAGER, self::GOOGLE_ADS];

    public const HOST = 'datamanager.googleapis.com';
    public const SCOPE = 'https://www.googleapis.com/auth/datamanager';
    public const INGEST_URL = 'https://' . self::HOST . '/v1/events:ingest';
    public const STATUS_URL = 'https://' . self::HOST . '/v1/requestStatus:retrieve?requestId=';
    /** The longest request id kept (202_destination_verdicts.request_id). */
    public const REQUEST_ID_BYTES = 255;

    /** What the log says of an event Google took and has not decided on. */
    public const ACCEPTED = 'accepted by Google, which says within a day whether it counted it';

    public const COUNTED = 'counted';
    public const PENDING = 'pending';
    public const RETRY = 'retry';
    public const REFUSED = 'refused';
    /** Google holds the conversion under this transaction id already. */
    public const DUPLICATE = 'duplicate';
    /** Google did not say (the request for its verdict failed). */
    public const UNREAD = 'unread';

    private const REASON_PREFIX = 'PROCESSING_ERROR_REASON_';
    private const WARNING_PREFIX = 'PROCESSING_WARNING_REASON_';
    /** What a later try can change. */
    private const PASSING = ['TOO_RECENT_CLICK', 'DESTINATION_TOO_RECENTLY_CREATED', 'INTERNAL_ERROR'];
    /** The conversion action or a setting of the account, which may be one campaign's: only the row waits. */
    private const ACTION_REASONS = ['INVALID_DESTINATION', 'INVALID_CONVERSION_ACTION_ID', 'INVALID_CONVERSION_ACTION_TYPE'];
    /** The Google user, the Cloud project or the account: nothing sends until the operator mends it. */
    private const ACCOUNT_REASONS = [
        'NOT_ALLOWLISTED', 'OPERATING_ACCOUNT_LOGIN_ACCOUNT_MISMATCH', 'DESTINATION_ACCOUNT_TYPE_MISMATCH', 'TERMS_AND_CONDITIONS_NOT_SIGNED',
        'DESTINATION_ACCOUNT_NOT_ENABLED_ENHANCED_CONVERSIONS_FOR_LEADS', 'DESTINATION_ACCOUNT_DATA_POLICY_PROHIBITS_ENHANCED_CONVERSIONS',
        'DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED', 'EU_POLITICAL_ADVERTISING_DECLARATION_REQUIRED',
    ];
    private const HINTS = [
        'SERVICE_DISABLED' => 'turn on the Data Manager API in the Google Cloud project of your OAuth client, then wait a few minutes',
        'ACCESS_TOKEN_SCOPE_INSUFFICIENT' => 'press Connect Google Ads on Setup › Destinations again and allow every permission Google lists',
    ];

    /**
     * The request for one ClickConversion (GoogleAdsDestination::conversion()),
     * so both APIs are sent the same click id, value, time and hashes.
     *
     * @param array<string, mixed> $conversion
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function request(array $conversion, array $settings, int $time, string $zone, bool $test): array
    {
        [$owner, $actionId] = self::action((string) $conversion['conversionAction']);
        $destination = ['operatingAccount' => self::account($owner)];
        if (isset($settings['login_customer_id'])) {
            $destination['loginAccount'] = self::account((string) $settings['login_customer_id']);
        }
        $destination['productDestinationId'] = $actionId;

        $event = [
            'transactionId' => $conversion['orderId'],
            'eventTimestamp' => self::timestamp($time, $zone),
            'eventSource' => 'WEB',
            'conversionValue' => $conversion['conversionValue'],
            'currency' => $conversion['currencyCode'],
        ];
        $clickIds = array_intersect_key($conversion, array_flip(GoogleAdsDestination::CLICK_IDS));
        if ($clickIds !== []) {
            $event['adIdentifiers'] = $clickIds;
        }
        $identifiers = [];
        foreach ($conversion['userIdentifiers'] ?? [] as $identifier) {
            $identifiers[] = isset($identifier['hashedEmail']) ? ['emailAddress' => $identifier['hashedEmail']] : ['phoneNumber' => $identifier['hashedPhoneNumber']];
        }
        if ($identifiers !== []) {
            $event['userData'] = ['userIdentifiers' => $identifiers];
        }
        if (isset($conversion['consent'])) {
            $event['consent'] = array_map(static fn (string $stated): string => 'CONSENT_' . $stated, $conversion['consent']);
        }

        return ['destinations' => [$destination], 'events' => [$event], 'encoding' => 'HEX', 'validateOnly' => $test];
    }

    /**
     * What Google's answer to events:ingest means. An accepted event is
     * delivered, with its request id in the summary. A test passes when
     * Google found nothing wrong but its made-up click.
     */
    public static function answer(int $status, string $body, bool $test, int $now): SendResult
    {
        $decoded = self::decode($body);
        if ($status >= 200 && $status < 300) {
            if ($test && $decoded !== null && !isset($decoded['error'])) {
                return new SendResult(true, false, $status, '', messages: self::fieldWarnings($decoded));
            }
            $id = $decoded['requestId'] ?? null;
            if (!is_string($id) || $id === '' || strlen($id) > self::REQUEST_ID_BYTES) {
                // The transaction id makes a second try safe: Google changes the conversion it holds rather than adding one.
                return new SendResult(false, !$test, $status, 'Google\'s Data Manager API answered ' . $status . ' without a request id to check the conversion by');
            }
            $warnings = self::fieldWarnings($decoded);

            return new SendResult(true, false, $status, self::ACCEPTED . ($warnings === [] ? '' : '; it warned: ' . implode(' ', $warnings)), ['request_id' => $id], $warnings);
        }

        [$reasons, $messages, $fields] = self::errors($decoded['error'] ?? null);
        if ($test && $fields !== [] && array_filter($fields, static fn (string $f): bool => !str_ends_with($f, 'gclid')) === []) {
            return new SendResult(true, false, $status, '');
        }
        $text = $messages !== [] ? implode(' ', $messages) : trim(mb_substr((string) preg_replace('/\s+/', ' ', $body), 0, 200));
        $why = 'Google\'s Data Manager API answered ' . $status . ($text !== '' ? ': ' . $text : '');
        if ($test) {
            return new SendResult(false, false, $status, $why, messages: $messages);
        }
        // A 401 is an access token gone stale mid-run: a plain retry mints another.
        $account = $status === 403 || array_intersect($reasons, self::ACCOUNT_REASONS) !== [];
        if ($status !== 401 && ($account || array_intersect($reasons, self::ACTION_REASONS) !== [])) {
            $hint = array_values(array_intersect_key(self::HINTS, array_flip($reasons)))[0] ?? ($account
                ? 'fix the connected Google user\'s access or the customer IDs on Setup › Destinations'
                : 'fix this conversion action on Setup › Destinations');

            return new SendResult(false, true, $status, SendResult::FOR_OPERATOR . $hint . '; ' . $why, waitUntil: $now + GoogleAdsDestination::AUTH_WAIT, destinationWaits: $account);
        }
        if (in_array('CONVERSION_ACTION_TOO_RECENTLY_CREATED', $reasons, true)) {
            return new SendResult(false, true, $status, 'waiting: ' . $text, waitUntil: $now + GoogleAdsDestination::CLICK_HOLD);
        }

        return new SendResult(false, $status >= 500 || in_array($status, [401, 408, 409, 429], true), $status, $why);
    }

    /**
     * What requestStatus:retrieve says of a request that carried one event.
     *
     * @return array{state: string, reason: string, status: int} reason is '' for a conversion counted without a warning
     */
    public static function verdict(int $status, string $body): array
    {
        $unread = static fn (string $why): array => ['state' => self::UNREAD, 'reason' => $why, 'status' => $status];
        $decoded = self::decode($body);
        if ($status < 200 || $status >= 300) {
            $messages = self::errors($decoded['error'] ?? null)[1];

            return $unread('Google answered ' . $status . ($messages !== [] ? ': ' . implode(' ', $messages) : ''));
        }
        $destinations = $decoded['requestStatusPerDestination'] ?? null;
        $answer = is_array($destinations) && count($destinations) === 1 ? ($destinations[0] ?? null) : null;
        if (!is_array($answer) || !is_string($answer['requestStatus'] ?? null)) {
            return $unread('Google\'s answer does not say what became of the conversion');
        }
        $errors = self::reasons($answer['errorInfo']['errorCounts'] ?? [], self::REASON_PREFIX);
        $warnings = self::reasons($answer['warningInfo']['warningCounts'] ?? [], self::WARNING_PREFIX);
        $say = static fn (string $state, string $reason): array => ['state' => $state, 'reason' => $reason, 'status' => $status];
        if ($answer['requestStatus'] === 'PROCESSING' || $answer['requestStatus'] === 'REQUEST_STATUS_UNKNOWN') {
            return $say(self::PENDING, '');
        }
        if ($errors !== []) {
            $named = implode(', ', $errors);

            return match (true) {
                in_array('DUPLICATE_TRANSACTION_ID', $errors, true) => $say(self::DUPLICATE, $named),
                array_diff($errors, self::PASSING) === [] => $say(self::RETRY, $named),
                default => $say(self::REFUSED, $named . self::because($errors)),
            };
        }

        return match ($answer['requestStatus']) {
            'SUCCESS', 'PARTIAL_SUCCESS' => $say(self::COUNTED, $warnings === [] ? '' : 'counted by Google, with a warning: ' . implode(', ', $warnings)),
            'FAILED' => $say(self::REFUSED, 'Google gave no reason'),
            default => $unread('Google answered with a status this version does not know: ' . mb_substr($answer['requestStatus'], 0, 60)),
        };
    }

    /**
     * A conversion action's owner and number. The account in the request
     * must be the one that owns the action.
     *
     * @return array{0: string, 1: string}
     */
    private static function action(string $resource): array
    {
        if (preg_match('/\Acustomers\/([0-9]{10})\/conversionActions\/([1-9][0-9]{0,18})\z/D', $resource, $m) !== 1) {
            throw new DestinationInputException('settings.conversion_action', 'the conversion action ' . $resource . ' names no account and action');
        }

        return [$m[1], $m[2]];
    }

    /** @return array{accountType: string, accountId: string} */
    private static function account(string $id): array
    {
        return ['accountType' => 'GOOGLE_ADS', 'accountId' => $id];
    }

    /** RFC 3339 in $zone, with the offset in force at that instant. */
    private static function timestamp(int $time, string $zone): string
    {
        return str_replace(' ', 'T', GoogleAdsDestination::dateTime($time, $zone));
    }

    /** @return array<string, mixed>|null */
    private static function decode(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A google.rpc.Status: its reasons, what it says in sentences, and the
     * request fields it names.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private static function errors(mixed $error): array
    {
        $reasons = $messages = $fields = [];
        foreach (is_array($error) && is_array($error['details'] ?? null) ? $error['details'] : [] as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            if (is_string($detail['reason'] ?? null)) {
                $reasons[] = $detail['reason'];
            }
            foreach (is_array($detail['fieldViolations'] ?? null) ? $detail['fieldViolations'] : [] as $violation) {
                if (!is_array($violation)) {
                    continue;
                }
                $field = is_string($violation['field'] ?? null) ? $violation['field'] : '';
                $reason = is_string($violation['reason'] ?? null) ? $violation['reason'] : '';
                $said = is_string($violation['description'] ?? null) ? mb_substr($violation['description'], 0, 200) : '';
                $fields[] = $field;
                if ($reason !== '') {
                    $reasons[] = $reason;
                }
                $messages[] = trim(implode(': ', array_filter([$reason, $field, $said], static fn (string $s): bool => $s !== '')));
            }
        }
        if ($messages === [] && is_array($error) && is_string($error['message'] ?? null)) {
            $messages[] = trim(mb_substr((string) preg_replace('/\s+/', ' ', $error['message']), 0, 200));
        }

        return [array_values(array_unique($reasons)), $messages, $fields];
    }

    /**
     * @param array<string, mixed> $decoded
     * @return list<string>
     */
    private static function fieldWarnings(array $decoded): array
    {
        $out = [];
        foreach (is_array($decoded['fieldWarnings'] ?? null) ? $decoded['fieldWarnings'] : [] as $warning) {
            if (is_array($warning)) {
                $parts = array_filter([$warning['reason'] ?? null, $warning['field'] ?? null, $warning['description'] ?? null], static fn (mixed $s): bool => is_string($s) && $s !== '');
                $out[] = mb_substr(implode(': ', $parts), 0, 200);
            }
        }

        return $out;
    }

    /** @return list<string> the reasons Google counted, without their prefix */
    private static function reasons(mixed $counts, string $prefix): array
    {
        $out = [];
        foreach (is_array($counts) ? $counts : [] as $count) {
            $reason = is_array($count) && is_string($count['reason'] ?? null) ? $count['reason'] : 'UNSPECIFIED';
            $out[] = mb_substr(str_starts_with($reason, $prefix) ? substr($reason, strlen($prefix)) : $reason, 0, 80);
        }

        return array_values(array_unique($out));
    }

    /** @param list<string> $reasons */
    private static function because(array $reasons): string
    {
        $said = [
            'DENIED_CONSENT' => 'the consent sent with it does not allow ad measurement',
            'NO_CONSENT' => 'no consent was stated: set Ad User Data consent on the destination',
            'UNKNOWN_CONSENT' => 'no consent was stated: set Ad User Data consent on the destination',
            'EVENT_TOO_OLD' => 'the conversion is too old',
            'EXPIRED_CLICK' => 'the click is older than the conversion action\'s click window',
            'CLICK_NOT_FOUND' => 'Google knows no such click',
            'INVALID_CLICK' => 'Google does not count this click',
            'CONVERSION_PRECEDES_CLICK' => 'the conversion is dated before the click',
            'INVALID_OPERATING_ACCOUNT_FOR_CLICK' => 'the click belongs to another Google Ads account',
        ];
        foreach ($reasons as $reason) {
            if (isset($said[$reason])) {
                return ' (' . $said[$reason] . ')';
            }
        }

        return '';
    }
}
