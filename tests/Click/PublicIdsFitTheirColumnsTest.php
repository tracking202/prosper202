<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\PublicId;
use Tests\Support\SourceScan;

/**
 * The public id of a campaign, landing page or redirector names one row and
 * fits its column (documentation/invariants/click.md CLICK-29): a digit, the
 * row id, a digit, with the leading digit drawn from those that fit. Made
 * with a fixed 1-9 leading digit, a row past the first ten million was
 * clamped to the column's maximum by a non-strict server, so every such row shared one id,
 * and refused by a strict one. They are read by PublicId::parse(), which is
 * ClickId::parse() (CLICK-01).
 */
final class PublicIdsFitTheirColumnsTest extends TestCase
{
    /** Click scripts make the click's public id for BIGINT UNSIGNED (CLICK-15); the frozen rungs are as tagged. */
    private const OWN_GENERATORS = [
        'tracking202/static/record_simple.php', 'tracking202/static/record_adv.php',
        'tracking202/redirect/dl.php', 'tracking202/redirect/rtr.php', '202-config/functions-upgrade.php',
        '202-config/Click/PublicId.php',
    ];

    public function testEveryRowIdNearAColumnsLimitGetsAnIdThatFitsAndNamesIt(): void
    {
        foreach ([PublicId::UNSIGNED_INT_MAX, PublicId::SIGNED_INT_MAX] as $max) {
            // The largest row id whose smallest public id (1, id, 1) fits.
            $last = 10 ** (strlen((string) $max) - 2) - 1;
            self::assertLessThanOrEqual($max, (int) ('1' . $last . '9'));
            $rows = [1, 2, 9, 10, 99, 100, $last, $last - 1];
            for ($p = 1; $p <= 9; $p++) {
                foreach ([-2, -1, 0, 1, 2] as $d) {
                    $rows[] = 10 ** $p + $d;
                    $rows[] = 2 * 10 ** $p + $d;
                    $rows[] = 4 * 10 ** $p + $d;
                }
            }
            foreach (array_unique($rows) as $row) {
                if ($row < 1) {
                    continue;
                }
                if ($row > $last) {
                    try {
                        PublicId::forRow($row, $max);
                        self::fail("row $row was given an id past $max");
                    } catch (\RangeException $e) {
                        self::assertStringContainsString((string) $row, $e->getMessage());
                    }
                    continue;
                }
                for ($i = 0; $i < 40; $i++) {
                    $id = PublicId::forRow($row, $max);
                    self::assertLessThanOrEqual($max, $id, "row $row");
                    self::assertSame($id, PublicId::parse((string) $id), "row $row");
                    self::assertSame((string) $row, substr((string) $id, 1, -1), "row $row: the middle digits are the row");
                }
            }
            // The last row id that fits does fit, and the next does not.
            self::assertLessThanOrEqual($max, PublicId::forRow($last, $max));
        }
    }

    public function testEveryPublicIdIsMadeByTheOneGenerator(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            if (in_array($path, self::OWN_GENERATORS, true)) {
                continue;
            }
            if (preg_match('/random_int\(\s*1\s*,\s*\$?\w+\s*\)\s*\.\s*\$/', $source) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found, 'make a public id with PublicId::forRow(), which keeps it inside its column');
    }
}
