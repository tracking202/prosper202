<?php

declare(strict_types=1);

namespace Tests\Consent;

use PHPUnit\Framework\TestCase;

/**
 * landing.php's consent block, the shipped code with the identity block
 * before it, run under node (consent-harness.js): the banner, the page's
 * IAB TCF and Google Consent Mode tools, Global Privacy Control, a yes's
 * lifetime, and each choice posted with the record request's proof.
 */
final class LandingConsentScriptTest extends TestCase
{
    public function testTheBannerToolsAndChoicesRunAsShipped(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::assertFalse(getenv('CI') === 'true', 'node is not on PATH, so the script was not run');
            self::markTestSkipped('node is not on PATH');
        }
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/consent-harness.js') . ' '
            . escapeshellarg(dirname(__DIR__, 2) . '/tracking202/static/landing.php') . ' 2>&1';
        exec($command, $lines, $status);
        self::assertSame(0, $status, implode("\n", $lines));
        self::assertSame('Consent harness passed', implode("\n", $lines));
    }
}
