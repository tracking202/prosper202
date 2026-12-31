<?php

declare(strict_types=1);

namespace Tests\Report\Bots;

use PHPUnit\Framework\TestCase;
use Prosper202\Report\Bots\BotClickModel;

/**
 * What BotClickModel reads that the reference scoring has no column for
 * (Prosper202's bot check, the always-filtered list, the crawler ranges,
 * landing page clicks, masked addresses), and how it holds its memory
 * (one stream per address, the costliest flagged addresses, a cap on
 * placements).
 */
final class BotClickModelTest extends TestCase
{
    private const int NOON = 1764590400; // 2025-12-01 12:00 UTC

    /** @param array<string, mixed> $over */
    private static function click(int $t, array $over = []): array
    {
        return $over + [
            't' => $t, 'day' => gmdate('Y-m-d', $t), 'country' => 'US',
            'isp' => 'Comcast Cable',
            'place' => '', 'conv' => false, 'cost' => 1.0, 'bot' => false, 'listed' => false, 'crawler' => false,
            'clicked_out' => null, 'campaign' => '', 'keyword' => '', 'click_id' => false, 'filtered' => false,
        ];
    }

    /** @return array<string, int> signal => clicks */
    private static function signals(array $result): array
    {
        $out = [];
        foreach ($result['signals'] as $s) {
            $out[$s['signal']] = $s['clicks'];
        }

        return $out;
    }

    public function testTheBotCheckAndTheAlwaysFilteredListMakeAClickLikelyOnTheirOwn(): void
    {
        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [self::click(self::NOON, ['bot' => true, 'filtered' => true])]);
        $m->add('198.51.100.2', true, [self::click(self::NOON, ['listed' => true])]);
        // a bot that converted is still a bot; a buyer from the list is not cleared either,
        // since the list is the owner's word
        $m->add('198.51.100.3', true, [self::click(self::NOON, ['bot' => true, 'conv' => true])]);
        $r = $m->result();

