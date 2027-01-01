<?php

declare(strict_types=1);

namespace Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Prosper202\Install\HeldFeatures;
use Prosper202\Privacy\OutboundFlows;
use Tests\Support\SourceScan;

/**
 * Account › What Prosper202 sends lists every request the code makes
 * (GR7M), and each sender of a visitor's data asks for their refusal at the
 * send (RF6P).
 *
 * Not seen: a request made through a sender handed in under another name,
 * and whether a flow's words are still true.
 */
final class OutboundFlowsAreDisclosedTest extends TestCase
{
    /** A held feature's flow is checked as it will be shown once it opens. */
    protected function setUp(): void
    {
        putenv('P202_OPEN_FEATURES=' . HeldFeatures::SHARED_BENCHMARKS);
    }

    protected function tearDown(): void
    {
        putenv('P202_OPEN_FEATURES');
    }

    /** Functions that open a connection or send mail. */
    private const PRIMITIVES = [
        'curl_init', 'curl_multi_init', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_context_create',
        'mail', 'get_headers', 'dns_get_record', 'gethostbyname', 'gethostbynamel', 'socket_connect', 'ftp_connect', 'ssh2_connect',
    ];

    /** Functions that open a connection when their argument is an address. */
    private const URL_READERS = ['file_get_contents', 'fopen', 'copy', 'readfile', 'file', 'simplexml_load_file'];

    /** The shared senders: a file that calls one makes a request of its own. */
    private const SENDER_CLASSES = [
        'WebhookSender', 'PostbackSender', 'SlackWebhook', 'TelegramBot', 'GuardedCurlTransport', 'AdvertiserApi', 'GoogleAdsApi',
        'MessagingClient', 'ChatPassClient', 'PairingClient', 'BenchmarksClient', 'IpqsClient', 'FraudDetectionIPQS',
        'EgressProxyCheck', 'SoapClient',
    ];
    private const SENDER_FUNCTIONS = ['getdata', 'geturl', 'getwallpaper'];

    /** Not another server's: a loopback request, or the transport a listed sender calls. */
    private const NOT_A_FLOW = [
        '202-cronjobs/process_dataengine_job.php' => 'asks this install\'s own page',
        '202-config/Setup/TrackingCheck/InstallRequests.php' => 'the tracking check asking this install\'s own endpoints, at its own tracking domain',
        'build/whmcs/modules/servers/prosper202/lib/Client.php'
            => 'no install\'s: a hosting company\'s WHMCS ordering from the partner API',
        'cli/ApiClient.php' => 'the command line asking the user\'s own install',
        '202-config/Http/VendorFetch.php' => 'the transport of getData() and getUrl(), whose callers are listed',
        '202-config/functions-tracking202api.php' => 'getUrl() itself',
        '202-config/Attribution/WebhookSender.php' => 'the transport of the listed webhook and platform senders',
        '202-config/Notifications/PostbackSender.php' => 'the transport of the listed postback senders',
    ];

