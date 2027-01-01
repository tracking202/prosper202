<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Attribution\WebhookSender;
use Prosper202\Http\PostedId;

/**
 * Google Ads click conversions with the operator's own OAuth client, through
 * one of two Google APIs (the google_api setting): the Data Manager API
 * (GoogleDataManager), or the Google Ads API's
 * ConversionUploadService.UploadClickConversions, which Google closed to
 * Cloud projects that were not uploading by 15 June 2026. A destination that
 * states neither was made before there was a choice and uses the second. One
 * conversion goes per request, posted through WebhookSender::post(). An
 * access token is minted from the stored refresh token (GoogleAdsOAuth) once
 * per run and kept only in memory. A test fire sets validateOnly, so nothing
 * is recorded.
 *
 * A refund of a sale already sent is a correction by its order id
 * (sendCorrection()), through the API the sale went by: in the Google Ads
 * API a restatement to the sale's value now, or a retraction when nothing of
 * it is left; in the Data Manager API the sale's value now, 0 when nothing is.
 *
 * Google matches a conversion to its click by gclid, wbraid or gbraid (one,
 * in that order), or, for enhanced conversions for leads, by hashed email and
 * phone. A conversion with neither is withheld. Google refuses a click less
 * than 6 hours old (TOO_RECENT_EVENT): such a row waits, uncounted. So
 * does one Google refuses for something the operator mends (operatorWait()).
 * Every wait ends: past CLICK_MAX_AGE the row fails, measured from the click,
 * or from the conversion when the click's time is unknown (a click is never
 * later than its conversion, so that age is a floor).
 *
 * The customer and the conversion action may be left out when the
 * destination is made: Setup › Destinations lists the connected Google
 * user's accounts and their actions to pick from (GoogleAdsAccounts). Until
 * both are set the destination's conversions wait (configured()).
 */
final class GoogleAdsDestination implements CorrectingDestination, AuthorisedDestination
{
    public const TYPE = 'google_ads';
    public const API_VERSION = 'v26';
    public const ADJUSTMENT_SUPERSEDED = 'Google Ads holds a later restatement of this conversion:';
    public const HOST = 'googleads.googleapis.com';
    /** Google takes a click's conversion 6 hours after the click (TOO_RECENT_EVENT). */
    public const CLICK_HOLD = 6 * 3600;
    /** No conversion action's click-through window is longer than 90 days. */
    public const CLICK_MAX_AGE = 90 * 86400;
    /** The click ids Google matches a conversion by, in Google's own precedence; gbraid and wbraid together are refused. */
    public const CLICK_IDS = ['gclid', 'wbraid', 'gbraid'];
    /** Google takes a correction of a conversion 24 hours after the conversion was uploaded (TOO_RECENT_CONVERSION). */
    public const ADJUSTMENT_HOLD = 24 * 3600;
    /** Google takes no correction of a conversion more than 54 days old (CONVERSION_EXPIRED). */
    public const ADJUSTMENT_MAX_AGE = 54 * 86400;
    /** How long a destination that needs its operator waits before it is tried again. */
    public const AUTH_WAIT = 3600;
    /** A test's made-up click id: Google checks everything else, then refuses the click, which is expected. */
    public const TEST_GCLID = 'Prosper202-test-click-id';
    private const TEST_CLICK_ERRORS = ['UNPARSEABLE_GCLID', 'EVENT_NOT_FOUND', 'CLICK_NOT_FOUND', 'TOO_RECENT_EVENT', 'EXPIRED_EVENT'];
    /**
     * How a row Google already held is logged. Google keeps the conversion it holds, and the API reads no click
     * conversion back, so this one's value and time are not compared with it.
     */
    public const ALREADY_IN_GOOGLE_ADS = 'already in Google Ads (Google keeps the conversion it holds; this one\'s value and time were not compared with it): ';
    /** Google already holds this conversion (the same order id, or the same click and time). */
    private const ALREADY_THERE = ['ORDER_ID_ALREADY_IN_USE', 'CLICK_CONVERSION_ALREADY_EXISTS'];
    private const RETRY_FAMILIES = ['quotaError', 'internalError'];
    /** The OAuth user's access, the Cloud project or the account: nothing sends until the operator mends it, so every row of the destination waits. */
    private const OPERATOR_FAMILIES = ['authenticationError', 'authorizationError'];
    private const OPERATOR_CODES = ['INVALID_CUSTOMER_ID', 'INVALID_LOGIN_CUSTOMER_ID', 'INVALID_LINKED_CUSTOMER_ID', 'CUSTOMER_NOT_ACCEPTED_CUSTOMER_DATA_TERMS'];
    /** The conversion action, which may be one campaign's: only the row waits. */
    private const ACTION_CODES = ['NO_CONVERSION_ACTION_FOUND', 'INVALID_CONVERSION_ACTION_TYPE'];
    private const NOT_ALLOWLISTED = 'CUSTOMER_NOT_ALLOWLISTED_FOR_THIS_FEATURE';
    /** How a sale refunded in full is logged when it went through the Data Manager API. */
    public const VALUE_ZEROED = 'set to 0 in Google Ads, where it still counts as one conversion (the Data Manager API takes none back)';
    private const CORRECTION_CLOSED = 'not sent: Google takes no correction of this conversion from your Google Cloud project; change its value in Google Ads by hand: ';
    /** The credential key holding what the Google user allowed at the consent screen (GoogleAdsOAuth::grants()). */
    public const GRANTED_SCOPE = 'granted_scope';
    private const ACTION = '/\Acustomers\/([0-9]{10})\/conversionActions\/([1-9][0-9]{0,18})\z/D';

    /** @var array<string, array{0: string, 1: int}> access tokens minted this run, by client and grant */
    private array $tokens = [];
    private GoogleAdsOAuth $oauth;

    public function __construct(private ?WebhookSender $sender = null, ?GoogleAdsOAuth $oauth = null)
    {
        $this->oauth = $oauth ?? new GoogleAdsOAuth($sender);
    }

    public function settingKeys(): array
    {
        return [GoogleDataManager::SETTING, 'customer_id', 'login_customer_id', 'conversion_action', 'campaign_conversion_actions', 'labels'];
    }

    /** The grant (refresh_token) and its scope are not ones: only the consent screen fills them. */
    public function credentialKeys(): array
    {
        return ['developer_token', 'oauth_client_id', 'oauth_client_secret'];
    }

    /**
     * Which of Google's APIs the destination sends through.
     *
     * @param array<string, mixed> $settings
     * @throws DestinationInputException for a stored value that names neither
     */
    public static function api(array $settings): string
    {
        $api = $settings[GoogleDataManager::SETTING] ?? GoogleDataManager::GOOGLE_ADS;
        if (!in_array($api, GoogleDataManager::APIS, true)) {
            throw new DestinationInputException('settings.' . GoogleDataManager::SETTING, GoogleDataManager::SETTING . ' must be one of: ' . implode(', ', GoogleDataManager::APIS) . '.');
        }

        return $api;
    }

    public function host(array $settings): string
    {
        return self::api($settings) === GoogleDataManager::DATA_MANAGER ? GoogleDataManager::HOST : self::HOST;
    }

