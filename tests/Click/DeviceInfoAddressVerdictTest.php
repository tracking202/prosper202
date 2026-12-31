<?php

declare(strict_types=1);

namespace Tests\Click;

use Prosper202\Repository\LookupRepositoryFactory;
use mysqli;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\AssistantClaim;
use Prosper202\Click\AssistantRangeList;
use Prosper202\Click\ClickBotDetector;
use Prosper202\Repository\DeviceType;
use Prosper202\Repository\InMemory\InMemoryDeviceRepository;
use Tests\Support\DeviceRepositoryStandIn;

/**
 * botCheck() judges the request's address, and get_device_info() caches the
 * user agent's parse per agent. The verdict used to be folded into that
 * entry, so one click from a listed range (Google, Facebook, Apple) marked
 * every later visitor with the same agent as a bot, click_bot and
 * click_filtered included, for as long as the entry lived. Runs the real
 * PLATFORMS class extracted from functions-click-visitor.php, as DeviceInfoCarriesUaFamilyTest
 * does, against a cache that returns what was written to it and an in-memory
 * device repository where the factory would build the MySQL one.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DeviceInfoAddressVerdictTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';
    private const LISTED = '17.1.2.3';   // 17.0.0.0/8, a botCheck() range
    private const HUMAN = '203.0.113.7'; // in no range
    private const ASSISTANT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0;'
        . ' +https://openai.com/bot';

    private static InMemoryDeviceRepository $devices;
    private static mysqli $db;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/202-config/DeviceDetect.php';

        require_once __DIR__ . '/../Config/fixtures/lift-function.php';
        $visitor = $root . '/202-config/functions-click-visitor.php';
        self::assertMatchesRegularExpression(
            '/^class PLATFORMS$/m',
            (string) file_get_contents($visitor),
            'class PLATFORMS not found in functions-click-visitor.php'
        );

        // Stubs for what PLATFORMS calls. Its device repository is an
        // in-memory one, whose ids tell the Bot model from the Desktop one.
        eval(<<<'PHP'
            function systemHash(): string { return 'test'; }
            function setCache($key, $value, $exp = null) {
                $GLOBALS['cacheStore'][$key] = $value;
                $GLOBALS['cacheWrites'][$key] = $value;
                return true;
            }
            PHP);
        eval('use UAParser\Parser; ' . lift_class($visitor, 'PLATFORMS'));
        self::$devices = new InMemoryDeviceRepository();
        self::$db = DeviceRepositoryStandIn::connectionFor(self::$devices);

        $GLOBALS['cacheStore'] = [];
        $GLOBALS['cacheWrites'] = [];
        $GLOBALS['memcacheWorking'] = true;
        $GLOBALS['memcache'] = new class {
            public function get(string $key): mixed
            {
                return $GLOBALS['cacheStore'][$key] ?? false;
            }
        };
    }

    public function testABotAddressDoesNotMarkTheNextVisitorWithTheSameAgent(): void
    {
        $bot = self::click(self::LISTED);
        self::assertSame('4', (string) $bot['type'], 'the listed address is still a bot');
        self::assertSame(self::modelId('Bot'), $bot['device']);
        self::assertNotSame(self::modelId('Desktop'), $bot['device']);
        self::assertTrue(ClickBotDetector::isBot(self::CHROME, $bot));

        $human = self::click(self::HUMAN);
        self::assertSame('1', (string) $human['type'], 'a later visitor inherited the address verdict');
        self::assertSame(self::modelId('Desktop'), $human['device']);
        self::assertFalse(ClickBotDetector::isBot(self::CHROME, $human));
    }

    public function testTheCachedEntryHoldsOnlyWhatTheAgentSays(): void
    {
        self::click(self::LISTED);

        $entry = $GLOBALS['cacheWrites'][self::key()] ?? null;
        self::assertIsArray($entry);
        self::assertSame('1', (string) $entry['type']);
        self::assertSame(self::modelId('Desktop'), $entry['device']);
        self::assertTrue($entry['ua_only']);
    }

    public function testAnAddressInARangeIsABotOnACacheHitToo(): void
    {
        self::click(self::HUMAN);
        $GLOBALS['cacheWrites'] = [];

        $bot = self::click(self::LISTED);

        self::assertArrayNotHasKey(self::key(), $GLOBALS['cacheWrites'], 'the agent was parsed again');
        self::assertSame('4', (string) $bot['type']);
    }

    /** An entry cached by an earlier version may hold another visitor's type 4. */
    public function testAnEntryCachedBeforeTheFixIsParsedAgain(): void
    {
        $GLOBALS['cacheStore'][self::key()] = [
            'browser' => 1, 'platform' => 2, 'device' => self::modelId('Bot'), 'type' => '4', 'ua_device_family' => 'Other',
        ];

        $human = self::click(self::HUMAN);

        self::assertSame('1', (string) $human['type']);
        self::assertTrue($GLOBALS['cacheWrites'][self::key()]['ua_only'] ?? false, 'the stale entry was not replaced');
    }

    public function testWithoutACacheTheVerdictIsStillPerRequest(): void
    {
        $GLOBALS['memcacheWorking'] = false;

        self::assertSame('4', (string) self::click(self::LISTED)['type']);
        self::assertSame('1', (string) self::click(self::HUMAN)['type']);
    }

    /**
     * rtr.php keeps the address as the plain string VisitorIp::fromServer()
     * returns, not ipAddress()'s object, and botCheck() read only the object.
     */
    public function testAnAddressHeldAsAPlainStringIsJudgedToo(): void
    {
        $GLOBALS['ip_address'] = self::LISTED;
        self::assertSame('4', (string) \PLATFORMS::get_device_info(self::db(), new \DeviceDetect(), self::CHROME)['type']);

        $GLOBALS['ip_address'] = self::HUMAN;
        self::assertSame('1', (string) \PLATFORMS::get_device_info(self::db(), new \DeviceDetect(), self::CHROME)['type']);
    }

    /**
     * Whether an assistant's name is proven is the request's address's
     * verdict too: judged on every click, and kept out of the entry cached
     * for the agent, so one verified click never vouches for the next.
     */
    public function testAnAssistantClaimIsJudgedPerRequestAndNeverCached(): void
    {
        self::assistantListHolds('192.0.2.10/32');

        $verified = self::assistantClick('192.0.2.10');
        self::assertSame(AssistantClaim::VERIFIED, $verified['assistant']);
        self::assertFalse(ClickBotDetector::isBot(self::ASSISTANT, $verified));

        $refuted = self::assistantClick('203.0.113.7');
        self::assertSame(AssistantClaim::REFUTED, $refuted['assistant'], 'the first click\'s verdict was reused');

        $key = md5('user-agent-typed' . self::ASSISTANT . LookupRepositoryFactory::cacheNamespace());
        self::assertIsArray($GLOBALS['cacheStore'][$key] ?? null);
        self::assertArrayNotHasKey('assistant', $GLOBALS['cacheStore'][$key]);
        $again = self::assistantClick('192.0.2.10');
        self::assertSame(AssistantClaim::VERIFIED, $again['assistant'], 'on a cache hit too');
    }

    /**
     * The address checked is the one the request came from, not the global
     * the privacy setting masks: a masked 192.0.2.0 is not the published
     * 192.0.2.10.
     */
    public function testTheAddressCheckedIsTheRequestsUnmasked(): void
    {
        self::assistantListHolds('192.0.2.10/32');
        $masked = new \stdClass();
        $masked->address = '192.0.2.0';
        $GLOBALS['ip_address'] = $masked;
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';

        $info = \PLATFORMS::get_device_info(self::db(), new \DeviceDetect(), self::ASSISTANT);

        self::assertSame(AssistantClaim::VERIFIED, $info['assistant']);
    }

    public function testAClickNamingNoAssistantReadsNoListAndCarriesNoVerdict(): void
    {
        AssistantClaim::readWith(static function (string $operator): never {
            throw new \LogicException('a list was read for an agent that names no assistant');
        });
        $_SERVER['REMOTE_ADDR'] = self::HUMAN;

        self::assertArrayNotHasKey('assistant', self::click(self::HUMAN));
    }

    /** With no list to read (an upgrade not yet run), the name is not trusted. */
    public function testWhenTheListCannotBeReadTheClaimIsUnknown(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $GLOBALS['ip_address'] = '192.0.2.10';
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-assistant');
        ini_set('error_log', $log);

        // The stand-in handle is not connected, so the store's read fails.
        $info = \PLATFORMS::get_device_info(self::db(), new \DeviceDetect(), self::ASSISTANT);

        self::assertSame(AssistantClaim::UNKNOWN, $info['assistant']);
        self::assertStringContainsString('openai could not be read', (string) file_get_contents($log));
        @unlink($log);
    }

    /** With no connection there is no list to read: unknown, and no TypeError on the click path. */
    public function testWithNoConnectionTheClaimIsUnknown(): void
    {
        self::assistantListHolds('192.0.2.10/32');
        $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
        $GLOBALS['ip_address'] = '192.0.2.10';

        $info = \PLATFORMS::applyAddressVerdict(null, ['type' => '1', 'ua_device_family' => 'Spider'], self::ASSISTANT);

        self::assertSame(AssistantClaim::UNKNOWN, $info['assistant']);
    }

    private static function assistantListHolds(string $prefix): void
    {
        AssistantClaim::readWith(static fn (string $operator): ?array => $operator !== 'openai' ? null : [
            'list' => AssistantRangeList::parse('{"prefixes":[{"ipv4Prefix":"' . $prefix . '"}]}'),
            'fetched_at' => time() - 60,
            'attempted_at' => time() - 60,
            'failure' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private static function assistantClick(string $address): array
    {
        $_SERVER['REMOTE_ADDR'] = $address;
        $GLOBALS['ip_address'] = $address;

        return \PLATFORMS::get_device_info(self::db(), new \DeviceDetect(), self::ASSISTANT);
    }

    /** @return array<string, mixed> */
    private static function click(string $address): array
    {
        $ip = new \stdClass();
        $ip->address = $address;
        $GLOBALS['ip_address'] = $ip;

        return \PLATFORMS::get_device_info(self::db(), new \DeviceDetect(), self::CHROME);
    }

    private static function key(): string
    {
        return md5('user-agent-typed' . self::CHROME . LookupRepositoryFactory::cacheNamespace());
    }

    /** The Bot model is type 4 and the Desktop one type 1, as PLATFORMS stores them. */
    private static function modelId(string $name): int
    {
        return self::$devices->findOrCreateDevice($name, $name === 'Bot' ? DeviceType::Bot : DeviceType::Desktop);
    }

    private static function db(): mysqli
    {
        return self::$db;
    }
}