    /** file => the flows its requests belong to */
    private const SENDERS = [
        '202-account/administration.php' => ['egress_proxy'],
        '202-account/ajax/chat-pass.php' => ['support_chat'],
        '202-account/ajax/check-for-update.php' => ['updates'],
        '202-account/ajax/wallpaper.php' => ['sign_in_picture', 'sign_in_ad'],
        '202-account/api-integrations.php' => ['maxx'],
        '202-account/auto-upgrade-premium.php' => ['updates', 'one_click_upgrade'],
        '202-account/auto-upgrade.php' => ['updates', 'one_click_upgrade'],
        '202-account/benchmarks.php' => ['benchmarks'],
        '202-appstore/index.php' => ['feeds'],
        '202-config/AdPlatforms/OpenAiAds/AdvertiserApi.php' => ['openai_ads'],
        '202-config/Alerts/AlertNotifier.php' => ['alert_email', 'slack', 'telegram'],
        '202-config/Alerts/AlertRun.php' => ['slack'],
        '202-config/Attribution/ExportDeliveries.php' => ['webhooks'],
        '202-config/Attribution/ExportRunner.php' => ['webhooks'],
        '202-config/Attribution/WebhookGuard.php' => ['name_lookups'],
        '202-config/Backup/S3Client.php' => ['backups'],
        '202-config/Benchmarks/BenchmarkDeletes.php' => ['benchmarks'],
        '202-config/Benchmarks/BenchmarkReader.php' => ['benchmarks'],
        '202-config/Benchmarks/BenchmarksClient.php' => ['benchmarks'],
        '202-config/Benchmarks/ContributionSender.php' => ['benchmarks'],
        '202-config/Click/AssistantRangeRefresh.php' => ['assistant_ranges'],
        '202-config/Conversion/TrafficSourcePixels.php' => ['traffic_source_postbacks'],
        '202-config/Cron/AutoCronService.php' => ['autocron'],
        '202-config/Destinations/ConversionsApiDestination.php' => ['ad_platforms'],
        '202-config/Destinations/Ga4Destination.php' => ['ad_platforms'],
        '202-config/Destinations/GoogleAdsAccounts.php' => ['google_ads'],
        '202-config/Destinations/GoogleAdsApi.php' => ['google_ads', 'ad_platforms'],
        '202-config/Destinations/GoogleAdsDestination.php' => ['ad_platforms'],
        '202-config/Destinations/GoogleAdsOAuth.php' => ['google_ads', 'ad_platforms'],
        '202-config/Extension/ExtensionCaller.php' => ['extensions'],
        '202-config/Fraud/IpqsClient.php' => ['ipqs'],
        '202-config/FraudDetectionIPQS.class.php' => ['ipqs'],
        '202-config/GeoIp/GuardedCurlTransport.php' => ['geoip'],
        '202-config/GeoIp/MaxMindDownload.php' => ['geoip'],
        '202-config/Home/HomeOffers.php' => ['offers'],
        '202-config/HostSurvey/HostSurveyClient.php' => ['host_survey'],
        '202-config/Http/DnsLookup.php' => ['name_lookups'],
        '202-config/Integrations/Providers/IPQualityScore.php' => ['ipqs'],
        '202-config/Integrations/Providers/Slack.php' => ['slack'],
        '202-config/Integrations/Providers/Telegram.php' => ['telegram'],
        '202-config/License/ClickServerKeyValidator.php' => ['licence'],
        '202-config/License/Entitlement/CurlLicencePortal.php' => ['signed_licence'],
        '202-config/Links/LinkProbe.php' => ['link_check'],
        '202-config/Links/LinkWatch.php' => ['slack'],
        '202-config/Lpo/PairingClient.php' => ['maxx'],
        '202-config/Ltv/DeliverySender.php' => ['webhooks', 'maxx', 'extensions'],
        '202-config/Ltv/Payback/Learning/PaybackBenchmarkRead.php' => ['benchmarks'],
        '202-config/Messaging/ChatPassClient.class.php' => ['support_chat'],
        '202-config/Messaging/MessagingClient.class.php' => ['usage'],
        '202-config/Messaging/MessagingService.class.php' => ['usage'],
        '202-config/Notifications/NotificationOutbox.php' => ['traffic_source_postbacks'],
        '202-config/Notifications/SlackNoticeQueue.php' => ['slack'],
        '202-config/Notifications/SlackWebhook.php' => ['slack'],
        '202-config/Notifications/TelegramBot.php' => ['telegram'],
        '202-config/Notifications/TelegramNoticeQueue.php' => ['telegram'],
        '202-config/Referral/RemoteJson.php' => ['referral'],
        '202-config/Rotator/FraudScore.php' => ['ipqs'],
        '202-config/Setup/LandingPageCheck.php' => ['landing_page_check'],
        '202-config/Setup/PreflightProbe.php' => ['address_check'],
        '202-config/Skills/SkillUpdates.php' => ['skill_updates'],
        '202-config/Slack.class.php' => ['slack'],
        '202-config/Update/ReleaseSignature.php' => ['one_click_upgrade'],
        '202-config/User/ExchangeRates.php' => ['exchange_rates'],
        '202-config/functions-alerts-ui.php' => ['slack'],
        '202-config/functions-telegram-ui.php' => ['telegram'],
        '202-config/functions-tracking202.php' => [
            'licence', 'survey_status', 'vip_perks', 'redirector_suggestions', 'updates', 'offer_import', 'exchange_rates',
        ],
        '202-config/functions.php' => ['updates', 'sign_in_picture'],
        '202-config/requirements.php' => ['feeds'],
        '202-config/upgrade.php' => ['feeds'],
        '202-cronjobs/bridge_config.php' => ['maxx'],
        '202-cronjobs/index.php' => ['maxx'],
        '202-cronjobs/lpo_dimensions.php' => ['maxx'],
        '202-lost-pass.php' => ['password_reset'],
        '202-resources/index.php' => ['feeds'],
        '202-tv/index.php' => ['feeds'],
        'api/v3/Apps/Android/Integrity/GooglePlayIntegrityClient.php' => ['play_integrity'],
        'api/v3/Controllers/DestinationsController.php' => ['google_ads'],
        'api/v3/Support/AiWatchers.php' => ['ai_connector'],
        'api/v3/Support/RemoteApiClient.php' => ['sync'],
        'tracking202/Apps/StoreListing.php' => ['app_store'],
    ];