    /** Connected, and with the permission the chosen API asks for: a grant made for the Google Ads API lacks the Data Manager API's. */
    public function authorised(array $settings, array $credentials): bool
    {
        if (!self::hasGrant($credentials)) {
            return false;
        }

        return ($settings[GoogleDataManager::SETTING] ?? GoogleDataManager::GOOGLE_ADS) === GoogleDataManager::GOOGLE_ADS
            || GoogleAdsOAuth::grants($credentials[self::GRANTED_SCOPE] ?? null, GoogleDataManager::SCOPE);
    }

    /** @param array<string, mixed> $credentials */
    public static function hasGrant(array $credentials): bool
    {
        return is_string($credentials[self::GRANT] ?? null) && $credentials[self::GRANT] !== '';
    }

    public function keptOnReplace(array $stored, array $given): array
    {
        if (self::hasGrant($stored) && ($stored['oauth_client_id'] ?? null) === ($given['oauth_client_id'] ?? null)) {
            $given += array_intersect_key($stored, [self::GRANT => true, self::GRANTED_SCOPE => true]);
        }

        return $given;
    }

    /** Whether the settings name the customer and the conversion action a send needs. */
    public function configured(array $settings): bool
    {
        return is_string($settings['customer_id'] ?? null) && $settings['customer_id'] !== ''
            && is_string($settings['conversion_action'] ?? null) && $settings['conversion_action'] !== '';
    }

    public function backfillDays(): int
    {
        return intdiv(self::CLICK_MAX_AGE, 86400);
    }

    public function takesConsent(): bool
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
        if (array_key_exists(GoogleDataManager::SETTING, $post)) {
            $settings[GoogleDataManager::SETTING] = DestinationForm::text($post, GoogleDataManager::SETTING);
        }
        $settings['customer_id'] = DestinationForm::text($post, 'customer_id');
        $settings['login_customer_id'] = DestinationForm::text($post, 'login_customer_id');
        $settings['conversion_action'] = DestinationForm::text($post, 'conversion_action');
        $settings['campaign_conversion_actions'] = [];
        foreach (DestinationForm::pairs($post, 'cca_campaign', 'cca_action', 'settings.campaign_conversion_actions', 'A per-campaign conversion action needs its campaign.') as [$campaign, $action]) {
            $id = PostedId::read($campaign) ?? throw new DestinationInputException('settings.campaign_conversion_actions', 'A per-campaign conversion action names a campaign from the list.');
            if (isset($settings['campaign_conversion_actions'][$id])) {
                throw new DestinationInputException('settings.campaign_conversion_actions', 'Campaign ' . $id . ' has two conversion actions; keep one.');
            }
            $settings['campaign_conversion_actions'][$id] = $action;
        }

