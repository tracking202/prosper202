<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\GeoIp\CityDatabase;
use Prosper202\Http\UnlistedProxySighting;

/** ReportsController::geoPlacement(): what decides where a visitor was placed, said without a path or an address. */
final class GeoPlacementTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/p202-geo-placement-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/202-config/temp', 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->root . '/202-config/temp/*') ?: []);
        rmdir($this->root . '/202-config/temp');
        rmdir($this->root . '/202-config');
        rmdir($this->root);
    }

    private function sighting(int $windows, int $lastAt): void
    {
        file_put_contents(UnlistedProxySighting::path($this->root), (string) json_encode([
            'peer' => '10.1.2.3', 'masked' => false, 'headers' => ['HTTP_X_FORWARDED_FOR'],
            'first_at' => $lastAt - 3600, 'last_at' => $lastAt, 'windows' => $windows,
        ]));
    }

    public function testAnOldDatabaseIsNamedWithItsAgeAndNoPath(): void
    {
        $status = CityDatabase::status(CityDatabase::PATH);
        self::assertNotNull($status->builtAt, 'the shipped database has a build date');
        $now = $status->builtAt + 400 * 86400;

        $placement = ReportsController::geoPlacement($this->root, $now);
        self::assertSame('stale', $placement['geoip']['state']);
        self::assertSame(400, $placement['geoip']['age_days']);
        self::assertSame(CityDatabase::STALE_AFTER_DAYS, $placement['geoip']['stale_after_days']);
        self::assertStringContainsString('400 days ago', (string) $placement['geoip']['warning']);
        self::assertNull($placement['proxy_warning']);
        self::assertStringNotContainsString('.mmdb', (string) json_encode($placement));

        $current = ReportsController::geoPlacement($this->root, $status->builtAt + 86400);
        self::assertSame('current', $current['geoip']['state']);
        self::assertNull($current['geoip']['warning']);
    }

    public function testAMissingDatabaseSaysNoVisitorCanBePlaced(): void
    {
        $placement = ReportsController::geoPlacement($this->root, time(), $this->root . '/nowhere.mmdb');
        self::assertSame('missing', $placement['geoip']['state']);
        self::assertStringContainsString('no visitor can be placed', (string) $placement['geoip']['warning']);
        self::assertStringNotContainsString('nowhere', (string) json_encode($placement));
    }

    public function testAnUnlistedProxyIsSaidWithoutItsAddress(): void
    {
        $now = 1_800_000_000;
        $this->sighting(UnlistedProxySighting::MIN_WINDOWS, $now - 60);
        $placement = ReportsController::geoPlacement($this->root, $now);
        self::assertSame(ReportsController::GEO_PROXY_WARNING, $placement['proxy_warning']);
        self::assertStringNotContainsString('10.1.2', (string) json_encode($placement));

        $this->sighting(UnlistedProxySighting::MIN_WINDOWS - 1, $now - 60);
        self::assertNull(ReportsController::geoPlacement($this->root, $now)['proxy_warning'], 'not yet a proxy');
        $this->sighting(UnlistedProxySighting::MIN_WINDOWS, $now - UnlistedProxySighting::RECENT_SECONDS - 1);
        self::assertNull(ReportsController::geoPlacement($this->root, $now)['proxy_warning'], 'seen too long ago');
    }
}