    /** Files whose markup or script makes the browser load from another host => the flows. */
    private const BROWSER_LOADS = [
        '202-account/index.php' => ['way_back'],
        '202-config/Slack.class.php' => ['slack'],
        '202-config/assets.php' => ['charts'],
        '202-config/functions.php' => ['sign_in_picture'],
        '202-config/get_apikey.php' => ['way_back'],
        'api-key-required.php' => ['way_back'],
        '202-js/p202-fb-pixel-assistant.js' => ['landing_page_pixels'],
        'tracking202/static/landing.php' => ['landing_page_pixels'],
    ];

    /**
     * A flow with a visitor in it => where the refusal is asked: file,
     * method, the call that asks, and the send it comes before ('' where the
     * method only asks and throws). An empty list says in the flow's own
     * words why a refusal does not stop it.
     *
     * @var array<string, list<array{string, string, string, string}>>
     */
    private const REFUSAL_ASKED = [
        'maxx' => [
            ['202-config/Ltv/WebhookDispatcher.php', 'sendDelivery', 'hasRefusalForDispatch', 'transport'],
            ['202-config/Ltv/WebhookDispatcher.php', 'sendEngagement', 'hasRefusalForDispatch', 'transport'],
        ],
        'ad_platforms' => [
            ['202-config/Destinations/DestinationQueue.php', 'assertReadyForDispatch', 'hasRefusalForDispatch', ''],
            ['202-config/Destinations/DestinationQueue.php', 'assertCorrectionReady', 'hasRefusalForDispatch', ''],
        ],
        'traffic_source_postbacks' => [
            ['202-config/Notifications/NotificationOutbox.php', 'sendDue', 'fromParts', 'fetch'],
            ['202-config/Conversion/TrafficSourcePixels.php', 'fire', 'allows', 'fetch'],
        ],
        'landing_page_pixels' => [
            ['202-config/Click/FacebookPixelAssistantScript.php', 'forClick', 'clickRefused', ''],
            ['202-config/Click/OpenAiPixelScript.php', 'forClick', 'clickRefused', ''],
        ],
        'webhooks' => [],
        'extensions' => [],
        'backups' => [],
        'ipqs' => [],
        'play_integrity' => [],
    ];

    public function testEveryRequestBelongsToAFlow(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (self::sends($source)) {
                $found[] = $file;
            }
        }
        sort($found);
        self::assertGreaterThan(40, count($found), 'the scan saw the senders');

