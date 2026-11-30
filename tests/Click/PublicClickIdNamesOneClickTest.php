<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Tests\Support\Property;

/**
 * A click's public id (a cloaked link's pci) names that click alone
 * (documentation/invariants/click.md, CLICK-15): a digit, the click id, a
 * digit. pci.php redirects whoever holds a public id to the click's
 * destination and records its exit, so two clicks sharing one would send a
 * visitor to another visitor's offer.
 */
final class PublicClickIdNamesOneClickTest extends TestCase
{
    /**
     * Every statement in the click scripts that gives a click its public id:
     * a new one in the form below, or the one the click already has (a
     * re-click's, a parallel-tracking click's stored row).
     */
    private const ASSIGNMENTS = [
        'tracking202/redirect/dl.php' => [
            "\$click_id_public = '';",
            '$click_id_public = random_int(1, 9) . $click_id . random_int(1, 9);',
        ],
        'tracking202/redirect/rtr.php' => [
            "\$click_id_public = \$reClick !== null && \$reClick['click_id_public'] !== '' && \$reClick['click_id_public'] !== '0'"
                . " ? \$reClick['click_id_public'] : random_int(1,9) . \$click_id . random_int(1,9);",
        ],
        'tracking202/static/record_adv.php' => [
            '$click_id_public = $raParallelClick->clickIdPublic;',
            '$click_id_public = random_int(1, 9) . $click_id . random_int(1, 9);',
        ],
        'tracking202/static/record_simple.php' => [
            '$click_id_public = $rsParallelClick->clickIdPublic;',
            '$click_id_public = random_int(1, 9) . $click_id . random_int(1, 9);',
        ],
    ];

    /** The premise the proof below stands on: a new public id is always digit, click id, digit. */
    public function testEveryClickScriptBuildsThePublicIdAsDigitIdDigit(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];
        foreach (['tracking202/redirect', 'tracking202/static'] as $directory) {
            foreach ((array) glob($root . '/' . $directory . '/*.php') as $path) {
                $source = (string) file_get_contents((string) $path);
                if (preg_match_all('/\$click_id_public\s*=(?!=)[^;]*;/', $source, $matches) > 0) {
                    $found[substr((string) $path, strlen($root) + 1)] = array_map(
                        static fn (string $statement): string => (string) preg_replace('/\s+/', ' ', $statement),
                        $matches[0]
                    );
                }
            }
        }
        ksort($found);

        self::assertSame(self::ASSIGNMENTS, $found);
    }

    public function testEveryPublicIdOfAClickNamesThatClickAndNoOther(): void
    {
        /** @var array<string, int> $clickOf */
        $clickOf = [];
        $checked = Property::exhaust(
            'd1 . id . d2 is a click id-shaped number whose middle digits are id, and no other click makes it',
            (static function (): iterable {
                $ids = range(1, 3000);
                foreach ([9_999, 10_000, 99_999, 100_000, 999_999_999, 9_999_999_999, ClickId::EDGE_FIRST, 90_000_000_000, 99_999_999_999] as $edge) {
                    $ids[] = $edge;
                }
                foreach ($ids as $id) {
                    for ($first = 1; $first <= 9; $first++) {
                        for ($last = 1; $last <= 9; $last++) {
                            yield [$id, $first . $id . $last];
                        }
                    }
                }
            })(),
            static function (array $case) use (&$clickOf): void {
                [$id, $public] = $case;
                $read = ClickId::parse($public);
                self::assertIsInt($read, 'pci.php reads it as one id');
                self::assertSame($public, (string) $read);
                self::assertSame((string) $id, substr($public, 1, -1));
                self::assertSame($id, $clickOf[$public] ??= $id);
            }
        );

        self::assertSame(3009 * 81, $checked);
    }
}
