<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\CachedRedirectUrl;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\Notifications\NotificationOutbox;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;

/**
 * A URL's [[tokens]] are filled in one pass: what a placeholder is replaced
 * with is never read as template again, wherever the value came from
 * (documentation/invariants/click.md CLICK-04). Each filler is asked with a
 * template whose brackets a value would complete, and the served code is
 * held to filling only through them.
 */
final class PlaceholdersAreFilledInOnePassTest extends TestCase
{
    /**
     * Replacement calls with a `[[` in their own arguments that fill nothing
     * a later replacement reads, and why.
     */
    private const LISTED = [
        '202-config/Setup/LandingPageCheck.php' => 'removes every bracket pair in one call to look at the rest of the URL; fills nothing',
    ];

    private const REPLACERS = [
        'str_replace', 'str_ireplace', 'strtr', 'preg_replace', 'preg_replace_callback',
        'preg_replace_callback_array', 'preg_filter', 'substr_replace',
    ];

    public function testAValueThatCompletesAPlaceholderStaysText(): void
    {
        // c1 `id` completes [[subid]] around it; emptied c1 joins [[ and subid]].
        self::assertSame('http://o/?s=[[subid]]', TrafficSourcePixels::replaceTokens('http://o/?s=[[sub[[c1]]]]', ['subid' => '777', 'c1' => 'id'], 1));
        self::assertSame('http://o/?s=[[subid]]', TrafficSourcePixels::replaceTokens('http://o/?s=[[[[c1]]subid]]', ['subid' => '777'], 1));
        self::assertSame('http://o/?s=[[cpc]]&t=5', TrafficSourcePixels::replaceTokens('http://o/?s=[[cp[[c2]]c]]&t=[[subid]]', ['subid' => '5', 'cpc' => '0.3'], 1));
        // Not filling blanks: the one pass still reads only the template.
        self::assertSame('x=[[c1]]', TrafficSourcePixels::replaceTokens('x=[[c[[subid]]]]', ['subid' => '1', 'c1' => 'no']));
    }

    public function testANotificationsOwnTokenIsFilledInThePassThatFillsTheRest(): void
    {
        self::assertSame(
            'https://n.test/?a=[[c1]]&v=2.50&s=9',
            NotificationOutbox::replaceTokens('https://n.test/?a=[[c[[p202_conv_id]]]]&v=[[p202_previous_value]]&s=[[subid]]', ['subid' => '9', 'c1' => 'no'], [
                'p202_conv_id' => '1',
                'p202_previous_value' => '2.50',
            ])
        );
        $this->expectException(\InvalidArgumentException::class);
        TrafficSourcePixels::replaceTokens('x', [], 1, ['subid' => '1']);
    }

    public function testACachedRedirectFillsInOnePass(): void
    {
        $fill = static fn (string $url, array $get): string => CachedRedirectUrl::fill($url, $get, ['c1', 'c2', 'c3', 'c4']);

        // A visitor's c1 `2` makes [[c2]]: it stays, and c2 is not read into it.
        self::assertSame('http://o/?a=[[c2]]&b=x', $fill('http://o/?a=[[c[[c1]]]]&b=[[c2]]', ['c1' => '2', 'c2' => 'x']));
        // An emptied install token does not join [[sub and id]].
        self::assertSame('http://o/?s=[[subid]]&t=p202', $fill('http://o/?s=[[sub[[P202_install_TOKEN]]id]]&t=[[subid]]', []));
        // As before: p202 for the click, p202<name> for one not sent, values encoded, names as written.
        self::assertSame(
            'http://o/?s=p202&c1=a%20b&c2=p202c2&c3=[[C3]]&g=p202gclid&k=',
            CachedRedirectUrl::fill('http://o/?s=[[subid]]&c1=[[c1]]&c2=[[c2]]&c3=[[C3]]&g=[[gclid]]&k=[[p202_install_token]]', ['c1' => 'a b', 'c2' => ['x']], ['c1', 'c2', 'c3', 'gclid'])
        );
    }

    /** replaceTrackerPlaceholders(), lifted out of connect2.php and run beside a stand-in read. */
    public function testTheTrackersFillerReadsTheTemplateOnce(): void
    {
        // [[subid]] makes [[c1]]: the row's c1 is not read into it, and nothing else asks for the row.
        self::assertSame(['url' => 'https://o.test/?x=[[c1]]', 'reads' => 0], self::tracker('https://o.test/?x=[[c[[subid]]]]', '1'));
        self::assertSame(
            ['url' => 'https://o.test/?x=[[c1]]&y=from-the-row', 'reads' => 1],
            self::tracker('https://o.test/?x=[[c[[subid]]]]&y=[[c1]]', '1')
        );
        // rtr.php's publisher, handed in, is filled in the same pass.
        self::assertSame(['url' => 'https://o.test/?x=[[c1]]&p=1', 'reads' => 0], self::tracker('https://o.test/?x=[[c[[t202pubid]]]]&p=[[T202PUBID]]', '42', '1'));
    }

    /**
     * No replacement call in served code has a placeholder in its own
     * arguments: the fillers above are the only way a URL's tokens are
     * filled. A filler's result handed to another filler is not seen here.
     */
    public function testServedCodeFillsPlaceholdersOnlyThroughTheOnePassFillers(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (!str_contains($source, '[[') && !str_contains($source, '\\[\\[')) {
                continue;
            }
            foreach (CallArgs::calls($source, self::REPLACERS) as $call) {
                if ($call['operator'] !== '') {
                    continue;
                }
                foreach ($call['args'] as $arg) {
                    foreach ($arg as $token) {
                        if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)
                            && (str_contains($token[1], '[[') || str_contains($token[1], '\\[\\['))) {
                            $found[$path][] = $call['name'] . '() on line ' . $call['line'];
                        }
                    }
                }
            }
        }
        $found = array_map(static fn (array $calls): array => array_values(array_unique($calls)), $found);

        self::assertSame(array_keys(self::LISTED), array_keys($found), 'a replacement call writes placeholders itself: '
            . var_export($found, true) . '. Fill a URL through TrafficSourcePixels::replaceTokens() (replaceTokens(),'
            . ' replaceTrackerPlaceholders()) or CachedRedirectUrl::fill(), which fill in one pass.');
    }

    /** @return array<string, mixed> */
    private static function tracker(string $url, string $clickId, ?string $publisher = null): array
    {
        $runner = dirname(__DIR__) . '/Redirect/fixtures/tracker-placeholders-runner.php';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' ' . escapeshellarg($url) . ' '
            . escapeshellarg($clickId) . ' row 6' . ($publisher === null ? '' : ' ' . escapeshellarg($publisher)) . ' 2>&1';
        $output = (string) shell_exec($command);
        $answer = json_decode($output, true);
        self::assertIsArray($answer, $output);
        unset($answer['read']);

        return $answer;
    }
}
