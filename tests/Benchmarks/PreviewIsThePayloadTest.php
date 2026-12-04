<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * What a person is shown is what is sent: a month's payload is built in one
 * place, NextContribution::of(), which alone calls
 * PayloadBuilder::contribution(), and the sender, the settings page and the
 * API's preview all take it from there. The sender also posts the bytes it
 * logged (PayloadBuilder::body() splices them in unchanged); that the bytes
 * posted are the preview's is run against a real server and the stand-in in
 * SharingIntegrationTest::testThePreviewIsWhatTheSenderSendsByteForByte.
 *
 * The scan reads every PHP file outside tests/ token by token for the call,
 * whatever its spacing or a leading backslash.
 */
final class PreviewIsThePayloadTest extends TestCase
{
    /** Each place that shows or sends a month's contribution. */
    private const USERS = [
        '202-config/Benchmarks/ContributionSender.php',
        '202-account/benchmarks.php',
        'api/v3/Controllers/BenchmarksController.php',
    ];

    public function testOnlyNextContributionBuildsAMonthsPayload(): void
    {
        $callers = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (self::callsContribution($source)) {
                $callers[] = $path;
            }
        }
        $this->assertSame(['202-config/Benchmarks/NextContribution.php'], $callers);
    }

    public function testTheSenderThePageAndTheApiTakeItFromNextContribution(): void
    {
        $files = SourceScan::phpFiles();
        foreach (self::USERS as $path) {
            $this->assertArrayHasKey($path, $files, $path . ' is gone; update the list.');
            $this->assertMatchesRegularExpression('/\bNextContribution::of\s*\(/', $files[$path], $path);
        }
    }

    public function testTheScanSeesTheCallInEverySpelling(): void
    {
        foreach ([
            '<?php PayloadBuilder::contribution($d, $f, $m, $g, $id);',
            '<?php \Prosper202\Benchmarks\PayloadBuilder :: contribution ($d);',
            "<?php PayloadBuilder::\ncontribution(\$d);",
        ] as $source) {
            $this->assertTrue(self::callsContribution($source), $source);
        }
        $this->assertFalse(self::callsContribution('<?php // PayloadBuilder::contribution() is called by NextContribution'));
        $this->assertFalse(self::callsContribution('<?php PayloadBuilder::contributions($x);'));
    }

    private static function callsContribution(string $source): bool
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[1] !== 'contribution' || ($tokens[$i - 1][0] ?? null) !== T_DOUBLE_COLON) {
                continue;
            }
            $class = $tokens[$i - 2] ?? null;
            $name = is_array($class) ? $class[1] : '';
            if (($name === 'PayloadBuilder' || str_ends_with($name, '\\PayloadBuilder')) && ($tokens[$i + 1] ?? null) === '(') {
                return true;
            }
        }

        return false;
    }
}
