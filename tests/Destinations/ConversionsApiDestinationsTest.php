<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Destinations\ConversionFacts;
use Prosper202\Destinations\ConversionsApiDestination;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\LinkedInCapiDestination;
use Prosper202\Destinations\MetaCapiDestination;
use Prosper202\Destinations\PiiHash;
use Prosper202\Destinations\TikTokEventsDestination;

/**
 * Meta's, TikTok's and LinkedIn's conversions APIs: their settings, the
 * body each builds, the check every body passes before it goes, and what
 * each answer means, through the guarded sender with a stubbed resolver and
 * transport. Nothing reaches any platform: the resolver answers only the
 * three hosts, with a documentation address, and the transport is a stub.
 */
final class ConversionsApiDestinationsTest extends TestCase
{
    private const TOKEN = 'EAAG-token_0123456789abcdefXYZ';
    private const NOW = 1_780_000_000;
    private const UA = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0';

    /** @var list<array<int, mixed>> */
    private array $sent = [];

    /**
     * @template T of ConversionsApiDestination
     * @param class-string<T> $class
     * @param array<string, mixed> $answer
     * @return T
     */
    private function type(string $class, array $answer = []): ConversionsApiDestination
    {
        $hosts = [MetaCapiDestination::HOST, TikTokEventsDestination::HOST, LinkedInCapiDestination::HOST];
        $guard = new WebhookGuard(static fn (string $host): array => in_array($host, $hosts, true) ? ['203.0.113.20'] : [], '203.0.113.0/24');
        $transport = function (array $options) use ($answer): array {
            $this->sent[] = $options;

            return $answer + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => '{"events_received":1,"code":0,"message":"OK"}'];
        };

