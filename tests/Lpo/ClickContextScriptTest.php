<?php

declare(strict_types=1);

namespace Tests\Lpo;

use PHPUnit\Framework\TestCase;

final class ClickContextScriptTest extends TestCase
{
    public function testOnlyTheCurrentConsentedRecorderResponsePublishesContext(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::assertFalse(getenv('CI') === 'true', 'node is not on PATH, so the script was not run');
            self::markTestSkipped('node is not on PATH');
        }
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/click-context-harness.js') . ' '
            . escapeshellarg(dirname(__DIR__, 2) . '/tracking202/static/landing.php') . ' 2>&1';
        exec($command, $lines, $status);
        self::assertSame(0, $status, implode("\n", $lines));
        self::assertSame('Click context harness passed', implode("\n", $lines));
    }
}
