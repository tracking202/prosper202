<?php

declare(strict_types=1);

namespace Tests\Cron;

use PHPUnit\Framework\TestCase;

/**
 * The Facebook Pixel Assistant's values (Prosper202\Click\FacebookPixelValues)
 * are asked for in the cron job's minute tier: a source due is worked out
 * once an hour, and one just set up within a minute, not an hour.
 */
final class PixelValuesAreWorkedOutEveryMinuteTest extends TestCase
{
    public function testTheMinuteTierWorksThemOut(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../202-cronjobs/index.php');
        self::assertSame(1, preg_match('/^function RunSecondsCronjob\(\).*?^\}\n/ms', $source, $tier));
        self::assertSame(1, preg_match_all('/^        WorkOutPixelValues\(\);$/m', $tier[0]), 'called once, alone');
        self::assertSame(1, preg_match('/^function WorkOutPixelValues\(\): void.*?^\}\n/ms', $source, $job));
        self::assertMatchesRegularExpression('/^\s+\$done = .*->workOutDue\(time\(\)\);$/m', $job[0]);
    }
}
