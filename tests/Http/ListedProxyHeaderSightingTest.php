<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\ClientAddressHeader;
use Prosper202\Http\ListedProxyHeaderSighting;
use Prosper202\Http\TrustedProxies;

/**
 * A listed proxy whose requests lack the header P202_CLIENT_ADDRESS_HEADER
 * names while carrying another (documentation/invariants/auth.md, AUTH-14):
 * recorded at most once a window, warned about once seen in MIN_WINDOWS of
 * them, and no more once the setting names the header the proxy writes or
 * the proxy sends it.
 */
final class ListedProxyHeaderSightingTest extends TestCase
{
    private const REAL_IP_ONLY = ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_REAL_IP' => '198.51.100.7'];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/p202-header-sighting-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/202-config/temp', 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->root . '/202-config/temp/*') ?: []);
        rmdir($this->root . '/202-config/temp');
        rmdir($this->root . '/202-config');
        rmdir($this->root);
    }

    public function testNothingIsWrittenUnlessAListedProxySendsAnotherHeaderInsteadOfTheOneNamed(): void
    {
        $lan = TrustedProxies::parse('10.1.2.0/24');
        $xff = ClientAddressHeader::parse('');
        ListedProxyHeaderSighting::record($this->root, ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7', 'HTTP_X_REAL_IP' => '1.2.3.4'], $lan, $xff);
        ListedProxyHeaderSighting::record($this->root, ['REMOTE_ADDR' => '10.1.2.3'], $lan, $xff);
        ListedProxyHeaderSighting::record($this->root, ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_X_REAL_IP' => '1.2.3.4'], $lan, $xff);
        ListedProxyHeaderSighting::record($this->root, self::REAL_IP_ONLY, $lan, ClientAddressHeader::parse('X-Real-IP'));
        ListedProxyHeaderSighting::record($this->root, self::REAL_IP_ONLY, $lan, ClientAddressHeader::parse('nonsense'));
        self::assertFileDoesNotExist(ListedProxyHeaderSighting::path($this->root));
    }

    public function testTheSameProxyInEnoughWindowsIsWarnedAboutUntilTheSettingOrTheProxyChanges(): void
    {
        $lan = TrustedProxies::parse('10.1.2.0/24');
        $xff = ClientAddressHeader::parse('');
        $t = 1_800_000_000;
        ListedProxyHeaderSighting::record($this->root, self::REAL_IP_ONLY, $lan, $xff, $t);
        $first = ListedProxyHeaderSighting::read($this->root);
        self::assertSame(['peer' => '10.1.2.3', 'masked' => false, 'headers' => ['HTTP_X_REAL_IP'], 'first_at' => $t, 'last_at' => $t, 'windows' => 1], $first);
        self::assertNull(ListedProxyHeaderSighting::warning($first, $lan, $xff, $t), 'one window is not yet a proxy');

        touch(ListedProxyHeaderSighting::path($this->root), $t);
        ListedProxyHeaderSighting::record($this->root, self::REAL_IP_ONLY, $lan, $xff, $t + 60);
        self::assertSame($first, ListedProxyHeaderSighting::read($this->root), 'inside the window nothing is written');
        foreach ([1, 2] as $n) {
            $at = $t + $n * ListedProxyHeaderSighting::RECORD_EVERY_SECONDS;
            ListedProxyHeaderSighting::record($this->root, self::REAL_IP_ONLY, $lan, $xff, $at);
            touch(ListedProxyHeaderSighting::path($this->root), $at);
        }
        $seen = ListedProxyHeaderSighting::read($this->root);
        self::assertIsArray($seen);
        self::assertSame(3, $seen['windows']);
        $warning = (string) ListedProxyHeaderSighting::warning($seen, $lan, $xff, $seen['last_at'] + 60);
        self::assertStringContainsString('the trusted proxy at 10.1.2.3 arrive without X-Forwarded-For', $warning);
        self::assertStringContainsString('but with X-Real-IP', $warning);
        self::assertStringContainsString('Set P202_CLIENT_ADDRESS_HEADER', $warning);
        self::assertStringNotContainsString('198.51.100.7', $warning, 'a header value is never shown');

        self::assertNull(ListedProxyHeaderSighting::warning($seen, $lan, ClientAddressHeader::parse('X-Real-IP'), $seen['last_at']), 'named now');
        self::assertNull(ListedProxyHeaderSighting::warning($seen, TrustedProxies::none(), $xff, $seen['last_at']), 'no longer listed');
        self::assertNull(ListedProxyHeaderSighting::warning($seen, $lan, $xff, $seen['last_at'] + ListedProxyHeaderSighting::RECENT_SECONDS + 1), 'a week later');

        ListedProxyHeaderSighting::record($this->root, ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'], $lan, $xff, $t + 5000);
        self::assertFileDoesNotExist(ListedProxyHeaderSighting::path($this->root), 'the proxy sends the header now');
    }

    public function testAPublicProxyIsKeptMasked(): void
    {
        $edge = TrustedProxies::parse('cloudflare');
        ListedProxyHeaderSighting::record($this->root, ['REMOTE_ADDR' => '172.64.10.20', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'], $edge, ClientAddressHeader::parse(''));
        $seen = ListedProxyHeaderSighting::read($this->root);
        self::assertIsArray($seen);
        self::assertSame(['172.64.10.0', true], [$seen['peer'], $seen['masked']]);
    }
}
