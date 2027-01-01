<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Destinations\Capi\PayloadCheck;
use Prosper202\Destinations\ConversionFacts;
use Prosper202\Destinations\Correction;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\GoogleAdsApi;
use Prosper202\Destinations\GoogleAdsDestination;
use Prosper202\Destinations\GoogleAdsOAuth;
use Prosper202\Destinations\GoogleDataManager;
use Prosper202\Destinations\SendResult;

/**
 * A Google Ads destination that sends through the Data Manager API: the
 * request, what Google's answer and its later verdict mean, and that the
 * developer token is needed by neither API. Stubbed transport (no network).
 */
final class GoogleDataManagerTest extends TestCase
{
    private const NOW = 1_780_000_000;
    private const SALE = self::NOW - 600;
    private const ACCESS = 'ya29.accessTokenValue';
    private const CREDENTIALS = [
        'oauth_client_id' => '1234-abcd.apps.googleusercontent.com', 'oauth_client_secret' => 'GOCSPX-clientSecret99',
        'refresh_token' => '1//0refreshTokenValue-xyz', 'granted_scope' => GoogleAdsOAuth::SCOPE . ' ' . GoogleDataManager::SCOPE,
    ];
    private const EMAIL = 'b4c9a289323b21a01c3e940f150eb9b8c542587f1abfd8f0e1cc1ffc5e475514';

