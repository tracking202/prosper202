<?php

declare(strict_types=1);

namespace Tests\Release;

use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * From 1.9.80 the services an install uses are named on prosper202.com. A
 * name from before (my, mcp, prosper, support, ads or rss under tracking202.com)
 * is written only where FORMER says why, and every prosper202.com name in what
 * ships is one the Release workflow asks before it builds
 * (scripts/check-service-addresses.sh), or NOT_ASKED says why not: a name
 * nobody set up would leave each install of that version cut off.
 *
 * Not seen: a name put together at run time from its parts.
 */
final class OurAddressesTest extends TestCase
{
    /** A moved name, also as a URL-encoded address holds it. */
    private const MOVED = '/(?<![a-z0-9.-])(?:https?%3A%2F%2F|%2F%2F)?(?:my|mcp|prosper|support|ads|rss)\\\\?\.tracking202\\\\?\.com(?![a-z0-9-])/i';

    /** What said so when it was written: the releases' own history. */
    private const HISTORY = '~^(?:changelogs(?:-app)?\.txt$|changelogs\.d/|\.github/release-notes/|202-config/changelogs\.json$)~';

    /** File => [how many, why]. */
    private const FORMER = [
        '202-config/FraudDetectionIPQS.class.php' => [1, 'The Referer IPQualityScore has always been sent.'],
        '202-config/Update/ReleaseSignature.php' => [1, 'A feed may still give a download on the former name.'],
        'RELEASING.md' => [1, 'The same, for whoever makes the feed.'],
        'documentation/tutorials-and-guides/05-upgrading-prosper202.md' => [2, 'What a firewall that lists hosts should keep, and that old connections go on.'],
        'api/v3/Support/AiConnect.php' => [1, 'The MCP server gives its former callback to an install it does not know to be 1.9.80.'],
        'tests/Connect/AiConnectTest.php' => [4, 'That callback, taken and refused.'],
        'tests/Http/SignInReturnTest.php' => [1, 'That callback, in the address a sign-in returns to.'],
        'tests/License/Entitlement/Vectors.php' => [1, 'A licence\'s issuer is a name in signed documents, not an address, and did not move.'],
        'tests/License/fixtures/entitlement-vectors.json' => [2, 'The same.'],
        'tests/Update/ReleaseSignatureTest.php' => [2, 'A download on the former name, taken and refused.'],
        'tests/User/SignInAdsTest.php' => [2, 'What released versions of the wallpaper service answer.'],
        'tests/fixtures/agent-eval/ci/licence-stub.sh' => [3, 'Versions before 1.9.80, which the upgrade job runs, ask the former name.'],
        'tests/live/upgrade-baseline/README.md' => [1, 'The same.'],
        'tests/live/upgrade-baseline/ub/portal.py' => [3, 'The same, and the release feed they read.'],
        'tests/fixtures/licence/fake_portal.py' => [1, 'Names the issuer it stands in for.'],
    ];

    /** Host => why a release does not ask it. An address an install calls is never one of these. */
    private const NOT_ASKED = [
        'app.prosper202.com' => 'The hosted app is not up yet, and no install calls it: a sign-in may only return there (AppSignIn::HOSTED_HOST).',
    ];

    public function testNoFileNamesAServiceByItsFormerAddress(): void
    {
        $found = [];
        foreach (self::trackedText() as $path => $source) {
            $count = SourceScan::countMatches(self::MOVED, $source, $path);
            if ($count > 0 && preg_match(self::HISTORY, $path) !== 1) {
                $found[$path] = $count;
            }
        }
        $listed = array_map(static fn (array $entry): int => $entry[0], self::FORMER);
        ksort($found);
        ksort($listed);
        self::assertSame($listed, $found, 'These name a service by its address from before 1.9.80. Write the prosper202.com one (my., mcp., support., ads., or the bare name for the site), or list the file in FORMER with why it has to know the old one.');
    }

    public function testEveryAddressThatShipsIsAskedBeforeARelease(): void
    {
        $manifest = require SourceScan::repoRoot() . '/build/release-manifest.php';
        $named = [];
        foreach (self::trackedText() as $path => $source) {
            $top = explode('/', $path)[0];
            if ($top === 'tests' || !in_array($top, $manifest['ship'], true) || preg_match(self::HISTORY, $path) === 1) {
                continue;
            }
            SourceScan::countMatches('~(?<![a-z0-9.@-])(?:[a-z0-9-]+\.)*prosper202\.com(?![a-z0-9-]|\.[a-z0-9])~', $source, $path, $matches);
            foreach ($matches[0] as $host) {
                $named[$host][] = $path;
            }
        }
        $script = (string) file_get_contents(SourceScan::repoRoot() . '/scripts/check-service-addresses.sh');
        self::assertGreaterThan(4, preg_match_all("~^    'https://([a-z0-9.-]+)/[^|']*\\|[^']+'$~m", $script, $asked));
        self::assertSame([], array_intersect(array_keys(self::NOT_ASKED), $asked[1]), 'The release check asks these now: take them off NOT_ASKED.');
        $hosts = array_values(array_unique([...$asked[1], ...array_keys(self::NOT_ASKED)]));
        sort($hosts);
        ksort($named);
        self::assertSame($hosts, array_keys($named), 'What ships names these addresses (second), and the release check asks these (first): '
            . json_encode(array_map(static fn (array $paths): string => $paths[0], $named), JSON_THROW_ON_ERROR));

        $workflow = (string) file_get_contents(SourceScan::repoRoot() . '/.github/workflows/release.yml');
        $check = strpos($workflow, "\n        run: ./scripts/check-service-addresses.sh\n");
        self::assertIsInt($check, 'the Release workflow runs the check');
        self::assertLessThan(strpos($workflow, 'build/scripts/package-release.sh' . "\n          version="), $check, 'before the build');
    }

    /** @return iterable<string, string> */
    private static function trackedText(): iterable
    {
        $root = SourceScan::repoRoot();
        if (!file_exists($root . '/.git')) {
            self::markTestSkipped('not a git checkout');
        }
        $files = array_filter(explode("\0", (string) shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z')));
        self::assertGreaterThan(1000, count($files), 'git ls-files listed almost nothing');
        foreach ($files as $path) {
            if (is_file("$root/$path") && !is_link("$root/$path")) {
                // The location databases are 90 MB: a binary file is known by its start.
                $start = file_get_contents("$root/$path", false, null, 0, 8000);
                self::assertIsString($start, $path);
                if (str_contains($start, "\0")) {
                    continue;
                }
                $source = file_get_contents("$root/$path");
                self::assertIsString($source, $path);
                yield $path => $source;
            }
        }
    }
}
