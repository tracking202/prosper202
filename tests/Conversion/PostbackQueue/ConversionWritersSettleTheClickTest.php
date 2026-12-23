<?php

declare(strict_types=1);

namespace Tests\Conversion\PostbackQueue;

use PHPUnit\Framework\TestCase;

/**
 * A conversion is written after the postbacks that wait on its click
 * (PostbackWorker::settleClick()). MysqlConversionRepository::record() sees to
 * it for every caller; recordInTransaction() cannot, inside its caller's
 * transaction, so each file that calls it settles the click itself or is
 * listed with why it need not. The list only shrinks.
 *
 * Read by name: a call through a variable method name is not seen.
 */
final class ConversionWritersSettleTheClickTest extends TestCase
{
    private const NEED_NOT = [
        // An event's own rows, keyed by the event: a postback with an event is never queued.
        '202-config/Goals/GoalEngine.php',
    ];

    public function testEveryWriterSettlesItsClickFirst(): void
    {
        $root = dirname(__DIR__, 3);
        $callers = [];
        foreach (['202-config', 'api', 'tracking202', '202-account', '202-cronjobs', 'cli'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $code = (string) php_strip_whitespace($file->getPathname());
                if (preg_match('/(?:\?->|->|::)\s*recordInTransaction\s*\(/i', $code) === 1) {
                    $callers[substr($file->getPathname(), strlen($root) + 1)] = strpos($code, 'PostbackWorker::settleClick(') !== false;
                }
            }
        }
        self::assertArrayHasKey('202-config/Click/PurLinkExit.php', $callers, 'the scan reads the calls');
        $unsettled = array_keys($callers, false, true);
        sort($unsettled);
        self::assertSame(self::NEED_NOT, $unsettled);

        $record = new \ReflectionMethod(\Prosper202\Conversion\MysqlConversionRepository::class, 'record');
        $lines = array_slice(file((string) $record->getFileName()) ?: [], $record->getStartLine() + 1, 3);
        self::assertStringContainsString('PostbackWorker::settleClick($this->conn,', implode('', $lines), 'first in record()');
    }
}
