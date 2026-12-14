<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\ExportReader;
use Prosper202\AccountHealth\HealthCheck;
use Prosper202\AccountHealth\SampleExport;

/**
 * The sample export the page offers before one's own is at hand: it reads
 * whole, its reports agree with one another, and its check shows what the
 * tool finds (the zero-sales checks among them) rather than an empty page.
 */
final class SampleExportTest extends TestCase
{
    public function testTheSampleReadsWholeAndItsReportsAgree(): void
    {
        $d = ExportReader::read(SampleExport::TEXT);
        $byCampaign = [];
        foreach ($d->campaigns as $c) {
            $byCampaign[$c->name] = [$c->cost, $c->conv, $c->clicks];
        }
        self::assertCount(4, $byCampaign);
        $kw = [];
        foreach ($d->keywords as $k) {
            $kw[$k->campaign][0] = ($kw[$k->campaign][0] ?? 0.0) + $k->cost;
            $kw[$k->campaign][1] = ($kw[$k->campaign][1] ?? 0.0) + $k->conv;
            $kw[$k->campaign][2] = ($kw[$k->campaign][2] ?? 0.0) + $k->clicks;
        }
        foreach ($byCampaign as $name => [$cost, $conv, $clicks]) {
            self::assertEqualsWithDelta($cost, $kw[$name][0], 1e-6, "$name: its keywords' cost is the campaign's");
            self::assertEqualsWithDelta($conv, $kw[$name][1], 1e-6, "$name: its keywords' conversions");
            self::assertEqualsWithDelta($clicks, $kw[$name][2], 1e-6, "$name: its keywords' clicks are the campaign's");
        }
        self::assertLessThanOrEqual(1, count($d->currencies), 'one currency at most');
    }

    public function testItsCheckFindsSpendWithNoSalesBeyondChance(): void
    {
        $a = HealthCheck::answer(ExportReader::read(SampleExport::TEXT), 'USD', 'export', null);
        self::assertSame(9270.0, (float) $a['totals']['cost']);
        self::assertSame(215.0, (float) $a['totals']['conversions']);
        self::assertGreaterThan(0, $a['fix']);
        $checks = array_column($a['checks'], null, 'id');
        foreach (['kw-waste', 'st-waste', 'camp-zero'] as $id) {
            self::assertSame('fix', $checks[$id]['status'], $id);
            self::assertSame('likely_waste', $checks[$id]['money_kind'], $id);
            self::assertSame('google', $checks[$id]['judged_on'], $id);
        }
        $items = implode("\n", $checks['kw-waste']['items']);
        self::assertStringContainsString('"roof replacement cost" (phrase): $1,380, 0 conversions where', $items);
        self::assertLessThan(1380.0 + 600 + 520 + 360, $checks['kw-waste']['money'], 'spend less its likely worth');
    }
}