        $listed = array_merge(array_keys(self::SENDERS), array_keys(self::NOT_A_FLOW));
        sort($listed);
        self::assertSame([], array_values(array_diff($found, $listed)), 'These files send something to another server. Describe it in'
            . ' Prosper202\\Privacy\\OutboundFlows, which Account › What Prosper202 sends shows, and list the file here.');
        self::assertSame([], array_values(array_diff($listed, $found)), 'These files send nothing any more: take them off the list.');
    }

    public function testEveryAddressAPageLoadsBelongsToAFlow(): void
    {
        $found = [];
        foreach (self::served() as $file => $source) {
            if (self::loads($source)) {
                $found[] = $file;
            }
        }
        sort($found);
        $listed = array_keys(self::BROWSER_LOADS);
        sort($listed);
        self::assertSame($listed, $found);
    }

    public function testEveryFlowHasASenderAndEverySenderAFlow(): void
    {
        $flows = array_keys(OutboundFlows::all());
        $used = array_unique(array_merge(...array_values(self::SENDERS), ...array_values(self::BROWSER_LOADS)));
        self::assertSame([], array_values(array_diff($used, $flows)), 'no such flow');
        self::assertSame([], array_values(array_diff($flows, $used)), 'flows nothing sends');
    }

    public function testEveryFlowSaysWhatItSendsAndWhereItsSwitchIs(): void
    {
        foreach (OutboundFlows::all() as $key => $flow) {
            self::assertArrayHasKey($flow['group'], OutboundFlows::GROUPS, $key);
            foreach (['title', 'to', 'sends', 'when'] as $field) {
                self::assertNotSame('', trim($flow[$field]), "$key: $field");
            }
            if (in_array($flow['group'], [OutboundFlows::WHEN_ON, OutboundFlows::UNTIL_OFF], true)) {
                self::assertArrayHasKey('switch', $flow, "$key is switched, so it says where");
            }
            if (!isset($flow['switch'])) {
                continue;
            }
            [$page, $anchor] = explode('#', $flow['switch'][1] . '#');
            $source = @file_get_contents(SourceScan::repoRoot() . '/' . $page);
            self::assertIsString($source, "$key: $page is a page of this install");
            if ($anchor !== '') {
                // The alerts card and the backups panel are drawn by their own functions files.
                $source .= (string) file_get_contents(SourceScan::repoRoot() . '/202-config/functions-alerts-ui.php')
                    . (string) file_get_contents(SourceScan::repoRoot() . '/202-config/functions-backups-ui.php');
                self::assertStringContainsString('id="' . $anchor . '"', $source, "$key: $page has no #$anchor");
            }
        }
        $shown = array_sum(array_map(static fn (string $group): int => count(OutboundFlows::of($group)), array_keys(OutboundFlows::GROUPS)));
        self::assertCount($shown, OutboundFlows::all(), 'the page shows every flow once');
    }

    public function testAVisitorsRefusalIsAskedForAtEachSend(): void
    {
        $visitors = array_keys(array_filter(OutboundFlows::all(), static fn (array $flow): bool => isset($flow['visitor'])));
        self::assertEqualsCanonicalizing($visitors, array_keys(self::REFUSAL_ASKED), 'every flow that carries a visitor is answered for here');

        foreach (self::REFUSAL_ASKED as $key => $places) {
            foreach ($places as [$file, $method, $asks, $send]) {
                $calls = self::callsIn((string) file_get_contents(SourceScan::repoRoot() . '/' . $file), $method);
                $asked = array_search(strtolower($asks), $calls, true);
                self::assertIsInt($asked, "$key: $file $method() no longer asks $asks()");
                if ($send === '') {
                    continue;
                }
                $sent = array_keys($calls, strtolower($send), true);
                self::assertNotSame([], $sent, "$key: $file $method() no longer sends with $send()");
                self::assertGreaterThan($asked, max($sent), "$key: $file $method() sends before it asks");
            }
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function shapes(): iterable
    {
        yield 'curl' => [true, '<?php $c = curl_init($u);'];
        yield 'curl, from the root' => [true, '<?php $c = \curl_init();'];
        yield 'curl, in capitals' => [true, '<?php $c = CURL_INIT();'];
        yield 'curl as a callable' => [true, '<?php $c = curl_init(...);'];
        yield 'mail' => [true, '<?php mail($a, $b, $c);'];
        yield 'an address read' => [true, "<?php \$x = file_get_contents('https://example.com/a');"];
        yield 'an address read, in double quotes' => [true, '<?php $x = fopen("http://example.com/$a", "r");'];
        yield 'a shared sender built' => [true, '<?php $s = new \Prosper202\Attribution\WebhookSender();'];
        yield 'a shared sender built by its short name' => [true, '<?php $s = new WebhookSender;'];
        yield 'getData' => [true, '<?php $x = @getData($url);'];
        yield 'VendorFetch' => [true, '<?php $x = \Prosper202\Http\VendorFetch::fetch($url);'];
        yield 'a file read' => [false, "<?php \$x = file_get_contents(__DIR__ . '/a.txt');"];
        yield 'a method of the name' => [false, '<?php $x = $this->mail($a); $y = Foo::getData();'];
        yield 'a function of the name' => [false, '<?php function getData($u) {}'];
        yield 'a comment' => [false, "<?php // curl_init() and new WebhookSender()\n"];
        yield 'a type' => [false, '<?php function f(WebhookSender $s) {}'];
    }

    /** @dataProvider shapes */
    public function testTheScanSeesEachShape(bool $sends, string $source): void
    {
        self::assertSame($sends, self::sends($source));
    }

    private static function sends(string $source): bool
    {
        $tokens = self::code($source);
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)) {
                continue;
            }
            $before = is_array($tokens[$i - 1] ?? null) ? $tokens[$i - 1][0] : null;
            $name = substr((string) strrchr('\\' . $token[1], '\\'), 1);
            if ($before === T_NEW) {
                if (in_array($name, self::SENDER_CLASSES, true)) {
                    return true;
                }
                continue;
            }
            if (
                $name === 'VendorFetch' && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_DOUBLE_COLON
                && strtolower($tokens[$i + 2][1] ?? '') === 'fetch'
            ) {
                return true;
            }
            if (
                ($tokens[$i + 1] ?? null) !== '('
                || in_array($before, [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
            ) {
                continue;
            }
            $name = strtolower($name);
            if (in_array($name, self::PRIMITIVES, true) || in_array($name, self::SENDER_FUNCTIONS, true)) {
                return true;
            }
            if (in_array($name, self::URL_READERS, true)) {
                $argument = $tokens[$i + 2] ?? null;
                $text = $argument === '"' ? ($tokens[$i + 3] ?? null) : $argument;
                if (is_array($text) && preg_match('~^["\']?(?:https?|ftp)://~i', $text[1]) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** An image, frame, script, stylesheet or background from another host, in markup or as a manifest or script address. */
    private static function loads(string $source): bool
    {
        $source = (string) preg_replace('~<!--.*?-->~s', '', $source);

        return preg_match('~<(?:img|iframe|script|video|audio|source|embed)\b[^>]*?\ssrc\s*=\s*\\\\?["\']?(?:(?:https?:)?//|<\?php echo \$e\(TRACKING202_)~i', $source) === 1
            || preg_match('~\bTRACKING202_ADS_URL\s*\.~', $source) === 1
            || preg_match('~["\'](?:https?:)?//[a-z0-9.-]+/[^"\'\s]*\.(?:js|css|jpe?g|png|gif)["\']~i', $source) === 1;
    }

    /** @return iterable<string, string> */
    private static function served(): iterable
    {
        yield from SourceScan::phpFiles();
        foreach (glob(SourceScan::repoRoot() . '/202-js/*.js') ?: [] as $path) {
            yield '202-js/' . basename($path) => (string) file_get_contents($path);
        }
    }

    /**
     * The names $method calls, in order, lower case.
     *
     * @return list<string>
     */
    private static function callsIn(string $source, string $method): array
    {
        $tokens = self::code($source);
        $calls = [];
        $depth = null;
        foreach ($tokens as $i => $token) {
            if ($depth === null) {
                if (
                    is_array($token) && $token[0] === T_STRING && $token[1] === $method && is_array($tokens[$i - 1] ?? null)
                    && $tokens[$i - 1][0] === T_FUNCTION
                ) {
                    $depth = 0;
                }
                continue;
            }
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($token === '}' && --$depth === 0) {
                break;
            } elseif (
                is_array($token) && in_array($token[0], [T_STRING, T_VARIABLE], true) && $depth > 0
                && in_array($tokens[$i + 1] ?? null, ['(', ')'], true)
            ) {
                $calls[] = strtolower(ltrim($token[1], '$'));
            }
        }

        return $calls;
    }

    /** @return list<array{int, string, int}|string> */
    private static function code(string $source): array
    {
        return array_values(array_filter(
            token_get_all($source),
            static fn (array|string $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    }
}
