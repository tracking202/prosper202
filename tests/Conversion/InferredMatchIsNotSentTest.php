<?php

declare(strict_types=1);

namespace Tests\Conversion;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Tests\Support\SourceScan;

/**
 * Every place that hands a conversion to an ad platform, and what keeps an
 * inferred click (MatchMethod::isInferred()) out of it. A new sender fails
 * here until it is listed with its guard, and the guard has to be in the
 * file; the integration tests named beside each run it.
 */
final class InferredMatchIsNotSentTest extends TestCase
{
    /** What sends or queues a send, as written at a call. */
    private const SEND = '/->(?:queueReached|queueConversion)\(|TrafficSourcePixels::fire\(|p202FireTrafficSourcePixels\(/';

    /**
     * File => [sends in it, what the guard reads, why it holds].
     *
     * @var array<string, array{int, ?string, string}>
     */
    private const SENDERS = [
        '202-config/Conversion/MysqlConversionRepository.php' => [
            2, '&& !$matchedBy->isInferred()', 'postbacks: VisitorCookieMatchIntegrationTest; queueConversion() refuses by DestinationQueue\'s own guard',
        ],
        '202-config/Goals/GoalEngine.php' => [1, '$event?->matchMethod->isInferred() === true', 'the goal then does not notify'],
        '202-config/Goals/TrafficSourceNotifier.php' => [1, "\$notice['kind'] !== 'reached'", 'a goal that does not notify is of kind off'],
        'tracking202/static/upx.php' => [1, '&& !$matchedBy->isInferred()', 'the pixels in its answer'],
        'tracking202/static/gpb.php' => [1, null, 'a server postback: no cookie and no visitor address reach it, so its click is always named'],
        '202-config/Click/PurLinkPixels.php' => [1, null, 'the click is the one a signed PurLink names'],
        '202-config/static-endpoint-helpers.php' => [2, null, 'p202FireTrafficSourcePixels() itself: its callers are listed'],
    ];

    /** Files that send later what the above queued, or build a file, by the stored method. */
    private const BY_STORED_METHOD = [
        '202-config/Destinations/DestinationQueue.php' => '$match->namesTheClick() ? null',
        '202-config/OfflineConversion/LeftOut.php' => '$method->namesTheClick()',
        '202-config/OfflineConversion/OfflineExport.php' => 'MatchMethod::naming()',
    ];

    /** @return array<string, int> repo path => sends in it */
    private static function sends(): array
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            $code = '';
            foreach (token_get_all($source) as $token) {
                if (!is_array($token)) {
                    $code .= $token;
                } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                    $code .= $token[1];
                }
            }
            $n = preg_match_all(self::SEND, $code);
            self::assertNotFalse($n);
            if ($n > 0) {
                $found[$path] = $n;
            }
        }

        return $found;
    }

    public function testEverySenderIsListedWithItsGuard(): void
    {
        $listed = array_map(static fn (array $sender): int => $sender[0], self::SENDERS);
        $found = self::sends();
        ksort($listed);
        ksort($found);
        self::assertSame($listed, $found, 'a sender of conversions to ad platforms: list it with what keeps an inferred match out');

        $guards = array_filter(array_map(static fn (array $sender): ?string => $sender[1], self::SENDERS)) + self::BY_STORED_METHOD;
        foreach ($guards as $path => $guard) {
            self::assertStringContainsString($guard, (string) file_get_contents(SourceScan::repoRoot() . '/' . $path), $path);
        }
    }

    public function testWhatIsInferredNamesNoClick(): void
    {
        $inferred = array_filter(MatchMethod::cases(), static fn (MatchMethod $m): bool => $m->isInferred());
        self::assertSame([MatchMethod::VISITOR_COOKIE, MatchMethod::SAME_IP], array_values($inferred));
        foreach ($inferred as $method) {
            self::assertFalse($method->namesTheClick(), $method->value);
        }
        self::assertStringContainsString('inferred', MatchMethod::VISITOR_COOKIE->label());
        // The column is varchar(16).
        foreach (MatchMethod::values() as $value) {
            self::assertLessThanOrEqual(16, strlen($value), $value);
        }
    }

    /** Each pixel tries the visitor cookie, and the address only when that found none. */
    public function testThePixelsTryTheVisitorCookieBeforeTheAddress(): void
    {
        $named = '\\Prosper202\\Click\\ClickId::parse($_GET[\'cid\'] ?? null)';
        foreach (['gpx' => $named, 'upx' => $named, 'px' => '(int) $aff_campaign_row[\'aff_campaign_id\']'] as $pixel => $campaign) {
            $source = (string) file_get_contents(SourceScan::repoRoot() . '/tracking202/static/' . $pixel . '.php');
            self::assertSame(1, substr_count($source, '$pixelCampaign = '), $pixel);
            self::assertStringContainsString('$pixelCampaign = ' . $campaign . ';', $source, $pixel);
            self::assertSame(1, preg_match(
                '/\$visitorClick = p202VisitorCookieClick\(\$db, \$pixelAccount, \$_GET, \$_COOKIE, \$pixelCampaign\);\s+'
                . '\$click_row1 = \$visitorClick === null \? p202SameIpFallbackClick\(\$db, \$pixelAccount, \$_GET, \$pixelCampaign\) : null;/',
                $source
            ), $pixel);
            self::assertStringContainsString('MatchMethod::VISITOR_COOKIE', $source, $pixel);
        }
    }
}