        self::assertSame(3, $r['likely']);
        self::assertSame(1, $r['likely_filtered']);
        self::assertSame(['botua' => 2, 'listed' => 1], array_filter(self::signals($r)));
        self::assertSame(['198.51.100.1', '198.51.100.2'], $r['exclude_ips'], 'a converting address is not excluded');
    }

    /**
     * An address is offered for exclusion only with 3 likely clicks, unless
     * the bot check, the list or a crawler range flagged one: one or two
     * clicks that only look odd may be a person's.
     */
    public function testOneOrTwoClicksThatOnlyLookOddDoNotExcludeAnAddress(): void
    {
        $dcBounce = ['isp' => 'Hetzner Online GmbH', 'clicked_out' => false];
        $m = new BotClickModel(['US']);
        $m->add('198.51.100.1', true, [self::click(self::NOON, $dcBounce)]);
        $m->add('198.51.100.2', true, [
            self::click(self::NOON, ['country' => 'BR']),
            self::click(self::NOON + 20, ['country' => 'BR']),
        ]);
        $m->add('198.51.100.3', true, [
            self::click(self::NOON, ['country' => 'BR']),
            self::click(self::NOON + 20, ['country' => 'BR']),
            self::click(self::NOON + 40, ['country' => 'BR']),
        ]);
        $m->add('198.51.100.4', true, [self::click(self::NOON, ['bot' => true])]);
        $m->add('198.51.100.5', true, [self::click(self::NOON, ['crawler' => true, 'clicked_out' => false])]);
        // three single odd clicks in one /24 make no wildcard either
        foreach ([1, 2, 3] as $i) {
            $m->add("192.0.2.$i", true, [self::click(self::NOON + $i, $dcBounce)]);
        }
        $r = $m->result();

        self::assertSame(1 + 2 + 3 + 1 + 1 + 3, $r['likely'], 'each odd click still scores likely');
        self::assertSame(['198.51.100.3', '198.51.100.4', '198.51.100.5'], $r['exclude_ips']);
        self::assertSame([], $r['wildcards']);
    }

    public function testDataCentreNamesMatchAsWordsAndLeaveOutNetworksPeopleUse(): void
    {
        foreach (
            [
                'Amazon.com, Inc.' => true, 'Amazon AWS' => true, 'AWS EC2 (us-east-1)' => true, 'Hetzner Online GmbH' => true,
                'ServerMania Inc.' => true, 'OVH SAS' => true, 'Microsoft Azure' => true, 'NordVPN' => false,
                'Example VPN Services' => true, 'Dawson Communications' => false, 'Observer Networks' => false,
                'Cloudflare, Inc.' => false, 'Cogent Communications' => false, 'Hurricane Electric LLC' => false,
                'Comcast Cable' => false, 'Spectrum' => false,
            ] as $isp => $dc
        ) {
            self::assertSame($dc, preg_match(BotClickModel::DATA_CENTRE, $isp) === 1, $isp);
        }
    }

    /**
     * A click from where a user of the install signed in is the owner's
     * own test click: not scored, its address never excluded, and its /24
     * never widened over.
     */
    public function testTheOwnersOwnClicksAreNotScoredOrExcluded(): void
    {
        $m = new BotClickModel();
        $m->startAddress('203.0.113.9', true);
        for ($i = 0; $i < 4; $i++) {
            $m->ownClick();
        }
        $m->endAddress();
        foreach ([1, 2, 3] as $i) {
            $m->add("203.0.113.$i", true, [self::click(self::NOON + $i, ['bot' => true])]);
        }
        $m->startAddress('198.51.100.7', true);
        $m->ownClick();
        foreach ([0, 10, 20] as $s) {
            $m->click(self::click(self::NOON + $s, ['bot' => true]));
        }
        $m->endAddress();
        $r = $m->result();

        self::assertSame(6, $r['clicks'], 'own clicks are not scored');
        self::assertSame(4, $r['addresses'], 'an address with only own clicks is not counted');
        self::assertSame(['203.0.113.1', '203.0.113.2', '203.0.113.3'], $r['ip_list'], 'no wildcard over the owner');
        self::assertNotContains('198.51.100.7', $r['exclude_ips'], 'an address the owner clicked from is kept');
        self::assertStringContainsString('Your own clicks: 5 clicks came', implode(' ', $r['not_checked']));
    }

    public function testACrawlerRangeIsADataCentreWhateverItsIspSays(): void
    {
        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [self::click(self::NOON, ['crawler' => true, 'isp' => ''])]);
        $m->add('198.51.100.2', true, [self::click(self::NOON, ['isp' => 'Hetzner Online GmbH'])]);
        $m->add('198.51.100.3', true, [self::click(self::NOON, ['isp' => 'Comcast Cable'])]);
        $r = $m->result();

        self::assertSame(2, self::signals($r)['dc']);
        self::assertSame(0, $r['likely'], 'a data centre alone (4) is suspect, not likely');
        self::assertSame(2, $r['suspect']);
    }

    public function testLeavingTheLandingPageCountsOnlyForLandingPageClicks(): void
    {
        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [self::click(self::NOON, ['clicked_out' => false, 'isp' => 'OVH SAS'])]);
        $m->add('198.51.100.2', true, [self::click(self::NOON, ['clicked_out' => true, 'isp' => 'OVH SAS'])]);
        $m->add('198.51.100.3', true, [self::click(self::NOON, ['clicked_out' => null, 'isp' => 'OVH SAS'])]);
        $r = $m->result();

        self::assertSame(1, self::signals($r)['noact']);
        self::assertSame(1, $r['likely'], 'data centre (4) and no click on to the offer (1)');
        self::assertSame('198.51.100.1', $r['flagged'][0]['address']);
        self::assertStringNotContainsString('Landing page activity', implode("\n", $r['not_checked']));
    }

    public function testRepeatsAreCountedPerDayAndTheMinuteCheckCrossesMidnight(): void
    {
        $m = new BotClickModel();
        $midnight = 1764633600; // 2025-12-02 00:00 UTC
        // two on each side of midnight, ten seconds apart across it
        $m->add('198.51.100.1', true, [
            self::click($midnight - 5000), self::click($midnight - 5),
            self::click($midnight + 5), self::click($midnight + 5000),
        ]);
        $r = $m->result();
        self::assertSame(0, self::signals($r)['repeat']);
        self::assertSame(2, self::signals($r)['fast']);

        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [
            self::click(self::NOON), self::click(self::NOON + 3000),
            self::click(self::NOON + 6000), self::click(self::NOON + 90000),
        ]);
        self::assertSame(3, self::signals($m->result())['repeat'], 'the first day\'s three, not the next day\'s one');
    }

    public function testAMaskedAddressSkipsTheAddressChecksAndIsNeverExcluded(): void
    {
        $m = new BotClickModel();
        $ovh = ['isp' => 'OVH SAS'];
        $burst = [self::click(self::NOON, $ovh), self::click(self::NOON + 5, $ovh), self::click(self::NOON + 9, $ovh)];
        $m->add('198.51.100.0', false, $burst);
        $m->add('2001:db8:1::', false, $burst);
        $r = $m->result();

        self::assertSame(0, self::signals($r)['fast'] + self::signals($r)['repeat']);
        self::assertSame(6, $r['masked_clicks']);
        self::assertSame([], $r['exclude_ips']);
        self::assertTrue($r['flagged'][0]['masked']);
        self::assertFalse($r['flagged'][0]['exclude']);
        self::assertStringContainsString('6 clicks have addresses masked', implode("\n", $r['not_checked']));
    }

    public function testClicksWithNoAddressAreScoredButListedUnderNone(): void
    {
        $m = new BotClickModel();
        $m->add('', false, [self::click(self::NOON, ['bot' => true]), self::click(self::NOON + 1, ['bot' => true])]);
        $r = $m->result();

        self::assertSame(2, $r['likely']);
        self::assertSame(0, $r['addresses']);
        self::assertSame([], $r['flagged']);
        self::assertSame(0, self::signals($r)['fast'], 'no address, no minute check');
    }

    public function testCostIsTheClicksOwnOrTheCostPerClickNeverAGuess(): void
    {
        $m = new BotClickModel([], 0.5);
        $m->add('198.51.100.1', true, [
            self::click(self::NOON, ['bot' => true, 'cost' => 2.0]),
            self::click(self::NOON + 100, ['bot' => true, 'cost' => 0.0]),
        ]);
        $r = $m->result();
        self::assertEqualsWithDelta(2.5, $r['likely_cost'], 1e-9);
        self::assertTrue($r['cost_known']);

        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [self::click(self::NOON, ['bot' => true, 'cost' => 0.0])]);
        $r = $m->result();
        self::assertSame(0.0, $r['likely_cost']);
        self::assertFalse($r['cost_known']);
    }

    public function testTargetsFlagOtherCountriesOnlyWhenNamed(): void
    {
        $m = new BotClickModel(['US']);
        $m->add('198.51.100.1', true, [
            self::click(self::NOON, ['country' => 'BR']),
            self::click(self::NOON + 900, ['country' => '']),
        ]);
        self::assertSame(1, self::signals($m->result())['geo']);

        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [self::click(self::NOON, ['country' => 'BR'])]);
        $r = $m->result();
        self::assertSame(0, self::signals($r)['geo']);
        self::assertStringContainsString('name the countries you target', implode("\n", $r['not_checked']));
    }

    public function testTheSmallHoursAreTheVisitorsNotTheAccounts(): void
    {
        $twoThirtyUtc = self::NOON - 9 * 3600 - 1800; // 2025-12-01 02:30 UTC
        self::assertTrue(BotClickModel::nightWhereClicked($twoThirtyUtc, 'GB'));
        // the same instant is 08:00 in India and 11:30 in Japan
        self::assertFalse(BotClickModel::nightWhereClicked($twoThirtyUtc, 'IN'));
        self::assertFalse(BotClickModel::nightWhereClicked($twoThirtyUtc, 'JP'));
        // 02:30 in Tokyo
        self::assertTrue(BotClickModel::nightWhereClicked(self::NOON - 9 * 3600 - 1800 - 9 * 3600 + 24 * 3600, 'JP'));
        // the US spans Hawaii to New York: no instant is the small hours in all of it
        for ($h = 0; $h < 24; $h++) {
            self::assertFalse(BotClickModel::nightWhereClicked(self::NOON + $h * 3600, 'US'), "US at +$h h");
        }
        self::assertFalse(BotClickModel::nightWhereClicked($twoThirtyUtc, ''));
        self::assertFalse(BotClickModel::nightWhereClicked($twoThirtyUtc, 'XX'));

        // A data-centre click at 02:30 UTC (an account in London reads 2:30 AM)
        // from India is mid-morning there: 4, suspect, not likely.
        $m = new BotClickModel();
        $m->add('198.51.100.1', true, [self::click($twoThirtyUtc, ['country' => 'IN', 'isp' => 'DigitalOcean LLC'])]);
        $m->add('198.51.100.2', true, [self::click($twoThirtyUtc, ['country' => 'GB', 'isp' => 'DigitalOcean LLC'])]);
        $r = $m->result();
        self::assertSame(1, $r['likely']);
        self::assertSame(1, $r['suspect']);
        self::assertSame(1, self::signals($r)['hour']);
    }

    public function testStreamingAnAddressAnswersAsAddingItWhole(): void
    {
        mt_srand(7);
        $clicks = [];
        for ($i = 0; $i < 400; $i++) {
            $clicks[] = self::click(self::NOON + mt_rand(0, 4 * 86400), [
                'isp' => mt_rand(0, 3) === 0 ? 'Amazon AWS' : 'Comcast Cable', 'conv' => mt_rand(0, 9) === 0,
                'clicked_out' => [null, true, false][mt_rand(0, 2)], 'cost' => mt_rand(0, 300) / 100,
                'place' => 'p' . mt_rand(1, 6),
            ]);
        }
        $streamed = new BotClickModel(['US'], 0.4);
        $added = new BotClickModel(['US'], 0.4);
        $sorted = $clicks;
        usort($sorted, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);
        foreach (array_chunk($sorted, 37) as $k => $chunk) {
            $ip = '198.51.100.' . ($k % 5 + 1);
            $streamed->startAddress($ip, true);
            foreach ($chunk as $c) {
                $streamed->click($c);
            }
            $streamed->endAddress();
            $shuffled = $chunk;
            shuffle($shuffled);
            $added->add($ip, true, $shuffled);
        }
        self::assertEquals($added->result(), $streamed->result());
    }

    public function testClicksOutOfOrderAndUnbalancedCallsAreRefused(): void
    {
        $m = new BotClickModel();
        $m->startAddress('198.51.100.1', true);
        $m->click(self::click(self::NOON));
        try {
            $m->click(self::click(self::NOON - 1));
            self::fail('an earlier click was taken');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('time order', $e->getMessage());
        }
        $this->expectException(\LogicException::class);
        $m->result();
    }

    /**
     * Three excluded addresses make a /24 wildcard only when every address
     * seen in that /24 is excluded: a neighbour that converted, a masked row
     * (which stands for the whole /24) and an address that was not flagged
     * each keep the block out of the wildcard, alone.
     */
    public function testAWildcardCoversOnlyABlockWhoseEveryAddressIsExcluded(): void
    {
        $m = new BotClickModel();
        $bot = ['bot' => true];
        foreach (['203.0.113', '198.51.100', '192.0.2', '10.9.8'] as $block) {
            for ($i = 1; $i <= 3; $i++) {
                $m->add("$block.$i", true, [self::click(self::NOON + $i, $bot)]);
            }
        }
        $m->add('203.0.113.50', true, [self::click(self::NOON + 60, ['conv' => true])]);
        $m->add('198.51.100.0', false, [self::click(self::NOON + 70)]);
        $m->add('192.0.2.77', true, [self::click(self::NOON + 80)]);
        $r = $m->result();

        self::assertCount(12, $r['exclude_ips'], 'each bot address is still excluded on its own');
        self::assertSame(['10.9.8.*'], array_column($r['wildcards'], 'block'), 'only the block with nothing else');
        self::assertContains('10.9.8.*', $r['ip_list']);
        foreach (['203.0.113', '198.51.100', '192.0.2'] as $block) {
            self::assertNotContains("$block.*", $r['ip_list'], "$block.* would cover what was kept");
            for ($i = 1; $i <= 3; $i++) {
                self::assertContains("$block.$i", $r['ip_list']);
            }
        }
        self::assertNotContains('203.0.113.50', $r['ip_list']);
    }

    public function testConversionsOnLikelyClicksAreCountedApart(): void
    {
        $m = new BotClickModel();
        // one likely click (the bot check), two that are not, one of them a sale
        $m->add('203.0.113.9', true, [
            self::click(self::NOON, ['bot' => true]),
            self::click(self::NOON + 3600),
            self::click(self::NOON + 7200, ['conv' => true]),
        ]);
        // a likely click that converted: the bot check keeps it likely
        $m->add('198.51.100.4', true, [self::click(self::NOON, ['bot' => true, 'conv' => true])]);
        $r = $m->result();

        self::assertSame(2, $r['likely']);
        self::assertSame(1, $r['likely_conversions']);
        self::assertSame(2, $r['likely_address_conversions']);
    }

    public function testTheCostliestFlaggedAddressesAreKeptAndEveryExcludedOneIsListed(): void
    {
        $m = new BotClickModel();
        $count = BotClickModel::KEEP_FLAGGED * 2 + 500;
        for ($i = 0; $i < $count; $i++) {
            // cost rises and falls so the costliest are spread through the stream
            $cost = (float) (($i * 7919) % $count + 1);
            $ip = '10.' . intdiv($i, 65536) . '.' . intdiv($i % 65536, 256) . '.' . ($i % 256 + 1);
            $m->add($ip, true, [self::click(self::NOON, ['bot' => true, 'cost' => $cost])]);
        }
        $r = $m->result();

        self::assertSame($count, $r['flagged_total']);
        self::assertCount(BotClickModel::KEEP_FLAGGED, $r['flagged']);
        $costs = array_column($r['flagged'], 'bad');
        self::assertSame((float) $count, $costs[0]);
        self::assertSame((float) ($count - BotClickModel::KEEP_FLAGGED + 1), $costs[BotClickModel::KEEP_FLAGGED - 1]);
        self::assertCount($count, $r['exclude_ips']);
        self::assertSame($r['flagged'][0]['address'], $r['exclude_ips'][0]);
    }

    public function testPlacementsPastTheCapAreCountedInNone(): void
    {
        $m = new BotClickModel();
        $clicks = [];
        for ($i = 0; $i <= BotClickModel::MAX_PLACES + 1; $i++) {
            $clicks[] = self::click(self::NOON + $i, ['place' => "p$i", 'bot' => true]);
        }
        $m->add('', false, $clicks);
        $r = $m->result();

        self::assertCount(BotClickModel::MAX_PLACES, $r['places']);
        self::assertStringContainsString('2 clicks from others are in no placement', implode("\n", $r['not_checked']));
    }

    public function testAMaskedAddressReadsAsOne(): void
    {
        self::assertTrue(BotClickModel::isMasked('203.0.113.0'));
        self::assertFalse(BotClickModel::isMasked('203.0.113.9'));
        self::assertTrue(BotClickModel::isMasked('2001:db8:1::'));
        self::assertFalse(BotClickModel::isMasked('2001:db8:1::5'));
        self::assertFalse(BotClickModel::isMasked(''));
        self::assertFalse(BotClickModel::isMasked('not an address'));
    }

    public function testTheConstructorRefusesWhatItCannotRead(): void
    {
        foreach ([[['us'], null], [['USA'], null], [[], 0.0], [[], -1.0]] as [$targets, $cpc]) {
            try {
                new BotClickModel($targets, $cpc);
                self::fail('accepted ' . json_encode([$targets, $cpc]));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