        return $settings;
    }

    /** The account by the name picked with it, else its dashed id. */
    public function label(array $settings): string
    {
        $id = is_string($settings['customer_id'] ?? null) ? GoogleAdsAccounts::dashed($settings['customer_id']) : '';
        $name = $settings['labels']['customer']['name'] ?? null;

        return 'Google Ads ' . (is_string($name) && $name !== '' ? $name . ' (' . $id . ')' : $id);
    }

    public function validate(array $settings, ?array $credentials): array
    {
        $out = array_key_exists(GoogleDataManager::SETTING, $settings) ? [GoogleDataManager::SETTING => self::statedApi($settings[GoogleDataManager::SETTING])] : [];
        $customer = self::customerId($settings['customer_id'] ?? null, 'customer_id', false);
        if ($customer !== null) {
            $out['customer_id'] = $customer;
        }
        $login = self::customerId($settings['login_customer_id'] ?? null, 'login_customer_id', false);
        if ($login !== null) {
            $out['login_customer_id'] = $login;
        }
        $action = $settings['conversion_action'] ?? null;
        if ($action !== null && $action !== '') {
            $out['conversion_action'] = self::action($action, 'settings.conversion_action');
        }
        // Everything else belongs to an account: none of it is kept without one.
        // (A label for a setting that is not there is dropped by labels().)
        $needsCustomer = array_filter([
            'login_customer_id' => $login !== null,
            'conversion_action' => isset($out['conversion_action']),
            'campaign_conversion_actions' => ($settings['campaign_conversion_actions'] ?? []) !== [],
        ]);
        if ($customer === null && $needsCustomer !== []) {
            throw new DestinationInputException('settings.customer_id', 'customer_id is required with ' . implode(', ', array_keys($needsCustomer))
                . ': the Google Ads customer ID, 10 digits (123-456-7890). Leave them all out to pick the account on Setup › Destinations after connecting.');
        }
        $byCampaign = $settings['campaign_conversion_actions'] ?? [];
        if (!is_array($byCampaign) || count($byCampaign) > 500) {
            throw new DestinationInputException('settings.campaign_conversion_actions', 'campaign_conversion_actions must be an object of campaign id to conversion action, at most 500.');
        }
        $map = [];
        foreach ($byCampaign as $campaignId => $action) {
            if (!is_int($campaignId) || $campaignId <= 0) {
                throw new DestinationInputException('settings.campaign_conversion_actions', 'campaign_conversion_actions is keyed by campaign id (p202 campaign list); "' . $campaignId . '" is not one.');
            }
            $map[$campaignId] = self::action($action, 'settings.campaign_conversion_actions');
        }
        if ($map !== []) {
            $out['campaign_conversion_actions'] = $map;
        }
        $labels = self::labels($settings['labels'] ?? [], $out);
        if ($labels !== []) {
            $out['labels'] = $labels;
        }
        if ($credentials === null) {
            return [$out, null];
        }
        if (array_key_exists(self::GRANT, $credentials)) {
            throw new DestinationInputException('credentials.' . self::GRANT, 'The refresh token is not typed in: connect Google Ads from Setup › Destinations, which stores it.');
        }
        $patterns = [
            'developer_token' => ['/\A[A-Za-z0-9_\-]{10,100}\z/D', 'credentials.developer_token must be your Google Ads API developer token (your manager account\'s API Center), or left out: Google no longer asks for one.'],
            'oauth_client_id' => ['/\A[A-Za-z0-9\-_.]{5,200}\.apps\.googleusercontent\.com\z/D', 'credentials.oauth_client_id must be an OAuth client ID from Google Cloud Console, ending .apps.googleusercontent.com.'],
            'oauth_client_secret' => ['/\A[A-Za-z0-9_\-]{10,200}\z/D', 'credentials.oauth_client_secret must be that OAuth client\'s secret.'],
        ];
        $creds = [];
        foreach ($patterns as $key => [$pattern, $message]) {
            $value = $credentials[$key] ?? '';
            if ($key === 'developer_token' && $value === '') {
                continue;
            }
            if (!is_string($value) || preg_match($pattern, trim($value)) !== 1) {
                throw new DestinationInputException('credentials.' . $key, $message);
            }
            $creds[$key] = trim($value);
        }

        return [$out, $creds];
    }

    public function send(array $settings, array $credentials, ConversionFacts $facts, bool $test, int $now): SendResult
    {
        $secrets = self::secrets($credentials);
        if (!$this->authorised($settings, $credentials)) {
            return self::notConnected($credentials, $now);
        }
        if (!$this->configured($settings)) {
            return new SendResult(false, true, null, SendResult::FOR_OPERATOR . 'pick the Google Ads account and conversion action on Setup › Destinations', waitUntil: $now + self::AUTH_WAIT, destinationWaits: true);
        }
        if ($test) {
            $facts = self::withTestClick($facts);
        }
        [$conversion, $clickType] = self::conversion($settings, $facts, $test ? $now : null);
        if ($conversion === null) {
            return new SendResult(false, false, null, 'withheld: nothing Google can match: the click has no gclid, wbraid or gbraid, and no hashed email or phone was sent', withheld: true);
        }
        $summary = self::summary($conversion, $clickType, $test);
        if (!$test && $clickType !== '') {
            if ($now - self::clickAgeFrom($facts) > self::CLICK_MAX_AGE) {
                return new SendResult(false, false, null, 'not sent: the click is more than 90 days old, longer than any Google Ads conversion window', $summary);
            }
            // The 6-hour hold needs the click's own time; without it Google says whether it is too recent.
            if ($facts->clickTime !== null && $now < $facts->clickTime + self::CLICK_HOLD) {
                return new SendResult(false, true, null, 'waiting: Google takes a click\'s conversion 6 hours after the click', $summary, waitUntil: $facts->clickTime + self::CLICK_HOLD);
            }
        }
        if (self::api($settings) === GoogleDataManager::DATA_MANAGER) {
            return $this->postEvent(
                GoogleDataManager::request($conversion, $settings, $test ? $now : $facts->convTime, $facts->zone, $test),
                $credentials,
                $summary + [GoogleDataManager::SETTING => GoogleDataManager::DATA_MANAGER],
                $test,
                $now,
                $facts->beforeTransport,
            );
        }
        $token = $this->accessToken($credentials, $now);
        if ($token instanceof SendResult) {
            return self::redacted($token, $secrets, $summary);
        }
        $secrets[] = $token;
        $headers = ['Content-Type: application/json', ...self::headers($credentials, $token, $settings['login_customer_id'] ?? null)];
        $body = ['conversions' => [$conversion], 'partialFailure' => true] + ($test ? ['validateOnly' => true] : []);
        $this->sender ??= new WebhookSender();
        $sent = $this->sender->post(
            'https://' . self::HOST . '/' . self::API_VERSION . '/customers/' . $settings['customer_id'] . ':uploadClickConversions',
            json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            $headers,
            [443],
            beforeTransport: $facts->beforeTransport,
        );
        if ($sent['refused'] !== null) {
            return self::redacted(new SendResult(false, false, null, 'not sent: ' . $sent['refused']), $secrets, $summary);
        }
        if ($sent['strayed'] !== null) {
            return new SendResult(false, false, null, 'not sent: the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned'], $summary);
        }
        if ($sent['status'] === 0) {
            return self::redacted(new SendResult(false, true, null, 'no answer: ' . ($sent['error'] ?? 'the request failed')), $secrets, $summary);
        }
        if ($sent['status'] === 401) {
            // The access token went stale mid-run: the next try mints another.
            unset($this->tokens[self::tokenKey($credentials)]);
        }

        $result = self::answer($sent['status'], $sent['body'], $test, $facts, $now, $conversion);
        if ($result->delivered && str_starts_with($result->reason, self::ALREADY_IN_GOOGLE_ADS)) {
            // Findable in the log: a corrected value or time sent under the same order id did not reach Google.
            $summary['already_in_google_ads'] = true;
        }

        return self::redacted($result, $secrets, $summary)->askedToWait($sent['retry_after'], $now);
    }

    /**
     * What Google's answer means. A test passes when Google found nothing
     * wrong but its made-up click.
     */
    public static function answer(int $status, string $body, bool $test, ConversionFacts $facts, int $now, ?array $submitted = null): SendResult
    {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        $decoded = is_array($decoded) ? $decoded : null;
        if ($status < 200 || $status >= 300) {
            $errors = self::errors($decoded['error'] ?? null);
            $families = array_column($errors, 0);
            $retry = $status >= 500 || $status === 408 || $status === 429 || $status === 401
                || array_intersect($families, self::RETRY_FAMILIES) !== [];
            $text = $errors !== [] ? self::describe($errors)
                : trim(mb_substr((string) preg_replace('/\s+/', ' ', (string) ($decoded['error']['message'] ?? $body)), 0, 200));
            $waits = self::operatorWait($status, $errors, $test, $now, 'Google Ads answered ' . $status . ($text !== '' ? ': ' . $text : '') . self::allowlistNote($errors));
            if ($waits !== null) {
                return $waits;
            }

            return new SendResult(false, $retry && !$test, $status, 'Google Ads answered ' . $status . ($text !== '' ? ': ' . $text : '') . self::allowlistNote($errors), messages: $test ? self::messages($errors) : []);
        }
        if ($decoded === null) {
            // orderId makes a second try safe; a test has nothing to retry.
            return new SendResult(false, !$test, $status, 'Google Ads answered ' . $status . ' with something that is not its JSON');
        }
        if (array_key_exists('error', $decoded)) {
            return new SendResult(false, !$test, $status, 'Google Ads returned an error instead of a conversion receipt');
        }
        $partial = $decoded['partialFailureError'] ?? null;
        $errors = self::errors($partial);
        if ($errors === [] && is_array($partial) && (int) ($partial['code'] ?? 0) !== 0) {
            $errors = [['', '', (string) ($partial['message'] ?? 'partial failure')]];
        }
        $codes = array_column($errors, 1);
        if ($test) {
            $unexpected = array_values(array_filter($errors, static fn (array $e): bool => !in_array($e[1], self::TEST_CLICK_ERRORS, true)));

            return new SendResult($unexpected === [], false, $status, $unexpected === [] ? '' : self::describe($unexpected) . self::allowlistNote($unexpected), messages: self::messages($unexpected));
        }
        if ($errors === []) {
            $receipt = self::singleReceipt($body, $decoded);
            if (!is_array($receipt) || $submitted === null || !self::matchesUpload($receipt, $submitted, $facts->convTime)
                || ($partial !== null && !is_array($partial))) {
                return new SendResult(false, true, $status, 'Google Ads did not confirm the submitted conversion');
            }

            return new SendResult(true, false, $status, '');
        }
        if (array_intersect($codes, self::ALREADY_THERE) !== []) {
            return new SendResult(true, false, $status, self::ALREADY_IN_GOOGLE_ADS . self::describe($errors));
        }
        // Still "too recent" a day after the click is not the click's age: an ordinary retry, counted.
        if (in_array('TOO_RECENT_EVENT', $codes, true) && $now - self::clickAgeFrom($facts) > 4 * self::CLICK_HOLD) {
            return new SendResult(false, true, $status, 'Google Ads answered ' . self::describe($errors));
        }
        if (in_array('TOO_RECENT_EVENT', $codes, true)) {
            return new SendResult(false, true, $status, 'waiting: ' . self::describe($errors), waitUntil: max($now + 900, self::clickAgeFrom($facts) + self::CLICK_HOLD));
        }
        $waits = self::operatorWait($status, $errors, false, $now, 'Google Ads refused it: ' . self::describe($errors) . self::allowlistNote($errors));
        if ($waits !== null) {
            return $waits;
        }
        if (in_array('TOO_RECENT_CONVERSION_ACTION', $codes, true)) {
            return new SendResult(false, true, $status, 'waiting: ' . self::describe($errors), waitUntil: $now + self::CLICK_HOLD);
        }

        return new SendResult(false, false, $status, 'Google Ads refused it: ' . self::describe($errors) . self::allowlistNote($errors));
    }

    public function correctionStyle(): string
    {
        return CorrectingDestination::RESTATE;
    }

    public function platform(): string
    {
        return 'Google Ads';
    }

    /** Through the API the conversion went by, which the destination may have left since: then only the correction waits for it. */
    public function sendCorrection(array $settings, array $credentials, Correction $correction, int $now): SendResult
    {
        $result = $this->correct($settings, $credentials, $correction, $now);
        if (!$result->destinationWaits || $correction->googleApi === self::api($settings) || !$this->authorised($settings, $credentials) || !$this->configured($settings)) {
            return $result;
        }

        return new SendResult($result->delivered, $result->retry, $result->status, $result->reason, $result->summary, $result->messages, $result->waitUntil);
    }

    /**
     * A conversion adjustment (uploadConversionAdjustments) by the order id
     * the conversion went under: a restatement to what the sale is worth
     * now, or a retraction when nothing of it counts. It is dated when it
     * is sent, so a later correction is always the more recent one Google
     * keeps. One that went by the Data Manager API: restateByEvent().
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $credentials
     */
    private function correct(array $settings, #[\SensitiveParameter] array $credentials, Correction $correction, int $now): SendResult
    {
        $secrets = self::secrets($credentials);
        if (!$this->authorised($settings, $credentials)) {
            return self::notConnected($credentials, $now);
        }
        if (!$this->configured($settings)) {
            return new SendResult(false, true, null, SendResult::FOR_OPERATOR . 'pick the Google Ads account and conversion action on Setup › Destinations', waitUntil: $now + self::AUTH_WAIT, destinationWaits: true);
        }
        if ($correction->googleApi === GoogleDataManager::DATA_MANAGER) {
            return $this->restateByEvent($settings, $credentials, $correction, $now);
        }
        // Google treats a zero restatement as terminal. Keep counted zero
        // available for a later correction and surface the difference locally.
        $adjustment = self::adjustment($settings, $correction, $now);
        if (($adjustment['restatementValue']['adjustedValue'] ?? null) === 0.0) {
            return new SendResult(false, false, null, 'withheld: the conversion still counts at zero; reconcile its value in Google Ads because a zero restatement prevents later adjustments', withheld: true);
        }
        $summary = self::adjustmentSummary($adjustment);
        $retract = $adjustment['adjustmentType'] === 'RETRACTION';
        if (self::clickType($correction->click) === 'wbraid') {
            return new SendResult(false, false, null, 'not sent: Google Ads takes no correction of a conversion it matched by wbraid', $summary);
        }
        // Judged when it could go: a correction that must wait out the hold past the limit never can.
        if (max($now, $correction->sentAt + self::ADJUSTMENT_HOLD) - $correction->saleTime > self::ADJUSTMENT_MAX_AGE) {
            return new SendResult(false, false, null, 'not sent: the sale is more than 54 days old by the time Google Ads would take a correction, and it takes none of an older conversion', $summary);
        }
        if ($now < $correction->sentAt + self::ADJUSTMENT_HOLD) {
            return new SendResult(false, true, null, 'waiting: Google Ads takes a correction 24 hours after the conversion was sent', $summary, waitUntil: $correction->sentAt + self::ADJUSTMENT_HOLD);
        }
        $token = $this->accessToken($credentials, $now);
        if ($token instanceof SendResult) {
            return self::redacted($token, $secrets, $summary);
        }
        $secrets[] = $token;
        $headers = ['Content-Type: application/json', ...self::headers($credentials, $token, $settings['login_customer_id'] ?? null)];
        $this->sender ??= new WebhookSender();
        $sent = $this->sender->post(
            'https://' . self::HOST . '/' . self::API_VERSION . '/customers/' . $settings['customer_id'] . ':uploadConversionAdjustments',
            json_encode(['conversionAdjustments' => [$adjustment], 'partialFailure' => true], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            $headers,
            [443],
            beforeTransport: $correction->beforeTransport,
        );
        if ($sent['refused'] !== null) {
            return self::redacted(new SendResult(false, false, null, 'not sent: ' . $sent['refused']), $secrets, $summary);
        }
        if ($sent['strayed'] !== null) {
            return new SendResult(false, false, null, 'not sent: the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned'], $summary);
        }
        if ($sent['status'] === 0) {
            return self::redacted(new SendResult(false, true, null, 'no answer: ' . ($sent['error'] ?? 'the request failed')), $secrets, $summary);
        }
        if ($sent['status'] === 401) {
            unset($this->tokens[self::tokenKey($credentials)]);
        }

        return self::redacted(self::adjustmentAnswer(
            $sent['status'], $sent['body'], $retract, $correction, $now, $adjustment['conversionAction']
        ), $secrets, $summary)->askedToWait($sent['retry_after'], $now);
    }

    /**
     * A correction through the Data Manager API: the sale's event again under
     * its transaction id, with its value now. The 54-day limit is the Google
     * Ads API's; Data Manager states none, but Google makes a new conversion
     * of an event that matches none it holds, so an old sale is not risked.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $credentials
     */
    private function restateByEvent(array $settings, #[\SensitiveParameter] array $credentials, Correction $correction, int $now): SendResult
    {
        $nothingLeft = $correction->value === null;
        [$conversion, $clickType] = self::conversion($settings, new ConversionFacts(
            $correction->sentConvId,
            $correction->clickId,
            $correction->campaignId,
            $correction->saleTime,
            $correction->value ?? '0',
            $correction->currency,
            $correction->eventId,
            $correction->click,
            null,
            $correction->emailHashes,
            $correction->phoneHashes,
            $correction->zone,
            recordedConsent: $correction->recordedConsent,
        ));
        if ($conversion === null) {
            return new SendResult(false, false, null, 'withheld: nothing Google can match the sale by any more: its click has no gclid, wbraid or gbraid, and no hashed email or phone is sent', withheld: true);
        }
        $summary = [
            'adjustment_type' => 'RESTATEMENT',
            'adjustment_date_time' => self::dateTime($now, $correction->zone),
            GoogleDataManager::SETTING => GoogleDataManager::DATA_MANAGER,
        ] + self::summary($conversion, $clickType, false);
        if ($now - $correction->saleTime > self::ADJUSTMENT_MAX_AGE) {
            return new SendResult(false, false, null, 'not sent: the sale is more than 54 days old, and Google may count a change to an older one as a second sale', $summary);
        }
        $result = $this->postEvent(
            GoogleDataManager::request($conversion, $settings, $correction->saleTime, $correction->zone, false),
            $credentials,
            $summary,
            false,
            $now,
            $correction->beforeTransport,
        );
        if (!$result->delivered || !$nothingLeft) {
            return $result;
        }

        return new SendResult(true, false, $result->status, self::VALUE_ZEROED . '; ' . $result->reason, $result->summary, $result->messages);
    }

    /**
     * Post one event to the Data Manager API.
     *
     * @param array<string, mixed> $request
     * @param array<string, mixed> $credentials
     * @param array<string, mixed> $summary
     */
    private function postEvent(array $request, #[\SensitiveParameter] array $credentials, array $summary, bool $test, int $now, ?\Closure $beforeTransport): SendResult
    {
        $secrets = self::secrets($credentials);
        $token = $this->accessToken($credentials, $now);
        if ($token instanceof SendResult) {
            return self::redacted($token, $secrets, $summary);
        }
        $secrets[] = $token;
        $this->sender ??= new WebhookSender();
        $sent = $this->sender->post(
            GoogleDataManager::INGEST_URL,
            json_encode($request, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ['Content-Type: application/json', 'Authorization: Bearer ' . $token, 'User-Agent: Prosper202-Destinations/1'],
            [443],
            beforeTransport: $beforeTransport,
        );
        if ($sent['refused'] !== null) {
            return self::redacted(new SendResult(false, false, null, 'not sent: ' . $sent['refused']), $secrets, $summary);
        }
        if ($sent['strayed'] !== null) {
            return new SendResult(false, false, null, 'not sent: the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned'], $summary);
        }
        if ($sent['status'] === 0) {
            return self::redacted(new SendResult(false, true, null, 'no answer: ' . ($sent['error'] ?? 'the request failed')), $secrets, $summary);
        }
        if ($sent['status'] === 401) {
            unset($this->tokens[self::tokenKey($credentials)]);
        }
        $result = GoogleDataManager::answer($sent['status'], $sent['body'], $test, $now);
        $summary += $result->summary;

        return self::redacted(new SendResult(
            $result->delivered,
            $result->retry,
            $result->status,
            $result->reason,
            $summary,
            $result->messages,
            $result->waitUntil,
            $result->destinationWaits,
        ), $secrets, $summary)->askedToWait($sent['retry_after'], $now);
    }

    /**
     * What Google decided about an event it took, by the request id its
     * answer gave (GoogleDataManager::verdict()).
     *
     * @param array<string, mixed> $credentials
     * @return array{state: string, reason: string, status: int} status 0 when Google did not answer or gave no access token
     */
    public function verdict(#[\SensitiveParameter] array $credentials, string $requestId, int $now): array
    {
        $unread = static fn (string $why): array => ['state' => GoogleDataManager::UNREAD, 'reason' => $why, 'status' => 0];
        $secrets = self::secrets($credentials);
        if (!self::hasGrant($credentials)) {
            return $unread('Google Ads is not connected');
        }
        $token = $this->accessToken($credentials, $now);
        if ($token instanceof SendResult) {
            // The connection's trouble, whatever OAuth's status (a revoked grant is a 400), and so every question's of the destination.
            return $unread(GoogleAdsOAuth::redact($token->reason, $secrets));
        }
        $this->sender ??= new WebhookSender();
        $sent = $this->sender->read(
            GoogleDataManager::STATUS_URL . rawurlencode($requestId),
            null,
            ['Authorization: Bearer ' . $token, 'User-Agent: Prosper202-Destinations/1'],
            [443]
        );
        $problem = match (true) {
            $sent['refused'] !== null => 'not asked: ' . $sent['refused'],
            $sent['strayed'] !== null => 'the connection went to ' . $sent['strayed'] . ' instead of the checked address ' . $sent['pinned'],
            $sent['status'] === 0 => 'no answer: ' . ($sent['error'] ?? 'the request failed'),
            default => null,
        };
        if ($problem !== null) {
            return $unread(GoogleAdsOAuth::redact($problem, [...$secrets, $token]));
        }
        if ($sent['status'] === 401) {
            unset($this->tokens[self::tokenKey($credentials)]);
        }
        $verdict = GoogleDataManager::verdict($sent['status'], $sent['body']);

        return ['reason' => GoogleAdsOAuth::redact($verdict['reason'], [...$secrets, $token])] + $verdict;
    }

    /**
     * @param array<string, mixed> $credentials
     * @return list<mixed>
     */
    private static function secrets(#[\SensitiveParameter] array $credentials): array
    {
        return [$credentials['developer_token'] ?? null, $credentials['oauth_client_secret'] ?? null, $credentials[self::GRANT] ?? null];
    }

    /**
     * A Google Ads API request's own headers. Google no longer reads the
     * developer token; one is sent when the destination has it.
     *
     * @param array<string, mixed> $credentials
     * @return list<string>
     */
    public static function headers(#[\SensitiveParameter] array $credentials, #[\SensitiveParameter] string $token, ?string $loginCustomerId): array
    {
        $developerToken = $credentials['developer_token'] ?? null;

        return [
            'Authorization: Bearer ' . $token,
            ...(is_string($developerToken) && $developerToken !== '' ? ['developer-token: ' . $developerToken] : []),
            'User-Agent: Prosper202-Destinations/1',
            ...($loginCustomerId !== null ? ['login-customer-id: ' . $loginCustomerId] : []),
        ];
    }

    /** @param array<string, mixed> $credentials */
    private static function notConnected(array $credentials, int $now): SendResult
    {
        return new SendResult(false, true, null, SendResult::FOR_OPERATOR . (self::hasGrant($credentials)
            ? 'this Google connection does not allow the Data Manager API; press Connect Google Ads on Setup › Destinations again and allow every permission'
            : 'Google Ads is not connected yet; press Connect Google Ads on Setup › Destinations'), waitUntil: $now + self::AUTH_WAIT, destinationWaits: true);
    }

    /**
     * Associative decoding alone treats an object keyed by "0" as a list.
     * Check the wire shape before using the decoded fields of the sole result.
     */
    private static function singleReceipt(string $body, array $decoded): ?array
    {
        $results = json_decode($body, false, 32)->results ?? null;
        if (!is_array($results) || count($results) !== 1 || !is_object($results[0])) {
            return null;
        }

        return $decoded['results'][0];
    }

    /**
     * ClickConversionResult identifies an upload by action, time and click
     * or user identifiers. Unlike an adjustment result it need not echo orderId.
     */
    private static function matchesUpload(array $receipt, array $sent, int $time): bool
    {
        if (!isset($sent['conversionAction']) || ($receipt['conversionAction'] ?? null) !== $sent['conversionAction']
            || !self::matchesReceiptTime($receipt['conversionDateTime'] ?? null, $time)
            || (array_key_exists('orderId', $receipt) && $receipt['orderId'] !== ($sent['orderId'] ?? null))) {
            return false;
        }
        $hasClick = false;
        foreach (self::CLICK_IDS as $field) {
            if (($sent[$field] ?? null) !== ($receipt[$field] ?? null)) {
                return false;
            }
            $hasClick = $hasClick || isset($sent[$field]);
        }

        return $hasClick || (!empty($sent['userIdentifiers'])
            && ($receipt['userIdentifiers'] ?? null) === $sent['userIdentifiers']);
    }

    /** A receipt may represent the submitted instant in a different time zone. */
    private static function matchesReceiptTime(mixed $time, int $submittedAt): bool
    {
        if (!is_string($time) || preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d[+-](?:0\d|1[0-4]):[0-5]\d\z/', $time) !== 1) {
            return false;
        }
        $instant = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP', $time);

        return $instant !== false && $instant->format('Y-m-d H:i:sP') === $time && $instant->getTimestamp() === $submittedAt;
    }

    /**
     * What Google's answer to an adjustment means.
     */
    public static function adjustmentAnswer(
        int $status,
        string $body,
        bool $retract,
        Correction $correction,
        int $now,
        ?string $action = null
    ): SendResult {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        $decoded = is_array($decoded) ? $decoded : null;
        if ($status < 200 || $status >= 300) {
            $errors = self::errors($decoded['error'] ?? null);
            $retry = $status >= 500 || $status === 408 || $status === 429 || $status === 401
                || array_intersect(array_column($errors, 0), self::RETRY_FAMILIES) !== [];
            $text = $errors !== [] ? self::describe($errors)
                : trim(mb_substr((string) preg_replace('/\s+/', ' ', (string) ($decoded['error']['message'] ?? $body)), 0, 200));
            $why = 'Google Ads answered ' . $status . ($text !== '' ? ': ' . $text : '');
            if (in_array(self::NOT_ALLOWLISTED, array_column($errors, 1), true)) {
                return new SendResult(false, false, $status, self::CORRECTION_CLOSED . $why);
            }

            return self::operatorWait($status, $errors, false, $now, $why) ?? new SendResult(false, $retry, $status, $why);
        }
        if ($decoded === null) {
            // A restatement dated when it was sent is safe to send again; so is a retraction.
            return new SendResult(false, true, $status, 'Google Ads answered ' . $status . ' with something that is not its JSON');
        }
        if (array_key_exists('error', $decoded)) {
            return new SendResult(false, true, $status, 'Google Ads returned an error instead of an adjustment receipt');
        }
        $partial = $decoded['partialFailureError'] ?? null;
        $errors = self::errors($partial);
        if ($errors === [] && is_array($partial) && (int) ($partial['code'] ?? 0) !== 0) {
            $errors = [['', '', (string) ($partial['message'] ?? 'partial failure')]];
        }
        if ($errors === []) {
            // The request contains exactly one adjustment. A successful HTTP
            // status alone cannot confirm the revision stored by the queue.
            $receipt = self::singleReceipt($body, $decoded);
            if (!is_array($receipt) || ($receipt['orderId'] ?? null) !== $correction->eventId
                || ($receipt['adjustmentType'] ?? null) !== ($retract ? 'RETRACTION' : 'RESTATEMENT')
                || ($action !== null && ($receipt['conversionAction'] ?? null) !== $action)
                || ((!$retract || array_key_exists('adjustmentDateTime', $receipt))
                    && !self::matchesReceiptTime($receipt['adjustmentDateTime'] ?? null, $now))
                || ($partial !== null && !is_array($partial))) {
                return new SendResult(false, true, $status, 'Google Ads did not confirm the submitted adjustment');
            }

            return new SendResult(true, false, $status, '');
        }
        $codes = array_column($errors, 1);
        $text = self::describe($errors);
        if (in_array('CONVERSION_ALREADY_RETRACTED', $codes, true)) {
            return $retract
                ? new SendResult(true, false, $status, 'already retracted in Google Ads: ' . $text)
                : new SendResult(false, false, $status, 'not sent: Google Ads already retracted this conversion, and a retracted conversion cannot be given a value again: ' . $text);
        }
        if (in_array('MORE_RECENT_RESTATEMENT_FOUND', $codes, true)) {
            return new SendResult(true, false, $status, self::ADJUSTMENT_SUPERSEDED . ' ' . $text);
        }
        if (in_array('RESTATEMENT_ALREADY_EXISTS', $codes, true)) {
            // Two restatements in one second: the next try is dated later.
            return new SendResult(false, true, $status, 'waiting: ' . $text, waitUntil: $now + 60);
        }
        if (in_array('TOO_RECENT_CONVERSION', $codes, true)) {
            return $now - $correction->sentAt > 3 * self::ADJUSTMENT_HOLD
                ? new SendResult(false, true, $status, 'Google Ads answered ' . $text)
                : new SendResult(false, true, $status, 'waiting: ' . $text, waitUntil: $now + self::CLICK_HOLD);
        }
        if (in_array('CONVERSION_NOT_FOUND', $codes, true)) {
            // Google finds an uploaded conversion by its order id some hours after the upload: tried again, counted.
            return new SendResult(false, true, $status, 'Google Ads has not found the conversion under order id ' . $correction->eventId . ': ' . $text);
        }
        if (in_array('CONVERSION_EXPIRED', $codes, true)) {
            return new SendResult(false, false, $status, 'not sent: Google Ads takes no correction of a conversion this old: ' . $text);
        }
        if (in_array('CANNOT_RESTATE_CONVERSION_ACTION_THAT_ALWAYS_USES_DEFAULT_CONVERSION_VALUE', $codes, true)) {
            return new SendResult(false, false, $status, 'not sent: the conversion action gives every conversion its one default value, so Google Ads takes no new value for it: ' . $text);
        }
        if (in_array(self::NOT_ALLOWLISTED, $codes, true)) {
            return new SendResult(false, false, $status, self::CORRECTION_CLOSED . $text);
        }
        $waits = self::operatorWait($status, $errors, false, $now, 'Google Ads refused it: ' . $text);
        if ($waits !== null) {
            return $waits;
        }
        if (in_array('TOO_RECENT_CONVERSION_ACTION', $codes, true)) {
            return new SendResult(false, true, $status, 'waiting: ' . $text, waitUntil: $now + self::CLICK_HOLD);
        }

        return new SendResult(false, false, $status, 'Google Ads refused it: ' . $text);
    }

    /** The exact currency rounding used for both Google uploads and restatements. */
    public static function wireValue(string $value, string $currency): float
    {
        return MinorUnits::of($value, $currency) / (10 ** MinorUnits::exponent($currency));
    }

    /**
     * The ConversionAdjustment: by order id alone, never with a click and
     * time (Google refuses both together).
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function adjustment(array $settings, Correction $correction, int $now): array
    {
        $retract = $correction->value === null;
        $adjustment = [
            'adjustmentType' => $retract ? 'RETRACTION' : 'RESTATEMENT',
            'conversionAction' => self::actionResource($settings, $correction->campaignId),
            'orderId' => $correction->eventId,
            'adjustmentDateTime' => self::dateTime($now, $correction->zone),
        ];
        if (!$retract) {
            $adjustment['restatementValue'] = ['adjustedValue' => self::wireValue((string) $correction->value, $correction->currency), 'currencyCode' => $correction->currency];
        }

        return $adjustment;
    }

    /**
     * @param array<string, mixed> $adjustment
     * @return array<string, mixed>
     */
    private static function adjustmentSummary(array $adjustment): array
    {
        return [
            'adjustment_type' => $adjustment['adjustmentType'],
            'conversion_action' => $adjustment['conversionAction'],
            'order_id' => $adjustment['orderId'],
            'adjustment_date_time' => $adjustment['adjustmentDateTime'],
            'value' => $adjustment['restatementValue']['adjustedValue'] ?? null,
            'currency' => $adjustment['restatementValue']['currencyCode'] ?? null,
        ];
    }

    /** @param array<string, string> $click the click id Google matched the conversion by, in Google's precedence ('' for none) */
    private static function clickType(array $click): string
    {
        foreach (self::CLICK_IDS as $type) {
            if (trim((string) ($click[$type] ?? '')) !== '') {
                return $type;
            }
        }

        return '';
    }

    /**
     * The time a click's age is measured from: the click's own, or the
     * conversion's when the click's is unknown (a floor on the click's age).
     */
    private static function clickAgeFrom(ConversionFacts $facts): int
    {
        return $facts->clickTime ?? $facts->convTime;
    }

    /**
     * The ClickConversion, and which click id it carries ('' for none). Null
     * when Google has nothing to match it by. $testTime replaces the
     * conversion's time on a test fire.
     *
     * @param array<string, mixed> $settings
     * @return array{0: array<string, mixed>|null, 1: string}
     */
    public static function conversion(array $settings, ConversionFacts $facts, ?int $testTime = null): array
    {
        $clickType = '';
        $conversion = [];
        // Google's own precedence; gbraid and wbraid together are refused (GBRAID_WBRAID_BOTH_SET).
        foreach (self::CLICK_IDS as $type) {
            $id = trim((string) ($facts->click[$type] ?? ''));
            if ($id !== '') {
                $clickType = $type;
                $conversion[$type] = $id;
                break;
            }
        }
        $identifiers = [];
        // Google ignores user identifiers sent with a wbraid or gbraid alone, so they are not sent.
        if ($clickType === '' || $clickType === 'gclid') {
            foreach ($facts->emailHashes as $hash) {
                $identifiers[] = ['hashedEmail' => $hash];
            }
            foreach ($facts->phoneHashes as $hash) {
                $identifiers[] = ['hashedPhoneNumber' => $hash];
            }
            $identifiers = array_slice($identifiers, 0, 5);
        }
        if ($clickType === '' && $identifiers === []) {
            return [null, ''];
        }
        $conversion += [
            'conversionAction' => self::actionResource($settings, $facts->campaignId),
            'conversionDateTime' => self::dateTime($testTime ?? $facts->convTime, $facts->zone),
            'conversionValue' => self::wireValue($facts->value, $facts->currency),
            'currencyCode' => $facts->currency,
            'orderId' => $facts->transactionId,
        ];
        $consent = [];
        foreach ($facts->consentSignals($settings) as $signal => $value) {
            $consent[$signal === 'ad_user_data' ? 'adUserData' : 'adPersonalization'] = $value;
        }
        if ($consent !== []) {
            $conversion['consent'] = $consent;
        }
        if ($identifiers !== []) {
            $conversion['userIdentifiers'] = $identifiers;
        }

        return [$conversion, $clickType];
    }

    /** yyyy-mm-dd hh:mm:ss+|-hh:mm in $zone, with the offset in force at that instant. */
    public static function dateTime(int $timestamp, string $zone): string
    {
        try {
            $tz = new \DateTimeZone($zone);
        } catch (\Exception) {
            $tz = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz)->format('Y-m-d H:i:sP');
    }

    /** @param array<string, mixed> $settings */
    public static function actionResource(array $settings, int $campaignId): string
    {
        $action = (string) (((array) ($settings['campaign_conversion_actions'] ?? []))[$campaignId] ?? $settings['conversion_action'] ?? '');

        return str_starts_with($action, 'customers/') ? $action : 'customers/' . ($settings['customer_id'] ?? '') . '/conversionActions/' . $action;
    }

    /**
     * What the log keeps: which click id and identifiers were sent, never their values.
     *
     * @param array<string, mixed> $conversion
     * @return array<string, mixed>
     */
    public static function summary(array $conversion, string $clickType, bool $test): array
    {
        return [
            'conversion_action' => $conversion['conversionAction'] ?? null,
            'click_id' => $clickType === '' ? null : $clickType,
            'conversion_date_time' => $conversion['conversionDateTime'] ?? null,
            'value' => $conversion['conversionValue'] ?? null,
            'currency' => $conversion['currencyCode'] ?? null,
            'order_id' => $conversion['orderId'] ?? null,
            'user_identifiers' => array_map(static fn (array $i): string => isset($i['hashedEmail']) ? 'email' : 'phone', $conversion['userIdentifiers'] ?? []),
            'consent' => $conversion['consent'] ?? null,
            'validate_only' => $test,
        ];
    }

    /** An access token from the stored grant, or why there is none. */
    private function accessToken(array $credentials, int $now): string|SendResult
    {
        $key = self::tokenKey($credentials);
        if (isset($this->tokens[$key]) && $this->tokens[$key][1] > $now + 60) {
            return $this->tokens[$key][0];
        }
        $answer = $this->oauth->token([
            'grant_type' => 'refresh_token',
            'client_id' => (string) ($credentials['oauth_client_id'] ?? ''),
            'client_secret' => (string) ($credentials['oauth_client_secret'] ?? ''),
            'refresh_token' => (string) $credentials[self::GRANT],
        ]);
        $token = $answer['json']['access_token'] ?? null;
        if ($answer['error'] === null && is_string($token) && $token !== '') {
            $this->tokens[$key] = [$token, $now + max(60, (int) ($answer['json']['expires_in'] ?? 3600))];

            return $token;
        }
        $error = $answer['error'] ?? 'Google\'s token endpoint gave no access token';
        if (!$answer['answered']) {
            return new SendResult(false, true, null, $error);
        }
        if ($answer['retry'] || $answer['status'] === 200) {
            return new SendResult(false, true, $answer['status'], $error);
        }
        // Revoked, expired or a wrong client: nothing sends until the operator connects again, so nothing is lost meanwhile.
        $fix = ($answer['json']['error'] ?? '') === 'invalid_grant'
            ? 'the Google authorisation was revoked or expired; press Connect Google Ads on Setup › Destinations again'
            : 'check the OAuth client ID and secret, then connect Google Ads again';

        return new SendResult(false, true, $answer['status'], SendResult::FOR_OPERATOR . $error . ' (' . $fix . ')', waitUntil: $now + self::AUTH_WAIT, destinationWaits: true);
    }

    private static function tokenKey(array $credentials): string
    {
        return hash('sha256', (string) ($credentials['oauth_client_id'] ?? '') . "\0" . (string) ($credentials[self::GRANT] ?? ''));
    }

    /**
     * The errors of a google.rpc.Status carrying GoogleAdsFailure details:
     * [error code family, code, message].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function errors(mixed $status): array
    {
        $out = [];
        foreach ((is_array($status) && is_array($status['details'] ?? null) ? $status['details'] : []) as $detail) {
            foreach ((is_array($detail) && is_array($detail['errors'] ?? null) ? $detail['errors'] : []) as $error) {
                if (!is_array($error)) {
                    continue;
                }
                $code = is_array($error['errorCode'] ?? null) ? $error['errorCode'] : [];
                $family = (string) array_key_first($code);
                $out[] = [$family, is_scalar($code[$family] ?? null) ? (string) $code[$family] : '', is_string($error['message'] ?? null) ? $error['message'] : ''];
            }
        }

        return $out;
    }

    /**
     * What a refused request's body says, in a sentence: Google's error
     * codes and messages, else its message, else nothing.
     */
    public static function failureText(string $body): string
    {
        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $errors = self::errors($error);
        if ($errors !== []) {
            return self::describe($errors) . self::allowlistNote($errors);
        }

        return is_array($error) && is_string($error['message'] ?? null)
            ? trim(mb_substr((string) preg_replace('/\s+/', ' ', $error['message']), 0, 200))
            : '';
    }

    /**
     * An error the operator mends (the Google Ads API closed to their Cloud
     * project, the OAuth user's access, the customer or login customer, the conversion
     * action) waits uncounted rather than failing: Google takes a click's
     * conversion for 90 days, so nothing queued meanwhile is lost.
     *
     * @param list<array{0: string, 1: string, 2: string}> $errors
     */
    private static function operatorWait(int $status, array $errors, bool $test, int $now, string $why): ?SendResult
    {
        if ($test) {
            return null;
        }
        $families = array_column($errors, 0);
        $codes = array_column($errors, 1);
        if (in_array(self::NOT_ALLOWLISTED, $codes, true)) {
            return new SendResult(false, true, $status, SendResult::FOR_OPERATOR . 'on Setup › Destinations, edit this destination to send through the Data Manager API, then connect Google again; '
                . $why, waitUntil: $now + self::AUTH_WAIT, destinationWaits: true);
        }
        // A 401 is an access token gone stale mid-run: a plain retry mints another.
        $account = $status !== 401 && ($status === 403 || array_intersect($families, self::OPERATOR_FAMILIES) !== [] || array_intersect($codes, self::OPERATOR_CODES) !== []);
        if (!$account && array_intersect($codes, self::ACTION_CODES) === []) {
            return null;
        }
        // The fix first: the log keeps 255 characters.
        $fix = SendResult::FOR_OPERATOR . ($account
            ? 'fix the connected Google user\'s access, the customer IDs or the Google Cloud project\'s access to the Google Ads API'
            : 'fix this conversion action on Setup › Destinations');

        return new SendResult(false, true, $status, $fix . '; ' . $why, waitUntil: $now + self::AUTH_WAIT, destinationWaits: $account);
    }

    /** @param list<array{0: string, 1: string, 2: string}> $errors */
    private static function describe(array $errors): string
    {
        return implode(' ', self::messages($errors));
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $errors
     * @return list<string>
     */
    private static function messages(array $errors): array
    {
        return array_map(static fn (array $e): string => trim($e[1] . ': ' . mb_substr($e[2], 0, 200), ': '), $errors);
    }

    /** @param list<array{0: string, 1: string, 2: string}> $errors */
    private static function allowlistNote(array $errors): string
    {
        return in_array(self::NOT_ALLOWLISTED, array_column($errors, 1), true)
            ? ' (The Google Ads API takes click conversions only from Google Cloud projects that uploaded some between 17 December 2025 and 15 June 2026.)'
            : '';
    }

    /** @param list<mixed> $secrets */
    private static function redacted(SendResult $result, array $secrets, array $summary): SendResult
    {
        return new SendResult(
            $result->delivered,
            $result->retry,
            $result->status,
            GoogleAdsOAuth::redact($result->reason, $secrets),
            $result->summary !== [] ? $result->summary : $summary,
            array_map(static fn (string $m): string => GoogleAdsOAuth::redact($m, $secrets), $result->messages),
            $result->waitUntil,
            $result->destinationWaits,
            $result->withheld,
        );
    }

    private static function withTestClick(ConversionFacts $facts): ConversionFacts
    {
        return new ConversionFacts(
            $facts->convId,
            $facts->clickId,
            $facts->campaignId,
            $facts->convTime,
            $facts->value,
            $facts->currency,
            $facts->transactionId,
            ['gclid' => self::TEST_GCLID] + $facts->click,
            $facts->customerId,
            $facts->emailHashes,
            $facts->phoneHashes,
            $facts->zone,
            $facts->clickTime,
        );
    }

    private static function statedApi(mixed $value): string
    {
        // A null is refused, never read as the default (CLAUDE.md #4).
        return self::api([GoogleDataManager::SETTING => $value ?? '']);
    }

    private static function customerId(mixed $value, string $key, bool $required): ?string
    {
        if (($value === null || $value === '') && !$required) {
            return null;
        }
        $digits = is_string($value) || is_int($value) ? (string) preg_replace('/[\s\-]/', '', (string) $value) : '';
        if (preg_match('/\A[0-9]{10}\z/D', $digits) !== 1) {
            throw new DestinationInputException('settings.' . $key, $key . ' must be a Google Ads customer ID, 10 digits (123-456-7890), as shown at the top of Google Ads.');
        }

        return $digits;
    }

    /**
     * The names Google gives the picked account and conversion action, for
     * display only: labels.customer and labels.conversion_action, each
     * {id, name}. A label is kept while its id is the setting it names, so
     * a customer_id or conversion_action changed without its label loses
     * the old name rather than showing it beside the new id.
     *
     * @param array<string, mixed> $out the settings validated so far
     * @return array<string, array{id: string, name: string}>
     */
    private static function labels(mixed $given, array $out): array
    {
        $field = 'settings.labels';
        if (!is_array($given) || array_diff(array_keys($given), ['customer', 'conversion_action']) !== []) {
            throw new DestinationInputException($field, 'labels may hold customer and conversion_action, each {"id", "name"}.');
        }
        $kept = [];
        foreach ($given as $what => $label) {
            $id = is_array($label) ? ($label['id'] ?? null) : null;
            $name = is_array($label) ? ($label['name'] ?? null) : null;
            if (
                !is_array($label) || array_diff(array_keys($label), ['id', 'name']) !== [] || !is_string($id) || !is_string($name)
                || trim($name) === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
            ) {
                throw new DestinationInputException($field . '.' . $what, 'labels.' . $what . ' must be {"id", "name"}: the ID it names and a name of at most 200 characters.');
            }
            $names = $what === 'customer' ? 'customer_id' : 'conversion_action';
            $stripped = $what === 'customer' ? (string) preg_replace('/[\s\-]/', '', $id) : trim($id);
            if (($out[$names] ?? null) === $stripped) {
                $kept[$what] = ['id' => $stripped, 'name' => trim($name)];
            }
        }

        return $kept;
    }

    /** A conversion action's id, or its resource name when another account (a manager) owns it. */
    private static function action(mixed $value, string $field): string
    {
        $text = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');
        if (preg_match('/\A[1-9][0-9]{0,18}\z/D', $text) === 1 || preg_match(self::ACTION, $text) === 1) {
            return $text;
        }
        throw new DestinationInputException($field, 'A conversion action is its ID (the ctId in the address of the action in Google Ads › Goals › Conversions), or customers/<id>/conversionActions/<id> for one a manager account owns.');
    }
}