        return new $class(new WebhookSender($guard, $transport));
    }

    private static function facts(
        array $click = ['fbclid' => 'IwAR2xYz', 'ttclid' => 'E.C.P.tt9'],
        int $convTime = self::NOW - 600,
        string $value = '49.50000',
        string $currency = 'USD',
        ?string $page = 'https://shop.example.com/checkout/done',
        array $emails = [],
        array $phones = [],
        ?string $ip = '198.51.100.23',
        ?string $ua = self::UA,
        ?int $customer = 812,
        bool $network = false,
    ): ConversionFacts {
        return new ConversionFacts(
            7, 4242, 30, $convTime, $value, $currency, 'ORD-1001',
            $click + ['c1' => '', 'gclid' => ''], $customer, $emails, $phones, 'UTC', self::NOW - 3600,
            $ip, $ua, $page, 70, ipIsNetworkOnly: $network
        );
    }

    /** @return array<string, mixed> the last body the transport was handed */
    private function lastBody(): array
    {
        self::assertNotSame([], $this->sent, 'something was sent');

        return json_decode((string) end($this->sent)[CURLOPT_POSTFIELDS], true, 32, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function lastHeaders(): array
    {
        return end($this->sent)[CURLOPT_HTTPHEADER];
    }

    private static function refused(callable $call, string $field): void
    {
        try {
            $call();
            self::fail('refused: ' . $field);
        } catch (DestinationInputException $e) {
            self::assertSame($field, $e->field);
        }
    }

    public function testTheThreeAreBuiltInAndTakeNoConsentSignal(): void
    {
        $types = DestinationStore::builtInTypes();
        foreach ([MetaCapiDestination::TYPE, TikTokEventsDestination::TYPE, LinkedInCapiDestination::TYPE] as $name) {
            self::assertArrayHasKey($name, $types);
            // So the queue withholds a visitor who may be in the EEA, the UK or Switzerland from them.
            self::assertFalse($types[$name]->takesConsent(), $name);
            self::assertSame(['access_token'], $types[$name]->credentialKeys(), $name);
            self::assertLessThanOrEqual(32, strlen($name), 'fits 202_destinations.type');
        }
    }

    public function testSettingsAreNormalised(): void
    {
        self::assertSame(
            [['pixel_id' => '123456789012345', 'event_name' => 'Purchase', 'action_source' => 'website'], ['access_token' => self::TOKEN]],
            $this->type(MetaCapiDestination::class)->validate(['pixel_id' => ' 123456789012345 '], ['access_token' => ' ' . self::TOKEN . ' '])
        );
        self::assertSame(
            [['pixel_id' => '123456789012345', 'event_name' => 'Lead', 'action_source' => 'system_generated', 'test_event_code' => 'TEST4321'], null],
            $this->type(MetaCapiDestination::class)->validate(['pixel_id' => "fbq('init', '123456789012345');", 'event_name' => 'Lead', 'action_source' => 'system_generated', 'test_event_code' => 'TEST4321'], null)
        );
        self::assertSame(
            [['event_source_id' => 'CPIXEL123', 'event_name' => 'Purchase', 'event_source' => 'web'], null],
            $this->type(TikTokEventsDestination::class)->validate(['event_source_id' => 'CPIXEL123'], null)
        );
        self::assertSame(
            [['conversion_rule_id' => '9876543'], null],
            $this->type(LinkedInCapiDestination::class)->validate(['conversion_rule_id' => 'urn:lla:llaPartnerConversion:9876543'], null)
        );
    }

    public function testEveryBadSettingIsRefusedNamingItsField(): void
    {
        $meta = $this->type(MetaCapiDestination::class);
        $tiktok = $this->type(TikTokEventsDestination::class);
        $linkedin = $this->type(LinkedInCapiDestination::class);
        $cases = [
            [$meta, ['pixel_id' => ''], 'settings.pixel_id'],
            [$meta, ['pixel_id' => '12ab'], 'settings.pixel_id'],
            [$meta, ['pixel_id' => ['123456']], 'settings.pixel_id'],
            [$meta, ['pixel_id' => '123456', 'event_name' => 'purchase'], 'settings.event_name'],
            [$meta, ['pixel_id' => '123456', 'action_source' => 'kiosk'], 'settings.action_source'],
            [$meta, ['pixel_id' => '123456', 'test_event_code' => 'has space'], 'settings.test_event_code'],
            [$tiktok, ['event_source_id' => ''], 'settings.event_source_id'],
            [$tiktok, ['event_source_id' => 'C1', 'event_name' => 'CompletePayment'], 'settings.event_name'],
            [$tiktok, ['event_source_id' => 'C1', 'event_source' => 'app'], 'settings.event_source'],
            [$linkedin, ['conversion_rule_id' => 'abc'], 'settings.conversion_rule_id'],
            [$linkedin, ['conversion_rule_id' => '0'], 'settings.conversion_rule_id'],
        ];
        foreach ($cases as [$type, $settings, $field]) {
            self::refused(static fn () => $type->validate($settings, null), $field);
        }
        foreach (['short', 'has a space in it 1234', 7, ''] as $token) {
            self::refused(static fn () => $meta->validate(['pixel_id' => '123456'], ['access_token' => $token]), 'credentials.access_token');
        }
    }

    public function testMetaGetsOneWebsiteEventWithTheVisitorAndTheClick(): void
    {
        $meta = $this->type(MetaCapiDestination::class, ['body' => '{"events_received":1,"fbtrace_id":"A1"}']);
        [$settings, $credentials] = $meta->validate(['pixel_id' => '123456789012345'], ['access_token' => self::TOKEN]);
        $email = PiiHash::emailPlain('Jane@Example.com');
        $phone = $meta->hashPhone('+1 212 555 0187');
        $result = $meta->send($settings, $credentials, self::facts(emails: [$email], phones: [$phone]), false, self::NOW);

        self::assertTrue($result->delivered, $result->reason);
        self::assertSame(200, $result->status);
        self::assertSame('https://graph.facebook.com/v26.0/123456789012345/events?access_token=' . self::TOKEN, end($this->sent)[CURLOPT_URL]);
        self::assertSame(hash('sha256', '12125550187'), $phone, 'Meta hashes the digits without the +');
        self::assertSame(['data' => [[
            'event_name' => 'Purchase',
            'event_time' => self::NOW - 600,
            'action_source' => 'website',
            'event_id' => 'ORD-1001',
            'event_source_url' => 'https://shop.example.com/checkout/done',
            'user_data' => [
                'em' => [$email],
                'ph' => [$phone],
                'external_id' => [hash('sha256', 'p202c.812')],
                'client_ip_address' => '198.51.100.23',
                'client_user_agent' => self::UA,
                'fbc' => 'fb.1.' . ((self::NOW - 3600) * 1000) . '.IwAR2xYz',
            ],
            'custom_data' => ['value' => 49.5, 'currency' => 'USD'],
        ]]], $this->lastBody());
        self::assertSame(['event' => 'Purchase', 'id' => 'ORD-1001', 'action_source' => 'website', 'amount' => 49.5, 'currency' => 'USD',
            'user' => ['em', 'ph', 'external_id', 'client_ip_address', 'client_user_agent', 'fbc']], $result->summary, 'no identifier\'s value is logged');
    }

    public function testAWebsiteEventWithoutTheVisitorsBrowserIsNotSent(): void
    {
        $meta = $this->type(MetaCapiDestination::class);
        [$settings] = $meta->validate(['pixel_id' => '123456'], null);
        $result = $meta->send($settings, ['access_token' => self::TOKEN], self::facts(ua: null), false, self::NOW);
        self::assertFalse($result->delivered);
        self::assertFalse($result->retry);
        self::assertStringContainsString('action_source to system_generated', $result->reason);
        self::assertSame([], $this->sent);

        // A server-reported conversion goes as system_generated, with no page and no browser.
        [$settings] = $meta->validate(['pixel_id' => '123456', 'action_source' => 'system_generated'], null);
        $result = $meta->send($settings, ['access_token' => self::TOKEN], self::facts(ua: null, page: null), false, self::NOW);
        self::assertTrue($result->delivered, $result->reason);
        $event = $this->lastBody()['data'][0];
        self::assertSame('system_generated', $event['action_source']);
        self::assertArrayNotHasKey('event_source_url', $event);
        self::assertArrayNotHasKey('client_user_agent', $event['user_data']);
    }

    public function testABodyTheCheckerRefusesIsNotSent(): void
    {
        $meta = $this->type(MetaCapiDestination::class);
        [$settings] = $meta->validate(['pixel_id' => '123456', 'action_source' => 'system_generated'], null);
        // No identifier at all: Meta needs one user_data field.
        $result = $meta->send($settings, ['access_token' => self::TOKEN], self::facts(click: [], ip: null, ua: null, customer: null), false, self::NOW);
        self::assertFalse($result->delivered);
        self::assertSame('not sent: data.0.user_data: user_data is empty. Meta needs at least one customer field.', $result->reason);
        self::assertSame([], $this->sent);
    }

    public function testOldConversionsAreFailedUnsent(): void
    {
        $meta = $this->type(MetaCapiDestination::class);
        [$web] = $meta->validate(['pixel_id' => '123456'], null);
        $old = $meta->send($web, ['access_token' => self::TOKEN], self::facts(convTime: self::NOW - 8 * 86400), false, self::NOW);
        self::assertSame('not sent: the conversion is more than 7 days old, older than Meta takes', $old->reason);
        [$offline] = $meta->validate(['pixel_id' => '123456', 'action_source' => 'physical_store'], null);
        self::assertTrue($meta->send($offline, ['access_token' => self::TOKEN], self::facts(convTime: self::NOW - 8 * 86400), false, self::NOW)->delivered);
        // Only physical_store events may be 62 days old; Meta takes every other source's for 7.
        [$system] = $meta->validate(['pixel_id' => '123456', 'action_source' => 'system_generated'], null);
        self::assertSame('not sent: the conversion is more than 7 days old, older than Meta takes', $meta->send($system, ['access_token' => self::TOKEN], self::facts(convTime: self::NOW - 8 * 86400), false, self::NOW)->reason);

        $linkedin = $this->type(LinkedInCapiDestination::class);
        [$rule] = $linkedin->validate(['conversion_rule_id' => '77'], null);
        self::assertSame('not sent: the conversion is more than 90 days old, older than LinkedIn takes', $linkedin->send($rule, ['access_token' => self::TOKEN], self::facts(convTime: self::NOW - 91 * 86400), false, self::NOW)->reason);
        self::assertCount(1, $this->sent);
    }

    public function testAnswersAreReadAndTheTokenNeverLogged(): void
    {
        $settings = ['pixel_id' => '123456', 'event_name' => 'Purchase', 'action_source' => 'website'];
        $send = fn (array $answer) => $this->type(MetaCapiDestination::class, $answer)->send($settings, ['access_token' => self::TOKEN], self::facts(), false, self::NOW);

        $key = $send(['status' => 401, 'body' => '{"error":{"message":"Invalid OAuth access token ' . self::TOKEN . '","code":190}}']);
        self::assertFalse($key->retry);
        self::assertStringContainsString('the Meta access token was refused (401', $key->reason);
        self::assertStringNotContainsString(self::TOKEN, $key->reason);

        $bad = $send(['status' => 400, 'body' => '{"error":{"message":"Invalid parameter"}}']);
        self::assertSame('Meta refused the event: Invalid parameter', $bad->reason);
        self::assertFalse($bad->retry);

        foreach ([500, 503, 429, 408] as $status) {
            self::assertTrue($send(['status' => $status, 'body' => ''])->retry, (string) $status);
        }
        $none = $send(['status' => 0, 'error' => 'timed out at https://graph.facebook.com/x?access_token=' . self::TOKEN]);
        self::assertTrue($none->retry);
        self::assertStringNotContainsString(self::TOKEN, $none->reason);

        $dropped = $send(['status' => 200, 'body' => '{"events_received":0}']);
        self::assertFalse($dropped->delivered);
        self::assertSame('Meta refused the event: Meta received no event (events_received 0)', $dropped->reason);
        self::assertFalse($dropped->retry);

        // A 2xx that does not say the event was received is not counted as sent, and is tried again.
        foreach (['', '{}', '<html>ok</html>', '{"fbtrace_id":"A1"}'] as $body) {
            $unread = $send(['status' => 200, 'body' => $body]);
            self::assertFalse($unread->delivered, $body);
            self::assertTrue($unread->retry, $body);
            self::assertSame('Meta refused the event: the answer did not say the event was received (no events_received)', $unread->reason, $body);
        }
        self::assertTrue($send(['status' => 200, 'body' => '{"events_received":1,"fbtrace_id":"A1"}'])->delivered);
    }

    public function testATestFireIsSentOnlyWithATestEventCode(): void
    {
        $meta = $this->type(MetaCapiDestination::class);
        $sample = ConversionFacts::sample(self::NOW, 'EUR');
        [$plain] = $meta->validate(['pixel_id' => '123456'], null);
        $checked = $meta->send($plain, ['access_token' => self::TOKEN], $sample, true, self::NOW);
        self::assertTrue($checked->delivered, $checked->reason);
        self::assertStringStartsWith('checked, not sent: Meta would count a test event as a real conversion', $checked->reason);
        self::assertFalse($checked->summary['sent']);
        self::assertSame([], $this->sent);

        [$coded] = $meta->validate(['pixel_id' => '123456', 'test_event_code' => 'TEST4321'], null);
        self::assertTrue($meta->send($coded, ['access_token' => self::TOKEN], $sample, true, self::NOW)->delivered);
        $body = $this->lastBody();
        self::assertSame('TEST4321', $body['test_event_code']);
        self::assertSame(self::NOW, $body['data'][0]['event_time']);
        self::assertSame(ConversionsApiDestination::TEST_USER_AGENT, $body['data'][0]['user_data']['client_user_agent']);
        self::assertSame(49, $body['data'][0]['custom_data']['value']);
        self::assertSame('EUR', $body['data'][0]['custom_data']['currency']);

        // LinkedIn has no test mode: built and checked, never sent.
        $linkedin = $this->type(LinkedInCapiDestination::class);
        [$rule] = $linkedin->validate(['conversion_rule_id' => '77'], null);
        $result = $linkedin->send($rule, ['access_token' => self::TOKEN], $sample, true, self::NOW);
        self::assertTrue($result->delivered, $result->reason);
        self::assertSame('checked, not sent: LinkedIn would count a test event as a real conversion (it has no test mode)', $result->reason);
        self::assertCount(1, $this->sent);
    }

    public function testTikTokGetsOneEventAndAnAnswerWithACodeIsARefusal(): void
    {
        $tiktok = $this->type(TikTokEventsDestination::class, ['body' => '{"code":0,"message":"OK"}']);
        [$settings] = $tiktok->validate(['event_source_id' => 'CPIXEL123'], null);
        $email = PiiHash::emailPlain('jane@example.com');
        $phone = $tiktok->hashPhone('+1 212 555 0187');
        self::assertSame(hash('sha256', '+12125550187'), $phone, 'TikTok hashes E.164 with the +');
        self::assertTrue($tiktok->send($settings, ['access_token' => self::TOKEN], self::facts(emails: [$email], phones: [$phone]), false, self::NOW)->delivered);
        self::assertSame('https://business-api.tiktok.com/open_api/v1.3/event/track/', end($this->sent)[CURLOPT_URL]);
        self::assertContains('Access-Token: ' . self::TOKEN, $this->lastHeaders());
        self::assertSame([
            'event_source' => 'web',
            'event_source_id' => 'CPIXEL123',
            'data' => [[
                'event' => 'Purchase',
                'event_time' => self::NOW - 600,
                'event_id' => 'ORD-1001',
                'user' => ['email' => $email, 'phone' => $phone, 'external_id' => hash('sha256', 'p202c.812'), 'ttclid' => 'E.C.P.tt9', 'ip' => '198.51.100.23', 'user_agent' => self::UA],
                'properties' => ['value' => 49.5, 'currency' => 'USD'],
                'page' => ['url' => 'https://shop.example.com/checkout/done'],
            ]],
        ], $this->lastBody());

        $refused = $this->type(TikTokEventsDestination::class, ['body' => '{"code":40001,"message":"Invalid access token"}'])
            ->send($settings, ['access_token' => self::TOKEN], self::facts(), false, self::NOW);
        self::assertFalse($refused->delivered);
        self::assertFalse($refused->retry);
        self::assertSame('TikTok refused the event: code 40001: Invalid access token', $refused->reason);

        // TikTok's rate limit and internal errors come as 200 with a code, and are tried again.
        foreach (['{"code":40100,"message":"Too many requests"}' => true, '{"code":50000,"message":"System error"}' => true, '{"code":"51002"}' => true, '{"code":40002}' => false] as $body => $retry) {
            $later = $this->type(TikTokEventsDestination::class, ['body' => $body])->send($settings, ['access_token' => self::TOKEN], self::facts(), false, self::NOW);
            self::assertFalse($later->delivered, $body);
            self::assertSame($retry, $later->retry, $body);
        }
        // A 200 with no code is not counted as sent.
        foreach (['', '{}', '<html>ok</html>', '{"message":"OK"}'] as $body) {
            $unread = $this->type(TikTokEventsDestination::class, ['body' => $body])->send($settings, ['access_token' => self::TOKEN], self::facts(), false, self::NOW);
            self::assertFalse($unread->delivered, $body);
            self::assertTrue($unread->retry, $body);
            self::assertSame('TikTok refused the event: the answer did not say the event was taken (no code)', $unread->reason, $body);
        }
    }

    public function testLinkedInGetsOneEventWithItsVersionHeaders(): void
    {
        $linkedin = $this->type(LinkedInCapiDestination::class, ['status' => 201, 'body' => '']);
        [$settings] = $linkedin->validate(['conversion_rule_id' => '9876543'], null);
        $email = PiiHash::emailPlain('jane@example.com');
        $result = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(currency: 'JPY', value: '1200.4', emails: [$email], phones: [$linkedin->hashPhone('+81 3 1234 5678')]), false, self::NOW);
        self::assertTrue($result->delivered, $result->reason);
        self::assertSame(201, $result->status);
        self::assertSame('https://api.linkedin.com/rest/conversionEvents', end($this->sent)[CURLOPT_URL]);
        foreach (['Authorization: Bearer ' . self::TOKEN, 'LinkedIn-Version: 202611', 'X-Restli-Protocol-Version: 2.0.0'] as $header) {
            self::assertContains($header, $this->lastHeaders());
        }
        self::assertSame([
            'conversion' => 'urn:lla:llaPartnerConversion:9876543',
            'conversionHappenedAt' => (self::NOW - 600) * 1000,
            'conversionValue' => ['currencyCode' => 'JPY', 'amount' => '1200'],
            'user' => ['userIds' => [
                ['idType' => 'SHA256_EMAIL', 'idValue' => $email],
                ['idType' => 'SHA256_PHONE', 'idValue' => hash('sha256', '81312345678')],
                ['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => '198.51.100.23'],
            ]],
            'eventId' => 'ORD-1001',
        ], $this->lastBody());
        self::assertSame(['conversion' => 'urn:lla:llaPartnerConversion:9876543', 'id' => 'ORD-1001', 'amount' => '1200', 'currency' => 'JPY',
            'user' => ['SHA256_EMAIL', 'SHA256_PHONE', 'PLAINTEXT_IP_ADDRESS']], $result->summary);

        // Without an identifier LinkedIn matches on it cannot take it, and nothing goes.
        $none = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(ip: null), false, self::NOW);
        self::assertSame('not sent: LinkedIn needs a hashed email or the visitor\'s IP address, and this conversion has neither; send user data, or record the customer\'s email with the conversion', $none->reason);
        // A hashed phone goes beside one of them, never alone (LinkedIn refuses that event).
        $phoneOnly = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(ip: null, phones: [$linkedin->hashPhone('+81 3 1234 5678')]), false, self::NOW);
        self::assertFalse($phoneOnly->delivered);
        self::assertStringStartsWith('not sent: LinkedIn needs a hashed email or the visitor\'s IP address, and this conversion has only a phone number', $phoneOnly->reason);
        $phoneAndIp = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(phones: [$linkedin->hashPhone('+81 3 1234 5678')]), false, self::NOW);
        self::assertTrue($phoneAndIp->delivered, $phoneAndIp->reason);
        self::assertCount(2, $this->sent);

        // An address sent network only names no visitor: it goes beside an email, never in place of one.
        $networkOnly = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(ip: '198.51.100.0', network: true), false, self::NOW);
        self::assertFalse($networkOnly->delivered);
        self::assertSame('not sent: LinkedIn needs a hashed email or the visitor\'s IP address, and this conversion has only the visitor\'s network (the destination sends the IP address network only), which names no visitor; set ip_address to full, or record the customer\'s email with the conversion', $networkOnly->reason);
        $networkAndPhone = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(ip: '198.51.100.0', network: true, phones: [$linkedin->hashPhone('+81 3 1234 5678')]), false, self::NOW);
        self::assertFalse($networkAndPhone->delivered);
        self::assertStringContainsString('only the visitor\'s network and a phone number (the destination sends the IP address network only)', $networkAndPhone->reason);
        self::assertCount(2, $this->sent, 'neither went');
        $networkAndEmail = $linkedin->send($settings, ['access_token' => self::TOKEN], self::facts(ip: '198.51.100.0', network: true, emails: [$email]), false, self::NOW);
        self::assertTrue($networkAndEmail->delivered, $networkAndEmail->reason);
        self::assertSame([
            ['idType' => 'SHA256_EMAIL', 'idValue' => $email],
            ['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => '198.51.100.0'],
        ], $this->lastBody()['user']['userIds']);
        // The test fire's made-up customer stands in when the network is all there is, so the check still passes.
        $fire = $linkedin->body($settings, self::facts(ip: '198.51.100.0', network: true), true, self::NOW);
        self::assertSame(['PLAINTEXT_IP_ADDRESS', 'SHA256_EMAIL'], array_column($fire['user']['userIds'], 'idType'));
    }

    /**
     * Meta and TikTok take any user field as a customer; an address sent
     * network only names no visitor, so with nothing else but the browser
     * the sale fails unsent, and beside a real identifier it still goes.
     */
    public function testANetworkOnlyAddressNeverStandsInForTheCustomerFieldMetaAndTikTokRequire(): void
    {
        $meta = $this->type(MetaCapiDestination::class);
        [$metaSettings] = $meta->validate(['pixel_id' => '123456789012345', 'action_source' => 'system_generated'], null);
        $tiktok = $this->type(TikTokEventsDestination::class, ['body' => '{"code":0,"message":"OK"}']);
        [$tiktokSettings] = $tiktok->validate(['event_source_id' => 'CPIXEL123'], null);
        $bare = static fn (bool $network, array $click = []): ConversionFacts => self::facts(click: $click, ip: $network ? '198.51.100.0' : '198.51.100.23', customer: null, network: $network);

        $whole = $meta->send($metaSettings, ['access_token' => self::TOKEN], $bare(false), false, self::NOW);
        self::assertTrue($whole->delivered, 'the positive control: the whole address and the browser: ' . $whole->reason);
        $cut = $meta->send($metaSettings, ['access_token' => self::TOKEN], $bare(true), false, self::NOW);
        self::assertFalse($cut->delivered);
        self::assertSame('not sent: Meta needs at least one customer field, and this conversion has only the visitor\'s network (the destination sends the IP address network only), which names no visitor; set ip_address to full, or record the customer\'s email with the conversion', $cut->reason);
        $withClick = $meta->send($metaSettings, ['access_token' => self::TOKEN], $bare(true, ['fbclid' => 'IwAR2xYz']), false, self::NOW);
        self::assertTrue($withClick->delivered, $withClick->reason);
        self::assertSame('198.51.100.0', $this->lastBody()['data'][0]['user_data']['client_ip_address'], 'the network goes beside the click id');

        $whole = $tiktok->send($tiktokSettings, ['access_token' => self::TOKEN], $bare(false), false, self::NOW);
        self::assertTrue($whole->delivered, 'the positive control: ' . $whole->reason);
        $cut = $tiktok->send($tiktokSettings, ['access_token' => self::TOKEN], $bare(true), false, self::NOW);
        self::assertFalse($cut->delivered);
        self::assertStringStartsWith('not sent: TikTok needs an email, phone, ttclid, or the visitor\'s IP address and browser, and this conversion has only the visitor\'s network', $cut->reason);
        $withClick = $tiktok->send($tiktokSettings, ['access_token' => self::TOKEN], $bare(true, ['ttclid' => 'E.C.P.tt9']), false, self::NOW);
        self::assertTrue($withClick->delivered, $withClick->reason);
        self::assertSame('198.51.100.0', $this->lastBody()['data'][0]['user']['ip']);
        self::assertCount(4, $this->sent, 'the two refused went nowhere');
    }

    public function testAnAmountBelowZeroOrAnUnknownCurrencyIsNotSent(): void
    {
        $tiktok = $this->type(TikTokEventsDestination::class);
        [$settings] = $tiktok->validate(['event_source_id' => 'C1'], null);
        self::assertStringStartsWith('not sent: the amount "-5.00"', $tiktok->send($settings, ['access_token' => self::TOKEN], self::facts(value: '-5.00'), false, self::NOW)->reason);
        self::assertStringStartsWith('not sent: the account\'s currency "XYZ"', $tiktok->send($settings, ['access_token' => self::TOKEN], self::facts(currency: 'XYZ'), false, self::NOW)->reason);
        self::assertSame([], $this->sent);
    }
}
