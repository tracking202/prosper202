<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\ClientAddressHeader;
use Prosper202\Http\VisitorIp;

/**
 * P202_CLIENT_ADDRESS_HEADER: unset or empty names X-Forwarded-For; a name
 * it cannot read reads no header, says why in the error log at most once an
 * hour, and Settings shows it (CLAUDE.md #11).
 */
final class ClientAddressHeaderTest extends TestCase
{
    private string|false $before = false;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->before = getenv(ClientAddressHeader::ENV);
        $this->dir = sys_get_temp_dir() . '/p202-header-setting-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        putenv($this->before === false ? ClientAddressHeader::ENV : ClientAddressHeader::ENV . '=' . $this->before);
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testTheEnvironmentNamesTheHeader(): void
    {
        $server = ['REMOTE_ADDR' => '172.64.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '203.0.113.5'];
        putenv(ClientAddressHeader::ENV);
        self::assertSame(VisitorIp::DEFAULT_ADDRESS_HEADER, ClientAddressHeader::fromEnvironment($this->dir)->serverKey());
        self::assertSame('198.51.100.7', VisitorIp::fromServer($server));
        self::assertStringContainsString('is not set: X-Forwarded-For', ClientAddressHeader::summary());
        putenv(ClientAddressHeader::ENV . '=');
        self::assertSame(VisitorIp::DEFAULT_ADDRESS_HEADER, ClientAddressHeader::fromEnvironment($this->dir)->serverKey(), 'empty is unset');
        putenv(ClientAddressHeader::ENV . '=cf-connecting-ip');
        self::assertSame('203.0.113.5', VisitorIp::fromServer($server), 'Cloudflare\'s own header, named');
        self::assertSame(ClientAddressHeader::ENV . ' = CF-Connecting-IP, walked from the right', ClientAddressHeader::summary());
    }

    public function testAnUnreadableNameIsLoggedOnceAnHourAndShown(): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-header-log-');
        $logBefore = ini_set('error_log', $log);
        try {
            $value = 'X-Forwarded-' . bin2hex(random_bytes(3));
            putenv(ClientAddressHeader::ENV . '=' . $value);
            self::assertNull(ClientAddressHeader::fromEnvironment($this->dir)->serverKey());
            self::assertNull(ClientAddressHeader::fromEnvironment($this->dir)->serverKey());
            self::assertSame(1, substr_count((string) file_get_contents($log), '"' . $value . '"'), 'logged once, naming the value');
            self::assertSame('10.0.0.1', VisitorIp::fromServer(
                ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'],
                \Prosper202\Http\TrustedProxies::parse('10.0.0.0/8')
            ), 'no header is read');
            $summary = ClientAddressHeader::summary();
            self::assertStringContainsString('"' . $value . '" is not one of X-Forwarded-For, Forwarded, CF-Connecting-IP', $summary);
            self::assertStringContainsString('recorded at the proxy\'s address', $summary);
        } finally {
            ini_set('error_log', $logBefore === false ? '' : $logBefore);
            @unlink($log);
        }
    }
}
