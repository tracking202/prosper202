<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;

/**
 * Whatever records a conversion or a goal event says what proved it
 * (Ledger\ConfirmedBy): left out, the row is "not recorded" and a real sale
 * on a click that looks like a bot is held from the ad platforms (BotHold).
 *
 * Every file that calls a writer is listed with the one thing its requests
 * can prove, and names it as often as it writes; a new caller fails until it
 * is listed. What it does not see: a call by another name, and whether the
 * value named reaches the row (BotHoldIntegrationTest runs that).
 */
final class ConversionCallersSayWhatProvedThemTest extends TestCase
{
    private const RECORDERS = ['p202RecordConversion', 'p202RecordLegacyConversion', 'p202RecordWebEvent', 'p202RecordPurLinkWebEvent'];

    /** File => what it names: a ConfirmedBy case, or the request's own credentials. */
    private const CALLERS = [
        'tracking202/static/px.php' => 'NOTHING',
        'tracking202/static/gpx.php' => 'NOTHING',
        'tracking202/static/upx.php' => 'NOTHING',
        'tracking202/static/event.php' => 'NOTHING',
        'tracking202/static/pb.php' => 'request',
        'tracking202/static/gpb.php' => 'request',
        '202-config/PaymentNotification/Processor.php' => 'PROVIDER',
        '202-config/InboundLog/InboundReplay.php' => 'OPERATOR',
        '202-config/Update/SubidBatch.php' => 'ACCOUNT',
        '202-config/Install/RecordingCheck.php' => 'OPERATOR',
        '202-config/Conversion/RevenueUploadImporter.php' => 'ACCOUNT',
        'api/v3/Controllers/ConversionsController.php' => 'ACCOUNT',
        'api/v3/Controllers/EventsController.php' => 'ACCOUNT',
        'api/v3/Apps/Android/InstallEventsIntake.php' => 'NOTHING',
    ];

    /** These pass on what their caller handed them. */
    private const SEAMS = ['202-config/static-endpoint-helpers.php', '202-config/Goals/GoalEngine.php', '202-config/Click/PurLinkExit.php',
        '202-config/Conversion/MysqlConversionRepository.php', '202-config/Conversion/PostbackQueue/PostbackWorker.php'];

    public function testEveryCallerNamesWhatProvedItsReport(): void
    {
        $writes = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            $calls = array_filter(
                CallArgs::calls($source, [...self::RECORDERS, 'record', 'recordInTransaction', 'ingest']),
                // The ledger's record() and the engine's ingest() take the method the click was found by.
                static fn (array $call): bool => in_array($call['name'], array_map('strtolower', self::RECORDERS), true)
                    || ($call['operator'] !== '' && preg_match('/MatchMethod::|\$matchedBy/', implode(',', array_map(CallArgs::text(...), $call['args']))) === 1)
            );
            if ($calls !== []) {
                $writes[$file] = count($calls);
            }
        }
        foreach (self::SEAMS as $seam) {
            self::assertArrayHasKey($seam, $writes, 'the scan sees the seams, or it sees nothing');
            unset($writes[$seam]);
        }
        $listed = array_keys(self::CALLERS);
        $found = array_keys($writes);
        sort($listed);
        sort($found);
        self::assertSame($listed, $found, 'list each file that records a conversion or event, with what its requests prove (ConfirmedBy)');

        foreach (self::CALLERS as $file => $proves) {
            $source = SourceScan::phpFiles()[$file];
            preg_match_all('/ConfirmedBy::([A-Z_]+)\b/', $source, $named);
            if ($proves === 'request') {
                self::assertSame([], $named[1], "$file: only the request's credentials say what it proved");
                self::assertCount(1, CallArgs::calls($source, ['p202PostbackConfirmedBy']), $file);
                foreach (CallArgs::calls($source, self::RECORDERS) as $call) {
                    self::assertStringContainsString('$confirmedBy', implode(',', array_map(CallArgs::text(...), $call['args'])), $file . ':' . $call['line']);
                }
                continue;
            }
            self::assertSame([$proves], array_values(array_unique($named[1])), $file);
            self::assertCount($writes[$file], $named[1], "$file: once for each write");
        }
    }

    public function testOnlyWhatAuthenticatesConfirms(): void
    {
        $confirms = array_map(static fn (ConfirmedBy $by): string => $by->value, ConfirmedBy::confirming());
        self::assertSame(['token', 'signature', 'provider', 'account', 'operator'], $confirms);
        self::assertSame(
            [ConfirmedBy::NOTHING, ConfirmedBy::TOKEN, ConfirmedBy::SIGNATURE, ConfirmedBy::NOTHING],
            array_map(ConfirmedBy::ofPostback(...), \Prosper202\Conversion\PostbackAuth\PostbackAuthGate::PRESENTED)
        );
        foreach ([null, '', 'none', 'TOKEN', 'yes', 1] as $stored) {
            self::assertFalse(ConfirmedBy::fromStored($stored)->authenticated(), var_export($stored, true));
        }
        $this->expectException(\InvalidArgumentException::class);
        ConfirmedBy::fromData(['confirmed_by' => 'token']);
    }
}