    /** @var list<array<int, mixed>> */
    private array $sent = [];
    /** @var list<array<string, mixed>> Google's answers after the token, in order (then an accepted event) */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->sent = [];
        $this->answers = [];
    }

    private function sender(): WebhookSender
    {
        return new WebhookSender(new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24'), function (array $options): array {
            $this->sent[] = $options;
            $answer = str_contains((string) $options[CURLOPT_URL], 'oauth2.googleapis.com')
                ? ['body' => '{"access_token":"' . self::ACCESS . '","expires_in":3599}']
                : array_shift($this->answers) ?? ['body' => '{"requestId":"req-1"}'];

            return $answer + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
        });
    }

    private function ads(): GoogleAdsDestination
    {
        return new GoogleAdsDestination($this->sender());
    }

    /** @return array<string, mixed> */
    private static function settings(array $over = []): array
    {
        return (new GoogleAdsDestination())->validate($over + ['google_api' => 'data_manager', 'customer_id' => '123-456-7890', 'conversion_action' => '987654'], null)[0];
    }

    private static function facts(array $click = ['gclid' => 'Cj0KCQ-gclid'], array $emails = [], array $phones = [], ?int $clickTime = self::NOW - 7 * 3600): ConversionFacts
    {
        return new ConversionFacts(7, 4242, 30, self::SALE, '19.90000', 'USD', 'ORD-1001', $click + ['gclid' => '', 'gbraid' => '', 'wbraid' => ''], 88, $emails, $phones, 'America/New_York', $clickTime);
    }

    private static function correction(?string $value, array $click = ['gclid' => 'Cj0KCQ-gclid'], int $sale = self::SALE, array $emails = [], string $api = 'data_manager'): Correction
    {
        return new Correction(9, 7, 4242, 30, 'ORD-1001', $click, 'USD', 'America/New_York', $sale, $sale + 60, $value, null, self::NOW, googleApi: $api, emailHashes: $emails);
    }

    /** @return array<string, mixed> the last request's body */
    private function lastBody(): array
    {
        return json_decode((string) end($this->sent)[CURLOPT_POSTFIELDS], true, 32, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function error(int $status, string $reason = '', string $field = '', string $message = 'm'): array
    {
        $details = [];
        if ($reason !== '') {
            $details[] = $field === ''
                ? ['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason, 'domain' => 'datamanager.googleapis.com']
                : ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => $field, 'description' => $message, 'reason' => $reason]]];
        }

        return ['status' => $status, 'body' => json_encode(['error' => ['code' => $status, 'message' => $message, 'status' => 'X', 'details' => $details]], JSON_THROW_ON_ERROR)];
    }

    public function testAConversionGoesAsOneEventInGooglesShape(): void
    {
        $settings = self::settings(['login_customer_id' => '111-222-3333', 'send_user_data' => true]) + ['consent' => ['ad_user_data' => 'granted', 'ad_personalization' => 'denied']];
        $result = $this->ads()->send($settings, self::CREDENTIALS, self::facts(emails: [self::EMAIL], phones: [str_repeat('a', 64)]), false, self::NOW);

        self::assertSame([true, false, 200, GoogleDataManager::ACCEPTED], [$result->delivered, $result->retry, $result->status, $result->reason]);
        self::assertSame('https://datamanager.googleapis.com/v1/events:ingest', end($this->sent)[CURLOPT_URL]);
        self::assertSame([
            'destinations' => [[
                'operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => '1234567890'],
                'loginAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => '1112223333'],
                'productDestinationId' => '987654',
            ]],
            'events' => [[
                'transactionId' => 'ORD-1001',
                'eventTimestamp' => str_replace(' ', 'T', (new \DateTimeImmutable('@' . self::SALE))->setTimezone(new \DateTimeZone('America/New_York'))->format('Y-m-d H:i:sP')),
                'eventSource' => 'WEB',
                'conversionValue' => 19.9,
                'currency' => 'USD',
                'adIdentifiers' => ['gclid' => 'Cj0KCQ-gclid'],
                'userData' => ['userIdentifiers' => [['emailAddress' => self::EMAIL], ['phoneNumber' => str_repeat('a', 64)]]],
                'consent' => ['adUserData' => 'CONSENT_GRANTED', 'adPersonalization' => 'CONSENT_DENIED'],
            ]],
            'encoding' => 'HEX',
            'validateOnly' => false,
        ], $this->lastBody());
        $headers = implode("\n", end($this->sent)[CURLOPT_HTTPHEADER]);
        self::assertStringContainsString('Authorization: Bearer ' . self::ACCESS, $headers);
        self::assertStringNotContainsString('developer-token', $headers);
        self::assertSame(['data_manager', 'req-1', 'ORD-1001'], [$result->summary['google_api'], $result->summary['request_id'], $result->summary['order_id']]);
        self::assertStringNotContainsString('Cj0KCQ-gclid', (string) json_encode($result->summary), 'the log keeps no click id');
    }

    public function testTheProductsOwnPayloadCheckFindsNothingWrongWithTheRequest(): void
    {
        $settings = self::settings() + ['consent' => ['ad_user_data' => 'granted']];
        $this->ads()->send($settings, self::CREDENTIALS, self::facts(), false, self::NOW);
        $report = PayloadCheck::report((string) json_encode(['consent' => ['adUserData' => 'CONSENT_GRANTED']] + $this->lastBody()), self::NOW * 1000.0);
        self::assertSame(['google', 0, 0], [$report['kind'], $report['bad'], $report['warn']], (string) json_encode($report));
    }

    public function testTheAccountNamedIsTheOneThatOwnsTheConversionAction(): void
    {
        $this->ads()->send(self::settings(['conversion_action' => 'customers/1112223333/conversionActions/55']), self::CREDENTIALS, self::facts(['wbraid' => 'W1']), false, self::NOW);
        $body = $this->lastBody();
        self::assertSame(['1112223333', '55'], [$body['destinations'][0]['operatingAccount']['accountId'], $body['destinations'][0]['productDestinationId']]);
        self::assertSame(['wbraid' => 'W1'], $body['events'][0]['adIdentifiers']);
        self::assertArrayNotHasKey('consent', $body['events'][0], 'nothing stated, nothing sent');
    }

    public function testAnAnswerWithoutARequestIdIsTriedAgain(): void
    {
        foreach (['{}', '', '<html>', '{"requestId":""}', '{"requestId":"' . str_repeat('a', 256) . '"}'] as $body) {
            $this->answers = [['body' => $body]];
            $result = $this->ads()->send(self::settings(), self::CREDENTIALS, self::facts(), false, self::NOW);
            self::assertSame([false, true, null], [$result->delivered, $result->retry, $result->waitUntil], $body);
        }
    }

    public function testWhatGooglesErrorsMean(): void
    {
        $cases = [
            // [answer, retry, waits, the whole destination waits, words in the reason]
            'a bad click id' => [self::error(400, 'INVALID_GCLID', 'events.events[0].ad_identifiers.gclid', 'The click ID is malformed.'), false, false, false, 'INVALID_GCLID'],
            'an unknown reason' => [self::error(400, 'SOMETHING_NEW', 'events.events[0].x'), false, false, false, 'SOMETHING_NEW'],
            'API not enabled' => [self::error(403, 'SERVICE_DISABLED'), true, true, true, 'turn on the Data Manager API in the Google Cloud project'],
            'scope missing' => [self::error(403, 'ACCESS_TOKEN_SCOPE_INSUFFICIENT'), true, true, true, 'Connect Google Ads'],
            'no access' => [self::error(403, 'PERMISSION_DENIED'), true, true, true, 'access'],
            'terms' => [self::error(400, 'DESTINATION_ACCOUNT_ENHANCED_CONVERSIONS_TERMS_NOT_SIGNED', 'destinations[0]'), true, true, true, 'TERMS_NOT_SIGNED'],
            'wrong action' => [self::error(400, 'INVALID_CONVERSION_ACTION_TYPE', 'destinations[0].product_destination_id'), true, true, false, 'conversion action'],
            'action too new' => [self::error(400, 'CONVERSION_ACTION_TOO_RECENTLY_CREATED', 'destinations[0]'), true, true, false, 'waiting'],
            'stale token' => [self::error(401), true, false, false, '401'],
            'quota' => [self::error(429), true, false, false, '429'],
            'aborted' => [self::error(409), true, false, false, '409'],
            'unavailable' => [self::error(503), true, false, false, '503'],
            'no answer' => [['status' => 0, 'error' => 'timed out'], true, false, false, 'no answer'],
        ];
        foreach ($cases as $name => [$answer, $retry, $waits, $destinationWaits, $words]) {
            $this->answers = [$answer];
            $result = $this->ads()->send(self::settings(), self::CREDENTIALS, self::facts(), false, self::NOW);
            self::assertSame([false, $retry, $waits, $destinationWaits], [$result->delivered, $result->retry, $result->waitUntil !== null, $result->destinationWaits], $name);
            self::assertStringContainsString($words, $result->reason, $name);
            self::assertSame($waits && $name !== 'action too new', str_starts_with($result->reason, SendResult::FOR_OPERATOR), $name);
        }
    }

    public function testATestAsksGoogleToCheckOnlyAndPassesWhenOnlyItsMadeUpClickIsRefused(): void
    {
        $sample = ConversionFacts::sample(self::NOW, 'USD', 'UTC');
        $this->answers = [['body' => '{}']];
        self::assertTrue($this->ads()->send(self::settings(), self::CREDENTIALS, $sample, true, self::NOW)->delivered, 'a validateOnly answer needs no request id');
        self::assertTrue($this->lastBody()['validateOnly']);

        $this->answers = [self::error(400, 'INVALID_GCLID', 'events.events[0].ad_identifiers.gclid')];
        self::assertTrue($this->ads()->send(self::settings(), self::CREDENTIALS, $sample, true, self::NOW)->delivered);

        foreach ([self::error(400, 'INVALID_DESTINATION', 'destinations[0]'), self::error(403, 'SERVICE_DISABLED'), self::error(400), ['body' => '<html>']] as $answer) {
            $this->answers = [$answer];
            self::assertFalse($this->ads()->send(self::settings(), self::CREDENTIALS, $sample, true, self::NOW)->delivered, (string) $answer['body']);
        }
    }

    public function testNoSecretIsInAnyReason(): void
    {
        $secrets = [self::CREDENTIALS['oauth_client_secret'], self::CREDENTIALS['refresh_token'], self::ACCESS];
        $this->answers = [self::error(400, 'X', 'f', implode(' ', $secrets)), self::error(500, message: implode(' ', $secrets))];
        $ads = $this->ads();
        $reasons = [$ads->send(self::settings(), self::CREDENTIALS, self::facts(), false, self::NOW)->reason, $ads->verdict(self::CREDENTIALS, 'req-1', self::NOW)['reason']];
        foreach ($reasons as $reason) {
            self::assertStringContainsString('…', $reason, 'the positive control: the answer was quoted');
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $reason);
            }
        }
    }

    public function testACorrectionIsTheSalesEventAgainWithItsValueNow(): void
    {
        $settings = self::settings();
        $this->ads()->send($settings, self::CREDENTIALS, self::facts(['wbraid' => 'W1']), false, self::NOW);
        $sale = $this->lastBody();

        $result = $this->ads()->sendCorrection($settings, self::CREDENTIALS, self::correction('15.00000', ['wbraid' => 'W1']), self::NOW);
        self::assertTrue($result->delivered);
        $sale['events'][0]['conversionValue'] = 15;
        self::assertEquals($sale, $this->lastBody(), 'the same event but for its value, a wbraid click included');
        self::assertSame(['RESTATEMENT', 'data_manager', 'req-1'], [$result->summary['adjustment_type'], $result->summary['google_api'], $result->summary['request_id']]);

        $full = $this->ads()->sendCorrection($settings, self::CREDENTIALS, self::correction(null), self::NOW);
        self::assertEquals(0, $this->lastBody()['events'][0]['conversionValue']);
        self::assertTrue($full->delivered);
        self::assertStringStartsWith(GoogleAdsDestination::VALUE_ZEROED, $full->reason, 'Google still counts the conversion, and the log says so');
    }

    public function testACorrectionGoogleCouldCountAsASecondSaleIsNotSent(): void
    {
        $old = $this->ads()->sendCorrection(self::settings(), self::CREDENTIALS, self::correction('15', sale: self::NOW - 55 * 86400), self::NOW);
        self::assertSame([false, false], [$old->delivered, $old->retry]);
        self::assertStringContainsString('54 days', $old->reason);
        $unnamed = $this->ads()->sendCorrection(self::settings(), self::CREDENTIALS, self::correction('15', []), self::NOW);
        self::assertTrue($unnamed->withheld);
        self::assertSame([], $this->sent);
    }

    public function testACorrectionGoesByTheApiItsSaleWentBy(): void
    {
        $this->answers = [self::error(503)];
        $this->ads()->sendCorrection(self::settings(), self::CREDENTIALS, self::correction('15', sale: self::NOW - 3 * 86400, api: 'google_ads'), self::NOW);
        self::assertStringContainsString(':uploadConversionAdjustments', (string) end($this->sent)[CURLOPT_URL]);

        $this->ads()->sendCorrection(self::settings(['google_api' => 'google_ads']), self::CREDENTIALS, self::correction('15'), self::NOW);
        self::assertSame(GoogleDataManager::INGEST_URL, end($this->sent)[CURLOPT_URL]);
    }

    public function testWhatGooglesVerdictsMean(): void
    {
        $status = static fn (string $said, array $errors = [], array $warnings = []): string => (string) json_encode(['requestStatusPerDestination' => [array_filter([
            'requestStatus' => $said,
            'errorInfo' => $errors === [] ? null : ['errorCounts' => array_map(static fn (string $r): array => ['recordCount' => '1', 'reason' => 'PROCESSING_ERROR_REASON_' . $r], $errors)],
            'warningInfo' => $warnings === [] ? null : ['warningCounts' => array_map(static fn (string $r): array => ['recordCount' => '1', 'reason' => 'PROCESSING_WARNING_REASON_' . $r], $warnings)],
        ])]]);
        $cases = [
            'counted' => [200, $status('SUCCESS'), 'counted', ''],
            'counted with a warning' => [200, $status('SUCCESS', [], ['INTERNAL_ERROR']), 'counted', 'INTERNAL_ERROR'],
            'still deciding' => [200, $status('PROCESSING'), 'pending', ''],
            'unknown' => [200, $status('REQUEST_STATUS_UNKNOWN'), 'pending', ''],
            'refused' => [200, $status('FAILED', ['CLICK_NOT_FOUND']), 'refused', 'Google knows no such click'],
            'refused for a reason this version does not know' => [200, $status('FAILED', ['BRAND_NEW']), 'refused', 'BRAND_NEW'],
            'refused without a reason' => [200, $status('FAILED'), 'refused', 'no reason'],
            'partial, with an error' => [200, $status('PARTIAL_SUCCESS', ['DENIED_CONSENT']), 'refused', 'DENIED_CONSENT'],
            'too soon' => [200, $status('FAILED', ['TOO_RECENT_CLICK']), 'retry', 'TOO_RECENT_CLICK'],
            'too soon and refused' => [200, $status('FAILED', ['TOO_RECENT_CLICK', 'EXPIRED_CLICK']), 'refused', 'EXPIRED_CLICK'],
            'held already' => [200, $status('FAILED', ['DUPLICATE_TRANSACTION_ID']), 'duplicate', 'DUPLICATE_TRANSACTION_ID'],
            'a status this version does not know' => [200, $status('ON_HOLD'), 'unread', 'ON_HOLD'],
            'no destination' => [200, '{}', 'unread', 'does not say'],
            'not JSON' => [200, '<html>', 'unread', 'does not say'],
            'an error' => [429, (string) self::error(429)['body'], 'unread', '429'],
        ];
        foreach ($cases as $name => [$code, $body, $state, $words]) {
            $verdict = GoogleDataManager::verdict($code, $body);
            self::assertSame([$state, $code], [$verdict['state'], $verdict['status']], $name);
            $words === '' ? self::assertSame('', $verdict['reason'], $name) : self::assertStringContainsString($words, $verdict['reason'], $name);
        }

        $this->answers = [['body' => $status('SUCCESS')]];
        self::assertSame('counted', $this->ads()->verdict(self::CREDENTIALS, 'a b&c', self::NOW)['state']);
        self::assertSame('https://datamanager.googleapis.com/v1/requestStatus:retrieve?requestId=a%20b%26c', end($this->sent)[CURLOPT_URL]);
        self::assertTrue(end($this->sent)[CURLOPT_HTTPGET]);
    }

    public function testAGrantMadeForTheGoogleAdsApiAloneIsNotEnough(): void
    {
        $ads = $this->ads();
        $old = array_diff_key(self::CREDENTIALS, ['granted_scope' => 1]);
        self::assertTrue($ads->authorised([], $old), 'a destination made before the setting keeps sending');
        self::assertTrue($ads->authorised(self::settings(['google_api' => 'google_ads']), $old));
        self::assertFalse($ads->authorised(self::settings(), $old));
        self::assertTrue($ads->authorised(self::settings(), self::CREDENTIALS));

        $result = $ads->send(self::settings(), $old, self::facts(), false, self::NOW);
        self::assertSame([true, true], [$result->retry, $result->destinationWaits]);
        self::assertStringContainsString('Connect Google Ads on Setup › Destinations again', $result->reason);
        self::assertSame([], $this->sent);
    }

    public function testTheConsentScreenAsksForWhatTheChosenApiNeeds(): void
    {
        self::assertSame(GoogleAdsOAuth::SCOPE, GoogleAdsOAuth::scope([]));
        self::assertSame(GoogleAdsOAuth::SCOPE, GoogleAdsOAuth::scope(['google_api' => 'google_ads']));
        self::assertSame(GoogleAdsOAuth::SCOPE . ' ' . GoogleDataManager::SCOPE, GoogleAdsOAuth::scope(['google_api' => 'data_manager']));
    }

    public function testAnApiItDoesNotKnowIsRefusedNotDefaulted(): void
    {
        foreach (['', 'DATA_MANAGER', 'datamanager', null, true, 0, ['data_manager']] as $bad) {
            try {
                self::settings(['google_api' => $bad]);
                self::fail('took ' . json_encode($bad));
            } catch (DestinationInputException $e) {
                self::assertSame('settings.google_api', $e->field);
                self::assertStringContainsString('data_manager, google_ads', $e->getMessage());
            }
        }
        self::assertArrayNotHasKey('google_api', (new GoogleAdsDestination())->validate([], null)[0], 'a stored setting that names none is not given one');
    }

    public function testNeitherApiIsSentADeveloperTokenThatWasNotGiven(): void
    {
        $this->ads()->send(self::settings(['google_api' => 'google_ads']), self::CREDENTIALS, self::facts(), false, self::NOW);
        self::assertStringContainsString(':uploadClickConversions', (string) end($this->sent)[CURLOPT_URL]);
        $this->answers = [['body' => '{"results":[]}']];
        (new GoogleAdsApi($this->sender()))->search('1234567890', null, 'SELECT customer.id FROM customer', self::CREDENTIALS, self::ACCESS);
        self::assertStringContainsString('googleAds:search', (string) end($this->sent)[CURLOPT_URL]);
        foreach ($this->sent as $request) {
            self::assertStringNotContainsStringIgnoringCase('developer-token', implode("\n", $request[CURLOPT_HTTPHEADER]));
        }
        $this->ads()->send(self::settings(['google_api' => 'google_ads']), ['developer_token' => 'devTOKEN_abc123XYZ'] + self::CREDENTIALS, self::facts(), false, self::NOW);
        self::assertContains('developer-token: devTOKEN_abc123XYZ', end($this->sent)[CURLOPT_HTTPHEADER], 'one that was given still goes');
    }
}
