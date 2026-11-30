<?php

declare(strict_types=1);

namespace Tests\Click\Filter;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\AddressRange;
use Prosper202\Click\Filter\ClickFilterEntry;
use Prosper202\Click\Filter\MysqlClickFilterStore;
use Prosper202\Database\Connection;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * The list entry the server picks for a click is the one the rule names
 * (documentation/invariants/click.md, CLICK-19): of the account's entries
 * whose block holds the address, an "always count" one before an "always
 * filter" one, then the narrowest, then the oldest; and never another
 * account's or the other family's. MysqlClickFilterStore::match() asks it in
 * SQL over packed bytes; this asks the same of AddressRange::contains() in
 * PHP, over lists of nested and overlapping blocks.
 *
 * @group integration
 */
final class ClickFilterMatchIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 990711;
    private const OTHER = 990712;

    /** Blocks that nest, touch and overlap, in both families, and a block of each next to them. */
    private const BLOCKS = [
        '10.0.0.0/8', '10.1.0.0/16', '10.1.2.0/24', '10.1.2.0/30', '10.1.2.3', '10.1.2.4/30', '10.1.3.0/24',
        '10.2.0.0/16', '11.0.0.0/8', '10.1.2.128/25', '255.255.255.255', '0.0.0.0/8',
        '2001:db8::/32', '2001:db8:1::/48', '2001:db8:1::/64', '2001:db8:1::1', '2001:db8:1:0:8000::/65',
        '2001:db9::/32', 'a01:203::/32', 'a01::/16',
    ];

    private const PROBES = [
        '10.1.2.3', '10.1.2.2', '10.1.2.4', '10.1.2.7', '10.1.2.8', '10.1.2.127', '10.1.2.128', '10.1.2.255',
        '10.1.3.0', '10.1.255.255', '10.2.0.0', '10.255.255.255', '11.0.0.0', '9.255.255.255', '12.0.0.0',
        '255.255.255.255', '255.255.255.254', '0.0.0.0', '0.255.255.255', '1.0.0.0', '::ffff:10.1.2.3',
        '2001:db8:1::1', '2001:db8:1::2', '2001:db8:1:0:8000::', '2001:db8:1:0:7fff:ffff:ffff:ffff',
        '2001:db8:1:1::', '2001:db8:2::', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', '2001:db9::', '2001:dba::',
        'a01:203::', 'a01:203:405:607::', 'a01:ffff::', 'a02::', '::1',
    ];

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
    }

    private static function cleanUp(): void
    {
        foreach (['202_click_filter_entries', '202_click_filter_settings'] as $table) {
            self::q("DELETE FROM $table WHERE user_id IN (" . self::OWNER . ', ' . self::OTHER . ')');
        }
    }

    public function testTheEntryTheServerPicksIsTheOneTheRuleNames(): void
    {
        $store = new MysqlClickFilterStore(new Connection(self::requireScratch()));
        $probed = 0;
        Property::forAll(
            'match() is the count-first, narrowest, oldest of the account\'s entries that contain the address',
            static function (Randomizer $r): array {
                $list = [];
                foreach ($r->shuffleArray(self::BLOCKS) as $i => $block) {
                    if ($i < $r->getInt(1, 9)) {
                        $list[] = [$block, $r->getInt(0, 2) === 0 ? ClickFilterEntry::COUNT : ClickFilterEntry::FILTER, $r->getInt(0, 3) === 0];
                    }
                }

                return $list;
            },
            static function (array $list) use ($store, &$probed): void {
                self::cleanUp();
                /** @var list<ClickFilterEntry> $mine */
                $mine = [];
                foreach ($list as [$block, $action, $others]) {
                    $entry = $store->addEntry($others ? self::OTHER : self::OWNER, AddressRange::parse($block), $action, '');
                    if (!$others) {
                        $mine[] = $entry;
                    }
                }
                foreach (self::PROBES as $address) {
                    $packed = AddressRange::packedForMatch($address);
                    self::assertIsString($packed);
                    $holding = array_values(array_filter($mine, static fn (ClickFilterEntry $e): bool => $e->range->contains($packed)));
                    usort($holding, static fn (ClickFilterEntry $a, ClickFilterEntry $b): int => [
                        $b->action === ClickFilterEntry::COUNT, $b->range->prefix, $a->id,
                    ] <=> [$a->action === ClickFilterEntry::COUNT, $a->range->prefix, $b->id]);
                    $expected = $holding[0] ?? null;

                    $picked = $store->match(self::OWNER, $packed);
                    self::assertSame($expected?->toArray(), $picked?->toArray(), $address);
                    $probed++;
                }
            },
            40
        );

        self::assertGreaterThanOrEqual(40 * count(self::PROBES), $probed);
    }

    /** What the list stores for a block is the block: read back, it holds the same addresses. */
    public function testAStoredBlockIsReadBackAsTheBlockItWas(): void
    {
        self::cleanUp();
        $store = new MysqlClickFilterStore(new Connection(self::requireScratch()));
        foreach (self::BLOCKS as $block) {
            $range = AddressRange::parse($block);
            $entry = $store->addEntry(self::OWNER, $range, ClickFilterEntry::FILTER, '');
            $read = $store->entry(self::OWNER, $entry->id);
            self::assertNotNull($read);
            self::assertSame([$range->family, bin2hex($range->start), bin2hex($range->end), $range->prefix], [
                $read->range->family, bin2hex($read->range->start), bin2hex($read->range->end), $read->range->prefix,
            ], $block);
            $row = self::$db->query('SELECT HEX(range_start) AS s, HEX(range_end) AS e FROM 202_click_filter_entries WHERE entry_id = ' . $entry->id);
            self::assertInstanceOf(\mysqli_result::class, $row);
            self::assertSame(['s' => strtoupper(bin2hex($range->start)), 'e' => strtoupper(bin2hex($range->end))], $row->fetch_assoc());
        }
    }
}
