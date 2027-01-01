<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;

/**
 * The installer, the requirements page and the upgrade page refuse the same
 * database servers. Each kept its own copy of the check, and they drifted:
 * upgrade.php once let MariaDB 10.0.12 and MySQL 5.6 through, and all three
 * missed MariaDB once mysqlnd dropped the "5.5.5-" prefix. They now share
 * database_version_check() (version.php, tested in DatabaseVersionCheckTest),
 * so a page that compares the server version itself fails here.
 */
final class DatabaseFloorsAgreeTest extends TestCase
{
    private const PAGES = ['202-config/install.php', '202-config/upgrade.php'];

    public function testEveryPageUsesTheSharedCheck(): void
    {
        foreach (self::PAGES as $page) {
            $src = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            $this->assertIsString($src);
            $this->assertSame(1, preg_match_all('/=\s*database_version_check\(/', $src), "$page calls database_version_check() once");
            $this->assertMatchesRegularExpression(
                '/\$version_error\[\'mysqlversion\'\]\s*=\s*\$dbCheck\[\'error\'\];/',
                $src,
                "$page refuses with the shared check's error"
            );
            $this->assertDoesNotMatchRegularExpression('/version_compare\(\$mysqlversion/', $src, "$page compares no server version itself");
            $this->assertDoesNotMatchRegularExpression('/-MariaDB/i', $src, "$page parses no server string itself");
        }
    }

    /** The requirements page, preflight.php and bin/p202-preflight show Preflight's answer. */
    public function testTheServerCheckUsesItToo(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/202-config/Setup/Preflight.php');
        $this->assertIsString($src);
        $this->assertSame(1, preg_match_all('/=\s*database_version_check\(/', $src));
        $this->assertStringContainsString("\$read['error'] === null", $src);
        $pages = ['202-config/requirements.php', '202-config/preflight.php', '202-config/Setup/PreflightCli.php'];
        foreach ([...$pages, '202-config/Setup/PreflightProbe.php'] as $page) {
            $src = file_get_contents(dirname(__DIR__, 2) . '/' . $page);
            $this->assertIsString($src);
            $this->assertDoesNotMatchRegularExpression(
                '/version_compare\(|database_version_check\(|MIN_M/',
                $src,
                "$page compares no version itself"
            );
            if (in_array($page, $pages, true)) {
                $this->assertStringContainsString('(new Preflight(', $src, "$page shows the shared report");
            }
        }
    }
}
